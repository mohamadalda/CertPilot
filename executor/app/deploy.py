"""Urutan deployment satu server: kirim, pantau, verifikasi dari luar, commit atau rollback."""
import secrets as pysecrets
import time

from . import certs
from .remote import Remote, RemoteError, tls_peer

TERMINAL = {"committed", "rolled_back", "rollback_failed", "failed", "dry_run_ok"}
POLL = 1.0


def _event(step, status, message=""):
    return {"type": "step", "at": time.time(), "step": step, "status": status, "message": message}


def _external(server, plan):
    """Handshake dari eksekutor ke setiap port publik, dengan SNI."""
    for t in plan["targets"]:
        for v in t["verify"]:
            port = v.get("public_port")
            if not port:
                yield _event("external_verify", "skipped", f"Port {v['port']} tidak dibuka keluar, cukup verifikasi lokal")
                continue
            want, last = v.get("expected") or plan["fingerprint"], ""
            for _ in range(5):
                try:
                    got = tls_peer(server["host"], port, v.get("sni"))["fingerprint"]
                    if got == want:
                        break
                    last = f"fingerprint aktif {got[:16]} berbeda"
                except RemoteError as e:
                    last = str(e)
                time.sleep(1)
            else:
                raise RemoteError(f"{server['host']}:{port} ({v.get('sni')}): {last}")
            yield _event("external_verify", "ok", f"{server['host']}:{port} SNI {v.get('sni')} cocok")


def follow(r, server, plan, grace):
    """Pantau transaksi sampai selesai. Putus koneksi ditoleransi selama `grace` detik."""
    seen, lost, decided = 0, None, False
    while True:
        try:
            st = r.helper("status", plan["id"], timeout=60)
            if lost:
                yield _event("connection", "ok", "Koneksi pulih")
                lost = None
        except RemoteError as e:
            # Transaksi sudah dimulai, jadi galat apa pun di sini dianggap gangguan sementara
            if not lost:
                lost = time.time()
                yield _event("connection", "failed", "Koneksi ke server putus. Helper di server akan menyelesaikan "
                                                     "atau mengembalikan perubahan sendiri")
            if time.time() - lost > grace:
                yield {"type": "final", "state": "unknown",
                       "error": "Server tidak bisa dihubungi. Tanpa konfirmasi, helper mengembalikan sertifikat lama otomatis"}
                return
            time.sleep(5)
            continue
        for e in st["events"][seen:]:
            yield {"type": "step", **e}
        seen = len(st["events"])
        if st["state"] in TERMINAL:
            yield {"type": "final", "state": st["state"], "error": st.get("error"),
                   "diagnostics": r.clean(st.get("diagnostics") or ""), "backup": st.get("backup"), "previous": st.get("previous")}
            return
        if st["state"] == "awaiting_commit" and not decided:
            verdict = "commit"
            if server.get("verify_mode") == "target":
                yield _event("external_verify", "skipped", "Server diatur untuk verifikasi lokal saja")
            else:
                try:
                    yield from _external(server, plan)
                except RemoteError as e:
                    yield _event("external_verify", "failed", str(e))
                    verdict = "rollback"
            try:
                r.helper(verdict, plan["id"], timeout=60)
                decided = True
            except RemoteError as e:
                if not e.unreachable:
                    decided = True  # helper sudah memutuskan sendiri; status berikutnya yang benar
            continue
        time.sleep(POLL)


def deploy(server, plan, cert):
    grace = int(plan.get("commit_timeout") or 120) + 180
    try:
        with Remote(server) as r:
            files = {}
            if not plan.get("restore_of"):
                files = certs.material(cert["cert"], cert["chain"], cert["key"])
                if r.windows:
                    pw = pysecrets.token_urlsafe(24)
                    r.secrets.append(pw)
                    files["cert.pfx"] = certs.to_pfx(cert["cert"], cert["chain"], cert["key"], pw)
                    files["pfx.pass"] = pw
            yield _event("connect", "running", "Mengirim rencana ke server")
            try:
                r.start(plan, files)
                yield _event("connect", "ok", "Transaksi dimulai di server")
            except RemoteError as e:
                if not e.unreachable:
                    raise
                # Koneksi bisa putus sesudah transaksi terlanjur dimulai: tanyakan statusnya
                yield _event("connect", "failed", str(e))
                try:
                    r.helper("status", plan["id"], timeout=60)
                except RemoteError as e2:
                    yield {"type": "final", "state": "unknown" if e2.unreachable else "failed", "error": str(e)}
                    return
            files.clear()
            yield from follow(r, server, plan, grace)
    except RemoteError as e:
        yield {"type": "final", "state": "unknown" if e.unreachable else "failed", "error": str(e)}


def reconcile(server, txn_id):
    with Remote(server) as r:
        st = r.helper("status", txn_id, timeout=90)
        st.pop("baseline", None)
        return st
