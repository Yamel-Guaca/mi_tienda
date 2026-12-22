<?php
// public/process_order.php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../includes/db.php';
$wompiCfg = require __DIR__ . '/../includes/wompi_config.php';

try {
    $pdo = DB::getConnection();
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Error de conexión a la base de datos']);
    exit;
}

// Asegurar columna wompi_link_id en orders si aún no existe
try {
    $colCheck = $pdo->query("SHOW COLUMNS FROM orders LIKE 'wompi_link_id'")->fetch(PDO::FETCH_ASSOC);
    if (!$colCheck) {
        $pdo->exec("ALTER TABLE orders ADD COLUMN wompi_link_id VARCHAR(100) NULL AFTER payment_method");
    }
} catch (Throwable $e) {
    error_log('orders wompi_link_id check: ' . $e->getMessage());
}

$input = file_get_contents('php://input');
$data  = json_decode($input, true);

if (!$data || empty($data['items']) || !is_array($data['items']) || empty($data['customer'])) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Datos de pedido incompletos']);
    exit;
}

$cust  = $data['customer'];
$items = $data['items'];

$custName    = mb_substr(trim((string)($cust['name'] ?? '')), 0, 150, 'UTF-8');
$custEmail   = mb_substr(trim((string)($cust['email'] ?? '')), 0, 150, 'UTF-8');
$custDocType = mb_substr(trim((string)($cust['doc_type'] ?? 'CC')), 0, 20, 'UTF-8');
$custDocNum  = mb_substr(trim((string)($cust['doc_num'] ?? '')), 0, 40, 'UTF-8');
$custPhone   = mb_substr(trim((string)($cust['phone'] ?? '')), 0, 30, 'UTF-8');
$custAddress = mb_substr(trim((string)($cust['address'] ?? '')), 0, 255, 'UTF-8');

if ($custName === '' || !filter_var($custEmail, FILTER_VALIDATE_EMAIL) || $custPhone === '' || $custAddress === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Por favor completa todos los datos de contacto y envío correctamente.']);
    exit;
}

// --- REVISIÓN RIGUROSA DE PRECIOS Y STOCK DESDE LA BASE DE DATOS ---
$totalCalculado = 0.0;
$itemsValidados = [];

$stmtProd = $pdo->prepare("
    SELECT p.id, p.name, COALESCE(NULLIF(p.price_unit, 0), p.price, 0) AS price,
           COALESCE((SELECT SUM(quantity) FROM inventory WHERE product_id = p.id), 0) AS total_stock
    FROM products p
    WHERE p.id = ? AND p.active = 1 AND p.visible_web = 1
");
$stmtTier = $pdo->prepare("SELECT price, unit_label FROM product_prices WHERE id = ? AND product_id = ?");

foreach ($items as $item) {
    $pId = (int)($item['id'] ?? 0);
    $qty = max(1, (int)($item['qty'] ?? 1));

    $stmtProd->execute([$pId]);
    $prodBD = $stmtProd->fetch(PDO::FETCH_ASSOC);

    if (!$prodBD) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Uno de los productos del carrito ya no está disponible.']);
        exit;
    }

    if ((float)$prodBD['total_stock'] < $qty) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error'   => "Stock insuficiente para \"{$prodBD['name']}\" (disponible: " . (int)$prodBD['total_stock'] . ")."
        ]);
        exit;
    }

    $realPrice = (float)$prodBD['price'];
    $itemTitle = $prodBD['name'];

    if (!empty($item['tier_id'])) {
        $tierId = (int)$item['tier_id'];
        $stmtTier->execute([$tierId, $pId]);
        $tierBD = $stmtTier->fetch(PDO::FETCH_ASSOC);
        if ($tierBD) {
            $realPrice = (float)$tierBD['price'];
            $itemTitle .= " (" . $tierBD['unit_label'] . ")";
        }
    }

    $subtotal = $realPrice * $qty;
    $totalCalculado += $subtotal;

    $itemsValidados[] = [
        'id'       => $pId,
        'name'     => $itemTitle,
        'price'    => $realPrice,
        'qty'      => $qty,
        'subtotal' => $subtotal
    ];
}

// --- CÁLCULO DE ENVÍO Y SEDE DE DESPACHO SEGÚN MODALIDAD ELEGIDA ---
$deliveryMode     = (string)($data['delivery_mode'] ?? 'pickup_danubio');
$dispatchBranchId = (int)($wompiCfg['dispatch_branch'] ?? 1);
$shippingFee      = 0.0;

if ($deliveryMode === 'pickup_veredita') {
    // Buscar dinámicamente el ID de la sucursal Veredita si existe en branches
    try {
        $stmtBr = $pdo->query("SELECT id FROM branches WHERE active = 1 AND name LIKE '%Veredita%' LIMIT 1");
        $vereditaId = $stmtBr->fetchColumn();
        if ($vereditaId) {
            $dispatchBranchId = (int)$vereditaId;
        }
    } catch (Throwable $e) {}
} elseif ($deliveryMode === 'domicilio_soacha') {
    $shippingFee = ($totalCalculado >= 80000) ? 0.0 : 5000.0;
} elseif ($deliveryMode === 'envio_bogota') {
    $shippingFee = 10000.0;
}

$totalCalculado += $shippingFee;
$amountInCents   = (int)round($totalCalculado * 100);

if ($amountInCents < 150000) { // Wompi exige mínimo $1.500 COP (150000 centavos)
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'El monto mínimo para pagos en línea es de $1.500 COP.']);
    exit;
}

try {
    $pdo->beginTransaction();

    $stmtOrder = $pdo->prepare("
        INSERT INTO orders 
        (branch_id, customer_name, customer_email, customer_doc_type, customer_doc_num, customer_phone, customer_address, total, status, fulfillment_status, payment_method) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'pendiente', 'pendiente', 'Wompi')
    ");
    $stmtOrder->execute([
        $dispatchBranchId,
        $custName,
        $custEmail,
        $custDocType,
        $custDocNum,
        $custPhone,
        $custAddress,
        $totalCalculado
    ]);

    $orderId = (int)$pdo->lastInsertId();

    $stmtItem = $pdo->prepare("
        INSERT INTO order_items (order_id, product_id, product_name, unit_price, quantity, subtotal) 
        VALUES (?, ?, ?, ?, ?, ?)
    ");

    foreach ($itemsValidados as $item) {
        $stmtItem->execute([$orderId, $item['id'], $item['name'], $item['price'], $item['qty'], $item['subtotal']]);
    }

    // Registrar también el costo de envío en order_items si aplica (sin llave foránea rota)
    if ($shippingFee > 0) {
        $shippingLabel = ($deliveryMode === 'domicilio_soacha')
            ? 'Costo Domicilio Soacha'
            : 'Costo Envío Bogotá / Alrededores';
        try {
            $stmtItem->execute([$orderId, null, $shippingLabel, $shippingFee, 1, $shippingFee]);
        } catch (Throwable $e) {
            // Si product_id no acepta NULL en BD, el total de orders ya incluye $shippingFee para Wompi
        }
    }

    // Petición a Wompi para crear el link de pago único
    $baseApi = ($wompiCfg['env'] === 'sandbox')
        ? 'https://sandbox.wompi.co/v1/payment_links'
        : 'https://production.wompi.co/v1/payment_links';

    $redirectBase = rtrim((string)$wompiCfg['redirect_url'], '?&');
    $redirectUrl  = $redirectBase . (str_contains($redirectBase, '?') ? '&' : '?') . 'order_id=' . $orderId;

    $payload = [
        'name'            => 'Pedido #' . $orderId . ' - Plásticos y Desechables Fress-Bolsa',
        'description'     => 'Compra tienda virtual - Orden #' . $orderId,
        'single_use'      => true,
        'collect_shipping'=> false,
        'currency'        => 'COP',
        'amount_in_cents' => $amountInCents,
        'redirect_url'    => $redirectUrl
    ];

    $ch = curl_init($baseApi);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . trim((string)$wompiCfg['private_key'])
    ]);

    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($ch);
    curl_close($ch);

    $responseData = json_decode((string)$response, true);

    if ($httpCode === 201 && !empty($responseData['data']['id'])) {
        $wompiLinkId = (string)$responseData['data']['id'];

        // Vincular el ID del link de Wompi con nuestra orden
        $stmtLink = $pdo->prepare("UPDATE orders SET wompi_link_id = ? WHERE id = ?");
        $stmtLink->execute([$wompiLinkId, $orderId]);

        $pdo->commit();

        echo json_encode([
            'success'     => true,
            'payment_url' => 'https://checkout.wompi.co/l/' . $wompiLinkId,
            'order_id'    => $orderId
        ]);
    } else {
        $pdo->rollBack();
        error_log("Wompi link error ({$httpCode}): {$curlErr} | {$response}");
        echo json_encode(['success' => false, 'error' => 'No se pudo generar el enlace con Wompi. Intenta nuevamente.']);
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('process_order exception: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Error interno procesando la orden']);
}