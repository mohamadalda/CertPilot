"""Validasi, pengurutan, dan konversi sertifikat."""
import base64
import datetime as dt
import re

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization as ser
from cryptography.hazmat.primitives.asymmetric import ec, rsa
from cryptography.hazmat.primitives.serialization import pkcs12
from cryptography.x509.oid import ExtensionOID, NameOID

PEM_RX = re.compile(rb"-----BEGIN ([A-Z0-9 ]+)-----.+?-----END \1-----", re.S)


class CertError(Exception):
    pass


def _spki(pub):
    return pub.public_bytes(ser.Encoding.DER, ser.PublicFormat.SubjectPublicKeyInfo)


def _pem(cert):
    return cert.public_bytes(ser.Encoding.PEM).decode()


def fingerprint(cert):
    return cert.fingerprint(hashes.SHA256()).hex()


def _load_key(data, password, der=False):
    loader = ser.load_der_private_key if der else ser.load_pem_private_key
    try:
        return loader(data, None)
    except TypeError:
        if not password:
            raise CertError("Private key dilindungi password, isi password-nya")
        try:
            return loader(data, password)
        except ValueError:
            raise CertError("Password private key salah")


def _read(name, data, password):
    """Kembalikan (daftar sertifikat, daftar key) dari satu file dengan format apa pun."""
    certs, keys = [], []
    blocks = list(PEM_RX.finditer(data))
    if blocks:
        for m in blocks:
            label, raw = m.group(1).decode(), m.group(0) + b"\n"
            if label in ("CERTIFICATE", "X509 CERTIFICATE", "TRUSTED CERTIFICATE"):
                certs.append(x509.load_pem_x509_certificate(raw))
            elif label.endswith("PRIVATE KEY"):
                keys.append(_load_key(raw, password))
        return certs, keys
    for pw in ([password] if password else [None, b""]):
        try:
            k, c, extra = pkcs12.load_key_and_certificates(data, pw)
            return [x for x in [c, *extra] if x], [k] if k else []
        except ValueError as e:
            if "password" in str(e).lower():
                p12_password_wrong = True
                continue
            p12_password_wrong = False
            break
    if p12_password_wrong:
        raise CertError(f"Password untuk {name} salah atau belum diisi")
    try:
        return [x509.load_der_x509_certificate(data)], []
    except ValueError:
        pass
    try:
        return [], [_load_key(data, password, der=True)]
    except (ValueError, TypeError):
        raise CertError(f"Format file {name} tidak dikenali")


def describe(cert):
    try:
        ext = cert.extensions.get_extension_for_oid(ExtensionOID.SUBJECT_ALTERNATIVE_NAME).value
        sans = [*ext.get_values_for_type(x509.DNSName), *map(str, ext.get_values_for_type(x509.IPAddress))]
    except x509.ExtensionNotFound:
        sans = []
    cn = cert.subject.get_attributes_for_oid(NameOID.COMMON_NAME)
    icn = cert.issuer.get_attributes_for_oid(NameOID.COMMON_NAME) or \
        cert.issuer.get_attributes_for_oid(NameOID.ORGANIZATION_NAME)
    pub = cert.public_key()
    if isinstance(pub, rsa.RSAPublicKey):
        kt = f"RSA {pub.key_size}"
    elif isinstance(pub, ec.EllipticCurvePublicKey):
        kt = f"ECDSA {pub.curve.name}"
    else:
        kt = type(pub).__name__.lstrip("_").replace("PublicKey", "")
    return {
        "common_name": cn[0].value if cn else (sans[0] if sans else cert.subject.rfc4514_string()),
        "issuer": icn[0].value if icn else cert.issuer.rfc4514_string(),
        "sans": sans,
        "serial": format(cert.serial_number, "x"),
        "key_type": kt,
        "fingerprint": fingerprint(cert),
        "not_before": cert.not_valid_before_utc.isoformat(),
        "not_after": cert.not_valid_after_utc.isoformat(),
    }


def describe_pem(pem):
    try:
        return describe(x509.load_pem_x509_certificate(pem.encode()))
    except (ValueError, AttributeError):
        return None


def _issued(child, parent):
    if child.issuer != parent.subject:
        return False
    try:
        child.verify_directly_issued_by(parent)
        return True
    except Exception:
        return False


def parse(files, password=None, now=None):
    now = now or dt.datetime.now(dt.timezone.utc)
    pw = password.encode() if password else None
    certs, keys = [], []
    for f in files:
        try:
            c, k = _read(f["name"], base64.b64decode(f["content"]), pw)
        except CertError:
            raise
        except Exception:
            raise CertError(f"File {f['name']} rusak atau formatnya tidak didukung")
        certs += c
        keys += k
    if not certs:
        raise CertError("Tidak ada sertifikat di dalam file yang diunggah")
    if not keys:
        raise CertError("Private key tidak ditemukan. Unggah juga file key atau PFX yang memuat key")
    uniq = list({fingerprint(c): c for c in certs}.values())
    leaf = key = None
    for k in keys:
        want = _spki(k.public_key())
        leaf = next((c for c in uniq if _spki(c.public_key()) == want), None)
        if leaf:
            key = k
            break
    if not leaf:
        raise CertError("Private key tidak cocok dengan sertifikat mana pun yang diunggah")
    if leaf.not_valid_after_utc <= now:
        raise CertError(f"Sertifikat sudah kedaluwarsa pada {leaf.not_valid_after_utc:%d-%m-%Y}")
    warnings, chain, cur = [], [], leaf
    pool = [c for c in uniq if c is not leaf]
    while cur.issuer != cur.subject:
        nxt = next((c for c in pool if _issued(cur, c)), None)
        if not nxt:
            break
        pool.remove(nxt)
        if nxt.issuer == nxt.subject:
            break  # root tidak perlu dikirim server
        chain.append(nxt)
        cur = nxt
    if uniq and [fingerprint(c) for c in uniq[:len(chain) + 1]] != [fingerprint(c) for c in [leaf, *chain]]:
        warnings.append("Urutan chain tidak sesuai dan sudah diperbaiki")
    if pool:
        warnings.append(f"{len(pool)} sertifikat tidak termasuk chain dan diabaikan")
    if leaf.issuer == leaf.subject:
        warnings.append("Sertifikat self-signed, browser tidak akan mempercayainya")
    elif not chain:
        warnings.append("Sertifikat intermediate tidak disertakan, sebagian klien bisa gagal memvalidasi")
    for c in chain:
        if c.not_valid_after_utc <= now:
            raise CertError("Sertifikat intermediate sudah kedaluwarsa")
    if leaf.not_valid_before_utc > now:
        warnings.append(f"Sertifikat baru berlaku mulai {leaf.not_valid_before_utc:%d-%m-%Y %H:%M} UTC")
    info = describe(leaf)
    if not info["sans"]:
        warnings.append("Sertifikat tidak punya SAN, browser modern akan menolaknya")
    if isinstance(key, rsa.RSAPrivateKey) and key.key_size < 2048:
        warnings.append(f"Key RSA {key.key_size} bit terlalu lemah")
    if leaf.signature_hash_algorithm and leaf.signature_hash_algorithm.name in ("md5", "sha1"):
        warnings.append("Tanda tangan sertifikat memakai algoritma lama")
    return {**info, "warnings": warnings, "cert": _pem(leaf), "chain": "".join(map(_pem, chain)),
            "key": key.private_bytes(ser.Encoding.PEM, ser.PrivateFormat.PKCS8, ser.NoEncryption()).decode()}


def material(cert, chain, key):
    """Semua bentuk PEM yang dibutuhkan target."""
    return {"cert.pem": cert, "chain.pem": chain, "fullchain.pem": cert + chain, "key.pem": key,
            "bundle.pem": cert + chain + key}


def to_pfx(cert, chain, key, password):
    k = ser.load_pem_private_key(key.encode(), None)
    # 3DES/SHA1 dipakai karena Windows Server 2016 ke bawah tidak bisa mengimpor PFX AES.
    # PFX ini hanya ada sebentar di direktori terbatas dan memakai password acak.
    enc = ser.PrivateFormat.PKCS12.encryption_builder().kdf_rounds(50000) \
        .key_cert_algorithm(pkcs12.PBES.PBESv1SHA1And3KeyTripleDESCBC).hmac_hash(hashes.SHA1()) \
        .build(password.encode())
    cas = x509.load_pem_x509_certificates(chain.encode()) if chain.strip() else None
    return pkcs12.serialize_key_and_certificates(b"ssl", k, x509.load_pem_x509_certificate(cert.encode()), cas, enc)
