import pytest
from cryptography.hazmat.primitives import serialization as ser
from cryptography.hazmat.primitives.serialization import pkcs12

from app import certs
from app.redact import redact
from conftest import key_pem, make, pem, up


def test_reorders_chain_and_drops_root(pki):
    (leaf, k), (inter, _), (root, _) = pki["leaf"], pki["inter"], pki["root"]
    r = certs.parse([up("a.crt", pem(root) + pem(inter) + pem(leaf)), up("a.key", key_pem(k))])
    assert r["cert"].encode() == pem(leaf) and r["chain"].encode() == pem(inter)
    assert r["sans"] == ["app.lab.test"] and any("Urutan" in w for w in r["warnings"])


def test_good_order_has_no_warning(pki):
    r = certs.parse([up("a.crt", pem(pki["leaf"][0]) + pem(pki["inter"][0])), up("a.key", key_pem(pki["leaf"][1]))])
    assert r["warnings"] == []


@pytest.mark.parametrize("pw", [None, b"s3cret"])
def test_pfx_roundtrip(pki, pw):
    (leaf, k), (inter, _) = pki["leaf"], pki["inter"]
    enc = ser.BestAvailableEncryption(pw) if pw else ser.NoEncryption()
    data = pkcs12.serialize_key_and_certificates(b"x", k, leaf, [inter], enc)
    r = certs.parse([up("a.pfx", data)], pw.decode() if pw else None)
    assert r["fingerprint"] == certs.fingerprint(leaf)
    out = certs.to_pfx(r["cert"], r["chain"], r["key"], "abc")
    assert pkcs12.load_key_and_certificates(out, b"abc")[1] == leaf


def test_der_and_encrypted_key(pki):
    leaf, k = pki["leaf"]
    files = [up("a.cer", leaf.public_bytes(ser.Encoding.DER)), up("a.key", key_pem(k, b"pw123"))]
    assert certs.parse(files, "pw123")["common_name"] == "app.lab.test"
    for bad in (None, "salah"):
        with pytest.raises(certs.CertError, match="(?i)password"):
            certs.parse(files, bad)


def test_rejections(pki):
    leaf, k = pki["leaf"]
    other = make("x.test")
    old = make("old.test", days=-1, start=-30)
    p12 = pkcs12.serialize_key_and_certificates(b"x", k, leaf, None, ser.BestAvailableEncryption(b"a"))
    for files, pw, msg in (
        ([up("c", pem(leaf)), up("k", key_pem(other[1]))], None, "tidak cocok"),
        ([up("c", pem(old[0])), up("k", key_pem(old[1]))], None, "kedaluwarsa"),
        ([up("c", pem(leaf))], None, "key tidak ditemukan"),
        ([up("c", b"halo")], None, "tidak dikenali"),
        ([up("c.pfx", p12)], "b", "(?i)password"),
    ):
        with pytest.raises(certs.CertError, match=msg):
            certs.parse(files, pw)


def test_redact(pki):
    t = redact("a password=abc123 " + key_pem(pki["leaf"][1]).decode() + " Authorization: Bearer xyz.k pw Zebra99", ["Zebra99"])
    for s in ("abc123", "xyz.k", "Zebra99", "MII"):
        assert s not in t
