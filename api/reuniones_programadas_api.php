<?php
/**
 * API para Programacion de Reuniones Autonomas, Monitoreo cada 5 min y Panel de Auditor.
 * Tablas: reuniones_programadas, reuniones_monitoreo_tramos
 */
require_once __DIR__ . '/db_config.php';
require_once __DIR__ . '/env_loader.php';

@ini_set('display_errors', '0');

$action = trim($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function jsonOut(array $data, int $code = 200): void {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function verifyBotTokenIfConfigured(): void {
    $expected = trim((string)getenv('BOT_API_KEY'));
    if ($expected === '') {
        return;
    }
    $provided = trim((string)($_SERVER['HTTP_X_BOT_TOKEN'] ?? $_GET['bot_token'] ?? ''));
    if (!hash_equals($expected, $provided)) {
        jsonOut(['success' => false, 'error' => 'Token de bot no autorizado'], 401);
    }
}

function ensureTables(PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS reuniones_programadas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            responsable_cedula VARCHAR(40) DEFAULT NULL,
            responsable_nombre VARCHAR(180) DEFAULT NULL,
            objeto_reunion TEXT NOT NULL,
            plataforma VARCHAR(30) NOT NULL DEFAULT 'meet',
            link_reunion VARCHAR(600) NOT NULL,
            fecha_hora_inicio DATETIME NOT NULL,
            duracion_max_min INT NOT NULL DEFAULT 120,
            estado VARCHAR(30) NOT NULL DEFAULT 'programada',
            participantes_count INT NOT NULL DEFAULT 0,
            tema_actual VARCHAR(255) DEFAULT NULL,
            ultima_alerta VARCHAR(500) DEFAULT NULL,
            transcripcion_completa LONGTEXT DEFAULT NULL,
            acta_borrador_json LONGTEXT DEFAULT NULL,
            log_error TEXT DEFAULT NULL,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            actualizado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_estado_fecha (estado, fecha_hora_inicio)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS reuniones_monitoreo_tramos (
            id INT AUTO_INCREMENT PRIMARY KEY,
            reunion_id INT NOT NULL,
            tramo_num INT NOT NULL,
            minuto_inicio INT NOT NULL DEFAULT 0,
            minuto_fin INT NOT NULL DEFAULT 5,
            tema_actual VARCHAR(255) DEFAULT NULL,
            resumen_parcial TEXT DEFAULT NULL,
            alertas TEXT DEFAULT NULL,
            transcripcion_tramo MEDIUMTEXT DEFAULT NULL,
            audio_ruta VARCHAR(400) DEFAULT NULL,
            screenshot_ruta VARCHAR(400) DEFAULT NULL,
            duracion_seg INT NOT NULL DEFAULT 0,
            creado_en TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_reunion_tramo (reunion_id, tramo_num),
            CONSTRAINT fk_tramo_reunion FOREIGN KEY (reunion_id)
                REFERENCES reuniones_programadas(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
}

function detectPlatform(string $url): string {
    $u = strtolower($url);
    if (strpos($u, 'meet.google.com') !== false) return 'meet';
    if (strpos($u, 'teams.microsoft.com') !== false || strpos($u, 'teams.live.com') !== false) return 'teams';
    if (strpos($u, 'zoom.us') !== false) return 'zoom';
    return 'otra';
}

function getUploadBaseDir(int $reunionId): string {
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'reuniones_bot' . DIRECTORY_SEPARATOR . $reunionId;
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

try {
    ensureTables($pdo);

    switch ($action) {
        case 'programar':
            if ($method !== 'POST') jsonOut(['success' => false, 'error' => 'Metodo no permitido'], 405);
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $link = trim((string)($input['link_reunion'] ?? ''));
            $fecha = trim((string)($input['fecha_hora_inicio'] ?? ''));
            $objeto = trim((string)($input['objeto_reunion'] ?? ''));
            $duracion = max(10, min(480, (int)($input['duracion_max_min'] ?? 120)));
            $cedula = trim((string)($input['responsable_cedula'] ?? ''));
            $nombre = trim((string)($input['responsable_nombre'] ?? ''));

            if ($link === '' || !filter_var($link, FILTER_VALIDATE_URL)) {
                jsonOut(['success' => false, 'error' => 'Ingrese un enlace valido de reunion (https://...)'], 400);
            }
            if ($fecha === '') {
                jsonOut(['success' => false, 'error' => 'Seleccione fecha y hora de inicio'], 400);
            }
            if ($objeto === '') {
                $objeto = 'Reunion virtual programada';
            }

            $fechaNorm = str_replace('T', ' ', $fecha);
            if (strlen($fechaNorm) === 16) $fechaNorm .= ':00';
            $plataforma = detectPlatform($link);

            $stmt = $pdo->prepare("
                INSERT INTO reuniones_programadas
                    (responsable_cedula, responsable_nombre, objeto_reunion, plataforma, link_reunion, fecha_hora_inicio, duracion_max_min, estado)
                VALUES (?, ?, ?, ?, ?, ?, ?, 'programada')
            ");
            $stmt->execute([$cedula ?: null, $nombre ?: null, $objeto, $plataforma, $link, $fechaNorm, $duracion]);
            $id = (int)$pdo->lastInsertId();

            jsonOut(['success' => true, 'id' => $id, 'plataforma' => $plataforma, 'message' => 'Reunion programada correctamente']);
            break;

        case 'listar':
            $stmt = $pdo->query("
                SELECT r.id, r.responsable_cedula, r.responsable_nombre, r.objeto_reunion, r.plataforma,
                       r.link_reunion, r.fecha_hora_inicio, r.duracion_max_min, r.estado,
                       r.participantes_count, r.tema_actual, r.ultima_alerta, r.log_error,
                       r.creado_en, r.actualizado_en,
                       (SELECT COUNT(*) FROM reuniones_monitoreo_tramos t WHERE t.reunion_id = r.id) AS total_tramos,
                       (SELECT COUNT(*) FROM reuniones_monitoreo_tramos t WHERE t.reunion_id = r.id AND t.alertas IS NOT NULL AND t.alertas != '' AND t.alertas != '[]') AS total_alertas
                FROM reuniones_programadas r
                ORDER BY FIELD(r.estado, 'en_curso', 'procesando', 'programada', 'no_admitido', 'error', 'completada', 'cancelada'),
                         r.fecha_hora_inicio DESC
                LIMIT 100
            ");
            jsonOut(['success' => true, 'data' => $stmt->fetchAll()]);
            break;

        case 'cancelar':
            if ($method !== 'POST') jsonOut(['success' => false, 'error' => 'Metodo no permitido'], 405);
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $id = (int)($input['id'] ?? 0);
            if ($id <= 0) jsonOut(['success' => false, 'error' => 'ID invalido'], 400);
            $stmt = $pdo->prepare("UPDATE reuniones_programadas SET estado = 'cancelada', log_error = 'Cancelada manualmente por el usuario' WHERE id = ? AND estado NOT IN ('completada', 'cancelada')");
            $stmt->execute([$id]);
            jsonOut(['success' => true]);
            break;

        case 'finalizar_manual':
            if ($method !== 'POST') jsonOut(['success' => false, 'error' => 'Metodo no permitido'], 405);
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $id = (int)($input['id'] ?? 0);
            if ($id <= 0) jsonOut(['success' => false, 'error' => 'ID invalido'], 400);
            $stmt = $pdo->prepare("UPDATE reuniones_programadas SET estado = 'finalizando' WHERE id = ? AND estado = 'en_curso'");
            $stmt->execute([$id]);
            jsonOut(['success' => true]);
            break;

        case 'pendientes':
            verifyBotTokenIfConfigured();
            $stmt = $pdo->query("
                SELECT id, responsable_cedula, responsable_nombre, objeto_reunion, plataforma,
                       link_reunion, fecha_hora_inicio, duracion_max_min
                FROM reuniones_programadas
                WHERE estado = 'programada'
                  AND fecha_hora_inicio <= DATE_ADD(NOW(), INTERVAL 2 MINUTE)
                ORDER BY fecha_hora_inicio ASC
                LIMIT 10
            ");
            jsonOut(['success' => true, 'data' => $stmt->fetchAll()]);
            break;

        case 'actualizar_estado':
            if ($method !== 'POST') jsonOut(['success' => false, 'error' => 'Metodo no permitido'], 405);
            verifyBotTokenIfConfigured();
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $id = (int)($input['id'] ?? 0);
            $estado = trim((string)($input['estado'] ?? ''));
            $allowed = ['programada', 'en_curso', 'finalizando', 'no_admitido', 'procesando', 'completada', 'error', 'cancelada'];
            if ($id <= 0 || !in_array($estado, $allowed, true)) {
                jsonOut(['success' => false, 'error' => 'Parametros invalidos'], 400);
            }
            $partCount = isset($input['participantes_count']) ? (int)$input['participantes_count'] : null;
            $alerta = isset($input['ultima_alerta']) ? trim((string)$input['ultima_alerta']) : null;
            $logError = isset($input['log_error']) ? trim((string)$input['log_error']) : null;

            $fields = ['estado = ?'];
            $params = [$estado];
            if ($partCount !== null) { $fields[] = 'participantes_count = ?'; $params[] = $partCount; }
            if ($alerta !== null) { $fields[] = 'ultima_alerta = ?'; $params[] = $alerta; }
            if ($logError !== null) { $fields[] = 'log_error = ?'; $params[] = $logError; }
            $params[] = $id;

            $stmt = $pdo->prepare("UPDATE reuniones_programadas SET " . implode(', ', $fields) . " WHERE id = ?");
            $stmt->execute($params);
            jsonOut(['success' => true]);
            break;

        case 'reporte_tramo':
            if ($method !== 'POST') jsonOut(['success' => false, 'error' => 'Metodo no permitido'], 405);
            verifyBotTokenIfConfigured();

            $reunionId = (int)($_POST['reunion_id'] ?? 0);
            $tramoNum = (int)($_POST['tramo_num'] ?? 1);
            if ($reunionId <= 0) jsonOut(['success' => false, 'error' => 'reunion_id requerido'], 400);

            $minInicio = max(0, ($tramoNum - 1) * 5);
            $minFin = $tramoNum * 5;
            $tema = trim((string)($_POST['tema_actual'] ?? ''));
            $resumen = trim((string)($_POST['resumen_parcial'] ?? ''));
            $alertas = trim((string)($_POST['alertas'] ?? ''));
            $transcripcion = trim((string)($_POST['transcripcion_tramo'] ?? ''));
            $duracionSeg = (int)($_POST['duracion_seg'] ?? 0);
            $partCount = isset($_POST['participantes_count']) ? (int)$_POST['participantes_count'] : null;

            $dir = getUploadBaseDir($reunionId);
            $audioRel = null;
            $shotRel = null;

            if (!empty($_FILES['audio']['tmp_name']) && is_uploaded_file($_FILES['audio']['tmp_name'])) {
                $ext = strtolower(pathinfo($_FILES['audio']['name'], PATHINFO_EXTENSION) ?: 'webm');
                if (!in_array($ext, ['webm', 'mp3', 'wav', 'ogg', 'm4a'], true)) $ext = 'webm';
                $audioName = sprintf('tramo_%03d.%s', $tramoNum, $ext);
                if (move_uploaded_file($_FILES['audio']['tmp_name'], $dir . DIRECTORY_SEPARATOR . $audioName)) {
                    $audioRel = "uploads/reuniones_bot/{$reunionId}/{$audioName}";
                }
            }

            if (!empty($_FILES['screenshot']['tmp_name']) && is_uploaded_file($_FILES['screenshot']['tmp_name'])) {
                $shotName = sprintf('shot_%03d.png', $tramoNum);
                if (move_uploaded_file($_FILES['screenshot']['tmp_name'], $dir . DIRECTORY_SEPARATOR . $shotName)) {
                    $shotRel = "uploads/reuniones_bot/{$reunionId}/{$shotName}";
                }
            }

            $stmt = $pdo->prepare("
                INSERT INTO reuniones_monitoreo_tramos
                    (reunion_id, tramo_num, minuto_inicio, minuto_fin, tema_actual, resumen_parcial, alertas, transcripcion_tramo, audio_ruta, screenshot_ruta, duracion_seg)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $reunionId, $tramoNum, $minInicio, $minFin,
                $tema ?: null, $resumen ?: null, $alertas ?: null,
                $transcripcion ?: null, $audioRel, $shotRel, $duracionSeg
            ]);
            $tramoId = (int)$pdo->lastInsertId();

            $updFields = [];
            $updParams = [];
            if ($tema !== '') { $updFields[] = 'tema_actual = ?'; $updParams[] = $tema; }
            if ($alertas !== '' && $alertas !== '[]') { $updFields[] = 'ultima_alerta = ?'; $updParams[] = $alertas; }
            if ($partCount !== null) { $updFields[] = 'participantes_count = ?'; $updParams[] = $partCount; }
            if (!empty($updFields)) {
                $updParams[] = $reunionId;
                $pdo->prepare("UPDATE reuniones_programadas SET " . implode(', ', $updFields) . " WHERE id = ?")->execute($updParams);
            }

            jsonOut(['success' => true, 'tramo_id' => $tramoId]);
            break;

        case 'finalizar_acta':
            if ($method !== 'POST') jsonOut(['success' => false, 'error' => 'Metodo no permitido'], 405);
            verifyBotTokenIfConfigured();
            $input = json_decode(file_get_contents('php://input'), true) ?: $_POST;
            $reunionId = (int)($input['reunion_id'] ?? 0);
            if ($reunionId <= 0) jsonOut(['success' => false, 'error' => 'reunion_id requerido'], 400);

            $transcripcion = trim((string)($input['transcripcion_completa'] ?? ''));
            $borrador = $input['acta_borrador'] ?? null;
            $borradorJson = is_array($borrador) ? json_encode($borrador, JSON_UNESCAPED_UNICODE) : (is_string($borrador) ? $borrador : null);

            $stmt = $pdo->prepare("
                UPDATE reuniones_programadas
                SET estado = 'completada',
                    transcripcion_completa = ?,
                    acta_borrador_json = ?
                WHERE id = ?
            ");
            $stmt->execute([$transcripcion ?: null, $borradorJson, $reunionId]);
            jsonOut(['success' => true]);
            break;

        case 'detalle_auditor':
            $id = (int)($_GET['id'] ?? 0);
            if ($id <= 0) jsonOut(['success' => false, 'error' => 'ID invalido'], 400);
            $stmt = $pdo->prepare("SELECT * FROM reuniones_programadas WHERE id = ?");
            $stmt->execute([$id]);
            $reunion = $stmt->fetch();
            if (!$reunion) jsonOut(['success' => false, 'error' => 'Reunion no encontrada'], 404);

            $stmtT = $pdo->prepare("SELECT * FROM reuniones_monitoreo_tramos WHERE reunion_id = ? ORDER BY tramo_num ASC");
            $stmtT->execute([$id]);
            $tramos = $stmtT->fetchAll();

            jsonOut(['success' => true, 'reunion' => $reunion, 'tramos' => $tramos]);
            break;

        case 'ver_audio':
        case 'ver_pantallazo':
            $tramoId = (int)($_GET['tramo_id'] ?? 0);
            if ($tramoId <= 0) { http_response_code(400); exit; }
            $col = $action === 'ver_audio' ? 'audio_ruta' : 'screenshot_ruta';
            $stmt = $pdo->prepare("SELECT {$col} AS ruta FROM reuniones_monitoreo_tramos WHERE id = ?");
            $stmt->execute([$tramoId]);
            $row = $stmt->fetch();
            if (!$row || empty($row['ruta'])) { http_response_code(404); exit; }

            $fullPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $row['ruta']);
            if (!is_file($fullPath)) { http_response_code(404); exit; }

            $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
            $mime = 'application/octet-stream';
            if ($ext === 'png') $mime = 'image/png';
            elseif ($ext === 'webm') $mime = 'audio/webm';
            elseif ($ext === 'mp3') $mime = 'audio/mpeg';
            elseif ($ext === 'wav') $mime = 'audio/wav';
            elseif ($ext === 'ogg') $mime = 'audio/ogg';
            elseif ($ext === 'm4a') $mime = 'audio/mp4';

            header('Content-Type: ' . $mime);
            header('Content-Length: ' . filesize($fullPath));
            header('Accept-Ranges: bytes');
            readfile($fullPath);
            exit;

        default:
            jsonOut(['success' => false, 'error' => 'Accion no valida'], 400);
    }
} catch (Throwable $e) {
    jsonOut(['success' => false, 'error' => $e->getMessage()], 500);
}
