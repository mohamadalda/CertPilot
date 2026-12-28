#!/usr/bin/python3 -I
"""ssl-txn: satu-satunya kode berhak root di server target Linux.

Subcommand: version | detect | start <stage_dir> | status <id> | commit <id> | rollback <id>

Prinsip:
- Perintah tes/reload dan path file berasal dari deteksi helper sendiri (atau template
  yang dipasang admin di /etc/ssl-updater/custom.d), bukan dari rencana yang dikirim.
- Transaksi berjalan lepas dari sesi SSH. Bila tidak ada commit sampai batas waktu,
  helper mengembalikan file lama sendiri.
Kompatibel Python 3.6+, hanya pustaka standar.
"""
import errno
import fcntl
import glob
import hashlib
import json
import os
import pwd
import re
import shlex
import shutil
import socket
import ssl
import stat
import subprocess
import sys
import time
import xml.etree.ElementTree as ET

VERSION = "1.1.1"
STATE = os.environ.get("SSL_TXN_STATE", "/var/lib/ssl-updater")
BACKUP = os.environ.get("SSL_TXN_BACKUP", "/var/backups/ssl-updater")
CUSTOM = os.environ.get("SSL_TXN_CUSTOM", "/etc/ssl-updater/custom.d")
MATERIAL = {"fullchain": "fullchain.pem", "cert": "cert.pem", "chain": "chain.pem",
            "key": "key.pem", "bundle": "bundle.pem"}
TERMINAL = ("committed", "rolled_back", "rollback_failed", "failed", "dry_run_ok")
ID_RE = re.compile(r"^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$")
PATH = "/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"


class TxnError(Exception):
    pass


# ---------------------------------------------------------------- utilitas

def sh(cmd, timeout=60, env=None, user=None):
    def drop():
        os.setgroups([])
        os.setgid(user[1])
        os.setuid(user[0])
    e = {"PATH": PATH, "LANG": "C", "LC_ALL": "C"}
    e.update(env or {})
    try:
        p = subprocess.run(cmd, stdout=subprocess.PIPE, stderr=subprocess.STDOUT,
                           stdin=subprocess.DEVNULL, timeout=timeout, env=e,
                           preexec_fn=drop if user else None)
        return p.returncode, p.stdout.decode("utf-8", "replace")
    except FileNotFoundError:
        return 127, "perintah tidak ditemukan: %s" % cmd[0]
    except subprocess.TimeoutExpired:
        return 124, "perintah melewati batas waktu: %s" % cmd[0]


def which(name):
    return shutil.which(name, path=PATH)


def redact(text):
    text = re.sub(r"-----BEGIN [^-]*PRIVATE KEY-----.*?(-----END [^-]*PRIVATE KEY-----|\Z)",
                  "[KUNCI DISENSOR]", text or "", flags=re.S)
    text = re.sub(r"(?i)((?:pass(?:word|phrase|wd)?|secret|token|api[_-]?key|authorization|"
                  r"keystorePass|certificateKeystorePassword)[\"']?\s*[=:]\s*)(\"[^\"]*\"|'[^']*'|\S+)",
                  r"\1[DISENSOR]", text)
    return text


def tail(text, n=25):
    return redact("\n".join((text or "").strip().splitlines()[-n:]))[-3000:]


def write_json(path, data):
    tmp = path + ".tmp"
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "w") as f:
        json.dump(data, f)
        f.flush()
        os.fsync(f.fileno())
    os.replace(tmp, path)


def read_json(path):
    with open(path) as f:
        return json.load(f)


def first_cert(text):
    m = re.search(r"-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----", text or "", re.S)
    return m.group(0) if m else None


def pem_fp(pem):
    return hashlib.sha256(ssl.PEM_cert_to_DER_cert(pem)).hexdigest()


def handshake(host, port, sni=None, timeout=4):
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
    ctx.check_hostname = False
    ctx.verify_mode = ssl.CERT_NONE
    with socket.create_connection((host, int(port)), timeout=timeout) as raw:
        with ctx.wrap_socket(raw, server_hostname=sni or None) as s:
            der = s.getpeercert(binary_form=True)
    return hashlib.sha256(der).hexdigest(), ssl.DER_cert_to_PEM_cert(der)


# ---------------------------------------------------------------- batas kepercayaan
# Helper berjalan sebagai root atas permintaan akun login yang tidak berhak root. Apa pun yang bisa
# diubah akun itu (proses, konfigurasi, symlink) tidak boleh mengarahkan helper ke file di luar
# jangkauan akun tersebut.

INVOKER = None  # uid akun yang memanggil lewat sudo; None berarti root sendiri


def set_invoker(uid):
    global INVOKER
    INVOKER = int(uid) if uid not in (None, "", 0, "0") else None


def can_write(st):
    if INVOKER is None:
        return False
    if st.st_uid == INVOKER or st.st_mode & 0o002:
        return True
    try:
        u = pwd.getpwuid(INVOKER)
        groups = os.getgrouplist(u.pw_name, u.pw_gid)
    except KeyError:
        groups = []
    return bool(st.st_mode & 0o020 and st.st_gid in groups)


def reach(path):
    """(path asli, True bila akun login bisa mengalihkan path ini ke file lain)."""
    todo, cur, open_dir, hops = [c for c in path.split("/") if c][::-1], "/", False, 0
    while todo:
        c = todo.pop()
        if c == ".":
            continue
        if c == "..":
            cur = os.path.dirname(cur)
            continue
        d, nxt = os.lstat(cur), os.path.join(cur, c)
        st = os.lstat(nxt)
        # Di direktori sticky (/tmp) hanya pemilik entri yang bisa menggantinya
        if can_write(d) and (not d.st_mode & stat.S_ISVTX or INVOKER in (d.st_uid, st.st_uid)):
            open_dir = True
        if stat.S_ISLNK(st.st_mode):
            hops += 1
            if hops > 40:
                raise OSError(errno.ELOOP, "terlalu banyak symlink", path)
            target = os.readlink(nxt)
            if target.startswith("/"):
                cur = "/"
            todo.extend([x for x in target.split("/") if x][::-1])
        else:
            cur = nxt
    return cur, open_dir


def controlled(path):
    """File ini memang sudah bisa diubah akun login tanpa helper."""
    if INVOKER is None:
        return False
    try:
        real, open_dir = reach(path)
        return open_dir or can_write(os.lstat(real))
    except (OSError, IOError):
        return True


def settle(path, untrusted=False):
    """Path asli yang aman dipakai, atau None bila akun login bisa mengarahkannya ke file yang
    bukan haknya. Hasilnya dibuka tanpa mengikuti symlink, jadi pertukaran sesudah ini tidak berpengaruh."""
    try:
        real, open_dir = reach(path)
        if INVOKER is None or not (untrusted or open_dir):
            return real
        return real if controlled(real) and os.lstat(real).st_nlink == 1 else None
    except (OSError, IOError):
        return None


def root_only(path):
    """File dan semua direktori di atasnya hanya bisa diubah root."""
    p = os.path.realpath(path)
    while True:
        st = os.lstat(p)
        if st.st_uid != 0 or st.st_mode & 0o022:
            return False
        if p == "/":
            return True
        p = os.path.dirname(p)


def open_real(path, flags, mode=0o600):
    """Buka path yang sudah diselesaikan tanpa mengikuti symlink di komponen mana pun."""
    parts = [c for c in path.split("/") if c]
    d = os.open("/", os.O_RDONLY | os.O_DIRECTORY)
    try:
        for c in parts[:-1]:
            n = os.open(c, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=d)
            os.close(d)
            d = n
        fd = os.open(parts[-1], flags | os.O_NOFOLLOW | os.O_NONBLOCK, mode, dir_fd=d)
    finally:
        os.close(d)
    st = os.fstat(fd)
    if not stat.S_ISREG(st.st_mode) or (st.st_nlink > 1 and controlled(path)):
        os.close(fd)
        raise TxnError("%s bukan file biasa" % path)
    return fd


def read_real(path):
    with os.fdopen(open_real(path, os.O_RDONLY), "rb") as f:
        return f.read(), os.fstat(f.fileno())


def in_place(path, data):
    """Tulis tanpa mengganti inode: pemilik, mode, label SELinux dan bind mount Docker per file
    tetap utuh. path harus sudah berupa path asli."""
    with os.fdopen(open_real(path, os.O_WRONLY), "wb") as f:
        os.ftruncate(f.fileno(), 0)
        f.write(data)
        f.flush()
        os.fsync(f.fileno())


PEM_RE = re.compile(r"-----BEGIN ([A-Z0-9 ]+)-----[A-Za-z0-9+/=\s]+-----END \1-----")
KEY_LABELS = ("PRIVATE KEY", "RSA PRIVATE KEY", "EC PRIVATE KEY")


def check_material(role, data):
    """Bahan baru harus murni PEM. Teks lain ditolak supaya tidak bisa menyelipkan isi file lain."""
    text = data.decode("ascii", "replace")
    labels = [m.group(1) for m in PEM_RE.finditer(text)]
    want = {"key": KEY_LABELS, "bundle": KEY_LABELS + ("CERTIFICATE",)}.get(role, ("CERTIFICATE",))
    if PEM_RE.sub("", text).strip() or any(x not in want for x in labels) or not (labels or role == "chain"):
        raise TxnError("Isi %s bukan PEM yang sah" % role)


def check_current(path, role, data):
    """File yang akan diganti harus memang sertifikat, key atau keystore."""
    if role == "keystore":
        ok = data[:4] in (b"\xfe\xed\xfe\xed", b"\xce\xce\xce\xce") or data[:1] == b"\x30"
    else:
        text = data.decode("utf-8", "replace")
        found = set(re.findall(r"-----BEGIN ([A-Z0-9 ]+)-----", text))
        keys = found & (set(KEY_LABELS) | {"ENCRYPTED PRIVATE KEY"})
        certs = found & {"CERTIFICATE", "TRUSTED CERTIFICATE"}
        ok = bool(keys if role == "key" else certs) or (role == "chain" and not text.strip())
    if not ok:
        raise TxnError("Isi %s sekarang bukan %s, jadi tidak akan ditimpa" % (path, role))


# ---------------------------------------------------------------- model service

class Service(object):
    def __init__(self, adapter, name="host", container=None):
        self.adapter, self.name, self.container = adapter, name, container
        self.key = "%s:%s" % (adapter, ("docker:" + container["name"]) if container else name)
        self.version, self.notes, self.sites = "", [], []
        self.test_cmd = self.reload_cmd = None
        self.unit = None
        self.startup_wait = 20
        self.test_fn = self.reload_fn = None
        self.log_files = []
        self.untrusted = False  # proses atau konfigurasinya dikendalikan akun login

    # -- akses host / container
    def cmd(self, argv):
        return ["docker", "exec", self.container["name"]] + argv if self.container else argv

    def run(self, argv, timeout=60, env=None):
        return sh(self.cmd(argv), timeout, env)

    def read(self, path):
        if self.container:
            rc, out = self.run(["cat", path])
            return out if rc == 0 else None
        try:
            with open(path, errors="replace") as f:
                return f.read()
        except (OSError, IOError):
            return None

    def host_path(self, path):
        if not self.container:
            return path
        return self.mount(path)[1]

    def mount(self, path):
        """(folder volume di host, path di host); (None, None) bila di luar volume."""
        path = os.path.normpath(path)
        best = None
        for m in self.container["mounts"]:
            dst = m["dst"].rstrip("/") or "/"
            if path == dst or path.startswith(dst.rstrip("/") + "/"):
                if best is None or len(dst) > len(best["dst"]):
                    best = {"dst": dst, "src": m["src"]}
        if not best:
            return None, None
        hp = os.path.normpath(best["src"] + path[len(best["dst"].rstrip("/")):])
        return best["src"], hp

    def settle(self, path):
        """Path asli di host untuk path di dalam service, None bila tidak aman."""
        src, hp = self.mount(path) if self.container else (None, path)
        real = settle(hp, self.untrusted) if hp else None
        if real and src:
            # Symlink buatan container tidak boleh membawa helper keluar dari volumenya
            root = os.path.realpath(src)
            if real != root and not real.startswith(root.rstrip("/") + "/"):
                return None
        return real

    def endpoint(self, addr, port):
        """Alamat untuk handshake dari server target sendiri dan port yang terlihat dari luar."""
        if self.container:
            pub = self.container["ports"].get(str(port))
            if pub:
                return "127.0.0.1", pub, pub
            if self.container["network"] == "host":
                return "127.0.0.1", port, port
            return self.container["ip"], port, None
        if addr in ("", "*", "0.0.0.0", "::", "[::]", None):
            return "127.0.0.1", port, port
        return addr.strip("[]"), port, port

    def add_site(self, domains, addr, port, files, secret=None, reason=None):
        """files: list (path di dalam service, role)"""
        out = []
        for path, role in files:
            hp, real = self.host_path(path), None
            if hp is None:
                reason = reason or ("Sertifikat %s tertanam di image/container dan tidak berada di volume. "
                                    "Bangun ulang image atau pindahkan file ke volume." % path)
            elif not os.path.isfile(hp):
                reason = reason or "File %s tidak ditemukan di host" % hp
            else:
                real = self.settle(path)
                if real is None:
                    reason = reason or ("%s bisa dialihkan ke file lain oleh akun login atau container. Pindahkan "
                                        "sertifikat ke direktori milik root, atau tangani manual" % hp)
            out.append({"path": hp or path, "role": role, "service_path": path,
                        "realpath": real})
        pem = None
        for f in out:
            if f["role"] in ("fullchain", "cert", "bundle"):
                pem = first_cert(self.read(f["service_path"]))
        local, lport, public = self.endpoint(addr, port)
        if pem is None:
            try:
                sni = next((d for d in domains if "*" not in d), None)
                pem = handshake(local, lport, sni, 2)[1]
            except Exception:
                pass
        site = {"domains": sorted(set(d for d in domains if d and d != "_")), "port": int(port),
                "public_port": public, "local_host": local, "local_port": int(lport or port),
                "files": out, "cert_pem": pem, "manual": bool(reason), "reason": reason, "_secret": secret}
        for s in self.sites:
            if s["port"] == site["port"] and s["domains"] == site["domains"] and \
                    [f["path"] for f in s["files"]] == [f["path"] for f in out]:
                return
        self.sites.append(site)

    # -- kontrak adapter
    def test(self):
        if self.test_fn:
            return self.test_fn()
        return self.run(self.test_cmd) if self.test_cmd else (0, "")

    def reload(self):
        if self.reload_fn:
            return self.reload_fn()
        return sh(self.reload_cmd, 180)

    def restart(self):
        """Cadangan saat rollback bila reload gagal atau service terlanjur mati."""
        if self.container:
            return sh(["docker", "restart", self.container["name"]], 120)
        if self.unit:
            return sh(["systemctl", "restart", self.unit], 180)
        if self.reload_fn or self.adapter == "custom":
            return self.reload()
        if self.adapter == "haproxy":
            return 1, "haproxy tidak dikelola systemd"
        return sh(["nginx"] if self.adapter == "nginx" else [self.reload_cmd[0], "-k", "restart"], 120)

    def alive(self):
        if self.container:
            rc, out = sh(["docker", "inspect", "-f", "{{.State.Running}}", self.container["name"]])
            return rc == 0 and out.strip() == "true"
        if self.unit:
            return sh(["systemctl", "is-active", "--quiet", self.unit])[0] == 0
        return True

    def diagnostics(self):
        if self.container:
            return tail(sh(["docker", "logs", "--tail", "40", self.container["name"]])[1])
        for pat in self.log_files:
            hit = sorted((p for p in glob.glob(pat) if settle(p, self.untrusted)), key=os.path.getmtime)
            if hit:
                return tail(sh(["tail", "-n", "40", hit[-1]])[1])
        if self.unit:
            return tail(sh(["journalctl", "-u", self.unit, "-n", "40", "--no-pager"])[1])
        return ""

    def public(self):
        return {"key": self.key, "adapter": self.adapter, "name": self.name, "version": self.version,
                "container": self.container["name"] if self.container else None,
                "image": self.container["image"] if self.container else None,
                "compose_project": self.container["project"] if self.container else None,
                "test_command": " ".join(self.cmd(self.test_cmd)) if self.test_cmd else None,
                "reload_command": " ".join(self.reload_cmd) if self.reload_cmd else None,
                "notes": self.notes,
                "sites": [{k: v for k, v in s.items() if k != "_secret"} for s in self.sites]}


def systemd_unit(*names):
    if not os.path.isdir("/run/systemd/system"):
        return None
    for n in names:
        if sh(["systemctl", "is-active", "--quiet", n])[0] == 0:
            return n
    # service mati (mis. saat pemulihan): pakai unit yang ada selama tidak ada proses yang dijalankan manual
    for n in names:
        if sh(["systemctl", "cat", n])[0] == 0 and sh(["pgrep", "-x", n])[0] != 0:
            return n
    return None


# ---------------------------------------------------------------- nginx

def nginx_tokens(text):
    i, n = 0, len(text)
    while i < n:
        c = text[i]
        if c.isspace():
            i += 1
        elif c == "#":
            while i < n and text[i] != "\n":
                i += 1
        elif c in "{};":
            yield c
            i += 1
        elif c in "\"'":
            j, buf = i + 1, []
            while j < n and text[j] != c:
                if text[j] == "\\" and j + 1 < n:
                    j += 1
                buf.append(text[j])
                j += 1
            yield "".join(buf)
            i = j + 1
        else:
            j = i
            while j < n and not text[j].isspace() and text[j] not in ";{":
                if text[j] == "$" and j + 1 < n and text[j + 1] == "{":
                    j = text.find("}", j)
                    if j < 0:
                        j = n - 1
                j += 1
            yield text[i:j]
            i = max(j, i + 1)


def nginx_servers(text):
    """Kembalikan blok server beserta ssl_certificate yang diwarisi dari http/stream."""
    out, stack, words = [], [{"name": "", "d": []}], []
    for t in nginx_tokens(text):
        if t == ";":
            if words:
                stack[-1]["d"].append(words)
            words = []
        elif t == "{":
            stack.append({"name": words[0] if words else "", "d": []})
            words = []
        elif t == "}":
            if len(stack) > 1:
                blk = stack.pop()
                if blk["name"] == "server" and stack[-1]["name"] in ("http", "stream", ""):
                    blk["parent"] = stack[-1]
                    out.append(blk)
            words = []
        else:
            words.append(t)
    return out


def split_listen(v):
    if v.startswith("unix:"):
        return None
    m = re.match(r"^(\[[^\]]+\]|[^:]*):(\d+)$", v)
    if m:
        return m.group(1), int(m.group(2))
    if v.isdigit():
        return "", int(v)
    return v, 80


def detect_nginx(container=None):
    svc = Service("nginx", container=container)
    if not container and not which("nginx"):
        return None
    rc, out = svc.run(["nginx", "-T"])
    vout = svc.run(["nginx", "-V"])[1]
    if rc != 0 and "server" not in out:
        svc.notes.append("nginx -T gagal: " + tail(out, 5))
    m = re.search(r"nginx version: \S+?/(\S+)", vout)
    svc.version = m.group(1) if m else ""
    m = re.search(r"--conf-path=(\S+)", vout)
    base = os.path.dirname(m.group(1)) if m else "/etc/nginx"
    svc.test_cmd = ["nginx", "-t"]
    if container:
        svc.reload_cmd = ["docker", "exec", container["name"], "nginx", "-s", "reload"]
    else:
        svc.unit = systemd_unit("nginx")
        svc.reload_cmd = ["systemctl", "reload", "nginx"] if svc.unit else ["nginx", "-s", "reload"]
    for blk in nginx_servers(out):
        def get(name):
            own = [d[1:] for d in blk["d"] if d[0] == name]
            return own or [d[1:] for d in blk["parent"]["d"] if d[0] == name]
        listens = [d[1:] for d in blk["d"] if d[0] == "listen"]
        ssl_on = any(d[:1] == ["on"] for d in get("ssl"))
        eps = [split_listen(l[0]) for l in listens if ssl_on or "ssl" in l or "quic" in l]
        eps = [e for e in eps if e]
        certs = [c[0] for c in get("ssl_certificate")]
        keys = [k[0] for k in get("ssl_certificate_key")]
        if not eps or not certs:
            continue
        domains = [x for d in blk["d"] if d[0] == "server_name" for x in d[1:] if not x.startswith("~")]
        domains = ["*" + d if d.startswith(".") else d for d in domains]
        for ep in sorted(set((e[0] if ":" not in e[0] else "", e[1]) for e in eps)):
            reason = None
            if any("$" in x for x in certs + keys):
                reason = "Path sertifikat memakai variabel nginx, perlu ditangani manual"
            elif len(certs) > 1:
                reason = "Beberapa sertifikat (RSA+ECDSA) pada satu server block, perlu ditangani manual"
            files = []
            for c, k in zip(certs, keys):
                c, k = os.path.join(base, c), os.path.join(base, k)
                files += [(c, "bundle")] if c == k else [(c, "fullchain"), (k, "key")]
            svc.add_site(domains, ep[0], ep[1], files, reason=reason)
    return svc


# ---------------------------------------------------------------- apache

def server_name(v):
    # ServerName boleh memuat skema dan port, dan sering ditulis seperti URL
    return re.sub(r":\d+$", "", re.sub(r"(?i)^https?://", "", v).split("/")[0])


def detect_apache(container=None):
    svc = Service("apache", container=container)
    names = ["httpd", "apache2ctl", "apachectl"] if container else ["apache2ctl", "apachectl", "httpd"]
    ctl = None
    for n in names:
        if (svc.run(["which", n])[0] == 0) if container else which(n):
            ctl = n
            break
    if not ctl:
        return None
    rc, vout = svc.run([ctl, "-V"])
    m = re.search(r"Server version: \S+?/(\S+)", vout)
    svc.version = m.group(1) if m else ""
    m = re.search(r'HTTPD_ROOT="([^"]+)"', vout)
    root = m.group(1) if m else "/etc/apache2"
    m = re.search(r'SERVER_CONFIG_FILE="([^"]+)"', vout)
    main = os.path.join(root, m.group(1) if m else "apache2.conf")
    svc.test_cmd = [ctl, "configtest"] if ctl != "httpd" else ["httpd", "-t"]
    if container:
        svc.reload_cmd = ["docker", "exec", container["name"], ctl, "-k", "graceful"]
    else:
        svc.unit = systemd_unit("apache2", "httpd")
        svc.reload_cmd = ["systemctl", "reload", svc.unit] if svc.unit else [ctl, "-k", "graceful"]
    rc, inc = svc.run([ctl, "-t", "-D", "DUMP_INCLUDES"])
    files = re.findall(r"^\s*\(\S+\)\s+(/\S.*)$", inc, re.M) or [main]
    defines = {}
    env = svc.read(os.path.join(root, "envvars"))
    for k, v in re.findall(r"^\s*(?:export\s+)?(\w+)=(\S*)", env or "", re.M):
        defines[k] = re.sub(r"\$\{?SUFFIX\}?", "", v).strip("\"'")
    listen, base_ssl, vhosts = [], {}, []
    for path in files:
        cur = None
        text = re.sub(r"\\\r?\n", " ", svc.read(path.strip()) or "")
        for line in text.splitlines():
            line = line.strip()
            if not line or line.startswith("#"):
                continue
            line = re.sub(r"\$\{(\w+)\}", lambda x: defines.get(x.group(1), x.group(0)), line)
            m = re.match(r"(?i)<VirtualHost\s+([^>]+)>", line)
            if m:
                cur = {"addr": m.group(1).split(), "names": [], "d": {}}
                continue
            if re.match(r"(?i)</VirtualHost>", line):
                if cur:
                    vhosts.append(cur)
                cur = None
                continue
            try:
                w = shlex.split(line)
            except ValueError:
                w = line.split()
            if not w:
                continue
            d = w[0].lower()
            if d == "define" and len(w) > 2:
                defines[w[1]] = w[2]
            elif d == "serverroot" and len(w) > 1:
                root = w[1]
            elif d == "listen" and len(w) > 1:
                listen.append(w[1])
            elif d in ("servername", "serveralias") and cur is not None:
                cur["names"] += [server_name(x) for x in w[1:]]
            elif d.startswith("ssl") and len(w) > 1:
                (cur["d"] if cur is not None else base_ssl).setdefault(d, []).append(w[1])
    for vh in vhosts:
        d = dict(base_ssl)
        d.update(vh["d"])
        if "sslcertificatefile" not in d or d.get("sslengine", ["off"])[-1].lower() == "off":
            continue
        cert = os.path.join(root, d["sslcertificatefile"][-1])
        key = d.get("sslcertificatekeyfile")
        chain = d.get("sslcertificatechainfile")
        reason = None
        if len(vh["d"].get("sslcertificatefile", [])) > 1:
            reason = "Beberapa sertifikat pada satu VirtualHost, perlu ditangani manual"
        if "${" in cert:
            reason = "Path sertifikat memakai variabel yang tidak dikenal"
        if not key:
            fl = [(cert, "bundle")]
        else:
            kp = os.path.join(root, key[-1])
            fl = [(cert, "bundle")] if kp == cert else [(cert, "cert" if chain else "fullchain"), (kp, "key")]
        if chain:
            fl.append((os.path.join(root, chain[-1]), "chain"))
        for a in vh["addr"]:
            m = re.match(r"^(.*):(\d+)$", a)
            addr, port = (m.group(1), int(m.group(2))) if m else (a, 443)
            svc.add_site(vh["names"], "" if addr in ("*", "_default_") else addr, port, fl, reason=reason)
    return svc


# ---------------------------------------------------------------- haproxy

def detect_haproxy(container=None):
    svc = Service("haproxy", container=container)
    if not container and not which("haproxy"):
        return None
    svc.version = (re.search(r"version (\S+)", svc.run(["haproxy", "-v"])[1]) or [None, ""])[1]
    cfg = next((p for p in ("/usr/local/etc/haproxy/haproxy.cfg", "/etc/haproxy/haproxy.cfg")
                if svc.read(p) is not None), None)
    if not cfg:
        svc.notes.append("haproxy.cfg tidak ditemukan")
        return svc
    svc.test_cmd = ["haproxy", "-c", "-f", cfg]
    if container:
        svc.reload_cmd = ["docker", "kill", "-s", "HUP", container["name"]]
    else:
        svc.unit = systemd_unit("haproxy")
        if svc.unit:
            svc.reload_cmd = ["systemctl", "reload", "haproxy"]
        else:
            # proses master (-W) memuat ulang saat menerima USR2
            svc.reload_cmd = ["pkill", "-USR2", "-o", "-x", "haproxy"]
    text = svc.read(cfg)
    cb = (re.search(r"^\s*crt-base\s+(\S+)", text, re.M) or [None, "/"])[1]
    kb = (re.search(r"^\s*key-base\s+(\S+)", text, re.M) or [None, cb])[1]
    for line in text.splitlines():
        w = line.split("#")[0].split()
        if len(w) < 3 or w[0] != "bind" or "ssl" not in w:
            continue
        eps = [split_listen(a) for a in w[1].split(",")]
        if "crt-list" in w:
            svc.notes.append("crt-list pada '%s' perlu ditangani manual" % w[1])
        for i, x in enumerate(w[:-1]):
            if x != "crt":
                continue
            p = os.path.join(cb, w[i + 1])
            if svc.container:
                rc, ls = svc.run(["sh", "-c", 'if [ -d "$1" ]; then ls -1 "$1"; else exit 9; fi', "sh", p])
                pems = [os.path.join(p, f) for f in ls.split()] if rc == 0 else [p]
            else:
                pems = sorted(glob.glob(p.rstrip("/") + "/*")) if os.path.isdir(p) else [p]
            for pem in pems:
                if pem.endswith((".key", ".ocsp", ".issuer", ".sctl", ".dh")):
                    continue
                body = svc.read(pem) or ""
                kp = os.path.join(kb, os.path.relpath(pem, cb)) + ".key"
                files = [(pem, "bundle")]
                if body and "PRIVATE KEY" not in body and svc.read(kp) is not None:
                    files = [(pem, "fullchain"), (kp, "key")]
                for ep in eps:
                    if ep:
                        svc.add_site([], ep[0], ep[1], files)
    return svc


# ---------------------------------------------------------------- traefik

def detect_traefik(container=None):
    svc = Service("traefik", container=container)
    if container:
        args = container["args"]
    else:
        args = None
        for p in glob.glob("/proc/[0-9]*/cmdline"):
            try:
                with open(p, "rb") as f:
                    a = f.read().decode("utf-8", "replace").split("\0")
                    uid = os.fstat(f.fileno()).st_uid
            except (OSError, IOError):
                continue
            if a and os.path.basename(a[0]) == "traefik":
                args = a[1:]
                svc.untrusted = INVOKER is not None and uid == INVOKER
        if args is None:
            return None
    joined = "\n".join(args)
    static = ""
    m = re.search(r"--configfile[=\n](\S+)", joined, re.I)
    for p in ([m.group(1)] if m else []) + ["/etc/traefik/traefik.yml", "/etc/traefik/traefik.yaml",
                                              "/etc/traefik/traefik.toml"]:
        static = svc.read(p) or ""
        if static:
            svc.untrusted = svc.untrusted or (not container and controlled(p))
            break
    m = re.search(r"--providers\.file\.filename[=\n](\S+)", joined, re.I)
    fname = m.group(1) if m else None
    m = re.search(r"--providers\.file\.directory[=\n](\S+)", joined, re.I)
    fdir = m.group(1) if m else None
    if not fname and not fdir and static:
        blk = re.search(r"(?ms)^\s*(?:\[providers\.file\]|file:)(.*?)(?=^\S|^\[|\Z)", static)
        b = blk.group(1) if blk else ""
        m = re.search(r"filename\s*[:=]\s*[\"']?([^\s\"']+)", b, re.I)
        fname = m.group(1) if m else None
        m = re.search(r"directory\s*[:=]\s*[\"']?([^\s\"']+)", b, re.I)
        fdir = m.group(1) if m else None
    if not fname and not fdir:
        svc.notes.append("Traefik tidak memakai file provider, sertifikatnya tidak dikelola dari file")
        return svc
    if fname:
        dyn = [fname]
    else:
        hd = svc.host_path(fdir)
        dyn = [os.path.join(fdir, os.path.relpath(p, hd)) for p in sorted(
            glob.glob(os.path.join(hd or fdir, "**"), recursive=True)) if p.endswith((".yml", ".yaml", ".toml"))]
    ports = set()
    for src in (joined, static):
        for m in re.finditer(r"(?i)address[\"']?\s*[=:]\s*[\"']?[^\s\"':]*:(\d+)", src):
            ports.add(int(m.group(1)))
    ports = [p for p in sorted(ports) if p not in (80, 8080)] or [443]
    touched = []
    for path in dyn:
        text = svc.read(path) or ""
        if not container and controlled(path):
            svc.untrusted = True
        certs = re.findall(r"(?i)[\"']?certFile[\"']?\s*[:=]\s*[\"']?([^\s\"']+)", text)
        keys = re.findall(r"(?i)[\"']?keyFile[\"']?\s*[:=]\s*[\"']?([^\s\"']+)", text)
        for c, k in zip(certs, keys):
            for port in ports:
                svc.add_site([], "", port, [(c, "fullchain"), (k, "key")])
        if certs and svc.settle(path):
            touched.append(svc.settle(path))

    def test():
        return (0, "Traefik tidak punya tes konfigurasi; diperiksa lewat log dan handshake") \
            if svc.alive() else (1, "Traefik tidak berjalan")

    def reload():
        # Traefik hanya membaca ulang sertifikat saat file dinamisnya berubah
        for p in touched:
            in_place(p, read_real(p)[0])
        return 0, "file provider disentuh: " + ", ".join(touched)
    svc.test_fn, svc.reload_fn = test, reload
    svc.touched = touched
    svc.startup_wait = 30
    return svc


# ---------------------------------------------------------------- tomcat

def detect_tomcat(container=None):
    found, owned, as_root = {}, set(), set()
    if container:
        env = dict(e.split("=", 1) for e in container["env"] if "=" in e)
        found[env.get("CATALINA_BASE", env.get("CATALINA_HOME", "/usr/local/tomcat"))] = None
    else:
        for p in glob.glob("/proc/[0-9]*/cmdline"):
            try:
                with open(p, "rb") as f:
                    raw = f.read().decode("utf-8", "replace")
                    uid = os.fstat(f.fileno()).st_uid
            except (OSError, IOError):
                continue
            m = re.search(r"-Dcatalina\.base=([^\0]+)", raw)
            if m:
                h = re.search(r"-Dcatalina\.home=([^\0]+)", raw)
                base = m.group(1)
                if INVOKER is not None and uid == INVOKER:
                    owned.add(base)
                if uid == 0:
                    as_root.add(base)
                found[base] = h.group(1) if h else base
    out = []
    for base, home in found.items():
        svc = Service("tomcat", name=base, container=container)
        text = svc.read(os.path.join(base, "conf/server.xml"))
        if not text:
            continue
        svc.untrusted = not container and (base in owned or controlled(os.path.join(base, "conf/server.xml")))
        svc.startup_wait = 90
        if container:
            svc.reload_cmd = ["docker", "restart", container["name"]]
        else:
            svc.log_files = [os.path.join(base, "logs/catalina.out"), os.path.join(base, "logs/catalina.*.log")]
            units = []
            if os.path.isdir("/run/systemd/system"):
                units = re.findall(r"^(tomcat\S*)\.service", sh(
                    ["systemctl", "list-units", "--no-legend", "--plain", "--type=service", "tomcat*"])[1], re.M)
            if len(units) == 1:
                svc.unit = units[0]
                svc.reload_cmd = ["systemctl", "restart", svc.unit]
            else:
                svc.reload_fn = tomcat_restart(base, home)
        try:
            root = ET.fromstring(text)
        except ET.ParseError as e:
            svc.notes.append("server.xml tidak bisa dibaca: %s" % e)
            out.append(svc)
            continue
        keystores = []
        for con in root.iter("Connector"):
            if con.get("SSLEnabled", "").lower() != "true":
                continue
            port, addr = int(con.get("port", "8443")), con.get("address", "")
            entries = []
            for hc in con.iter("SSLHostConfig"):
                host = hc.get("hostName")
                kids = list(hc.iter("Certificate")) or [hc]
                for c in kids:
                    entries.append((host, {k: c.get(k) or hc.get(k) for k in (
                        "certificateKeystoreFile", "certificateKeystorePassword", "certificateKeystoreType",
                        "certificateKeyAlias", "certificateKeyPassword", "certificateFile",
                        "certificateKeyFile", "certificateChainFile")}, len(kids)))
            if not entries:
                entries.append((None, {"certificateKeystoreFile": con.get("keystoreFile"),
                                       "certificateKeystorePassword": con.get("keystorePass"),
                                       "certificateKeystoreType": con.get("keystoreType"),
                                       "certificateKeyAlias": con.get("keyAlias"),
                                       "certificateKeyPassword": con.get("keyPass")}, 1))
            for host, a, n in entries:
                reason = "Beberapa Certificate pada satu SSLHostConfig" if n > 1 else None
                if base in as_root and svc.reload_fn and restart_is_unsafe(base, home):
                    reason = "Tomcat berjalan sebagai root tetapi foldernya bisa diubah pengguna lain"
                if a.get("certificateFile"):
                    chain = a.get("certificateChainFile")
                    fl = [(os.path.join(base, a["certificateFile"]), "cert" if chain else "fullchain"),
                          (os.path.join(base, a.get("certificateKeyFile") or a["certificateFile"]), "key")]
                    if chain:
                        fl.append((os.path.join(base, chain), "chain"))
                    if fl[0][0] == fl[1][0]:
                        fl = [(fl[0][0], "bundle")]
                    secret = None
                else:
                    ks = a.get("certificateKeystoreFile")
                    if not ks:
                        continue
                    pw = a.get("certificateKeystorePassword") or "changeit"
                    if "${" in pw or "${" in ks:
                        reason = "Keystore memakai variabel ${...}, perlu ditangani manual"
                    if a.get("certificateKeyPassword") not in (None, pw):
                        reason = "Password key berbeda dari password keystore, perlu ditangani manual"
                    secret = {"password": pw, "alias": a.get("certificateKeyAlias") or "tomcat",
                              "type": (a.get("certificateKeystoreType") or "").upper()}
                    path = os.path.join(base, re.sub(r"^file:/*", "/", ks))
                    fl = [(path, "keystore")]
                    keystores.append((path, secret))
                svc.add_site([host] if host and host != "_default_" else [], addr, port, fl, secret, reason)

        def test(svc=svc, keystores=keystores, xml=os.path.join(base, "conf/server.xml")):
            ET.fromstring(svc.read(xml))
            for path, sec in keystores:
                kt = keytool(svc, home)
                if kt:
                    rc, o = keytool_list(svc, kt, path, sec)
                    if rc != 0:
                        return rc, o
                elif not svc.container and which("openssl"):
                    rc, o = sh(["openssl", "pkcs12", "-in", path, "-nokeys", "-passin", "env:KSPW"],
                               env={"KSPW": sec["password"]})
                    if rc != 0:
                        return rc, o
            return 0, "keystore terbaca"
        svc.test_fn = test
        svc.keytool = lambda svc=svc: keytool(svc, home)
        out.append(svc)
    return out


def keytool(svc, home):
    if svc.container:
        return "keytool" if svc.run(["which", "keytool"])[0] == 0 else None
    cand = glob.glob("/usr/lib/jvm/*/bin/keytool") + glob.glob("/opt/java/*/bin/keytool") + \
        glob.glob("/opt/*/bin/keytool")
    return which("keytool") or (cand[0] if cand else None)


def keytool_list(svc, kt, path, sec):
    if svc.container:
        return sh(["docker", "exec", "-e", "KSPW", svc.container["name"], kt, "-list", "-keystore", path,
                   "-storepass:env", "KSPW"], env={"KSPW": sec["password"]})
    return sh([kt, "-list", "-keystore", path, "-storepass:env", "KSPW"], env={"KSPW": sec["password"]})


def restart_is_unsafe(base, home):
    """Tomcat yang berjalan sebagai root tidak boleh dijalankan ulang dari skrip yang bisa diubah akun login."""
    if INVOKER is None:
        return False
    script = os.path.join(home, "bin/catalina.sh")
    if not os.path.isfile(script) or not root_only(script):
        return True
    paths = [script, base] + [os.path.join(d, "bin", n) for d in (base, home) for n in ("", "setenv.sh")]
    return any(controlled(p) for p in paths if os.path.lexists(p))


def tomcat_restart(base, home):
    def go():
        pids, env, user = [], {"CATALINA_BASE": base, "CATALINA_HOME": home}, None
        for p in glob.glob("/proc/[0-9]*/cmdline"):
            try:
                with open(p, "rb") as f:
                    if ("-Dcatalina.base=" + base + "\0") not in f.read().decode("utf-8", "replace"):
                        continue
                pid = int(p.split("/")[2])
                st = os.stat("/proc/%d" % pid)
                if user is not None and user[0] != st.st_uid:
                    raise TxnError("Beberapa pengguna menjalankan Tomcat di %s" % base)
                pids.append(pid)
                user = (st.st_uid, st.st_gid)
                with open("/proc/%d/environ" % pid, "rb") as f:
                    for kv in f.read().decode("utf-8", "replace").split("\0"):
                        if kv.startswith(("JAVA_HOME=", "JRE_HOME=", "CATALINA_OPTS=", "JAVA_OPTS=")):
                            k, v = kv.split("=", 1)
                            env[k] = v
            except (OSError, IOError):
                pass
        user = user or last.get("user")
        env.update({k: v for k, v in last.get("env", {}).items() if k not in env})
        if user is None:
            return 1, "Tomcat tidak berjalan, jadi pemilik prosesnya tidak diketahui"
        last.update(user=user, env=env)
        script = os.path.join(home, "bin/catalina.sh")
        if user[0] == 0 and restart_is_unsafe(base, home):
            return 1, "Tomcat berjalan sebagai root tetapi foldernya bisa diubah pengguna lain, restart ditolak"
        for pid in pids:
            os.kill(pid, 15)
        for _ in range(60):
            if not any(os.path.exists("/proc/%d" % p) for p in pids):
                break
            time.sleep(0.5)
        else:
            for pid in pids:
                try:
                    os.kill(pid, 9)
                except OSError:
                    pass
        return sh([script, "start"], 90, env, user=user if user[0] else None)
    last = {}
    return go


# ---------------------------------------------------------------- template kustom

def detect_custom():
    out = []
    for path in sorted(glob.glob(os.path.join(CUSTOM, "*.json"))):
        st = os.stat(path)
        if os.geteuid() == 0 and (st.st_uid != 0 or st.st_mode & 0o022):
            continue
        t = read_json(path)
        if not all(os.path.isfile(f["path"]) for f in t["files"]):
            continue
        svc = Service("custom", name=t["slug"])
        svc.version = t["hash"]
        svc.startup_wait = 60
        svc.test_cmd = ["/bin/sh", "-c", t["test_command"]]
        svc.reload_cmd = ["/bin/sh", "-c", t["reload_command"]]
        svc.add_site(t.get("domains") or [], "", int(t["port"]), [(f["path"], f["role"]) for f in t["files"]])
        out.append(svc)
    return out


# ---------------------------------------------------------------- docker + deteksi total

def containers():
    if not which("docker"):
        return []
    rc, out = sh(["docker", "ps", "-q"])
    ids = out.split() if rc == 0 else []
    if not ids:
        return []
    rc, out = sh(["docker", "inspect"] + ids)
    try:
        data = json.loads(out)
    except ValueError:
        return []
    res = []
    for c in data:
        ports = {}
        for k, v in (c["NetworkSettings"].get("Ports") or {}).items():
            if v and k.endswith("/tcp"):
                ports[k.split("/")[0]] = int(v[0]["HostPort"])
        nets = c["NetworkSettings"].get("Networks") or {}
        ip = next((n.get("IPAddress") for n in nets.values() if n.get("IPAddress")), "127.0.0.1")
        cfg = c["Config"]
        res.append({"name": c["Name"].lstrip("/"), "image": cfg["Image"], "ip": ip, "ports": ports,
                    "network": c["HostConfig"].get("NetworkMode"), "env": cfg.get("Env") or [],
                    "project": (cfg.get("Labels") or {}).get("com.docker.compose.project"),
                    "args": [c.get("Path", "")] + (c.get("Args") or []),
                    "mounts": [{"src": m["Source"], "dst": m["Destination"]} for m in c.get("Mounts", [])
                               if m.get("Source")]})
    return res


def container_adapter(c):
    sig = " ".join([c["image"].split("@")[0]] + c["args"]).lower()
    if any(e.startswith("CATALINA_HOME=") for e in c["env"]):
        return detect_tomcat
    for word, fn in (("traefik", detect_traefik), ("haproxy", detect_haproxy), ("nginx", detect_nginx),
                     ("httpd", detect_apache), ("apache", detect_apache)):
        if word in sig:
            return fn
    return None


def detect():
    services, warnings = [], []

    def add(fn, *a):
        try:
            r = fn(*a)
        except Exception as e:  # satu adapter rusak tidak boleh menggagalkan deteksi lain
            warnings.append("%s: %s" % (fn.__name__, redact(str(e))))
            return
        services.extend(x for x in (r if isinstance(r, list) else [r]) if x)
    for fn in (detect_nginx, detect_apache, detect_haproxy, detect_traefik, detect_tomcat, detect_custom):
        add(fn)
    for c in containers():
        fn = container_adapter(c)
        if fn:
            add(fn, c)
    return services, warnings


def unknown_listeners(services):
    known = set()
    for s in services:
        for x in s.sites:
            known.update((x["port"] if not s.container else 0, x["public_port"] or 0))
    out, seen = [], set()
    for line in sh(["ss", "-H", "-ltnp"])[1].splitlines():
        w = line.split()
        if len(w) < 4 or ":" not in w[3]:
            continue
        addr, port = w[3].rsplit(":", 1)
        if not port.isdigit() or int(port) in known or int(port) in seen or int(port) == 22 or len(seen) >= 40:
            continue
        seen.add(int(port))
        proc = re.search(r'\(\("([^"]+)"', line)
        host = "127.0.0.1" if addr in ("*", "0.0.0.0", "[::]", "::") else addr.strip("[]").split("%")[0]
        try:
            pem = handshake(host, int(port), None, 1)[1]
        except Exception:
            continue
        out.append({"port": int(port), "process": proc.group(1) if proc else None, "cert_pem": pem})
    return out


# ---------------------------------------------------------------- transaksi

class Txn(object):
    def __init__(self, tid):
        if not ID_RE.match(tid):
            raise TxnError("id transaksi tidak sah")
        self.id = tid
        self.dir = os.path.join(STATE, "txn", tid)
        self.backup = os.path.join(BACKUP, tid)
        self.state_file = os.path.join(self.dir, "state.json")
        self.s = read_json(self.state_file) if os.path.exists(self.state_file) else None

    def save(self, **kw):
        self.s.update(kw)
        self.s["updated_at"] = time.time()
        write_json(self.state_file, self.s)

    def step(self, name, status, message=""):
        self.s["events"].append({"at": time.time(), "step": name, "status": status,
                                 "message": redact(message)[:4000]})
        self.save()

    def decide(self, value):
        """Keputusan pertama menang: commit, rollback, atau timeout."""
        path = os.path.join(self.dir, "decision")
        tmp = "%s.%d" % (path, os.getpid())
        with open(tmp, "w") as f:
            f.write(value)
        try:
            os.link(tmp, path)
        except OSError as e:
            if e.errno != errno.EEXIST:
                raise
        finally:
            os.unlink(tmp)
        return self.decision()

    def decision(self):
        try:
            with open(os.path.join(self.dir, "decision")) as f:
                return f.read()
        except (OSError, IOError):
            return None

    # -- alur
    def execute(self):
        plan = read_json(os.path.join(self.dir, "plan.json"))
        self.save(state="running", pid=os.getpid())
        changed = False
        try:
            work = self.resolve(plan)
            self.precheck(work)
            contents = self.contents(plan, work)
            if plan.get("dry_run"):
                for w in work:
                    for f in w["files"]:
                        self.step("install", "skipped", "Akan mengganti %s (%s)" % (f["path"], f["role"]))
                self.save(state="dry_run_ok")
                return
            self.do_backup(work, contents)
            changed = True
            self.step("install", "running", "Memasang file")
            real = {f["path"]: f["real"] for w in work for f in w["files"]}
            for path, data in contents.items():
                in_place(real[path], data)
            self.step("install", "ok", "%d file diganti" % len(contents))
            self.config_test(work)
            for w in work:
                rc, out = w["svc"].reload()
                self.step("reload", "ok" if rc == 0 else "failed", "%s: %s" % (w["svc"].key, tail(out) or "selesai"))
                if rc != 0:
                    raise TxnError("Reload %s gagal" % w["svc"].key)
            self.local_verify(work)
            self.await_commit(plan)
        except Exception as e:
            msg = redact(str(e)) or e.__class__.__name__
            self.s["error"] = msg
            if not changed:
                self.step("abort", "failed", msg + ". Tidak ada file yang diubah.")
                self.save(state="failed")
                return
            self.step("failure", "failed", msg)
            diag = [w["svc"].diagnostics() for w in work]
            self.save(diagnostics=tail("\n".join(d for d in diag if d), 60))
            self.rollback(work)
        finally:
            for n in list(MATERIAL.values()) + ["keystore.p12", "keystore.jks"]:
                p = os.path.join(self.dir, n)
                if os.path.exists(p):
                    os.unlink(p)
            prune(int(plan.get("retention_days") or 30), self.id)

    def resolve(self, plan):
        """Cocokkan rencana dengan hasil deteksi saat ini; yang tidak cocok ditolak."""
        self.step("resolve", "running", "Mencocokkan rencana dengan konfigurasi server saat ini")
        services = {s.key: s for s in detect()[0]}
        work = []
        for t in plan["targets"]:
            svc = services.get(t["service_key"])
            if not svc:
                raise TxnError("Service %s tidak lagi ditemukan" % t["service_key"])
            files, verify = {}, []
            for f in t["files"]:
                hit = [(s, x) for s in svc.sites for x in s["files"]
                       if x["path"] == f["path"] and x["role"] == f["role"] and not s["manual"]]
                if not hit:
                    raise TxnError("Path %s bukan sertifikat aktif milik %s" % (f["path"], svc.key))
                files[f["path"]] = {"path": f["path"], "role": f["role"], "secret": hit[0][0]["_secret"],
                                    "real": hit[0][1]["realpath"]}
            for v in t["verify"]:
                site = next((s for s in svc.sites if s["port"] == v["port"] and
                             any(x["path"] in files for x in s["files"])), None)
                if not site:
                    raise TxnError("Port %s tidak memakai sertifikat ini pada %s" % (v["port"], svc.key))
                verify.append({"host": site["local_host"], "port": site["local_port"], "sni": v.get("sni"),
                               "site_port": v["port"], "expected": v.get("expected") or plan["fingerprint"]})
            work.append({"svc": svc, "files": list(files.values()), "verify": verify})
        if not work:
            raise TxnError("Rencana kosong")
        self.step("resolve", "ok", "%d service cocok" % len(work))
        return work

    def precheck(self, work):
        self.step("precheck", "running", "Memeriksa kondisi awal")
        base = {}
        for w in work:
            for f in w["files"]:
                check_current(f["path"], f["role"], read_real(f["real"])[0])
            rc, out = w["svc"].test()
            if rc != 0:
                raise TxnError("Konfigurasi %s sudah bermasalah sebelum perubahan: %s" % (w["svc"].key, tail(out, 8)))
            for v in w["verify"]:
                try:
                    v["baseline"] = handshake(v["host"], v["port"], v["sni"])[0]
                except Exception as e:
                    raise TxnError("Handshake awal ke %s:%s gagal: %s" % (v["host"], v["port"], e))
                base["%s|%s|%s" % (w["svc"].key, v["port"], v["sni"])] = v["baseline"]
        need = 1024 * 1024
        os.makedirs(BACKUP, mode=0o700, exist_ok=True)
        os.chmod(BACKUP, 0o700)
        if shutil.disk_usage(BACKUP).free < need * 5:
            raise TxnError("Ruang disk untuk backup tidak cukup")
        self.save(baseline=base, previous=[
            {"service_key": w["svc"].key, "port": v["site_port"], "sni": v["sni"], "fingerprint": v["baseline"]}
            for w in work for v in w["verify"]])
        self.step("precheck", "ok", "Tes konfigurasi dan handshake awal berhasil")

    def contents(self, plan, work):
        out = {}
        if plan.get("restore_of"):
            src = Txn(plan["restore_of"])
            man = {m["path"]: m for m in read_json(os.path.join(src.backup, "manifest.json"))["files"]}
            for w in work:
                for f in w["files"]:
                    m = man.get(f["path"])
                    if not m:
                        raise TxnError("Backup %s tidak memuat %s" % (src.id, f["path"]))
                    with open(os.path.join(src.backup, m["file"]), "rb") as fh:
                        data = fh.read()
                    if hashlib.sha256(data).hexdigest() != m["sha256"]:
                        raise TxnError("Backup %s rusak" % f["path"])
                    out[f["path"]] = data
            return out
        for w in work:
            for f in w["files"]:
                if f["role"] == "keystore":
                    out[f["path"]] = self.keystore(w["svc"], f["secret"])
                else:
                    with open(os.path.join(self.dir, MATERIAL[f["role"]]), "rb") as fh:
                        out[f["path"]] = fh.read()
        return out

    def keystore(self, svc, sec):
        if not which("openssl"):
            raise TxnError("openssl diperlukan di server untuk membuat keystore Tomcat")
        p12, env = os.path.join(self.dir, "keystore.p12"), {"KSPW": sec["password"]}
        old = os.umask(0o077)
        try:
            rc, out = sh(["openssl", "pkcs12", "-export", "-in", os.path.join(self.dir, "fullchain.pem"),
                          "-inkey", os.path.join(self.dir, "key.pem"), "-name", sec["alias"], "-out", p12,
                          "-passout", "env:KSPW", "-keypbe", "PBE-SHA1-3DES", "-certpbe", "PBE-SHA1-3DES",
                          "-macalg", "sha1"], env=env)
            if rc != 0:
                raise TxnError("Gagal membuat keystore: " + tail(out, 5))
            res, kt = p12, None if svc.container else svc.keytool()
            if sec["type"] == "JKS" and kt:
                res = os.path.join(self.dir, "keystore.jks")
                rc, out = sh([kt, "-importkeystore", "-noprompt", "-srckeystore", p12, "-srcstoretype", "PKCS12",
                              "-destkeystore", res, "-deststoretype", "JKS", "-srcstorepass:env", "KSPW",
                              "-deststorepass:env", "KSPW"], env=env)
                if rc != 0:
                    raise TxnError("Gagal membuat JKS: " + tail(out, 5))
        finally:
            os.umask(old)
        with open(res, "rb") as f:
            return f.read()

    def do_backup(self, work, contents):
        self.step("backup", "running", "Membuat backup")
        os.makedirs(self.backup, mode=0o700)
        man, real = [], {f["path"]: f["real"] for w in work for f in w["files"]}
        for i, path in enumerate(contents):
            data, st = read_real(real[path])
            name = "%03d.bak" % i
            fd = os.open(os.path.join(self.backup, name), os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
            with os.fdopen(fd, "wb") as f:
                f.write(data)
                f.flush()
                os.fsync(f.fileno())
            man.append({"path": path, "real": real[path], "file": name, "sha256": hashlib.sha256(data).hexdigest(),
                        "mode": stat.S_IMODE(st.st_mode), "uid": st.st_uid, "gid": st.st_gid})
        write_json(os.path.join(self.backup, "manifest.json"), {
            "id": self.id, "created_at": time.time(), "files": man, "baseline": self.s.get("baseline")})
        for m in man:  # baca ulang: backup yang tidak bisa dibaca bukan backup
            with open(os.path.join(self.backup, m["file"]), "rb") as f:
                if hashlib.sha256(f.read()).hexdigest() != m["sha256"]:
                    raise TxnError("Verifikasi backup gagal")
        self.save(backup=self.backup, services=[w["svc"].key for w in work])
        self.step("backup", "ok", "%d file disimpan di %s" % (len(man), self.backup))

    def config_test(self, work):
        for w in work:
            rc, out = w["svc"].test()
            self.step("config_test", "ok" if rc == 0 else "failed", "%s: %s" % (w["svc"].key, tail(out, 10)))
            if rc != 0:
                raise TxnError("Tes konfigurasi %s gagal" % w["svc"].key)

    def local_verify(self, work, key="expected", step="local_verify"):
        for w in work:
            for v in w["verify"]:
                end, last = time.time() + w["svc"].startup_wait, ""
                while True:
                    try:
                        fp = handshake(v["host"], v["port"], v["sni"])[0]
                        if fp == v[key]:
                            break
                        last = "fingerprint aktif %s tidak sama dengan yang diharapkan" % fp[:16]
                    except Exception as e:
                        last = str(e)
                    if time.time() > end:
                        self.step(step, "failed", "%s:%s (%s): %s" % (v["host"], v["port"], v["sni"], last))
                        raise TxnError("Verifikasi handshake %s port %s gagal" % (w["svc"].key, v["port"]))
                    time.sleep(1)
                self.step(step, "ok", "%s:%s SNI %s cocok" % (v["host"], v["port"], v["sni"]))
            if not w["svc"].alive():
                raise TxnError("Service %s tidak aktif setelah reload" % w["svc"].key)

    def await_commit(self, plan):
        wait = max(10, min(int(plan.get("commit_timeout") or 120), 900))
        self.save(state="awaiting_commit", commit_deadline=time.time() + wait)
        self.step("await_commit", "running", "Menunggu konfirmasi verifikasi luar, maksimal %d detik" % wait)
        end = time.time() + wait
        while time.time() < end and self.decision() is None:
            time.sleep(0.3)
        d = self.decision() or self.decide("timeout")
        if d != "commit":
            raise TxnError("Tidak ada konfirmasi sampai batas waktu" if d == "timeout"
                           else "Verifikasi dari luar gagal")
        self.step("await_commit", "ok", "Perubahan dikonfirmasi")
        self.save(state="committed")

    def restore_files(self):
        for m in read_json(os.path.join(self.backup, "manifest.json"))["files"]:
            with open(os.path.join(self.backup, m["file"]), "rb") as f:
                data = f.read()
            real = m.get("real") or os.path.realpath(m["path"])
            try:
                in_place(real, data)  # inode sama, jadi pemilik dan mode tidak perlu disentuh
            except FileNotFoundError:
                with os.fdopen(open_real(real, os.O_WRONLY | os.O_CREAT | os.O_EXCL), "wb") as f:
                    f.write(data)
                    f.flush()
                    os.fchown(f.fileno(), m["uid"], m["gid"])
                    os.fchmod(f.fileno(), m["mode"])

    def rollback(self, work):
        self.save(state="rolling_back")
        self.step("rollback", "running", "Mengembalikan file dari backup")
        try:
            self.restore_files()
            reloaded = any(e["step"] == "reload" for e in self.s["events"])
            for w in work:
                rc, out = w["svc"].test()
                if rc != 0:
                    raise TxnError("Tes konfigurasi setelah rollback gagal: " + tail(out, 8))
                if reloaded or w["svc"].adapter == "traefik":
                    rc, out = w["svc"].reload()
                    time.sleep(0.5)
                    if rc != 0 or not w["svc"].alive():
                        rc, out = w["svc"].restart()
                    if rc != 0:
                        raise TxnError("Reload setelah rollback gagal: " + tail(out, 8))
            self.local_verify(work, "baseline", "rollback_verify")
        except Exception as e:
            self.step("rollback", "failed", "%s. Backup tetap ada di %s" % (redact(str(e)), self.backup))
            self.save(state="rollback_failed")
            return
        self.step("rollback", "ok", "Sertifikat lama aktif kembali")
        self.save(state="rolled_back")

    def recover(self):
        """Transaksi yang prosesnya mati (mis. server reboot) dikembalikan dari backup."""
        plan = read_json(os.path.join(self.dir, "plan.json"))
        self.s["error"] = "Proses di server terhenti sebelum selesai"
        self.step("recover", "running", self.s["error"])
        if not os.path.exists(os.path.join(self.backup, "manifest.json")):
            self.save(state="failed")
            return
        work = self.resolve(plan)
        for w in work:
            for v in w["verify"]:
                v["baseline"] = self.s["baseline"]["%s|%s|%s" % (w["svc"].key, v["port"], v["sni"])]
        self.s["events"].append({"at": time.time(), "step": "reload", "status": "ok", "message": "dipaksa saat pemulihan"})
        self.rollback(work)

    def dead(self):
        if self.s["state"] in TERMINAL:
            return False
        if self.s.get("pid"):
            try:
                with open("/proc/%d/cmdline" % self.s["pid"], "rb") as f:
                    return self.id.encode() not in f.read()
            except (OSError, IOError):
                return True
        return time.time() - self.s["updated_at"] > 30


def prune(days, keep):
    limit = time.time() - days * 86400
    for root in (BACKUP, os.path.join(STATE, "txn")):
        for name in os.listdir(root) if os.path.isdir(root) else []:
            p = os.path.join(root, name)
            if name != keep and ID_RE.match(name) and os.path.isdir(p) and not os.path.islink(p) \
                    and os.stat(p).st_mtime < limit:
                shutil.rmtree(p, ignore_errors=True)


    for p in glob.glob("/tmp/ssl-stage-*"):  # sisa stage bila koneksi putus saat pengunggahan
        if os.path.isdir(p) and not os.path.islink(p) and os.stat(p).st_mtime < time.time() - 3600:
            shutil.rmtree(p, ignore_errors=True)


def recover_all():
    root = os.path.join(STATE, "txn")
    for name in os.listdir(root) if os.path.isdir(root) else []:
        try:
            t = Txn(name)
            if t.s and t.dead():
                t.recover()
        except Exception as e:
            sys.stderr.write("pemulihan %s gagal: %s\n" % (name, redact(str(e))))


def lock(block=False):
    os.makedirs(os.path.join(STATE, "txn"), mode=0o700, exist_ok=True)
    os.chmod(STATE, 0o700)
    f = open(os.path.join(STATE, "lock"), "w")
    try:
        fcntl.flock(f, fcntl.LOCK_EX | (0 if block else fcntl.LOCK_NB))
    except (OSError, IOError):
        return None
    return f


STAGE_RE = re.compile(r"^/tmp/ssl-stage-[A-Za-z0-9_]+\Z")


def cmd_start(stage):
    """Salin stage milik pengguna ke direktori root lalu jalankan transaksi terlepas dari sesi."""
    held = lock()
    if not held:
        raise TxnError("Transaksi lain sedang berjalan di server ini")
    recover_all()

    if not STAGE_RE.match(stage):
        raise TxnError("Direktori stage tidak sah")
    try:
        d = os.open(stage, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    except OSError:
        raise TxnError("Direktori stage tidak sah")

    def grab(name, limit=1024 * 1024):
        fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK, dir_fd=d)
        with os.fdopen(fd, "rb") as f:
            st = os.fstat(f.fileno())
            if not stat.S_ISREG(st.st_mode) or st.st_uid != (INVOKER or 0) or st.st_nlink > 1:
                raise TxnError("stage berisi file tidak sah")
            return f.read(limit)
    try:
        if os.fstat(d).st_uid != (INVOKER or 0):
            raise TxnError("Direktori stage tidak sah")
        plan = json.loads(grab("plan.json").decode())
        t = Txn(plan["id"])
        if t.s:
            raise TxnError("Transaksi %s sudah pernah ada" % t.id)
        os.makedirs(t.dir, mode=0o700)
        write_json(os.path.join(t.dir, "plan.json"), plan)
        if not plan.get("restore_of"):
            for role, name in MATERIAL.items():
                try:
                    data = grab(name)
                except FileNotFoundError:
                    continue
                check_material(role, data)
                fd = os.open(os.path.join(t.dir, name), os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
                with os.fdopen(fd, "wb") as f:
                    f.write(data)
    finally:
        os.close(d)  # direktori stage dihapus pemiliknya sendiri (linux_start.yml)
    t.s = {"id": t.id, "state": "queued", "events": [], "invoker": INVOKER}
    t.save()
    held.close()
    me = os.path.abspath(__file__)
    if os.path.isdir("/run/systemd/system") and which("systemd-run"):
        rc, out = sh(["systemd-run", "--quiet", "--unit=ssl-txn-" + t.id, sys.executable, "-I", me, "run", t.id])
        if rc != 0:
            raise TxnError("systemd-run gagal: " + tail(out, 5))
    else:
        subprocess.Popen([sys.executable, "-I", me, "run", t.id], stdin=subprocess.DEVNULL,
                         stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, start_new_session=True,
                         cwd="/", env={"PATH": PATH})
    return {"id": t.id, "state": "queued"}


def main(argv):
    os.environ["PATH"] = PATH
    cmd = argv[0] if argv else ""
    set_invoker(os.environ.get("SUDO_UID"))
    if cmd == "version":
        return {"version": VERSION, "custom": sorted(
            read_json(p)["hash"] for p in glob.glob(os.path.join(CUSTOM, "*.json")))}
    if cmd == "detect":
        services, warnings = detect()
        return {"version": VERSION, "services": [s.public() for s in services], "warnings": warnings,
                "unknown": unknown_listeners(services), "hostname": socket.gethostname()}
    if cmd == "start" and len(argv) == 2:
        return cmd_start(argv[1])
    if cmd == "run" and len(argv) == 2:
        t = Txn(argv[1])
        if not t.s or t.s["state"] != "queued":
            raise TxnError("Transaksi tidak sedang menunggu dijalankan")
        set_invoker(t.s.get("invoker"))
        t.save(pid=os.getpid())
        held = lock(block=True)
        t.execute()
        held.close()
        return {}
    if cmd in ("status", "commit", "rollback") and len(argv) == 2:
        t = Txn(argv[1])
        if not t.s:
            raise TxnError("Transaksi tidak ditemukan")
        if cmd != "status":
            if t.s["state"] != "awaiting_commit":
                raise TxnError("Transaksi tidak sedang menunggu keputusan (status %s)" % t.s["state"])
            t.decide(cmd)
            for _ in range(20):
                t = Txn(argv[1])
                if t.s["state"] != "awaiting_commit":
                    break
                time.sleep(0.3)
        elif t.dead():
            held = lock()
            if held:
                t = Txn(argv[1])
                if t.dead():
                    t.recover()
        return {k: v for k, v in t.s.items() if k != "pid"}
    raise TxnError("pemakaian: ssl-txn version|detect|start DIR|status ID|commit ID|rollback ID")


if __name__ == "__main__":
    try:
        print(json.dumps(main(sys.argv[1:])))
    except (TxnError, OSError, ValueError, KeyError) as err:
        print(json.dumps({"error": redact("%s" % err)}))
        sys.exit(1)
