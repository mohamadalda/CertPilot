"""Uji ujung ke ujung terhadap service sungguhan di lab (lab/docker-compose.yml)."""
import json
import os
import socket
import subprocess
import threading
import time
import uuid

import pytest

from app import certs
from app.deploy import deploy
from app.remote import HELPER_VERSION, Remote, RemoteError, host_key, tls_peer
from conftest import key_pem, make, pem, up

PW = os.environ.get("LAB_PASSWORD", "")
HOSTS = {"nginx": ("nginx", "deploy", 443), "apache": ("apache", "deploy", 443),
         "haproxy": ("haproxy", "deploy", 443), "tomcat": ("tomcat", "deploy", 443),
         "sudo-rs": ("sudors", "deploy", 443),
         "docker-nginx": ("dockerhost", "root", 8443), "traefik": ("dockerhost", "root", 9443)}


def reachable(h):
    try:
        socket.create_connection((h, 22), 2).close()
        return True
    except OSError:
        return False


pytestmark = pytest.mark.skipif(not reachable("nginx"), reason="lab tidak berjalan")
_servers = {}


def server(target):
    host, user, _ = HOSTS[target]
    if host not in _servers:
        s = {"host": host, "port": 22, "os": "linux", "username": user,
             "host_key": host_key(host, 22, "linux")["host_key"],
             "auth": {"type": "password", "password": user[0].upper() + PW}}
        with Remote(s) as r:
            assert r.prepare([])["version"] == HELPER_VERSION
        _servers[host] = s
    return _servers[host]


def root(target, cmd):
    host = HOSTS[target][0]
    return subprocess.run(["sshpass", "-p", "R" + PW, "ssh", "-o", "StrictHostKeyChecking=no", "-o",
                           "UserKnownHostsFile=/dev/null", "-o", "LogLevel=ERROR", f"root@{host}", cmd],
                          capture_output=True, text=True, timeout=30).stdout


@pytest.fixture
def cert(pki):
    leaf, k = make("app.lab.test", pki["inter"])
    return certs.parse([up("c", pem(leaf) + pem(pki["inter"][0])), up("k", key_pem(k))])


def plan_for(target, cert, **kw):
    s = server(target)
    with Remote(s) as r:
        d = r.helper("detect")
    port = HOSTS[target][2]
    svc, site = next((v, x) for v in d["services"] for x in v["sites"] if x["public_port"] == port)
    assert not site["manual"], site["reason"]
    return s, {"id": "t" + uuid.uuid4().hex[:10], "commit_timeout": 60, "fingerprint": cert["fingerprint"], "targets": [
        {"service_key": svc["key"], "files": [{"path": f["path"], "role": f["role"]} for f in site["files"]],
         "verify": [{"port": site["port"], "public_port": port, "sni": "app.lab.test"}]}], **kw}


def run(s, plan, cert):
    ev = list(deploy(s, plan, cert))
    text = json.dumps(ev)
    assert "PRIVATE KEY" not in text and "K" + PW not in text
    return ev[-1], ev


def live(target):
    host, _, port = HOSTS[target]
    return tls_peer(host, port, "app.lab.test")["fingerprint"]


@pytest.mark.parametrize("target", HOSTS)
def test_success_then_restore(target, cert):
    before = live(target)
    s, plan = plan_for(target, cert)
    fin, ev = run(s, plan, cert)
    assert fin["state"] == "committed", ev
    assert live(target) == cert["fingerprint"]
    steps = [e["step"] for e in ev if e["type"] == "step"]
    assert steps.index("backup") < steps.index("install")
    # tidak ada key tertinggal di stage maupun direktori transaksi
    assert root(target, f"ls /tmp | grep ssl-stage; ls /var/lib/ssl-updater/txn/{plan['id']} | grep -E 'pem|p12'") == ""
    assert root(target, f"stat -c %a /var/backups/ssl-updater/{plan['id']}").strip() == "700"
    # rollback manual dari backup
    back = json.loads(json.dumps(plan))
    back.update(id=plan["id"] + "r", restore_of=plan["id"], fingerprint=before)
    fin, ev = run(s, back, None)
    assert fin["state"] == "committed", ev
    assert live(target) == before


@pytest.mark.parametrize("target", HOSTS)
def test_bad_material_rolls_back(target, cert):
    """Key tidak cocok: tes konfigurasi, reload, atau handshake harus gagal lalu kembali seperti semula."""
    before = live(target)
    s, plan = plan_for(target, cert)
    bad = {**cert, "key": key_pem(make("z.test")[1]).decode()}
    fin, ev = run(s, plan, bad)
    # Tomcat menolak lebih awal: keystore tidak bisa dibuat sehingga tidak ada perubahan
    assert fin["state"] == ("failed" if target == "tomcat" else "rolled_back"), ev
    if target in ("nginx", "haproxy", "docker-nginx"):
        assert any(e["step"] == "config_test" and e["status"] == "failed" for e in ev if e["type"] == "step")
    assert live(target) == before


@pytest.mark.parametrize("target", HOSTS)
def test_external_verify_failure_rolls_back(target, cert):
    before = live(target)
    s, plan = plan_for(target, cert)
    plan["targets"][0]["verify"][0]["public_port"] = 1
    fin, ev = run(s, plan, cert)
    assert fin["state"] == "rolled_back", ev
    assert live(target) == before


@pytest.mark.parametrize("target", ["nginx", "tomcat"])
def test_connection_drop_recovers(target, cert, monkeypatch):
    """sshd dan semua sesinya dimatikan tepat setelah transaksi dimulai."""
    before = live(target)
    s, plan = plan_for(target, cert, commit_timeout=10)
    orig = Remote.start

    def start(self, *a):
        r = orig(self, *a)
        root(target, "setsid sh -c 'sleep 0.3; touch /run/no-ssh; pkill -9 sshd; sleep 45; rm /run/no-ssh' >/dev/null 2>&1 </dev/null &")
        time.sleep(1)
        return r
    monkeypatch.setattr(Remote, "start", start)
    fin, ev = run(s, plan, cert)
    assert any(e.get("step") == "connection" and e["status"] == "failed" for e in ev), ev
    assert fin["state"] == "rolled_back", ev
    assert live(target) == before
    for _ in range(20):
        if reachable(HOSTS[target][0]):
            break
        time.sleep(1)


def test_wrong_sudo_password_is_reported():
    """Password sudo salah harus dilaporkan jelas, bukan habis waktu."""
    s = server("sudo-rs")
    root("sudo-rs", "mv /etc/sudoers.d/ssl-updater /root/")
    try:
        with Remote({**s, "auth": {**s["auth"], "become_password": "salah"}}) as r, pytest.raises(RemoteError) as e:
            r.prepare([])
        assert "sudo password" in str(e.value), e.value
    finally:
        root("sudo-rs", "mv /root/ssl-updater /etc/sudoers.d/")


def test_dead_process_recovers(cert):
    """Proses helper dibunuh saat menunggu commit (setara reboot): status berikutnya memulihkan."""
    before = live("nginx")
    s, plan = plan_for("nginx", cert)
    with Remote(s) as r:
        r.start(plan, certs.material(cert["cert"], cert["chain"], cert["key"]))
        for _ in range(40):
            if r.helper("status", plan["id"])["state"] == "awaiting_commit":
                break
        assert live("nginx") == cert["fingerprint"]
        root("nginx", f"pkill -9 -f 'run {plan['id']}'")
        assert r.helper("status", plan["id"])["state"] == "rolled_back"
    assert live("nginx") == before


def test_dry_run_changes_nothing(cert):
    before = live("nginx")
    s, plan = plan_for("nginx", cert, dry_run=True)
    assert run(s, plan, cert)[0]["state"] == "dry_run_ok"
    assert live("nginx") == before


def test_helper_rejects_foreign_path_and_service(cert):
    s, plan = plan_for("nginx", cert)
    plan["targets"][0]["files"][0]["path"] = "/etc/passwd"
    fin, _ = run(s, plan, cert)
    assert fin["state"] == "failed" and "/etc/passwd" in fin["error"]
    assert "root:" in root("nginx", "cat /etc/passwd")


def test_embedded_image_is_manual():
    with Remote(server("traefik")) as r:
        d = r.helper("detect")
    site = next(s for s in d["services"] if s["container"] == "baked")["sites"][0]
    assert site["manual"] and "image" in site["reason"]


def test_wrong_host_key_blocks():
    s = {**server("nginx"), "host_key": host_key("dockerhost", 22, "linux")["host_key"]}
    with Remote(s) as r, pytest.raises(RemoteError) as e:
        r.play("linux_ping")
    assert "host key" in str(e.value).lower()


def test_concurrent_transaction_rejected(cert):
    s, plan = plan_for("nginx", cert)
    out = {}
    t = threading.Thread(target=lambda: out.update(a=run(s, plan, cert)[0]["state"]))
    m = certs.material(cert["cert"], cert["chain"], cert["key"])
    with Remote(s) as r:
        r.start({**plan, "id": plan["id"] + "x", "commit_timeout": 25}, m)
        for _ in range(40):
            if r.helper("status", plan["id"] + "x")["state"] == "awaiting_commit":
                break
        t.start()
        t.join()
        assert out["a"] == "failed"
        r.helper("rollback", plan["id"] + "x")
        for _ in range(20):
            if r.helper("status", plan["id"] + "x")["state"] == "rolled_back":
                break
        else:
            raise AssertionError("tidak kembali")


def test_custom_template(cert):
    before = live("nginx")
    s = server("nginx")
    t = {"slug": "nginx-kustom", "hash": "h1", "files": [{"path": "/etc/lab/cert.pem", "role": "fullchain"},
         {"path": "/etc/lab/key.pem", "role": "key"}], "test_command": "nginx -t", "reload_command": "nginx -s reload",
         "port": 443, "domains": ["app.lab.test"]}
    with Remote(s) as r:
        assert r.prepare([t])["custom"] == ["h1"]
    try:
        plan = plan_for("nginx", cert)[1]
        plan["targets"][0]["service_key"] = "custom:nginx-kustom"
        plan["targets"][0]["verify"][0]["public_port"] = 1
        fin, ev = run(s, plan, cert)
        assert fin["state"] == "rolled_back", ev
        assert live("nginx") == before
    finally:
        with Remote(s) as r:
            assert r.prepare([])["custom"] == []


# ------------------------------------------------ akun login mencoba melampaui haknya

def as_deploy(host, script):
    p = subprocess.run(["sshpass", "-p", "D" + PW, "ssh", "-o", "StrictHostKeyChecking=no", "-o",
                        "UserKnownHostsFile=/dev/null", "-o", "LogLevel=ERROR", f"deploy@{host}", "bash -s"],
                       input=script, capture_output=True, text=True, timeout=60)
    return p.stdout + p.stderr


def test_start_cannot_delete_or_read_other_directories():
    server("nginx")
    root("nginx", "mkdir -p /etc/korban && echo x > /etc/korban/a; mkdir -p /tmp/ssl-stage-root && echo x > /tmp/ssl-stage-root/a")
    out = as_deploy("nginx", """
      sudo -n ssl-txn start /etc/korban
      ln -sfn /etc/korban /tmp/ssl-stage-link; sudo -n ssl-txn start /tmp/ssl-stage-link
      sudo -n ssl-txn start /tmp/ssl-stage-root; sudo -n ssl-txn start /tmp/ssl-stage-x/../../etc/korban""")
    assert out.count("tidak sah") == 4, out
    assert root("nginx", "cat /etc/korban/a /tmp/ssl-stage-root/a") == "x\nx\n"
    root("nginx", "rm -r /etc/korban /tmp/ssl-stage-root /tmp/ssl-stage-link")


@pytest.mark.parametrize("victim", ["/etc/cron.d/korban", "/etc/ssl/certs/korban.pem"])
@pytest.mark.parametrize("via", ["langsung", "symlink"])
def test_fake_tomcat_cannot_reach_root_files(cert, victim, via):
    """Proses palsu milik akun login menunjuk file milik root sebagai 'sertifikat aktif'."""
    server("nginx")
    root("nginx", f"cp /etc/lab/cert.pem {victim}")
    before = root("nginx", f"sha256sum {victim}")
    pid = "a" + uuid.uuid4().hex[:8]
    path = victim if via == "langsung" else "/tmp/evil/c.pem"
    xml = f'''<Server><Service><Connector port="443" SSLEnabled="true"><SSLHostConfig><Certificate
      certificateFile="{path}" certificateKeyFile="/tmp/evil/k.pem"/></SSLHostConfig></Connector></Service></Server>'''
    plan = {"id": pid, "commit_timeout": 10, "fingerprint": cert["fingerprint"], "targets": [
        {"service_key": "tomcat:/tmp/evil", "files": [{"path": path, "role": "fullchain"}], "verify": []}]}
    m = certs.material(cert["cert"], cert["chain"], cert["key"])
    out = as_deploy("nginx", f"""
      rm -rf /tmp/evil; mkdir -p /tmp/evil/conf /tmp/ssl-stage-{pid}; ln -s {victim} /tmp/evil/c.pem
      cat > /tmp/evil/conf/server.xml <<'E'
{xml}
E
      cat > /tmp/ssl-stage-{pid}/plan.json <<'E'
{json.dumps(plan)}
E
      cat > /tmp/ssl-stage-{pid}/fullchain.pem <<'E'
{m['fullchain.pem']}
E
      bash -c 'exec -a "x -Dcatalina.base=/tmp/evil" sleep 20' >/dev/null 2>&1 &
      sleep 0.5; tr '\\0' ' ' < /proc/$!/cmdline
      sudo -n ssl-txn start /tmp/ssl-stage-{pid}; sleep 4; sudo -n ssl-txn status {pid}; kill $!; rm -rf /tmp/evil /tmp/ssl-stage-{pid}""")
    assert "catalina.base=/tmp/evil" in out and "bukan sertifikat aktif" in out, out
    assert root("nginx", f"sha256sum {victim}") == before
    root("nginx", f"rm {victim}")


def test_symlink_swap_during_transaction(cert):
    """Sertifikat berada di folder akun login. File ditukar dengan symlink setelah transaksi berjalan."""
    s = server("apache")
    root("apache", """install -d -o deploy /home/deploy/tls && cp /etc/lab/cert.pem /etc/lab/key.pem /home/deploy/tls/ && chown deploy /home/deploy/tls/*
      cp /etc/lab/cert.pem /etc/korban && sed -i.asli 's#/etc/lab/#/home/deploy/tls/#' /etc/apache2/sites-enabled/000-default.conf
      rm -f /etc/apache2/sites-enabled/*.asli.bak; mv /etc/apache2/sites-enabled/000-default.conf.asli /root/; apachectl graceful; sleep 1""")
    try:
        before = root("apache", "sha256sum /etc/korban; stat -c '%U %a' /etc/korban")
        s, plan = plan_for("apache", cert, commit_timeout=60)
        assert plan["targets"][0]["files"][0]["path"].startswith("/home/deploy")
        with Remote(s) as r:
            r.start(plan, certs.material(cert["cert"], cert["chain"], cert["key"]))
            for _ in range(20):
                if r.helper("status", plan["id"])["state"] == "awaiting_commit":
                    break
            as_deploy("apache", "cd ~/tls && mv cert.pem asli && ln -s /etc/korban cert.pem")
            r.helper("rollback", plan["id"])
            for _ in range(20):
                st = r.helper("status", plan["id"])["state"]
                if st in ("rolled_back", "rollback_failed"):
                    break
        assert st == "rollback_failed"
        assert root("apache", "sha256sum /etc/korban; stat -c '%U %a' /etc/korban") == before
        # Symlink itu juga tidak diterima lagi sebagai tujuan baru
        with Remote(s) as r:
            site = next(v for v in r.helper("detect")["services"] if v["adapter"] == "apache")["sites"][0]
        assert site["manual"] and "dialihkan" in site["reason"]
    finally:
        root("apache", "mv /root/000-default.conf.asli /etc/apache2/sites-enabled/000-default.conf; rm -rf /home/deploy/tls /etc/korban; apachectl graceful")


def test_template_text_is_not_evaluated():
    """Teks template memuat sintaks Jinja: harus sampai apa adanya, tidak dijalankan di executor."""
    s = server("nginx")
    cmd = "echo '{{ lookup(\"pipe\",\"id\") }}' {% raw %}"
    t = {"slug": "jinja", "hash": "h2", "files": [{"path": "/etc/tidak-ada", "role": "fullchain"}],
         "test_command": cmd, "reload_command": "true", "port": 443, "domains": []}
    try:
        with Remote(s) as r:
            r.prepare([t])
        assert json.loads(root("nginx", "cat /etc/ssl-updater/custom.d/jinja.json"))["test_command"] == cmd
    finally:
        with Remote(s) as r:
            assert r.prepare([])["custom"] == []
