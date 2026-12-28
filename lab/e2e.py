#!/usr/bin/env python3
"""Uji panel terpasang ujung ke ujung terhadap server lab. Pemakaian: lab/e2e.py URL EMAIL (password dari env E2E_PASSWORD).
Menyimpan secret TOTP di env E2E_TOTP bila akun sudah terdaftar 2FA."""
import base64, hashlib, hmac, http.cookiejar, json, os, re, ssl, struct, subprocess, sys, tempfile, time, urllib.error, urllib.parse, urllib.request, uuid

URL, EMAIL = sys.argv[1].rstrip("/"), sys.argv[2]
LAB = os.environ["LAB_PASSWORD"]   # dari lab/.env
ctx = ssl._create_unverified_context()
op = urllib.request.build_opener(urllib.request.HTTPSHandler(context=ctx), urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
csrf = ""


def page(path, data=None):
    global csrf
    body = urllib.parse.urlencode({"_token": csrf, **data}).encode() if data else None
    html = op.open(URL + path, body, timeout=60).read().decode()
    m = re.search(r'name="(?:csrf-token|_token)" (?:content|value)="([^"]+)"', html)
    csrf = m.group(1) if m else csrf
    return html


def api(path, data=None, method="POST", files=None, expect=200):
    h = {"Accept": "application/json", "X-CSRF-TOKEN": csrf}
    if files:
        b = uuid.uuid4().hex
        body = b"".join(b'--%s\r\nContent-Disposition: form-data; name="files[]"; filename="%s"\r\n\r\n%s\r\n' % (b.encode(), n.encode(), d) for n, d in files)
        for k, v in (data or {}).items():
            body += b'--%s\r\nContent-Disposition: form-data; name="%s"\r\n\r\n%s\r\n' % (b.encode(), k.encode(), v.encode())
        body += b"--%s--\r\n" % b.encode()
        h["Content-Type"] = "multipart/form-data; boundary=" + b
    else:
        body = None if method == "GET" else json.dumps(data or {}).encode()
        h["Content-Type"] = "application/json"
    try:
        r = op.open(urllib.request.Request(URL + path, body, h, method=method), timeout=300)
        code, out = r.status, json.loads(r.read())
    except urllib.error.HTTPError as e:
        code, out = e.code, json.loads(e.read() or b"{}")
    assert code == expect, (path, code, out.get("message"), out.get("errors"))
    return out


def totp(secret):
    d = hmac.new(base64.b32decode(secret), struct.pack(">Q", int(time.time()) // 30), hashlib.sha1).digest()
    o = d[-1] & 15
    return "%06d" % ((struct.unpack(">I", d[o:o + 4])[0] & 0x7FFFFFFF) % 1000000)


def new_cert(cn="app.lab.test"):
    d = tempfile.mkdtemp()
    sh = lambda *a: subprocess.run(["openssl", *a], check=True, capture_output=True, cwd=d)
    sh("req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "80", "-subj", f"/CN={cn}", "-addext", f"subjectAltName=DNS:{cn}", "-keyout", "k", "-out", "c")
    sh("pkcs12", "-export", "-in", "c", "-inkey", "k", "-passout", "pass:" + LAB, "-out", "p")
    return open(d + "/p", "rb").read()


def wait(dep):
    after, steps = 0, []
    for _ in range(150):
        d = api(f"/deployments/{dep}/log?after={after}", method="GET")
        steps += d["steps"]
        after = max([after] + [s["id"] for s in d["steps"]])
        if d["status"] not in ("approved", "running"):
            return d, steps
        time.sleep(1)
    raise AssertionError("tidak selesai: " + json.dumps(d)[:1500])


def deploy(cert, servers, dry=False, canary=None):
    c = api("/deployments/candidates", {"certificate_id": cert, "servers": servers})
    sel = {str(s["id"]): [x["id"] for x in s["sites"] if x["match"] and not x["manual"]] for s in c["servers"]}
    assert all(sel.values()), c
    r = api("/deployments", {"certificate_id": cert, "dry_run": dry, "canary": canary or servers[0], "selection": sel})
    dep = r["redirect"].rsplit("/", 1)[1]
    api(f"/deployments/{dep}/approve", {"plan_hash": re.search(r'data-hash="(\w+)"', page(f"/deployments/{dep}")).group(1)})
    return dep, *wait(dep)


page("/login")
html = page("/login", {"email": EMAIL, "password": os.environ["E2E_PASSWORD"]})
m = re.search(r"kunci ini: <code>(\w+)</code>", html)
secret = m.group(1) if m else os.environ["E2E_TOTP"]
assert "Dashboard" in page("/2fa", {"code": totp(secret)})
print("login + 2FA ok")
if m:
    print("E2E_TOTP=" + secret, file=sys.stderr)

tag = uuid.uuid4().hex[:5]
ids = {}
creds = {u: None for u in ("deploy", "root")}
for u in creds:
    api("/credentials", {"name": f"lab {u} {tag}", "type": "password", "username": u, "password": u[0].upper() + LAB})
rows = api("/credentials/data?draw=1&length=100", method="GET")["data"]
creds = {u: next(r["id"] for r in rows if r["name"] == f"lab {u} {tag}") for u in creds}
old = {r["name"]: r["id"] for r in api("/servers/data?draw=1&length=100", method="GET")["data"]}
for h, u in (("nginx", "deploy"), ("apache", "deploy"), ("haproxy", "deploy"), ("tomcat", "deploy"), ("dockerhost", "root")):
    if h in old:
        ids[h] = old[h]
    else:
        ids[h] = api("/servers", {"name": h, "host": h, "port": 22, "os": "linux", "credential_id": creds[u], "verify_mode": "executor", "winrm_transport": "ntlm"})["id"]
    k = api(f"/servers/{ids[h]}/host-key")
    api(f"/servers/{ids[h]}/trust", {"fingerprint": k["fingerprint"]})
    api(f"/servers/{ids[h]}/prepare")
    api(f"/servers/{ids[h]}/detect")
    assert "Siap" in page(f"/servers/{ids[h]}")
print("5 server siap dan terdeteksi")

pfx = new_cert()
api("/certificates", {"password": "salah"}, files=[("a.pfx", pfx)], expect=422)
cert = int(api("/certificates", {"password": LAB, "name": f"app {tag}"}, files=[("a.pfx", pfx)])["redirect"].rsplit("/", 1)[1])
print("unggah PFX ok, password salah ditolak")

_, d, _ = deploy(cert, [ids["nginx"]], dry=True)
assert d["status"] == "success", d
print("dry-run ok")
t0 = time.time()
dep, d, steps = deploy(cert, list(ids.values()))
assert d["status"] == "success", json.dumps([d, steps], indent=1)
print(f"deployment massal 5 server ok, {time.time() - t0:.0f} detik")
assert "K" + LAB not in json.dumps(steps) and "PRIVATE KEY" not in json.dumps(steps)
bk = next(t["backup"] for t in d["targets"] if t["backup"])
dep = api(f"/backups/{bk}/restore")["redirect"].rsplit("/", 1)[1]
api(f"/deployments/{dep}/approve", {"plan_hash": re.search(r'data-hash="(\w+)"', page(f"/deployments/{dep}")).group(1)})
d, steps = wait(dep)
assert d["status"] == "success", json.dumps([d, steps], indent=1)
print("pemulihan sertifikat lama ok")
print("SEMUA LULUS")
