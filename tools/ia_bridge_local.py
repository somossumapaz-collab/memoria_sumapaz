"""
Puente local de IA para Actas Sumapaz (http://127.0.0.1:8765)
Expone un endpoint seguro para Cloudflare Tunnel conectado a Ollama (127.0.0.1:11434).
"""

import json
import os
import re
import urllib.request
import urllib.error
from typing import Optional

from fastapi import FastAPI, Header, HTTPException, Response
from fastapi.middleware.cors import CORSMiddleware
from pydantic import BaseModel
import uvicorn

OLLAMA_URL = os.environ.get("OLLAMA_URL", "http://127.0.0.1:11434")
BRIDGE_TOKEN = os.environ.get("IA_BRIDGE_TOKEN", "").strip()

app = FastAPI(title="Sumapaz IA Bridge Local")

app.add_middleware(
    CORSMiddleware,
    allow_origins=["*"],
    allow_credentials=False,
    allow_methods=["*"],
    allow_headers=["*"],
)


@app.middleware("http")
async def add_pna_headers(request, call_next):
    if request.method == "OPTIONS":
        resp = Response(status_code=204)
    else:
        resp = await call_next(request)
    resp.headers["Access-Control-Allow-Origin"] = "*"
    resp.headers["Access-Control-Allow-Methods"] = "GET, POST, OPTIONS"
    resp.headers["Access-Control-Allow-Headers"] = "*"
    resp.headers["Access-Control-Allow-Private-Network"] = "true"
    return resp


class RedactarRequest(BaseModel):
    transcript: str
    model: Optional[str] = None


def check_token(x_api_key: Optional[str]):
    if BRIDGE_TOKEN and (x_api_key or "").strip() != BRIDGE_TOKEN:
        raise HTTPException(status_code=401, detail="Token invalido o no proporcionado")


def ollama_request(path: str, payload: Optional[dict] = None, timeout: int = 180) -> dict:
    url = OLLAMA_URL.rstrip("/") + path
    data = json.dumps(payload).encode("utf-8") if payload is not None else None
    req = urllib.request.Request(
        url,
        data=data,
        headers={"Content-Type": "application/json"} if data else {},
        method="POST" if data else "GET",
    )
    with urllib.request.urlopen(req, timeout=timeout) as resp:
        return json.loads(resp.read().decode("utf-8"))


def parse_sections(raw: str) -> dict:
    m_obj = re.search(r"===OBJETO===\s*([\s\S]*?)(?====DESARROLLO===|$)", raw, re.I)
    m_dev = re.search(r"===DESARROLLO===\s*([\s\S]*?)(?====COMPROMISOS===|$)", raw, re.I)
    m_comp = re.search(r"===COMPROMISOS===\s*([\s\S]*)$", raw, re.I)

    objeto = m_obj.group(1).strip() if m_obj else ""
    desarrollo = m_dev.group(1).strip() if m_dev else raw.strip()
    compromisos = []

    if m_comp:
        for line in m_comp.group(1).splitlines():
            clean = re.sub(r"^[-*•\d.)\s]+", "", line.strip()).strip()
            if not clean or re.match(r"^NINGUNO$", clean, re.I):
                continue
            act = clean.split("|")[0].strip()
            if act:
                compromisos.append({"actividad": act, "responsable": "", "fecha_entrega": ""})

    return {
        "objeto_reunion": objeto,
        "desarrollo_conclusiones": desarrollo,
        "compromisos": compromisos,
    }


@app.get("/health")
def health():
    ollama_ok = False
    models = []
    try:
        tags = ollama_request("/api/tags", timeout=5)
        models = [m.get("name") for m in tags.get("models", []) if m.get("name")]
        ollama_ok = True
    except Exception:
        pass
    return {
        "success": True,
        "bridge": "online",
        "ollama_online": ollama_ok,
        "models": models,
        "token_required": bool(BRIDGE_TOKEN),
    }


@app.post("/redactar")
def redactar(body: RedactarRequest, x_api_key: Optional[str] = Header(default=None)):
    check_token(x_api_key)
    transcript = (body.transcript or "").strip()
    if len(transcript) < 10:
        return {"success": False, "error": "Transcripcion vacia o muy corta."}

    try:
        tags = ollama_request("/api/tags", timeout=5)
        models = [m.get("name") for m in tags.get("models", []) if m.get("name")]
    except Exception as exc:
        return {"success": False, "error": f"Ollama no responde en {OLLAMA_URL}: {exc}"}

    if not models:
        return {"success": False, "error": "No hay modelos descargados en Ollama."}

    chosen_model = body.model or next((m for m in models if "qwen2.5" in m.lower()), models[0])

    def call_chat(prompt_text: str) -> str:
        res = ollama_request(
            "/api/chat",
            {
                "model": chosen_model,
                "stream": False,
                "options": {"temperature": 0.3, "num_ctx": 16384, "num_predict": -1},
                "messages": [{"role": "user", "content": prompt_text}],
            },
            timeout=300,
        )
        return (res.get("message", {}) or {}).get("content", "").strip()

    words = transcript.split()
    max_words = 6000

    try:
        if len(words) <= max_words:
            prompt = f"""Eres una secretaria ejecutiva de la Alcaldia Local de Sumapaz y la Secretaria Distrital de Gobierno. A partir de la siguiente transcripcion, redacta el contenido del acta oficial en espanol, en TERCERA PERSONA y tono institucional.

REGLAS ESTRICTAS:
1. PROHIBIDO iniciar con "Siendo las..." o mencionar fechas/horas de inicio y cierre ("se dio por terminada la reunion a las..."). Ve directo al desarrollo de los temas tratados.
2. En el desarrollo, escribe una narracion tan EXTENSA, MINUCIOSA Y DETALLADA como sea necesario segun el contenido de la reunion, SIN limitarte en longitud ni resumir en exceso. Redacta todos los parrafos amplios que hagan falta, dedicando un parrafo completo y bien desarrollado a cada tema, intervencion, analisis, discusion, demostracion o bloque de la reunion. Usa listas con vinetas ("- ") cuando se enumeren pasos, requisitos, funcionalidades, hallazgos o puntos clave.
3. Conserva ABSOLUTAMENTE TODOS los detalles concretos mencionados: nombres propios, cargos, codigos de proyecto, metas, cifras, fechas mencionadas, versiones de formatos, nombres de plataformas/sistemas, problemas planteados, soluciones discutidas, procedimientos paso a paso, preguntas y orientaciones dadas. No inventes datos que no esten en la transcripcion.
4. Al final del desarrollo, agrega obligatoriamente una seccion titulada exactamente:
Conclusiones de la reunion
seguida de todas las vinetas ("- ") amplias y detalladas que sean necesarias (de 2 a 3 lineas cada una) para recoger todos los resultados, aprendizajes y decisiones clave.

Responde usando EXACTAMENTE este formato con las tres etiquetas (sin bloques markdown):

===OBJETO===
(Redacta un TITULO breve, formal e institucional para el acta basado EXCLUSIVAMENTE en el tema real tratado en esta transcripcion, en una sola frase nominal sin empezar con "La reunion tuvo como objetivo...". No copies ejemplos ni menciones codigos de proyecto que no aparezcan en el audio.)

===DESARROLLO===
(parrafos tan extensos y detallados como sea necesario separados por linea en blanco, con listas donde aplique, y al final la seccion "Conclusiones de la reunion" con vinetas "- " detalladas)

===COMPROMISOS===
(Lista UNICAMENTE los compromisos o entregables concretos acordados durante la reunion, uno por linea, redactados como entregable o accion real. NO incluyas nombre de responsable ni fecha de entrega, solo la descripcion del compromiso/entregable. Si no hubo compromisos concretos, escribe NINGUNO)

TRANSCRIPCION:
{transcript}"""
            raw_text = call_chat(prompt)
            parsed = parse_sections(raw_text)
        else:
            chunks = [" ".join(words[i:i + max_words]) for i in range(0, len(words), max_words)]
            partes = []
            for idx, chunk in enumerate(chunks, start=1):
                p_bloque = f"""Eres una secretaria ejecutiva de la Alcaldia Local de Sumapaz. Redacta en espanol, en TERCERA PERSONA y tono institucional el desarrollo detallado de este fragmento (parte {idx} de {len(chunks)}) de una reunion larga.

REGLAS:
- PROHIBIDO iniciar con "Siendo las..." o escribir conclusiones finales todavia.
- NO resumas en exceso: redacta parrafos amplios y minuciosos (con listas "- " donde aplique) conservando absolutamente todos los nombres, cargos, codigos, cifras, temas, preguntas, respuestas y acuerdos mencionados en este fragmento.
- Devuelve unicamente los parrafos redactados en texto limpio (sin encabezados como "Parte 1" ni bloques markdown).

FRAGMENTO {idx}:
{chunk}"""
                txt_parte = call_chat(p_bloque)
                if txt_parte:
                    partes.append(txt_parte)

            desarrollo_unido = "\n\n".join(partes).strip()
            p_final = f"""A partir del siguiente desarrollo completo de una reunion extensa, genera UNICAMENTE el titulo (Objeto), las Conclusiones globales y los Compromisos concretos usando estas tres etiquetas exactas:

===OBJETO===
(Un TITULO breve, formal e institucional basado EXCLUSIVAMENTE en los temas reales de esta reunion, en una sola frase nominal sin empezar con "La reunion tuvo como objetivo...".)

===CONCLUSIONES===
Conclusiones de la reunion
(Todas las vinetas "- " amplias y detalladas necesarias para recoger todos los resultados, aprendizajes y decisiones clave de toda la jornada.)

===COMPROMISOS===
(Lista UNICAMENTE los compromisos o entregables concretos acordados, uno por linea, sin responsable ni fecha. Si no hubo compromisos concretos, escribe NINGUNO)

DESARROLLO DE LA REUNION:
{desarrollo_unido[:32000]}"""
            cierre_raw = call_chat(p_final)
            m_obj = re.search(r"===OBJETO===\s*([\s\S]*?)(?====CONCLUSIONES===|$)", cierre_raw, re.I)
            m_conc = re.search(r"===CONCLUSIONES===\s*([\s\S]*?)(?====COMPROMISOS===|$)", cierre_raw, re.I)
            m_comp = re.search(r"===COMPROMISOS===\s*([\s\S]*)$", cierre_raw, re.I)

            objeto = m_obj.group(1).strip() if m_obj else ""
            conclusiones = m_conc.group(1).strip() if m_conc else ""
            comp_parsed = parse_sections("===COMPROMISOS===\n" + (m_comp.group(1) if m_comp else ""))
            parsed = {
                "objeto_reunion": objeto,
                "desarrollo_conclusiones": f"{desarrollo_unido}\n\n{conclusiones}".strip() if conclusiones else desarrollo_unido,
                "compromisos": comp_parsed.get("compromisos", []),
            }

        return {
            "success": True,
            "model": chosen_model,
            "data": parsed,
        }
    except Exception as exc:
        return {"success": False, "error": str(exc)}


if __name__ == "__main__":
    print("Iniciando Sumapaz IA Bridge Local en http://127.0.0.1:8765 ...")
    uvicorn.run(app, host="127.0.0.1", port=8765)
