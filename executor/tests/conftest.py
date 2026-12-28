import base64
import datetime as dt

import pytest
from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization as ser
from cryptography.hazmat.primitives.asymmetric import ec, rsa
from cryptography.x509.oid import NameOID


def name(cn):
    return x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, cn)])


def make(cn, issuer=None, ca=False, days=90, start=-1, sans=None, kind="rsa"):
    key = rsa.generate_private_key(65537, 2048) if kind == "rsa" else ec.generate_private_key(ec.SECP256R1())
    now = dt.datetime.now(dt.timezone.utc)
    icert, ikey = issuer or (None, key)
    b = (x509.CertificateBuilder().subject_name(name(cn)).issuer_name(icert.subject if icert else name(cn))
         .public_key(key.public_key()).serial_number(x509.random_serial_number())
         .not_valid_before(now + dt.timedelta(days=start)).not_valid_after(now + dt.timedelta(days=days))
         .add_extension(x509.BasicConstraints(ca, None), True))
    if not ca:
        b = b.add_extension(x509.SubjectAlternativeName([x509.DNSName(s) for s in sans or [cn]]), False)
    return b.sign(ikey, hashes.SHA256()), key


def pem(c):
    return c.public_bytes(ser.Encoding.PEM)


def key_pem(k, pw=None):
    enc = ser.BestAvailableEncryption(pw) if pw else ser.NoEncryption()
    return k.private_bytes(ser.Encoding.PEM, ser.PrivateFormat.PKCS8, enc)


def up(fname, data):
    return {"name": fname, "content": base64.b64encode(data).decode()}


@pytest.fixture(scope="session")
def pki():
    root = make("Lab Root", ca=True, days=3650)
    inter = make("Lab Intermediate", root, ca=True, days=1800)
    leaf = make("app.lab.test", inter)
    return {"root": root, "inter": inter, "leaf": leaf}
