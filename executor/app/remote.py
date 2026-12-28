"""Menjalankan playbook terhadap satu server. Semua rahasia hanya ada di direktori sementara (tmpfs)."""
import base64
import hashlib
import json
import os
import re
import shutil
import socket
import ssl
import subprocess
import tempfile
from pathlib import Path

from cryptography.hazmat.primitives import serialization as ser

from . import certs
from .redact import redact

BASE = Path(__file__).resolve().parent.parent
HELPER_VERSION = "1.1.0"
FORKS_ENV = {
    "ANSIBLE_BECOME_PLUGINS": str(BASE / "plugins" / "become"),
    "ANSIBLE_STDOUT_CALLBACK": "ansible.posix.json",
    "ANSIBLE_COLLECTIONS_PATH": "/usr/share/ansible/collections",
    "ANSIBLE_HOST_KEY_CHECKING": "True",
    "ANSIBLE_RETRY_FILES_ENABLED": "False",
    "ANSIBLE_LOCALHOST_WARNING": "False",
    "ANSIBLE_NOCOLOR": "1",
    "ANSIBLE_PIPELINING": "True",
    "ANSIBLE_DEPRECATION_WARNINGS": "False",
}


class RemoteError(Exception):
    def __init__(self, message, unreachable=False):
        super().__init__(message)
        self.unreachable = unreachable


def unsafe(v):
    # !unsafe mencegah nilai seperti "{{ ... }}" dievaluasi sebagai template
    return "!unsafe " + json.dumps(str(v))


class Remote:
    def __init__(self, server):
        self.s = server
        self.auth = server["auth"]
        self.windows = server["os"] == "windows"
        self.secrets = [self.auth.get(k) for k in ("password", "passphrase", "become_password")]
        self.dir = Path(tempfile.mkdtemp(prefix="x"))
        try:
            self._inventory()
        except BaseException:
            self.close()
            raise

    def __enter__(self):
        return self

    def __exit__(self, *a):
        self.close()

    def close(self):
        shutil.rmtree(self.dir, ignore_errors=True)

    def write(self, name, data):
        p = self.dir / name
        fd = os.open(p, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
        with os.fdopen(fd, "wb") as f:
            f.write(data if isinstance(data, bytes) else data.encode())
        return p

    def _inventory(self):
        s, a = self.s, self.auth
        if not s.get("host_key"):
            raise RemoteError("Identitas server belum dikonfirmasi admin")
        v = {"ansible_host": unsafe(s["host"]), "ansible_port": int(s["port"]), "ansible_user": unsafe(s["username"])}
        if self.windows:
            v.update({"ansible_connection": "winrm", "ansible_winrm_scheme": "https",
                      "ansible_winrm_transport": s.get("winrm_transport") or "ntlm",
                      "ansible_winrm_server_cert_validation": "validate",
                      "ansible_winrm_ca_trust_path": str(self.write("ca.pem", s["host_key"])),
                      "ansible_password": unsafe(a.get("password") or ""),
                      "ansible_winrm_read_timeout_sec": 70, "ansible_winrm_operation_timeout_sec": 60})
        else:
            host = s["host"] if int(s["port"]) == 22 else f"[{s['host']}]:{s['port']}"
            kh = self.write("known_hosts", f"{host} {s['host_key'].strip()}\n")
            v["ansible_ssh_common_args"] = json.dumps(
                f"-o UserKnownHostsFile={kh} -o GlobalKnownHostsFile=/dev/null -o StrictHostKeyChecking=yes "
                "-o ConnectTimeout=10 -o ServerAliveInterval=5 -o ServerAliveCountMax=3")
            v["ansible_python_interpreter"] = "auto_silent"
            if a["type"] == "key":
                v["ansible_ssh_private_key_file"] = str(self.write("id", self._plain_key()))
            else:
                v["ansible_password"] = unsafe(a["password"])
            if a.get("become_password") or a.get("password"):
                v["ansible_become_password"] = unsafe(a.get("become_password") or a["password"])
        lines = ["all:", "  hosts:", "    target:"] + [f"      {k}: {x}" for k, x in v.items()]
        self.write("inventory.yml", "\n".join(lines) + "\n")

    def _plain_key(self):
        raw = self.auth["private_key"].replace("\r\n", "\n").strip().encode() + b"\n"
        pw = (self.auth.get("passphrase") or "").encode() or None
        for load in (ser.load_ssh_private_key, ser.load_pem_private_key):
            for p in {pw, None}:
                try:
                    return load(raw, p).private_bytes(ser.Encoding.PEM, ser.PrivateFormat.OpenSSH, ser.NoEncryption())
                except (ValueError, TypeError):
                    continue
        raise RemoteError("SSH key tidak bisa dibaca atau passphrase salah")

    def play(self, name, extra=None, timeout=180):
        """Jalankan playbook, kembalikan hasil tugas bernama 'result'."""
        ev = self.write("vars.json", json.dumps({**(extra or {}), "work": str(self.dir), "helpers": str(BASE / "helpers")}))
        env = {**os.environ, **FORKS_ENV, "HOME": str(self.dir), "ANSIBLE_LOCAL_TEMP": str(self.dir / "tmp"),
               "ANSIBLE_SSH_CONTROL_PATH_DIR": str(self.dir / "cp")}
        cmd = ["ansible-playbook", "-i", str(self.dir / "inventory.yml"), "-e", f"@{ev}",
               str(BASE / "playbooks" / f"{name}.yml")]
        try:
            p = subprocess.run(cmd, capture_output=True, text=True, timeout=timeout, env=env, cwd=self.dir)
        except subprocess.TimeoutExpired:
            raise RemoteError("Playbook melewati batas waktu", unreachable=True)
        try:
            data = json.loads(p.stdout[p.stdout.index("{"):])
        except ValueError:
            raise RemoteError(self.clean(p.stderr or p.stdout)[-1500:] or "Ansible gagal dijalankan")
        result = None
        for play in data["plays"]:
            for task in play["tasks"]:
                h = task["hosts"].get("target")
                if not h:
                    continue
                if h.get("unreachable"):
                    raise RemoteError(self._why(h.get("msg", "")), unreachable=True)
                if h.get("failed") and not h.get("ignored") and "rescue" not in task["task"]["name"]:
                    msg = "\n".join(str(h.get(k) or "") for k in ("msg", "stderr", "stdout", "module_stderr"))
                    # Koneksi yang putus di tengah modul dilaporkan Ansible sebagai kegagalan modul, bukan unreachable
                    cut = any(x in msg for x in ("MODULE FAILURE", "Connection reset", "closed by remote", "Broken pipe"))
                    raise RemoteError(f"{task['task']['name']}: {self.clean(msg).strip()[:1500]}", unreachable=cut)
                if task["task"]["name"] == "result":
                    result = h
        return result or {}

    def clean(self, text):
        return redact(text, [s for s in self.secrets if s])

    def _why(self, msg):
        m = self.clean(msg)
        for needle, text in (
            ("Host key verification failed", "Host key server berbeda dari yang dikonfirmasi. Koneksi dihentikan"),
            ("REMOTE HOST IDENTIFICATION", "Host key server berbeda dari yang dikonfirmasi. Koneksi dihentikan"),
            ("CERTIFICATE_VERIFY_FAILED", "Sertifikat WinRM tidak cocok dengan yang dikonfirmasi"),
            ("Permission denied", "Login ditolak, periksa username dan credential"),
            ("Invalid/incorrect password", "Password salah"),
            ("credentials were rejected", "Login WinRM ditolak, periksa username dan password"),
            ("timed out", "Server tidak menjawab (timeout)"),
            ("Connection refused", "Koneksi ditolak, periksa port"),
        ):
            if needle.lower() in m.lower():
                return text
        return "Server tidak bisa dihubungi: " + m.strip()[-400:]

    # -- helper di target
    def helper(self, *args, timeout=180):
        r = self.play("windows_helper" if self.windows else "linux_helper",
                      {"helper_args": list(args), "is_root": self.s["username"] == "root"}, timeout)
        return self._json(r)

    def _json(self, r):
        out = (r.get("stdout") or "").strip()
        try:
            data = json.loads(out[out.index("{"):])
        except ValueError:
            err = self.clean((r.get("stderr") or "") + out + str(r.get("msg") or "")).strip()
            if r.get("rc") in (1, 2, 126, 127) or "sudo" in err or "No such file" in err:
                raise RemoteError("Helper belum siap di server. Jalankan \"Siapkan server\" dulu. " + err[-300:])
            raise RemoteError("Jawaban helper tidak terbaca: " + err[-300:], unreachable=True)
        if data.get("error") and "state" not in data:
            raise RemoteError(self.clean(data["error"]))
        return data

    def prepare(self, templates):
        # Isi template dikirim sebagai file, bukan variabel: variabel Ansible dievaluasi sebagai Jinja di executor
        slugs = []
        for t in templates:
            if not re.fullmatch(r"[a-z0-9-]{1,64}", t["slug"]):
                raise RemoteError("Nama template tidak sah")
            self.write(f"template-{t['slug']}.json", json.dumps(t))
            slugs.append(t["slug"])
        r = self.play("windows_prepare" if self.windows else "linux_prepare",
                      {"is_root": self.s["username"] == "root", "templates": slugs}, 240)
        return self._json(r)

    def start(self, plan, files):
        names = []
        for n, data in {"plan.json": json.dumps(plan), **files}.items():
            self.write("stage-" + n, data)
            names.append(n)
        try:
            return self._json(self.play("windows_start" if self.windows else "linux_start",
                                        {"names": names, "is_root": self.s["username"] == "root"}, 240))
        finally:
            for n in names:
                (self.dir / ("stage-" + n)).unlink(missing_ok=True)


# ------------------------------------------------ pemeriksaan tanpa login

def host_key(host, port, os_type):
    if os_type == "windows":
        pem = tls_peer(host, port)["pem"]
        info = certs.describe_pem(pem)
        return {"host_key": pem, "type": "x509 " + info["common_name"], "fingerprint": "SHA256:" + info["fingerprint"]}
    p = subprocess.run(["ssh-keyscan", "-T", "8", "-p", str(int(port)), "-t", "ed25519,ecdsa,rsa", "--", host],
                       capture_output=True, text=True, timeout=30)
    keys = {}
    for line in p.stdout.splitlines():
        w = line.split()
        if len(w) == 3 and not line.startswith("#"):
            keys[w[1]] = w[2]
    for t in ("ssh-ed25519", "ecdsa-sha2-nistp256", "ecdsa-sha2-nistp384", "ecdsa-sha2-nistp521", "ssh-rsa"):
        if t in keys:
            fp = base64.b64encode(hashlib.sha256(base64.b64decode(keys[t])).digest()).decode().rstrip("=")
            return {"host_key": f"{t} {keys[t]}", "type": t, "fingerprint": "SHA256:" + fp}
    raise RemoteError("Host key SSH tidak bisa diambil, periksa alamat dan port", unreachable=True)


def tls_peer(host, port, sni=None, timeout=6):
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_CLIENT)
    ctx.check_hostname = False
    ctx.verify_mode = ssl.CERT_NONE
    try:
        with socket.create_connection((host, int(port)), timeout=timeout) as raw, \
                ctx.wrap_socket(raw, server_hostname=sni or None) as s:
            der = s.getpeercert(binary_form=True)
            proto = s.version()
    except OSError as e:
        raise RemoteError(f"Handshake TLS ke {host}:{port} gagal: {e}", unreachable=True)
    return {"fingerprint": hashlib.sha256(der).hexdigest(), "pem": ssl.DER_cert_to_PEM_cert(der), "protocol": proto}
