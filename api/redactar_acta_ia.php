<?php
/**
 * Proxy PHP hacia el puente local de IA (expuesto por Cloudflare Tunnel).
 * Permite que cualquier usuario en https://productorescampesinos.com use
 * el modelo Ollama corriendo en la GPU del equipo local.
 */
header('Content-Type: application/json; charset=utf-8');
@ini_set('display_errors', '0');
@set_time_limit(240);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Metodo no permitido']);
    exit;
}

require_once __DIR__ . '/env_loader.php';

$bridgeUrl = rtrim(trim((string)getenv('IA_BRIDGE_URL')), '/');
$bridgeToken = trim((string)getenv('IA_BRIDGE_TOKEN'));

if ($bridgeUrl === '') {
    echo json_encode(['success' => false, 'error' => 'IA_BRIDGE_URL no configurada en .env']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$transcript = trim((string)($input['transcript'] ?? ''));

if ($transcript === '') {
    echo json_encode(['success' => false, 'error' => 'Transcripcion vacia']);
    exit;
}

$headers = ['Content-Type: application/json'];
if ($bridgeToken !== '') {
    $headers[] = 'X-API-Key: ' . $bridgeToken;
}

$ch = curl_init($bridgeUrl . '/redactar');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_POSTFIELDS => json_encode(['transcript' => $transcript], JSON_UNESCAPED_UNICODE),
    CURLOPT_TIMEOUT => 240,
]);

$resp = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlErr = curl_error($ch);
curl_close($ch);

if ($resp === false || $httpCode < 200 || $httpCode >= 300) {
    echo json_encode([
        'success' => false,
        'error' => 'No se pudo conectar con el servidor local de IA: ' . ($curlErr ?: "HTTP $httpCode"),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

echo $resp;
