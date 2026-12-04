<?php
// api/webhook_sms.php
ini_set('display_errors', 0);
error_reporting(E_ALL);
date_default_timezone_set('America/Bogota');

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../includes/db.php';

$TOKEN_SECRETO = 'CLAVE_SEGURA_POS_2026';

// Leer cuerpo JSON de forma segura (máximo 10 KB)
$rawBody = file_get_contents('php://input', false, null, 0, 10240);
$input = json_decode($rawBody ?: '', true);
if (!is_array($input)) {
    $input = [];
}

// Lee el token desde cabecera, URL (?token=...) o cuerpo JSON/POST
$token = (string)(
    $_SERVER['HTTP_X_WEBHOOK_TOKEN']
    ?? $_GET['token']
    ?? $input['token']
    ?? $_POST['token']
    ?? ''
);

// Lee el mensaje desde "text" (Sms Forwarder) o "mensaje"
$mensaje = trim((string)($input['text'] ?? $input['mensaje'] ?? $_POST['mensaje'] ?? ''));

if ($token === '' || !hash_equals($TOKEN_SECRETO, $token)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'No autorizado']);
    exit;
}

if ($mensaje === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Mensaje vacío']);
    exit;
}

// Regex exacta para el formato de SMS Bancolombia
$regex = '/recibiste una transferencia de (.+?) por \$([\d,]+\.\d{2}) en tu cuenta (\*\d+).*? el (\d{2}\/\d{2}\/\d{2}) a las (\d{2}:\d{2})/i';

if (!preg_match($regex, $mensaje, $matches)) {
    echo json_encode(['success' => false, 'error' => 'Formato de SMS no coincide']);
    exit;
}

$remitente = mb_substr(trim($matches[1]), 0, 120, 'UTF-8');
$monto     = (float) str_replace(',', '', $matches[2]);
$cuenta    = mb_substr(trim($matches[3]), 0, 20, 'UTF-8');
$fecha     = trim($matches[4]);
$hora      = trim($matches[5]);

if ($monto <= 0) {
    echo json_encode(['success' => false, 'error' => 'Monto inválido']);
    exit;
}

try {
    $pdo = DB::getConnection();

    // 1. Bloquear duplicados si SMS Forwarder reenvía el mismo mensaje por fallo de red
    $stmtDup = $pdo->prepare("
        SELECT id
        FROM bank_transfers
        WHERE sender_name = ?
          AND amount = ?
          AND transfer_date = ?
          AND transfer_time = ?
          AND account_last4 = ?
        LIMIT 1
    ");
    $stmtDup->execute([$remitente, $monto, $fecha, $hora, $cuenta]);
    $existingId = $stmtDup->fetchColumn();

    if ($existingId) {
        echo json_encode([
            'success'   => true,
            'id'        => (int)$existingId,
            'monto'     => $monto,
            'duplicate' => true
        ]);
        exit;
    }

    // 2. Insertar transferencia con hora sincronizada de MySQL (NOW() en -05:00)
    $stmt = $pdo->prepare("
        INSERT INTO bank_transfers (
            sender_name,
            amount,
            account_last4,
            transfer_date,
            transfer_time,
            raw_message,
            status,
            created_at
        )
        VALUES (?, ?, ?, ?, ?, ?, 'disponible', NOW())
    ");
    $stmt->execute([$remitente, $monto, $cuenta, $fecha, $hora, $mensaje]);

    echo json_encode([
        'success' => true,
        'id'      => (int)$pdo->lastInsertId(),
        'monto'   => $monto
    ]);
} catch (Throwable $e) {
    error_log('Error en webhook_sms.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Error interno del servidor']);
}