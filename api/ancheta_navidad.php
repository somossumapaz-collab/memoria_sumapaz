<?php
/**
 * API Endpoint: Calificaciones de la ancheta navideña 2026 (página /navidad)
 * GET  -> promedio y número de calificaciones por producto
 * POST -> guarda una calificación {producto, nombre, estrellas, comentario}
 * Alcaldía Local de Sumapaz - Somos Sumapaz
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/db_config.php';

$PRODUCTOS = ['queso','mantequilla','miel','polen','arequipe','yogur','papa','sabajon','chirunza','jabon','arveja','huevos'];

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS ancheta_navidad_calificaciones (
        id INT AUTO_INCREMENT PRIMARY KEY,
        producto_id VARCHAR(30) NOT NULL,
        producto VARCHAR(60) NOT NULL,
        estrellas TINYINT NOT NULL,
        comentario TEXT NULL,
        ip_hash CHAR(64) NULL,
        creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_producto (producto_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Columnas para saber de qué productor es el producto calificado
    $cols = $pdo->query("SHOW COLUMNS FROM ancheta_navidad_calificaciones")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('productor', $cols, true)) {
        $pdo->exec("ALTER TABLE ancheta_navidad_calificaciones ADD COLUMN productor VARCHAR(80) NULL AFTER producto, ADD COLUMN emprendimiento VARCHAR(80) NULL AFTER productor");
    }
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'No fue posible preparar la tabla.']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $rows = $pdo->query("SELECT producto_id, COUNT(*) AS n, AVG(estrellas) AS prom
                         FROM ancheta_navidad_calificaciones GROUP BY producto_id")->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $out[$r['producto_id']] = ['n' => (int)$r['n'], 'prom' => round((float)$r['prom'], 2)];
    }
    echo json_encode(['success' => true, 'promedios' => $out], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST') {
    $d = json_decode(file_get_contents('php://input'), true);
    $producto = strtolower(trim((string)($d['producto'] ?? '')));
    $estrellas = (int)($d['estrellas'] ?? 0);
    if (!in_array($producto, $PRODUCTOS, true) || $estrellas < 1 || $estrellas > 5) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Datos de calificación no válidos.']);
        exit;
    }
    $nombre = mb_substr(trim(strip_tags((string)($d['nombre'] ?? $producto))), 0, 60);
    $productor = mb_substr(trim(strip_tags((string)($d['productor'] ?? ''))), 0, 80);
    $emprendimiento = mb_substr(trim(strip_tags((string)($d['emprendimiento'] ?? ''))), 0, 80);
    $comentario = mb_substr(trim(strip_tags((string)($d['comentario'] ?? ''))), 0, 600);
    $ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|ancheta2026');

    // Evita envíos repetidos: máximo 3 calificaciones por producto desde la misma conexión en 10 minutos
    $q = $pdo->prepare("SELECT COUNT(*) FROM ancheta_navidad_calificaciones
                        WHERE producto_id = ? AND COALESCE(productor,'') = ? AND ip_hash = ? AND creado_en > (NOW() - INTERVAL 10 MINUTE)");
    $q->execute([$producto, $productor, $ipHash]);
    if ((int)$q->fetchColumn() >= 3) {
        http_response_code(429);
        echo json_encode(['success' => false, 'message' => 'Has enviado varias calificaciones seguidas desde esta red. Intenta de nuevo en unos minutos.']);
        exit;
    }

    $st = $pdo->prepare("INSERT INTO ancheta_navidad_calificaciones (producto_id, producto, productor, emprendimiento, estrellas, comentario, ip_hash)
                         VALUES (?, ?, ?, ?, ?, ?, ?)");
    $st->execute([$producto, $nombre, $productor ?: null, $emprendimiento ?: null, $estrellas, $comentario !== '' ? $comentario : null, $ipHash]);
    echo json_encode(['success' => true]);
    exit;
}

http_response_code(405);
echo json_encode(['success' => false, 'message' => 'Método no permitido.']);
