"""
Bot autonomo de reuniones virtuales para Sumapaz (silencioso y en segundo plano).
- Consulta reuniones programadas en api/reuniones_programadas_api.php
- Entra sin mostrar ventanas (headless) ni reproducir audio en los parlantes
- Captura audio WebRTC remoto en bloques de 5 minutos + pantallazos
- Transcribe en GPU (RTX) con faster-whisper large-v3-turbo
- Genera resumen parcial + alertas cada 5 min para el Panel de Auditor
- Al finalizar, estructura el acta GDI-GPD-F029
"""

import argparse
import asyncio
import base64
import json
import os
import shutil
import sys
import tempfile
import time
from pathlib import Path
from typing import Optional

import requests
from playwright.async_api import async_playwright

ROOT_DIR = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT_DIR))

from tools.transcriber_local import get_model  # noqa: E402


def load_env_file(env_path: Path) -> None:
    if not env_path.exists():
        return
    for raw in env_path.read_text(encoding="utf-8", errors="ignore").splitlines():
        line = raw.strip()
        if not line or line.startswith("#") or "=" not in line:
            continue
        k, v = line.split("=", 1)
        k = k.strip()
        v = v.strip().strip('"').strip("'")
        if k and k not in os.environ:
            os.environ[k] = v


load_env_file(ROOT_DIR / ".env")

API_URL = os.environ.get(
    "SUMAPAZ_BOT_API_URL",
    "https://productorescampesinos.com/api/reuniones_programadas_api.php",
)
ESTRUCTURAR_URL = os.environ.get(
    "SUMAPAZ_ESTRUCTURAR_URL",
    "https://productorescampesinos.com/api/estructurar_acta.php",
)
BOT_TOKEN = os.environ.get("BOT_API_KEY", "")
PROFILE_DIR = ROOT_DIR / "tools" / "bot_profile"
CHUNK_SECONDS = int(os.environ.get("BOT_CHUNK_SECONDS", "300"))
POLL_SECONDS = int(os.environ.get("BOT_POLL_SECONDS", "20"))

HEADERS = {"X-Bot-Token": BOT_TOKEN} if BOT_TOKEN else {}

WEBRTC_TAP_SCRIPT = r"""
(() => {
  if (window.__sumapazAudioTapInstalled) return;
  window.__sumapazAudioTapInstalled = true;

  const ctx = new (window.AudioContext || window.webkitAudioContext)();
  const dest = ctx.createMediaStreamDestination();
  const zeroGain = ctx.createGain();
  zeroGain.gain.value = 0.0;
  zeroGain.connect(ctx.destination);
  const attachedTracks = new Set();
  const pcs = [];
  let recorder = null;
  let chunks = [];

  // Mantener vivo el stream de MediaRecorder incluso antes de que llegue el primer track remoto
  try {
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();
    gain.gain.value = 0.0;
    osc.connect(gain);
    gain.connect(dest);
    osc.start();
  } catch (e) {}

  function attachTrack(track) {
    if (!track || track.kind !== 'audio' || attachedTracks.has(track.id)) return;
    attachedTracks.add(track.id);
    try {
      const ms = new MediaStream([track]);
      const src = ctx.createMediaStreamSource(ms);
      src.connect(dest);
      src.connect(zeroGain);
    } catch (e) {}
  }

  function attachStream(stream) {
    if (!stream || typeof stream.getAudioTracks !== 'function') return;
    stream.getAudioTracks().forEach(attachTrack);
  }

  function scanAll() {
    if (ctx.state === 'suspended') {
      ctx.resume().catch(() => {});
    }
    pcs.forEach(pc => {
      try {
        pc.getReceivers().forEach(r => {
          if (r.track) attachTrack(r.track);
        });
      } catch (e) {}
    });
    document.querySelectorAll('audio, video').forEach(el => {
      if (el.srcObject) attachStream(el.srcObject);
      try {
        el.volume = 0;
      } catch (e) {}
    });
  }

  const origPlay = HTMLMediaElement.prototype.play;
  HTMLMediaElement.prototype.play = function(...args) {
    try {
      if (this.srcObject) attachStream(this.srcObject);
      this.volume = 0;
    } catch (e) {}
    return origPlay.apply(this, args);
  };

  setInterval(scanAll, 2000);

  const OrigPC = window.RTCPeerConnection;
  if (OrigPC) {
    window.RTCPeerConnection = function(...args) {
      const pc = new OrigPC(...args);
      pcs.push(pc);
      pc.addEventListener('track', ev => {
        if (ev.track && ev.track.kind === 'audio') {
          attachTrack(ev.track);
          if (ev.streams && ev.streams.length) {
            ev.streams.forEach(attachStream);
          }
        }
      });
      return pc;
    };
    window.RTCPeerConnection.prototype = OrigPC.prototype;
  }

  function startRecorder() {
    scanAll();
    chunks = [];
    const mime = MediaRecorder.isTypeSupported('audio/webm;codecs=opus')
      ? 'audio/webm;codecs=opus'
      : 'audio/webm';
    recorder = new MediaRecorder(dest.stream, { mimeType: mime });
    recorder.ondataavailable = ev => {
      if (ev.data && ev.data.size > 0) chunks.push(ev.data);
    };
    recorder.start(1000);
  }

  window.__sumapazStartTap = () => {
    scanAll();
    if (!recorder || recorder.state === 'inactive') startRecorder();
  };

  window.__sumapazTapStats = () => ({
    tracks: attachedTracks.size,
    pcs: pcs.length,
    ctxState: ctx.state,
    chunks: chunks.length,
    recState: recorder ? recorder.state : 'none'
  });

  window.__sumapazFlushChunk = () => new Promise(resolve => {
    scanAll();
    if (!recorder || recorder.state === 'inactive') {
      resolve(null);
      return;
    }
    recorder.onstop = async () => {
      const blob = new Blob(chunks, { type: 'audio/webm' });
      startRecorder();
      if (!blob.size) {
        resolve(null);
        return;
      }
      const reader = new FileReader();
      reader.onloadend = () => {
        const b64 = String(reader.result || '').split(',')[1] || '';
        resolve(b64);
      };
      reader.readAsDataURL(blob);
    };
    recorder.stop();
  });
})();
"""


def transcribe_bytes_gpu(audio_bytes: bytes) -> str:
    if not audio_bytes or len(audio_bytes) < 512:
        return ""
    with tempfile.NamedTemporaryFile(delete=False, suffix=".webm") as tmp:
        tmp.write(audio_bytes)
        tmp_path = tmp.name
    try:
        model = get_model("large-v3-turbo")
        segments, _info = model.transcribe(
            tmp_path,
            language="es",
            beam_size=5,
            vad_filter=True,
            vad_parameters={"min_silence_duration_ms": 600},
        )
        lines = []
        for seg in segments:
            txt = (seg.text or "").strip()
            if txt:
                mm = int(seg.start // 60)
                ss = int(seg.start % 60)
                lines.append(f"[{mm:02d}:{ss:02d}] {txt}")
        return "\n".join(lines)
    finally:
        if os.path.exists(tmp_path):
            try:
                os.remove(tmp_path)
            except OSError:
                pass


def analyze_chunk_ai(transcript_chunk: str, tramo_num: int) -> dict:
    if not transcript_chunk.strip():
        return {
            "tema_actual": "Silencio o sin intervención audible",
            "resumen_parcial": "No se detectó voz en este tramo de 5 minutos.",
            "alertas": "Silencio prolongado en el tramo",
        }

    prompt = (
        "Analiza este tramo de 5 minutos de una reunión de la Alcaldía Local de Sumapaz. "
        "Devuelve SOLO un JSON válido con 3 claves: "
        "\"tema_actual\" (máximo 10 palabras sobre qué están tratando ahora), "
        "\"resumen_parcial\" (2 oraciones claras de lo ocurrido en el tramo) y "
        "\"alertas\" (string vacío \"\" si todo está normal, o breve alerta si mencionan bloqueos, retrasos, quejas, vencimientos o falta de quórum).\n\n"
        f"Tramo {tramo_num}:\n{transcript_chunk[:6000]}"
    )

    openai_key = os.environ.get("OPENAI_API_KEY", "").strip()
    groq_key = os.environ.get("GROQ_API_KEY", "").strip()

    for url, key, model in [
        ("https://api.openai.com/v1/chat/completions", openai_key, "gpt-4o-mini"),
        ("https://api.groq.com/openai/v1/chat/completions", groq_key, "llama-3.3-70b-versatile"),
    ]:
        if not key:
            continue
        try:
            r = requests.post(
                url,
                headers={"Authorization": f"Bearer {key}", "Content-Type": "application/json"},
                json={
                    "model": model,
                    "temperature": 0.2,
                    "messages": [{"role": "user", "content": prompt}],
                },
                timeout=30,
            )
            data = r.json()
            raw = data["choices"][0]["message"]["content"].strip()
            raw = raw.removeprefix("```json").removeprefix("```").removesuffix("```").strip()
            parsed = json.loads(raw)
            return {
                "tema_actual": str(parsed.get("tema_actual", "En desarrollo"))[:240],
                "resumen_parcial": str(parsed.get("resumen_parcial", "")),
                "alertas": str(parsed.get("alertas", "")),
            }
        except Exception:
            continue

    first_line = transcript_chunk.splitlines()[0] if transcript_chunk else ""
    return {
        "tema_actual": f"Tramo {tramo_num} transcrito",
        "resumen_parcial": first_line[:280],
        "alertas": "",
    }


def get_remote_state(reunion_id: int) -> str:
    try:
        r = requests.get(f"{API_URL}?action=detalle_auditor&id={reunion_id}", headers=HEADERS, timeout=10)
        j = r.json()
        if j.get("success") and j.get("reunion"):
            return str(j["reunion"].get("estado") or "")
    except Exception:
        pass
    return ""


def is_canceled(reunion_id: int) -> bool:
    return get_remote_state(reunion_id) == "cancelada"


def update_status(reunion_id: int, estado: str, **extra) -> None:
    payload = {"id": reunion_id, "estado": estado, **extra}
    try:
        requests.post(f"{API_URL}?action=actualizar_estado", json=payload, headers=HEADERS, timeout=15)
    except Exception as exc:
        print(f"[Bot #{reunion_id}] Error actualizando estado: {exc}")


async def upload_status_snapshot(page, rid: int, tema: str, resumen: str, alerta: str = "") -> None:
    try:
        shot_bytes = await page.screenshot(type="png")
        files = {"screenshot": ("shot_000.png", shot_bytes, "image/png")} if shot_bytes else {}
        data_form = {
            "reunion_id": str(rid),
            "tramo_num": "0",
            "tema_actual": tema,
            "resumen_parcial": resumen,
            "alertas": alerta,
            "transcripcion_tramo": "",
            "duracion_seg": "0",
        }
        requests.post(f"{API_URL}?action=reporte_tramo", data=data_form, files=files, headers=HEADERS, timeout=30)
    except Exception:
        pass


async def join_meeting(page, rid: int, url: str, plataforma: str) -> bool:
    await page.goto(url, wait_until="domcontentloaded", timeout=60000)
    await page.wait_for_timeout(4000)

    if plataforma == "meet":
        # Si Google pide iniciar sesion obligatoriamente
        if "accounts.google.com" in page.url:
            await upload_status_snapshot(
                page, rid,
                "Requiere inicio de sesion en Google",
                "La reunion exige cuenta Google iniciada. Ejecute: python tools/bot_reuniones.py --login",
                "Bot bloqueado por pantalla de login Google",
            )
            return False

        # Cerrar modal inicial de Meet: "Continue without microphone and camera" o notificaciones
        for dismiss_text in [
            "Continue without microphone and camera",
            "Continuar sin micrófono ni cámara",
            "Continuar sin micrófono y cámara",
            "Ahora no",
            "Not now",
            "Dismiss",
            "Cerrar",
        ]:
            d_btn = page.locator(f'button:has-text("{dismiss_text}"), [role="button"]:has-text("{dismiss_text}"), span:has-text("{dismiss_text}")').first
            if await d_btn.count():
                try:
                    await d_btn.click(timeout=3000)
                    await page.wait_for_timeout(1000)
                except Exception:
                    pass

        # Silenciar microfono y camara antes de unirse
        for label in ["Desactivar micrófono", "Turn off microphone", "Desactivar cámara", "Turn off camera"]:
            btn = page.locator(f'[aria-label*="{label}"]').first
            if await btn.count():
                try:
                    await btn.click(timeout=2000)
                except Exception:
                    pass

        # Si pide nombre de invitado, escribirlo
        name_input = page.locator('input[placeholder*="nombre" i], input[placeholder*="name" i], input[aria-label*="nombre" i], input[aria-label*="name" i]').first
        if await name_input.count():
            try:
                await name_input.fill("Asistente Actas Sumapaz")
                await page.wait_for_timeout(500)
            except Exception:
                pass

        for join_text in [
            "Unirme ahora",
            "Unirse ahora",
            "Join now",
            "Pedir unirse",
            "Solicitar unirse",
            "Ask to join",
        ]:
            btn = page.locator(f'button:has-text("{join_text}"), [role="button"]:has-text("{join_text}")').first
            if await btn.count():
                await btn.click(timeout=5000)
                break

        # Detectar rechazo inmediato de Meet ("You can't join this video call")
        blocked = await page.locator("text=/You can't join this video call|No puedes unirte a esta videollamada/i").count()
        if blocked:
            await upload_status_snapshot(
                page, rid,
                "Meet rechazo el acceso (requiere cuenta Google)",
                "Google Meet bloqueo el ingreso anonimo. Ejecute 'python tools/bot_reuniones.py --login' para iniciar sesion con una cuenta Google.",
                "Acceso rechazado por Meet (sin cuenta iniciada o restringida)",
            )
            return False

        await upload_status_snapshot(
            page, rid,
            "Esperando admision en sala de espera",
            "El bot abrio el enlace y solicito unirse a la llamada.",
        )

        # Esperar hasta 10 min a ser admitido (boton de salir visible)
        for step in range(120):
            if step % 2 == 0 and await asyncio.to_thread(is_canceled, rid):
                return False
            leave_btn = page.locator('[aria-label*="Salir de la llamada"], [aria-label*="Leave call"]').first
            if await leave_btn.count():
                await upload_status_snapshot(
                    page, rid,
                    "Bot dentro de la llamada",
                    "El bot fue admitido y esta grabando audio en bloques de 5 minutos.",
                )
                return True
            await page.wait_for_timeout(5000)
        return False

    # Teams / Zoom generico: intentar unirse desde web
    for join_text in ["Join now", "Unirse ahora", "Continuar en este explorador", "Continue on this browser"]:
        btn = page.get_by_role("button", name=join_text).first
        if await btn.count():
            try:
                await btn.click(timeout=4000)
            except Exception:
                pass
    await page.wait_for_timeout(6000)
    await upload_status_snapshot(
        page, rid,
        "Bot dentro de la llamada",
        "El bot ingreso a la reunion y esta grabando audio.",
    )
    return True


async def run_meeting_bot(reunion: dict) -> None:
    rid = int(reunion["id"])
    url = reunion["link_reunion"]
    plataforma = reunion.get("plataforma", "meet")
    max_min = int(reunion.get("duracion_max_min", 120))
    print(f"[Bot #{rid}] Iniciando en segundo plano: {url}")
    update_status(rid, "en_curso")

    PROFILE_DIR.mkdir(parents=True, exist_ok=True)
    full_transcript_parts = []
    tramo_num = 0
    start_ts = time.time()

    try:
        run_profile = PROFILE_DIR / f"reunion_{rid}"
        base_profile = PROFILE_DIR / "base_login"
        if base_profile.exists() and not run_profile.exists():
            shutil.copytree(
                base_profile,
                run_profile,
                ignore=shutil.ignore_patterns("Singleton*", "lockfile", "*.lock"),
                dirs_exist_ok=True,
            )

        async with async_playwright() as p:
            launch_opts = dict(
                user_data_dir=str(run_profile),
                headless=True,
                ignore_default_args=["--enable-automation"],
                args=[
                    "--headless=new",
                    "--autoplay-policy=no-user-gesture-required",
                    "--use-fake-ui-for-media-stream",
                    "--use-fake-device-for-media-stream",
                    "--disable-blink-features=AutomationControlled",
                    "--no-sandbox",
                ],
                viewport={"width": 1280, "height": 720},
            )
            try:
                context = await p.chromium.launch_persistent_context(channel="chrome", **launch_opts)
            except Exception:
                context = await p.chromium.launch_persistent_context(**launch_opts)
            page = context.pages[0] if context.pages else await context.new_page()
            await page.add_init_script(WEBRTC_TAP_SCRIPT)

            admitted = await join_meeting(page, rid, url, plataforma)
            if not admitted:
                if not await asyncio.to_thread(is_canceled, rid):
                    update_status(rid, "no_admitido", log_error="No fue admitido en la sala de espera tras 10 minutos.")
                await context.close()
                return

            await page.evaluate("window.__sumapazStartTap && window.__sumapazStartTap()")

            canceled_mid_call = False
            stop_and_deliver = False
            while (time.time() - start_ts) < max_min * 60:
                elapsed_chunk = 0
                while elapsed_chunk < CHUNK_SECONDS:
                    step_wait = min(15, CHUNK_SECONDS - elapsed_chunk)
                    await page.wait_for_timeout(step_wait * 1000)
                    elapsed_chunk += step_wait
                    remote_st = await asyncio.to_thread(get_remote_state, rid)
                    if remote_st == "cancelada":
                        canceled_mid_call = True
                        break
                    if remote_st == "finalizando":
                        stop_and_deliver = True
                        break
                if canceled_mid_call:
                    print(f"[Bot #{rid}] Cancelada por el usuario; cerrando navegador.")
                    break
                tramo_num += 1

                tap_stats = await page.evaluate("window.__sumapazTapStats ? window.__sumapazTapStats() : {}")
                b64_audio = await page.evaluate("window.__sumapazFlushChunk ? window.__sumapazFlushChunk() : null")
                audio_bytes = base64.b64decode(b64_audio) if b64_audio else b""
                print(f"[Bot #{rid}] Tramo {tramo_num}: tap={tap_stats}, audio_bytes={len(audio_bytes)}")
                shot_bytes = await page.screenshot(type="png")

                tramo_text = await asyncio.to_thread(transcribe_bytes_gpu, audio_bytes)
                if tramo_text:
                    full_transcript_parts.append(tramo_text)

                analysis = await asyncio.to_thread(analyze_chunk_ai, tramo_text, tramo_num)

                files = {}
                if audio_bytes:
                    files["audio"] = (f"tramo_{tramo_num:03d}.webm", audio_bytes, "audio/webm")
                if shot_bytes:
                    files["screenshot"] = (f"shot_{tramo_num:03d}.png", shot_bytes, "image/png")

                data_form = {
                    "reunion_id": str(rid),
                    "tramo_num": str(tramo_num),
                    "tema_actual": analysis["tema_actual"],
                    "resumen_parcial": analysis["resumen_parcial"],
                    "alertas": analysis["alertas"],
                    "transcripcion_tramo": tramo_text,
                    "duracion_seg": str(elapsed_chunk or CHUNK_SECONDS),
                }
                requests.post(f"{API_URL}?action=reporte_tramo", data=data_form, files=files, headers=HEADERS, timeout=60)

                if stop_and_deliver:
                    print(f"[Bot #{rid}] Finalizacion manual solicitada; generando acta ahora.")
                    break

                # Verificar si la llamada termino
                ended = await page.locator("text=/Saliste de la reunión|You left the meeting|La llamada finalizó/i").count()
                if ended:
                    break

            await context.close()

        if canceled_mid_call:
            return

        update_status(rid, "procesando")
        full_transcript = "\n\n".join(full_transcript_parts).strip()
        acta_borrador = None
        if full_transcript:
            try:
                r = requests.post(ESTRUCTURAR_URL, json={"transcript": full_transcript}, timeout=60)
                j = r.json()
                if j.get("success") and j.get("data"):
                    acta_borrador = j["data"]
            except Exception:
                pass

        requests.post(
            f"{API_URL}?action=finalizar_acta",
            json={
                "reunion_id": rid,
                "transcripcion_completa": full_transcript,
                "acta_borrador": acta_borrador,
            },
            headers=HEADERS,
            timeout=30,
        )
        print(f"[Bot #{rid}] Finalizado y acta estructurada.")
    except Exception as exc:
        update_status(rid, "error", log_error=str(exc))
        print(f"[Bot #{rid}] Error: {exc}")


async def main_loop() -> None:
    print(f"[Bot Sumapaz] Escuchando cola en {API_URL} cada {POLL_SECONDS}s (modo silencioso/headless)...")
    active_ids = set()
    while True:
        try:
            r = requests.get(f"{API_URL}?action=pendientes", headers=HEADERS, timeout=15)
            data = r.json()
            for reunion in data.get("data", []):
                rid = int(reunion["id"])
                if rid not in active_ids:
                    active_ids.add(rid)
                    asyncio.create_task(run_meeting_bot(reunion))
        except Exception as exc:
            print(f"[Bot Sumapaz] Error consultando pendientes: {exc}")
        await asyncio.sleep(POLL_SECONDS)


async def login_setup() -> None:
    PROFILE_DIR.mkdir(parents=True, exist_ok=True)
    async with async_playwright() as p:
        login_opts = dict(
            user_data_dir=str(PROFILE_DIR / "base_login"),
            headless=False,
            ignore_default_args=["--enable-automation"],
            args=["--disable-blink-features=AutomationControlled"],
        )
        try:
            ctx = await p.chromium.launch_persistent_context(channel="chrome", **login_opts)
        except Exception:
            ctx = await p.chromium.launch_persistent_context(**login_opts)
        page = ctx.pages[0] if ctx.pages else await ctx.new_page()
        await page.goto("https://accounts.google.com")
        print("Inicie sesion en Google/Microsoft en la ventana abierta y luego cierre el navegador.")
        await page.wait_for_event("close", timeout=0)


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--login", action="store_true", help="Abrir navegador visible una vez para iniciar sesion")
    args = parser.parse_args()
    if args.login:
        asyncio.run(login_setup())
    else:
        asyncio.run(main_loop())
