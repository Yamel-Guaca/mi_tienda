<?php
// public/wompi_webhook.php - Webhook oficial de Wompi con validación SHA256 e inventario
declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';
$wompiCfg = require __DIR__ . '/../includes/wompi_config.php';

$rawInput = file_get_contents('php://input');
$event    = json_decode((string)$rawInput, true);

if (!$event || ($event['event'] ?? '') !== 'transaction.updated') {
    http_response_code(400);
    echo 'Evento no válido';
    exit;
}

// =========================================================================
// 1. VALIDACIÓN DE FIRMA CRIPTOGRÁFICA (SHA256) DE WOMPI
// =========================================================================
$eventsSecret = trim((string)($wompiCfg['events_secret'] ?? ''));
$checksumSent = (string)($_SERVER['HTTP_X_EVENT_CHECKSUM'] ?? ($event['signature']['checksum'] ?? ''));
$properties   = $event['signature']['properties'] ?? [];
$timestamp    = (string)($event['timestamp'] ?? '');

if ($eventsSecret !== '' && !empty($properties) && $checksumSent !== '') {
    $concatValues = '';
    foreach ($properties as $propPath) {
        $parts = explode('.', (string)$propPath);
        $val   = $event['data'] ?? [];
        foreach ($parts as $part) {
            $val = $val[$part] ?? '';
        }
        $concatValues .= (string)$val;
    }
    $concatValues .= $timestamp . $eventsSecret;
    $expectedChecksum = hash('sha256', $concatValues);

    if (!hash_equals($expectedChecksum, $checksumSent)) {
        error_log('Wompi webhook: firma inválida detectada.');
        http_response_code(401);
        echo 'Firma no autorizada';
        exit;
    }
}

$transaction   = $event['data']['transaction'] ?? null;
if (!$transaction) {
    http_response_code(400);
    echo 'Transacción vacía';
    exit;
}

$status        = (string)($transaction['status'] ?? '');
$wompiTxId     = (string)($transaction['id'] ?? '');
$paymentLinkId = (string)($transaction['payment_link_id'] ?? '');
$reference     = (string)($transaction['reference'] ?? '');

try {
    $pdo = DB::getConnection();
    $pdo->beginTransaction();

    // Buscar la orden por payment_link_id (principal) o por ID numérico en reference
    $order = null;
    if ($paymentLinkId !== '') {
        $stmtFind = $pdo->prepare("SELECT * FROM orders WHERE wompi_link_id = ? LIMIT 1 FOR UPDATE");
        $stmtFind->execute([$paymentLinkId]);
        $order = $stmtFind->fetch(PDO::FETCH_ASSOC);
    }

    if (!$order && $reference !== '') {
        if (preg_match('/(\d+)/', $reference, $m)) {
            $stmtFindRef = $pdo->prepare("SELECT * FROM orders WHERE id = ? LIMIT 1 FOR UPDATE");
            $stmtFindRef->execute([(int)$m[1]]);
            $order = $stmtFindRef->fetch(PDO::FETCH_ASSOC);
        }
    }

    if (!$order) {
        $pdo->rollBack();
        error_log("Wompi webhook: orden no encontrada (link={$paymentLinkId}, ref={$reference})");
        http_response_code(200); // Responder 200 para evitar reintentos infinitos de Wompi
        echo 'Orden no localizada';
        exit;
    }

    $orderId  = (int)$order['id'];
    $branchId = (int)($order['branch_id'] ?? 1);

    if ($status === 'APPROVED') {
        // Idempotencia: solo descontar inventario si aún no estaba marcada como pagada
        if (($order['status'] ?? '') !== 'pagado') {
            $stmtUpd = $pdo->prepare("
                UPDATE orders 
                SET status = 'pagado', payment_reference = ? 
                WHERE id = ?
            ");
            $stmtUpd->execute([$wompiTxId, $orderId]);

            // Descontar unidades vendidas del inventario de la sucursal de despacho
            $stmtItems = $pdo->prepare("SELECT product_id, quantity FROM order_items WHERE order_id = ?");
            $stmtItems->execute([$orderId]);
            $orderItems = $stmtItems->fetchAll(PDO::FETCH_ASSOC);

            $stmtDecBranch = $pdo->prepare("
                UPDATE inventory 
                SET quantity = GREATEST(0, quantity - ?) 
                WHERE product_id = ? AND branch_id = ?
            ");
            $stmtCheckBranch = $pdo->prepare("SELECT quantity FROM inventory WHERE product_id = ? AND branch_id = ? LIMIT 1");
            $stmtDecAny = $pdo->prepare("
                UPDATE inventory 
                SET quantity = GREATEST(0, quantity - ?) 
                WHERE product_id = ? AND quantity > 0 
                ORDER BY quantity DESC LIMIT 1
            ");

            foreach ($orderItems as $oi) {
                $prodId = (int)$oi['product_id'];
                $qty    = (float)$oi['quantity'];

                $stmtCheckBranch->execute([$prodId, $branchId]);
                $branchQty = $stmtCheckBranch->fetchColumn();

                if ($branchQty !== false && (float)$branchQty >= $qty) {
                    $stmtDecBranch->execute([$qty, $prodId, $branchId]);
                } else {
                    $stmtDecAny->execute([$qty, $prodId]);
                }
            }
        }
    } elseif (in_array($status, ['DECLINED', 'VOIDED', 'ERROR'], true)) {
        if (($order['status'] ?? '') === 'pendiente') {
            $stmtRej = $pdo->prepare("
                UPDATE orders 
                SET status = 'rechazado', payment_reference = ? 
                WHERE id = ?
            ");
            $stmtRej->execute([$wompiTxId, $orderId]);
        }
    }

    $pdo->commit();
    http_response_code(200);
    echo 'OK';
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Wompi webhook error: ' . $e->getMessage());
    http_response_code(500);
    echo 'Error interno';
}