"""
Servidor local de transcripcion de reuniones (Faster-Whisper / Hugging Face).
Corre en http://127.0.0.1:8765 para transcribir audio de Meet/Teams usando GPU o CPU.
"""

import os
import tempfile
import time
from typing import Optional

from fastapi import FastAPI, File, Form, UploadFile, Response
from fastapi.middleware.cors import CORSMiddleware
from faster_whisper import WhisperModel
import uvicorn

app = FastAPI(title="Transcriptor Local Sumapaz")

app.add_middleware(
    CORSMiddleware,
    allow_origins=["*"],
    allow_credentials=False,
    allow_methods=["*"],
    allow_headers=["*"],
)


@app.middleware("http")
async def add_private_network_header(request, call_next):
    if request.method == "OPTIONS":
        resp = Response(status_code=204)
    else:
        resp = await call_next(request)
    resp.headers["Access-Control-Allow-Origin"] = "*"
    resp.headers["Access-Control-Allow-Methods"] = "GET, POST, OPTIONS"
    resp.headers["Access-Control-Allow-Headers"] = "*"
    resp.headers["Access-Control-Allow-Private-Network"] = "true"
    return resp


DEFAULT_MODEL = os.environ.get("WHISPER_MODEL", "large-v3-turbo")
_model_cache = {}
_device_info = {"device": "unknown", "compute_type": "unknown"}


def get_model(model_size: str = DEFAULT_MODEL):
    if model_size in _model_cache:
        return _model_cache[model_size]

    # Intentar primero con GPU (CUDA), si faltan librerias CUDA en Windows cae a CPU sin fallar
    attempts = [
        ("cuda", "float16"),
        ("cuda", "int8_float16"),
        ("cpu", "int8"),
    ]
    last_err = None
    for device, compute_type in attempts:
        try:
            print(f"[Transcriptor] Cargando modelo '{model_size}' en {device} ({compute_type})...")
            model = WhisperModel(model_size, device=device, compute_type=compute_type)
            _model_cache[model_size] = model
            _device_info["device"] = device
            _device_info["compute_type"] = compute_type
            print(f"[Transcriptor] Modelo listo en {device} ({compute_type}).")
            return model
        except Exception as exc:
            last_err = exc
            print(f"[Transcriptor] No se pudo iniciar en {device} ({compute_type}): {exc}")

    raise RuntimeError(f"No se pudo cargar WhisperModel: {last_err}")


@app.get("/health")
def health():
    return {
        "success": True,
        "status": "ready",
        "default_model": DEFAULT_MODEL,
        "device": _device_info["device"],
        "compute_type": _device_info["compute_type"],
    }


@app.post("/transcribe")
async def transcribe(
    audio: UploadFile = File(...),
    language: Optional[str] = Form("es"),
    model_size: Optional[str] = Form(None),
):
    chosen_model = (model_size or DEFAULT_MODEL).strip()
    suffix = os.path.splitext(audio.filename or "reunion.webm")[1] or ".webm"

    tmp_path = None
    t0 = time.time()
    try:
        content = await audio.read()
        if not content:
            return {"success": False, "error": "El archivo de audio esta vacio."}

        with tempfile.NamedTemporaryFile(delete=False, suffix=suffix) as tmp:
            tmp.write(content)
            tmp_path = tmp.name

        model = get_model(chosen_model)
        segments, info = model.transcribe(
            tmp_path,
            language=language or "es",
            beam_size=5,
            vad_filter=True,
            vad_parameters={"min_silence_duration_ms": 600},
        )

        lines = []
        seg_count = 0
        for seg in segments:
            text = (seg.text or "").strip()
            if not text:
                continue
            seg_count += 1
            mm = int(seg.start // 60)
            ss = int(seg.start % 60)
            lines.append(f"[{mm:02d}:{ss:02d}] {text}")

        full_text = "\n".join(lines)
        elapsed = round(time.time() - t0, 2)

        return {
            "success": True,
            "text": full_text,
            "segments_count": seg_count,
            "audio_duration_seconds": round(getattr(info, "duration", 0) or 0, 1),
            "processing_seconds": elapsed,
            "model": chosen_model,
            "device_used": _device_info["device"],
        }
    except Exception as exc:
        return {"success": False, "error": str(exc)}
    finally:
        if tmp_path and os.path.exists(tmp_path):
            try:
                os.remove(tmp_path)
            except OSError:
                pass


if __name__ == "__main__":
    print("Iniciando Transcriptor Local Sumapaz en http://127.0.0.1:8765 ...")
    uvicorn.run(app, host="127.0.0.1", port=8765)
