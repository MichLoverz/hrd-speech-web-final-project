"""
ASR Lab: a small web page for the Deep Learning presentation.

    services\.venv\Scripts\python.exe -m uvicorn server:app --app-dir asr-lab --port 8770

Shows the Whisper models evaluated in this project side by side: stored
evaluation results on the held-out test set (U1-U2), live re-runs on the
server, uploads, the log-Mel input Whisper sees, metrics and training curves.
It is separate from HireNote: it reads services/ (same Whisper engine wrapper
as the evaluation scripts) but changes nothing there.

Data comes from asr-lab/build_data.py (data/lab.json, data/audio/).
"""

from __future__ import annotations

import base64
import os
import sys
import threading
import time
import uuid
from collections import OrderedDict
from io import BytesIO
from pathlib import Path

HERE = Path(__file__).resolve().parent
ROOT = HERE.parent
sys.path.insert(0, str(ROOT / "services"))
sys.path.insert(0, str(ROOT / "tools"))
sys.path.insert(0, str(HERE))

import json                                                    # noqa: E402

import numpy as np                                             # noqa: E402
from fastapi import FastAPI, File, Form, HTTPException, UploadFile   # noqa: E402
from fastapi.responses import FileResponse, JSONResponse       # noqa: E402
from faster_whisper.audio import decode_audio                  # noqa: E402
from faster_whisper.feature_extractor import FeatureExtractor  # noqa: E402
from pydantic import BaseModel                                 # noqa: E402

from app.asr.engine import WhisperEngine                       # noqa: E402  (services/app)
from app.config import AsrConfig                               # noqa: E402
from build_data import align                                   # noqa: E402
from fleurs_eval import load_audio                             # noqa: E402
from wer_eval import score                                     # noqa: E402

DATA = HERE / "data"
LAB = json.loads((DATA / "lab.json").read_text(encoding="utf-8"))
SAMPLES = {s["id"]: s for s in LAB["samples"]}
MODELS = {m["key"]: m for m in LAB["models"]}
THREADS = int(os.environ.get("ASRLAB_THREADS") or os.cpu_count() or 4)
MAX_UPLOAD_S = 30.0
MAX_UPLOAD_BYTES = 15 * 1024 * 1024
SR = 16_000

app = FastAPI(title="ASR Lab", docs_url=None, redoc_url=None)

_engines: dict[str, WhisperEngine] = {}
_load_seconds: dict[str, float] = {}
_lock = threading.Lock()          # one inference at a time: the server has 4 vCPU and HireNote runs beside it
_uploads: "OrderedDict[str, dict]" = OrderedDict()
_fe = FeatureExtractor(feature_size=80)


def available(key: str) -> bool:
    """Fine-tuned folders must be copied to the server by hand; Whisper sizes download themselves."""
    path = MODELS[key]["path"]
    return "/" not in path or (ROOT / path / "model.bin").exists()


def engine(key: str) -> WhisperEngine:
    if key not in _engines:
        path = MODELS[key]["path"]
        if "/" in path:
            path = str(ROOT / path)
        cfg = AsrConfig(model_size=path, partial_model_size=None, compute_type="int8",
                        cpu_threads=THREADS, language="id")
        _engines[key] = WhisperEngine(cfg)
        _load_seconds[key] = _engines[key].load_seconds
    return _engines[key]


def spectrogram(audio: np.ndarray) -> dict:
    """The log-Mel input exactly as Whisper builds it: audio padded with zeros to 30 s -> 80 x 3000."""
    n = 30 * SR
    padded = np.zeros(n, dtype=np.float32)
    padded[: min(len(audio), n)] = audio[:n]
    mel = _fe(padded, padding=0)[:, :3000]                   # 80 mel bins x 3000 frames (10 ms each)
    mel = mel.reshape(80, 1500, 2).max(axis=2)               # halve the time axis for transfer
    lo, hi = float(mel.min()), float(mel.max())
    img = np.round((mel - lo) / max(hi - lo, 1e-6) * 255).astype(np.uint8)
    return {"mels": 80, "frames": 1500, "seconds": 30, "audio_seconds": round(min(len(audio), n) / SR, 2),
            "lo": round(lo, 3), "hi": round(hi, 3),
            "data": base64.b64encode(img[::-1].tobytes()).decode()}   # row 0 = highest mel bin


def get_audio(source: str, ident: str) -> np.ndarray:
    if source == "sample":
        s = SAMPLES.get(ident)
        if not s:
            raise HTTPException(404, "contoh tidak ditemukan")
        return load_audio(DATA / "audio" / s["audio"])
    up = _uploads.get(ident)
    if not up:
        raise HTTPException(404, "audio upload sudah kedaluwarsa, upload ulang")
    return up["audio"]


@app.get("/")
def index():
    return FileResponse(HERE / "static" / "index.html", headers={"Cache-Control": "no-cache"})


@app.get("/logo-icon.png")
def logo_icon():
    """HireNote logo icon, copied to data/ with the audio (kept out of the public repo)."""
    f = DATA / "logo-icon.png"
    if not f.exists():
        raise HTTPException(404, "logo tidak ada")
    return FileResponse(f, media_type="image/png", headers={"Cache-Control": "max-age=86400"})


@app.get("/api/lab")
def lab():
    return JSONResponse(LAB, headers={"Cache-Control": "no-cache"})


@app.get("/api/status")
def status():
    return {"threads": THREADS, "loaded": sorted(_engines), "load_seconds": _load_seconds, "busy": _lock.locked(),
            "available": [k for k in MODELS if available(k)]}


@app.get("/api/audio/{sample_id}")
def audio_file(sample_id: str):
    s = SAMPLES.get(sample_id)
    if not s:
        raise HTTPException(404, "contoh tidak ditemukan")
    return FileResponse(DATA / "audio" / s["audio"], media_type="audio/wav")


@app.get("/api/spec/{sample_id}")
def sample_spec(sample_id: str):
    return spectrogram(get_audio("sample", sample_id))


@app.post("/api/upload")
async def upload(file: UploadFile = File(...)):
    raw = await file.read(MAX_UPLOAD_BYTES + 1)
    if len(raw) > MAX_UPLOAD_BYTES:
        raise HTTPException(413, "file terlalu besar (maks 15 MB)")
    try:
        audio = decode_audio(BytesIO(raw), sampling_rate=SR)
    except Exception:
        raise HTTPException(400, "file tidak bisa dibaca sebagai audio")
    dur = len(audio) / SR
    if dur < 0.3:
        raise HTTPException(400, "audio terlalu pendek")
    if dur > MAX_UPLOAD_S:
        raise HTTPException(400, f"audio {dur:.0f} detik; maksimal 30 detik (satu jendela Whisper)")
    token = uuid.uuid4().hex
    _uploads[token] = {"audio": audio.astype(np.float32), "at": time.time()}
    while len(_uploads) > 30:
        _uploads.popitem(last=False)
    return {"token": token, "durasi": round(dur, 2), "spec": spectrogram(audio)}


class RunRequest(BaseModel):
    source: str              # "sample" | "upload"
    id: str
    model: str
    ref: str | None = None   # reference text for uploads (optional)


@app.post("/api/run")
def run(req: RunRequest):
    if req.model not in MODELS:
        raise HTTPException(404, "model tidak dikenal")
    if not available(req.model):
        raise HTTPException(409, "model ini tidak dipasang di server; yang tampil hasil eval tersimpan")
    if req.source not in ("sample", "upload"):
        raise HTTPException(400, "source harus sample atau upload")
    audio = get_audio(req.source, req.id)
    ref = SAMPLES[req.id]["ref"] if req.source == "sample" else (req.ref or "").strip()
    with _lock:
        loaded_now = req.model not in _engines
        eng = engine(req.model)
        t = eng.transcribe(audio, final=True)
    out = {"model": req.model, "hyp": t.text, "inference_ms": t.inference_ms, "rtf": t.real_time_factor,
           "load_s": _load_seconds[req.model] if loaded_now else None, "threads": THREADS}
    if ref:
        out["wer"] = round(score(ref, t.text, numbers=True).wer, 4)
        out["align"] = align(ref, t.text)
    return out


def _warm():
    for k in ("ft8", "small"):
        with _lock:
            engine(k)


if os.environ.get("ASRLAB_WARM", "1") == "1":
    threading.Thread(target=_warm, daemon=True).start()
