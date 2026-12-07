<?php
/**
 * API Endpoint: Estructurar transcripcion de reunion en campos del Acta GDI-GPD-F029
 * Soporta GEMINI_API_KEY, GROQ_API_KEY u OPENAI_API_KEY configuradas en .env
 */
header('Content-Type: application/json; charset=utf-8');
@ini_set('display_errors', '0');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Metodo no permitido']);
    exit;
}

require_once __DIR__ . '/env_loader.php';

$input = json_decode(file_get_contents('php://input'), true);
$transcript = trim($input['transcript'] ?? '');

if ($transcript === '') {
    echo json_encode(['success' => false, 'error' => 'La transcripcion esta vacia.']);
    exit;
}

$systemPrompt = "Eres un asistente administrativo experto de la Alcaldia Local de Sumapaz y la Secretaria Distrital de Gobierno. "
    . "Recibiras la transcripcion cruda de una reunion virtual (puede tener errores menores de reconocimiento de voz). "
    . "Debes interpretar su contenido y devolver EXCLUSIVAMENTE un objeto JSON valido (sin bloques markdown) con exactamente estas 3 claves:\n"
    . "1. \"objeto_reunion\": string conciso (1 a 2 oraciones) que resuma el proposito u objetivo principal de la reunion.\n"
    . "2. \"desarrollo_conclusiones\": string redactado en tono tecnico, claro e institucional (en tercera persona, sin marcas de tiempo) resumiendo los temas tratados, puntos clave y conclusiones.\n"
    . "3. \"compromisos\": arreglo de objetos con {\"actividad\": string, \"responsable\": string, \"fecha_entrega\": \"YYYY-MM-DD\" o null}. Si no se mencionan compromisos claros, devuelve [].";

function parseJsonResponseText(string $rawText): ?array {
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

function callOpenAICompatible(string $url, string $apiKey, string $model, string $systemPrompt, string $transcript): ?array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'model' => $model,
            'temperature' => 0.2,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => "TRANSCRIPCION:\n" . $transcript],
            ],
        ]),
        CURLOPT_TIMEOUT => 45,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code >= 200 && $code < 300 && $resp) {
        $json = json_decode($resp, true);
        $text = $json['choices'][0]['message']['content'] ?? '';
        return parseJsonResponseText($text);
    }
    return null;
}

function callGemini(string $apiKey, string $systemPrompt, string $transcript): ?array {
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=' . urlencode($apiKey);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode([
            'contents' => [[
                'parts' => [[
                    'text' => $systemPrompt . "\n\nTRANSCRIPCION:\n" . $transcript
                ]]
            ]],
            'generationConfig' => [
                'temperature' => 0.2,
                'responseMimeType' => 'application/json',
            ],
        ]),
        CURLOPT_TIMEOUT => 45,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code >= 200 && $code < 300 && $resp) {
        $json = json_decode($resp, true);
        $text = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
        return parseJsonResponseText($text);
    }
    return null;
}

$geminiKey = trim((string)getenv('GEMINI_API_KEY'));
$groqKey   = trim((string)getenv('GROQ_API_KEY'));
$openaiKey = trim((string)getenv('OPENAI_API_KEY'));

$structured = null;
$providerUsed = null;

if ($geminiKey !== '') {
    $structured = callGemini($geminiKey, $systemPrompt, $transcript);
    if ($structured) $providerUsed = 'gemini';
}
if (!$structured && $groqKey !== '') {
    $structured = callOpenAICompatible('https://api.groq.com/openai/v1/chat/completions', $groqKey, 'llama-3.3-70b-versatile', $systemPrompt, $transcript);
    if ($structured) $providerUsed = 'groq';
}
if (!$structured && $openaiKey !== '') {
    $structured = callOpenAICompatible('https://api.openai.com/v1/chat/completions', $openaiKey, 'gpt-4o-mini', $systemPrompt, $transcript);
    if ($structured) $providerUsed = 'openai';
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
        'error' => 'No hay proveedor de IA de redaccion activo (GEMINI_API_KEY, GROQ_API_KEY u OPENAI_API_KEY).',
    ], JSON_UNESCAPED_UNICODE);
}
