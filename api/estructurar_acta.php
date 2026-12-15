<?php
/**
 * API Endpoint: Estructurar transcripcion de reunion en campos del Acta GDI-GPD-F029
 * Motor principal: OpenAI Multiagente con Structured Outputs (api/openai_acta_engine.php)
 * Soporta modos: exhaustivo (predeterminado), profesional y rapido.
 * Soporta acciones: generar (default), regenerar_seccion, evaluar, contexto_default.
 * Mantiene compatibilidad total con llamadas simples { "transcript": "..." }.
 */
header('Content-Type: application/json; charset=utf-8');
@ini_set('display_errors', '0');
@set_time_limit(240);

require_once __DIR__ . '/env_loader.php';
require_once __DIR__ . '/openai_acta_engine.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['action'] ?? '') === 'contexto_default') {
    echo json_encode([
        'success' => true,
        'contexto' => getDefaultActaInstitutionalContext(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Metodo no permitido']);
    exit;
}

// Control basico de tamano de solicitud (max ~1.2 MB)
$rawBody = file_get_contents('php://input');
if ($rawBody === false || strlen($rawBody) > 12582912) {
    http_response_code(413);
    echo json_encode(['success' => false, 'error' => 'El tamano de la solicitud excede el limite permitido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$input = json_decode($rawBody, true);
if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Cuerpo JSON no valido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$action = strtolower(trim((string)($input['action'] ?? ($_GET['action'] ?? 'generar'))));
$transcript = trim((string)($input['transcript'] ?? ''));

if (safeStrlen($transcript) > 600000) {
    http_response_code(413);
    echo json_encode(['success' => false, 'error' => 'La transcripcion excede el maximo permitido (600,000 caracteres).'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($transcript === '') {
    echo json_encode(['success' => false, 'error' => 'La transcripcion esta vacia.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$options = [
    'modo' => $input['modo'] ?? 'exhaustivo',
    'contexto_institucional' => $input['contexto_institucional'] ?? null,
];

$openaiKey = trim((string)getenv('OPENAI_API_KEY'));

try {
    if ($openaiKey !== '') {
        if ($action === 'regenerar_seccion') {
            $seccion = strtolower(trim((string)($input['seccion'] ?? '')));
            $actaActual = is_array($input['acta_actual'] ?? null) ? $input['acta_actual'] : [];
            $res = regenerateActaSection($seccion, $transcript, $actaActual, $options);
            echo json_encode([
                'success' => true,
                'provider' => 'openai',
                'action' => 'regenerar_seccion',
                'data' => $res,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($action === 'evaluar') {
            $actaActual = is_array($input['acta_actual'] ?? null) ? $input['acta_actual'] : [];
            $validated = validateAndSanitizeActa($actaActual);
            $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
            $calidad = evaluateActaQuality($transcript, $validated, getActaEngineConfig(), $usage);
            echo json_encode([
                'success' => true,
                'provider' => 'openai',
                'action' => 'evaluar',
                'data' => [
                    'calidad' => $calidad,
                    'uso_tokens' => $usage,
                ],
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $result = generateInstitutionalActa($transcript, $options);
        echo json_encode([
            'success' => true,
            'provider' => 'openai',
            'data' => $result,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => 'Error al procesar el acta institucional: ' . $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// Respaldo legacy si no hay OPENAI_API_KEY (Gemini / Groq)
function parseLegacyJsonResponseText(string $rawText): ?array {
    $clean = trim($rawText);
    $clean = preg_replace('/^```json\s*/i', '', $clean);
    $clean = preg_replace('/^```\s*/i', '', $clean);
    $clean = preg_replace('/\s*```$/', '', $clean);
    $decoded = json_decode($clean, true);
    if (is_array($decoded) && (isset($decoded['objeto_reunion']) || isset($decoded['desarrollo_conclusiones']))) {
        return $decoded;
    }
    return null;
}

$fallbackPrompt = loadActaPrompt('prompt_maestro_v2') . "\n\n"
    . "Devuelve un JSON con objeto_reunion (string), desarrollo_conclusiones (string) y compromisos (arreglo de {actividad, responsable, fecha_entrega}).";

$geminiKey = trim((string)getenv('GEMINI_API_KEY'));
$groqKey   = trim((string)getenv('GROQ_API_KEY'));
$structured = null;
$providerUsed = null;

if ($geminiKey !== '') {
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . urlencode($geminiKey);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'contents' => [['parts' => [['text' => $fallbackPrompt . "\n\n" . wrapUntrustedTranscript($transcript)]]]],
            'generationConfig' => ['temperature' => 0.2, 'responseMimeType' => 'application/json'],
        ]),
        CURLOPT_TIMEOUT => 60,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code >= 200 && $code < 300 && $resp) {
        $json = json_decode($resp, true);
        $structured = parseLegacyJsonResponseText($json['candidates'][0]['content']['parts'][0]['text'] ?? '');
        if ($structured) $providerUsed = 'gemini';
    }
}

if (!$structured && $groqKey !== '') {
    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $groqKey],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => 'llama-3.3-70b-versatile',
            'temperature' => 0.2,
            'messages' => [
                ['role' => 'system', 'content' => $fallbackPrompt],
                ['role' => 'user', 'content' => wrapUntrustedTranscript($transcript)],
            ],
        ]),
        CURLOPT_TIMEOUT => 60,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code >= 200 && $code < 300 && $resp) {
        $json = json_decode($resp, true);
        $structured = parseLegacyJsonResponseText($json['choices'][0]['message']['content'] ?? '');
        if ($structured) $providerUsed = 'groq';
    }
}

if ($structured) {
    echo json_encode([
        'success' => true,
        'provider' => $providerUsed,
        'data' => [
            'objeto_reunion' => trim((string)($structured['objeto_reunion'] ?? '')),
            'desarrollo_conclusiones' => trim((string)($structured['desarrollo_conclusiones'] ?? '')),
            'compromisos' => is_array($structured['compromisos'] ?? null) ? $structured['compromisos'] : [],
        ],
    ], JSON_UNESCAPED_UNICODE);
} else {
    echo json_encode([
        'success' => false,
        'error' => 'No hay proveedor de IA de redaccion activo (OPENAI_API_KEY, GEMINI_API_KEY o GROQ_API_KEY).',
    ], JSON_UNESCAPED_UNICODE);
}
