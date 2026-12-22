<?php
// admin/ajax/attendance_ping.php
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../../includes/auth_functions.php';
require_once __DIR__ . '/../../includes/db.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

$userId = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);
$roleId = (int)($_SESSION['user']['role_id'] ?? $_SESSION['role_id'] ?? 0);
$branchId = (int)($_SESSION['branch_id'] ?? $_SESSION['user']['branch_id'] ?? 1);

// Solo aplica para personal interno (roles 2 al 6: Supervisor, Cajero, Auxiliar, Repartidor, Contador)
// Si también quieres que cuente al Admin (1), cambia "between 2 and 6" por "between 1 and 6"
if ($userId <= 0 || $roleId < 2 || $roleId > 6) {
    echo json_encode(['ok' => false, 'reason' => 'role_excluded']);
    exit;
}

// Configurar zona horaria local (Colombia)
date_default_timezone_set('America/Bogota');
$today = date('Y-m-d');
$now   = date('Y-m-d H:i:s');

// Umbral mínimo: 4 horas = 14400 segundos
$requiredSeconds = 4 * 3600;

try {
    $pdo = DB::getConnection();

    // 1. Registrar primer ingreso del día o actualizar última actividad
    $stmt = $pdo->prepare("
        INSERT INTO user_attendance_logs (user_id, branch_id, work_date, first_login_at, last_seen_at, credited)
        VALUES (?, ?, ?, ?, ?, 0)
        ON DUPLICATE KEY UPDATE
            last_seen_at = VALUES(last_seen_at),
            branch_id = VALUES(branch_id)
    ");
    $stmt->execute([$userId, $branchId, $today, $now, $now]);

    // 2. Consultar tiempo transcurrido desde el primer ingreso de hoy
    $stmtCheck = $pdo->prepare("
        SELECT id, credited, TIMESTAMPDIFF(SECOND, first_login_at, last_seen_at) AS elapsed_seconds
        FROM user_attendance_logs
        WHERE user_id = ? AND work_date = ?
        LIMIT 1
    ");
    $stmtCheck->execute([$userId, $today]);
    $row = $stmtCheck->fetch(PDO::FETCH_ASSOC);

    $elapsed = (int)($row['elapsed_seconds'] ?? 0);
    $credited = (int)($row['credited'] ?? 0);

    // 3. Si cumplió 4 horas y aún no se ha acreditado el día, insertarlo en work_days
    if ($elapsed >= $requiredSeconds && $credited === 0) {
        $pdo->beginTransaction();

        $stmtWork = $pdo->prepare("
            INSERT IGNORE INTO work_days (user_id, branch_id, work_date, day_type, notes, is_paid, created_by)
            VALUES (?, ?, ?, 'completo', 'Registro automático (4h+ conectado)', 0, ?)
        ");
        $stmtWork->execute([$userId, $branchId, $today, $userId]);

        $stmtMark = $pdo->prepare("UPDATE user_attendance_logs SET credited = 1 WHERE id = ?");
        $stmtMark->execute([(int)$row['id']]);

        $pdo->commit();
        $credited = 1;
    }

    echo json_encode([
        'ok'              => true,
        'elapsed_seconds' => $elapsed,
        'required'        => $requiredSeconds,
        'credited'        => (bool)$credited
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Error en attendance_ping.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false]);
}