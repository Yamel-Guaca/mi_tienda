<?php
// api/webhook_sms.php
header('Content-Type: application/json');
require_once __DIR__ . '/../includes/db.php';

$TOKEN_SECRETO = 'CLAVE_SEGURA_POS_2026';

$input = json_decode(file_get_contents('php://input'), true) ?: [];

// Lee el token desde la URL (?token=...) o desde el cuerpo JSON/POST
$token = $_GET['token'] ?? $input['token'] ?? $_POST['token'] ?? '';

// Lee el mensaje desde "text" (Sms Forwarder) o "mensaje"
$mensaje = trim($input['text'] ?? $input['mensaje'] ?? $_POST['mensaje'] ?? '');

if ($token !== $TOKEN_SECRETO) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Token inválido']);
    exit;
}

// Regex exacta para el formato de SMS Bancolombia
$regex = '/recibiste una transferencia de (.+?) por \$([\d,]+\.\d{2}) en tu cuenta (\*\d+).*? el (\d{2}\/\d{2}\/\d{2}) a las (\d{2}:\d{2})/i';

if (!preg_match($regex, $mensaje, $matches)) {
    // Devolvemos HTTP 200 aunque no coincida el texto para que el botón TEST de la app no marque error de red
    echo json_encode(['success' => false, 'error' => 'Formato de SMS no coincide', 'recibido' => $mensaje]);
    exit;
}

$remitente = trim($matches[1]);
$monto = (float) str_replace(',', '', $matches[2]);
$cuenta = $matches[3];
$fecha = $matches[4];
$hora = $matches[5];

try {
    $pdo = DB::getConnection();
    $stmt = $pdo->prepare("
        INSERT INTO bank_transfers (sender_name, amount, account_last4, transfer_date, transfer_time, raw_message, status)
        VALUES (?, ?, ?, ?, ?, ?, 'disponible')
    ");
    $stmt->execute([$remitente, $monto, $cuenta, $fecha, $hora, $mensaje]);

    echo json_encode(['success' => true, 'id' => $pdo->lastInsertId(), 'monto' => $monto]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}