"""Parser helper Linux tanpa server."""
import importlib.util
from pathlib import Path

import pytest

spec = importlib.util.spec_from_file_location("txn", Path(__file__).parent.parent / "helpers/ssl-txn.py")
txn = importlib.util.module_from_spec(spec)
spec.loader.exec_module(txn)


def test_nginx_inherit_and_quotes():
    b = txn.nginx_servers('''http { ssl_certificate /a/w.crt; # c } {
      server { listen 443 ssl; server_name a.test "b.test"; location / { return 200 "x;}"; } }
      server { listen 80; } }''')
    assert len(b) == 2
    assert ["server_name", "a.test", "b.test"] in b[0]["d"]
    assert ["ssl_certificate", "/a/w.crt"] in b[0]["parent"]["d"]


@pytest.mark.parametrize("v,exp", [("443", ("", 443)), ("10.0.0.1:8443", ("10.0.0.1", 8443)),
                                   ("[::]:443", ("[::]", 443)), ("unix:/x", None), ("*:443", ("*", 443)), (":443", ("", 443))])
def test_listen(v, exp):
    assert txn.split_listen(v) == exp


def test_container_path_mapping():
    s = txn.Service("nginx", container={"name": "w", "mounts": [{"src": "/srv/a", "dst": "/tls"},
                                                               {"src": "/srv/b", "dst": "/tls/sub"}]})
    assert s.host_path("/tls/x.pem") == "/srv/a/x.pem"
    assert s.host_path("/tls/sub/x.pem") == "/srv/b/x.pem"
    assert s.host_path("/tlsx/x.pem") is None


@pytest.mark.parametrize("bad", ["../x", "", "a/b", "-x", "a" * 65])
def test_bad_id(bad):
    with pytest.raises(txn.TxnError):
        txn.Txn(bad)


def test_first_decision_wins(tmp_path, monkeypatch):
    monkeypatch.setattr(txn, "STATE", str(tmp_path))
    (tmp_path / "txn/a").mkdir(parents=True)
    t = txn.Txn("a")
    assert t.decide("timeout") == "timeout"
    assert t.decide("commit") == "timeout"


def test_container_path_cannot_leave_volume(tmp_path):
    vol = tmp_path / "vol"
    vol.mkdir()
    (tmp_path / "luar.pem").write_text("x")
    (vol / "link.pem").symlink_to(tmp_path / "luar.pem")
    (vol / "ok.pem").write_text("x")
    s = txn.Service("nginx", container={"name": "w", "mounts": [{"src": str(vol), "dst": "/tls"}]})
    assert s.host_path("/tls/../../etc/cron.d/x") is None
    assert s.settle("/tls/link.pem") is None
    assert s.settle("/tls/ok.pem") == str((vol / "ok.pem").resolve())


CERT = b"-----BEGIN CERTIFICATE-----\nQUJD\n-----END CERTIFICATE-----\n"
KEY = CERT.replace(b"CERTIFICATE", b"PRIVATE KEY")


def test_material_must_be_pure_pem():
    txn.check_material("fullchain", CERT + CERT)
    txn.check_material("chain", b"")
    txn.check_material("bundle", CERT + KEY)
    for role, bad in (("chain", b"* * * * * root id\n"), ("fullchain", b"deploy ALL=(ALL) NOPASSWD: ALL\n" + CERT),
                      ("fullchain", b"# " + CERT), ("key", CERT), ("cert", CERT + KEY), ("cert", b"")):
        with pytest.raises(txn.TxnError):
            txn.check_material(role, bad)


def test_only_certificate_files_are_replaced():
    txn.check_current("/x", "fullchain", b"subject=/CN=a\n" + CERT)
    txn.check_current("/x", "keystore", b"\x30\x82")
    for role, bad in (("fullchain", b"root:x:0:0::/root:/bin/sh\n"), ("key", CERT), ("keystore", b"PK"), ("chain", b"x")):
        with pytest.raises(txn.TxnError):
            txn.check_current("/x", role, bad)


@pytest.mark.parametrize("v", ["https://a.test/", "https://a.test:443", "HTTPS://a.test:443/x", "a.test:443", "a.test"])
def test_server_name_written_as_url(v):
    assert txn.server_name(v) == "a.test"
