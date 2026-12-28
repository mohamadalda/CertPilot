import hmac
import json
import logging
import os
from pathlib import Path

from fastapi import Depends, FastAPI, Header, HTTPException, Request
from fastapi.responses import JSONResponse, StreamingResponse

from . import certs
from .deploy import deploy, reconcile
from .remote import HELPER_VERSION, Remote, RemoteError, host_key

log = logging.getLogger("uvicorn.error")


def _token():
    f = os.environ.get("EXECUTOR_TOKEN_FILE")
    return Path(f).read_text().strip() if f else os.environ.get("EXECUTOR_TOKEN", "")


TOKEN = _token()


def auth(authorization: str = Header("")):
    if not TOKEN or not hmac.compare_digest(authorization.encode(), f"Bearer {TOKEN}".encode()):
        raise HTTPException(401, "token tidak sah")


app = FastAPI(docs_url=None, redoc_url=None, openapi_url=None)


@app.exception_handler(RemoteError)
@app.exception_handler(certs.CertError)
def known(_: Request, e: Exception):
    return JSONResponse({"error": str(e), "unreachable": getattr(e, "unreachable", False)}, 422)


@app.get("/health")
def health():
    return {"ok": True, "helper_version": HELPER_VERSION}


@app.post("/certificates/parse", dependencies=[Depends(auth)])
def parse(body: dict):
    return certs.parse(body["files"], body.get("password"))


@app.post("/servers/host-key", dependencies=[Depends(auth)])
def scan(body: dict):
    return host_key(body["host"], body["port"], body["os"])


@app.post("/servers/ping", dependencies=[Depends(auth)])
def ping(body: dict):
    """Uji login, lalu cek apakah helper terpasang dan versinya sesuai."""
    with Remote(body["server"]) as r:
        r.play("windows_ping" if r.windows else "linux_ping", timeout=60)
        try:
            v = r.helper("version", timeout=60)
        except RemoteError as e:
            if e.unreachable:
                raise
            return {"ok": True, "helper": None, "ready": False}
        return {"ok": True, "helper": v["version"], "custom": v["custom"], "ready": v["version"] == HELPER_VERSION}


@app.post("/servers/prepare", dependencies=[Depends(auth)])
def prepare(body: dict):
    with Remote(body["server"]) as r:
        v = r.prepare(body.get("templates") or [])
        return {"ok": True, "helper": v["version"], "custom": v["custom"], "ready": v["version"] == HELPER_VERSION}


@app.post("/servers/detect", dependencies=[Depends(auth)])
def detect(body: dict):
    with Remote(body["server"]) as r:
        d = r.helper("detect", timeout=180)
    for item in [x for s in d["services"] for x in s["sites"]] + d["unknown"]:
        for k in ("port", "public_port", "local_port"):  # target yang dibobol bisa mengirim apa saja
            v = item.get(k)
            if v is not None and (type(v) is not int or not 0 < v < 65536):
                raise RemoteError("Jawaban helper tidak sah: port bukan angka")
        item["cert"] = certs.describe_pem(item.pop("cert_pem", None) or "")
    return d


@app.post("/deploy", dependencies=[Depends(auth)])
def run(body: dict):
    def stream():
        try:
            for e in deploy(body["server"], body["plan"], body.get("certificate")):
                yield json.dumps(e) + "\n"
        except Exception as e:  # rincian tidak dikirim karena bisa memuat rahasia
            log.error("deploy gagal: %s", type(e).__name__)
            yield json.dumps({"type": "final", "state": "unknown", "error": f"Kesalahan eksekutor: {type(e).__name__}"}) + "\n"
    return StreamingResponse(stream(), media_type="application/x-ndjson")


@app.post("/deploy/status", dependencies=[Depends(auth)])
def status(body: dict):
    return reconcile(body["server"], body["id"])
