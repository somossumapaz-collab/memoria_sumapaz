import { pipeline, env } from 'https://cdn.jsdelivr.net/npm/@huggingface/transformers@3.4.0';

env.useBrowserCache = true;

let cachedModelId = null;
let cachedDevice = null;
let transcriberPromise = null;

async function getTranscriber(modelId) {
    if (transcriberPromise && cachedModelId === modelId) {
        return transcriberPromise;
    }

    cachedModelId = modelId;
    const hasWebGpu = typeof navigator !== 'undefined' && !!navigator.gpu;
    const isLarge = modelId.includes('large');
    const attempts = hasWebGpu
        ? [
            {
                device: 'webgpu',
                dtype: isLarge
                    ? { encoder_model: 'fp16', decoder_model_merged: 'q4' }
                    : { encoder_model: 'fp32', decoder_model_merged: 'q4' }
            },
            {
                device: 'webgpu',
                dtype: { encoder_model: 'q8', decoder_model_merged: 'q4' }
            },
            { device: 'wasm', dtype: 'q8' }
          ]
        : [{ device: 'wasm', dtype: 'q8' }];

    transcriberPromise = (async () => {
        let lastErr = null;
        for (const cfg of attempts) {
            try {
                self.postMessage({
                    type: 'status',
                    message: `Cargando modelo ${modelId} en ${cfg.device.toUpperCase()}...`
                });
                const pipe = await pipeline('automatic-speech-recognition', modelId, {
                    device: cfg.device,
                    dtype: cfg.dtype,
                    progress_callback: (p) => {
                        if (p && p.status === 'progress' && typeof p.progress === 'number') {
                            self.postMessage({
                                type: 'progress',
                                file: p.file || '',
                                progress: Math.round(p.progress)
                            });
                        }
                    }
                });
                cachedDevice = cfg.device;
                return pipe;
            } catch (err) {
                lastErr = err;
            }
        }
        throw lastErr || new Error('No se pudo inicializar el modelo Whisper en el navegador.');
    })();

    return transcriberPromise;
}

function formatSec(sec) {
    if (typeof sec !== 'number' || isNaN(sec)) return '00:00';
    const m = String(Math.floor(sec / 60)).padStart(2, '0');
    const s = String(Math.floor(sec % 60)).padStart(2, '0');
    return `${m}:${s}`;
}

self.onmessage = async (event) => {
    const { type, modelId, audio } = event.data || {};
    if (type === 'preload') {
        const chosenModel = modelId || 'onnx-community/whisper-large-v3-turbo';
        try {
            await getTranscriber(chosenModel);
            self.postMessage({
                type: 'preloaded',
                modelId: chosenModel,
                device: cachedDevice || 'local'
            });
        } catch (err) {
            transcriberPromise = null;
            self.postMessage({
                type: 'error',
                error: err && err.message ? err.message : String(err)
            });
        }
        return;
    }
    if (type !== 'transcribe') return;

    const chosenModel = modelId || 'onnx-community/whisper-large-v3-turbo';
    const t0 = performance.now();

    try {
        const transcriber = await getTranscriber(chosenModel);
        self.postMessage({
            type: 'status',
            message: `Transcribiendo audio en ${String(cachedDevice || 'local').toUpperCase()}...`
        });

        const output = await transcriber(audio, {
            language: 'spanish',
            task: 'transcribe',
            chunk_length_s: 30,
            stride_length_s: 5,
            return_timestamps: true
        });

        let formattedText = '';
        if (output && Array.isArray(output.chunks) && output.chunks.length > 0) {
            formattedText = output.chunks
                .map((c) => {
                    const ts = Array.isArray(c.timestamp) ? formatSec(c.timestamp[0]) : '00:00';
                    return `[${ts}] ${(c.text || '').trim()}`;
                })
                .filter((line) => !line.endsWith(']'))
                .join('\n');
        } else {
            formattedText = (output && output.text ? output.text : '').trim();
        }

        const elapsed = ((performance.now() - t0) / 1000).toFixed(1);
        self.postMessage({
            type: 'done',
            text: formattedText,
            device: cachedDevice || 'local',
            elapsedSeconds: elapsed
        });
    } catch (err) {
        transcriberPromise = null;
        self.postMessage({
            type: 'error',
            error: err && err.message ? err.message : String(err)
        });
    }
};
