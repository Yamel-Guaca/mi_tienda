<?php
// admin/invoice_print.php
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

// Exigir sesión iniciada de Administrador (1) o Cajero (3)
require_role([1, 2, 3]);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Cabeceras de seguridad HTTP
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

$pdo = DB::getConnection();

$userRole        = (int)($_SESSION['user']['role_id'] ?? $_SESSION['role_id'] ?? 3);
$currentBranchId = (int)($_SESSION['branch_id'] ?? 0);
$isAdmin         = ($userRole === 1);

if (!$isAdmin && $currentBranchId <= 0) {
    http_response_code(403);
    exit('No hay sucursal asignada en la sesión.');
}

// Validar que la URL del logotipo sea segura (ruta relativa o http/https)
function safeMediaUrl(?string $url): string {
    $url = trim((string)$url);
    if ($url === '') return '';
    if (preg_match('#^(https?://|/)#i', $url) || !preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
        return $url;
    }
    return '';
}

// --- Sincronización de Zona Horaria ---
date_default_timezone_set('America/Bogota'); 

$fecha = new DateTime();
$offset = $fecha->format('P');

try {
    $stmtTz = $pdo->prepare("SET time_zone = ?");
    $stmtTz->execute([$offset]);
} catch (Exception $e) {}

// --- Cargar configuración de la empresa desde settings si existe ---
$company = [
    'name'    => 'Mi Negocio S.A.',
    'nit'     => '900123456-7',
    'address' => 'Cll 123 #45-67',
    'legend'  => 'Factura de venta. Conserve este comprobante.',
    'logo'    => '',
    'phone'   => ''
];

try {
    $stmtSet = $pdo->prepare("SELECT `key`, `value` FROM settings WHERE `key` IN ('company_name','company_nit','company_address','company_legend','company_logo','company_phone')");
    $stmtSet->execute();
    $rows = $stmtSet->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        switch ($r['key']) {
            case 'company_name': $company['name'] = $r['value']; break;
            case 'company_nit': $company['nit'] = $r['value']; break;
            case 'company_address': $company['address'] = $r['value']; break;
            case 'company_legend': $company['legend'] = $r['value']; break;
            case 'company_logo': $company['logo'] = $r['value']; break;
            case 'company_phone': $company['phone'] = $r['value']; break;
        }
    }
} catch (Exception $e) {}

// Parámetros
$sessionId  = isset($_GET['session_id']) ? intval($_GET['session_id']) : 0;
$orderId    = isset($_GET['order_id']) ? intval($_GET['order_id']) : 0;
$gastoId    = isset($_GET['gasto_id']) ? intval($_GET['gasto_id']) : 0;
$purchaseId = isset($_GET['purchase_id']) ? intval($_GET['purchase_id']) : 0;

if ($sessionId <= 0 && $orderId <= 0 && $gastoId <= 0 && $purchaseId <= 0) {
    http_response_code(400);
    exit('Documento no especificado.');
}

$cart = [];
$invoiceData = [
    'number'           => date('YmdHis'),
    'date'             => date('Y-m-d H:i:s'),
    'cashier'          => $_SESSION['user']['name'] ?? 'Cajero',
    'customer_name'    => 'Consumidor Final',
    'customer_doc_type'=> 'CC',
    'customer_doc_num' => '222222222222',
    'customer_phone'   => '',
    'customer_email'   => '',
    'customer_address' => ''
];

$branchIdForQr = null;

/* ===========================================================
   BLOQUE: Reimprimir Gasto
   =========================================================== */
if ($gastoId > 0) {
    $stmt = $pdo->prepare("
        SELECT g.*, u.name AS usuario_nombre, b.name AS branch_name
        FROM gastos g
        LEFT JOIN users u ON u.id = g.usuario_id
        LEFT JOIN branches b ON b.id = g.branch_id
        WHERE g.id = ?
        LIMIT 1
    ");
    $stmt->execute([$gastoId]);
    $g = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$g) {
        http_response_code(404);
        exit('Gasto no encontrado.');
    }

    if (!$isAdmin && (int)($g['branch_id'] ?? 0) !== $currentBranchId) {
        http_response_code(403);
        exit('Acceso denegado.');
    }

    if (!empty($g['branch_id'])) {
        try {
            $stmtBranchG = $pdo->prepare("SELECT * FROM branches WHERE id = ? LIMIT 1");
            $stmtBranchG->execute([(int)$g['branch_id']]);
            $branchForGasto = $stmtBranchG->fetch(PDO::FETCH_ASSOC);
            if ($branchForGasto) {
                $company['name']    = $branchForGasto['name'] ?? $company['name'];
                $company['nit']     = $branchForGasto['nit'] ?? $company['nit'];
                $company['address'] = $branchForGasto['address'] ?? $company['address'];
                $company['phone']   = $branchForGasto['phone'] ?? $company['phone'];
                $company['logo']    = $branchForGasto['company_logo'] ?? $company['logo'];
                $company['legend']  = $branchForGasto['invoice_legend'] ?? $company['legend'];
            }
        } catch (Exception $e) {}
    }

    $logoSafe = safeMediaUrl($company['logo']);
    $fmt = function($v){ return '$' . number_format(floatval($v), 0, ",", "."); };

    ob_start();
    ?>
    <!doctype html>
    <html lang="es">
    <head>
      <meta charset="utf-8">
      <title>Reimpresión Gasto #<?= htmlspecialchars((string)$g['id']) ?></title>
      <style>
        body{font-family:monospace;font-size:12px;color:#000;font-weight:700;margin:0;padding:10px;}
        .ticket{max-width:320px;margin:0 auto;}
        .row{display:flex;justify-content:space-between;margin:4px 0;}
        .label{font-weight:bold;}
        .value{text-align:right;}
        .sep{border-top:1px dashed #000;margin:6px 0;}
        .center{text-align:center;font-weight:bold;}
        .no-print{display:block;}
        @media print {.no-print{display:none}}
      </style>
    </head>
    <body>
      <div class="ticket">
        <?php if ($logoSafe !== ''): ?>
          <div style="text-align:center;margin-bottom:6px;"><img src="<?= htmlspecialchars($logoSafe) ?>" alt="Logo" style="max-width:160px;max-height:60px;"></div>
        <?php endif; ?>
        <div class="center" style="font-weight:900;font-size:14px;"><?= htmlspecialchars($company['name']) ?></div>
        <div class="center" style="font-weight:900;font-size:11px;">NIT: <?= htmlspecialchars($company['nit']) ?></div>
        <div class="center" style="font-weight:900;font-size:11px;"><?= htmlspecialchars($company['address']) ?></div>
        <?php if (!empty($company['phone'])): ?>
          <div class="center" style="font-weight:900;font-size:11px;">Tel: <?= htmlspecialchars($company['phone']) ?></div>
        <?php endif; ?>

        <div class="sep"></div>

        <div class="center">Reimpresión de Gasto</div>
        <div class="row"><div class="label">ID</div><div class="value"><?= htmlspecialchars((string)$g['id']) ?></div></div>
        <div class="row"><div class="label">Usuario</div><div class="value"><?= htmlspecialchars((string)($g['usuario_nombre'] ?? '')) ?></div></div>
        <div class="row"><div class="label">Sucursal</div><div class="value"><?= htmlspecialchars((string)($g['branch_name'] ?? '')) ?></div></div>
        <div class="row"><div class="label">Fecha</div><div class="value"><?= htmlspecialchars(trim(($g['fecha'] ?? '').' '.($g['hora'] ?? ''))) ?></div></div>
        <div class="row"><div class="label">Valor</div><div class="value"><?= $fmt($g['valor'] ?? 0) ?></div></div>
        <div class="row"><div class="label">Descripción</div><div class="value"><?= htmlspecialchars((string)($g['descripcion'] ?? '')) ?></div></div>
        <?php if (!empty($g['referencia'])): ?>
        <div class="row"><div class="label">Referencia</div><div class="value"><?= htmlspecialchars((string)$g['referencia']) ?></div></div>
        <?php endif; ?>
        <?php if (!empty($g['anulado'])): ?>
        <div class="sep"></div>
        <div class="center" style="color:#b00020; font-size:14px; border:2px solid #b00020; padding:4px;">*** GASTO ANULADO ***</div>
        <?php endif; ?>
        <div class="sep"></div>
        <div class="center">Gracias</div>
        <div style="margin-top:10px;text-align:center;" class="no-print">
          <button onclick="window.print()">Imprimir</button>
          <button onclick="window.close()">Cerrar</button>
        </div>
      </div>
    </body>
    </html>
    <?php
    $html_gasto = ob_get_clean();

    try {
        $stmtSaveG = $pdo->prepare("UPDATE gastos SET printed_invoice_html = ?, printed_at = NOW() WHERE id = ?");
        $stmtSaveG->execute([$html_gasto, $gastoId]);
    } catch (Exception $e) {}

    echo $html_gasto;
    exit;
}

/* ===========================================================
   BLOQUE: Reimprimir / Imprimir Compra a Proveedor
   =========================================================== */
if ($purchaseId > 0) {
    $stmtP = $pdo->prepare("
        SELECT p.*, 
               u.name AS usuario_nombre, 
               b.name AS branch_name,
               COALESCE(p.provider_name, 'Proveedor General') AS supplier_name
        FROM purchases p
        LEFT JOIN users u ON u.id = p.user_id
        LEFT JOIN branches b ON b.id = p.branch_id
        WHERE p.id = ?
        LIMIT 1
    ");
    $stmtP->execute([$purchaseId]);
    $pur = $stmtP->fetch(PDO::FETCH_ASSOC);

    if (!$pur) {
        http_response_code(404);
        exit('Compra a proveedor no encontrada.');
    }

    if (!$isAdmin && (int)($pur['branch_id'] ?? 0) !== $currentBranchId) {
        http_response_code(403);
        exit('Acceso denegado.');
    }

    if (!empty($pur['branch_id'])) {
        try {
            $stmtBranchP = $pdo->prepare("SELECT * FROM branches WHERE id = ? LIMIT 1");
            $stmtBranchP->execute([(int)$pur['branch_id']]);
            $branchForPurchase = $stmtBranchP->fetch(PDO::FETCH_ASSOC);
            if ($branchForPurchase) {
                $company['name']    = $branchForPurchase['name'] ?? $company['name'];
                $company['nit']     = $branchForPurchase['nit'] ?? $company['nit'];
                $company['address'] = $branchForPurchase['address'] ?? $company['address'];
                $company['phone']   = $branchForPurchase['phone'] ?? $company['phone'];
                $company['logo']    = $branchForPurchase['company_logo'] ?? $company['logo'];
                $company['legend']  = $branchForPurchase['invoice_legend'] ?? $company['legend'];
            }
        } catch (Exception $e) {}
    }

    $purchaseItems = [];
    try {
        $stmtPI = $pdo->prepare("
            SELECT pi.*, 
                   COALESCE(prod.name, CONCAT('Producto #', pi.product_id)) AS item_name
            FROM purchase_items pi
            LEFT JOIN products prod ON prod.id = pi.product_id
            WHERE pi.purchase_id = ?
        ");
        $stmtPI->execute([$purchaseId]);
        $purchaseItems = $stmtPI->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $purchaseItems = [];
    }

    $logoSafe = safeMediaUrl($company['logo']);
    $fmt = function($v){ return '$' . number_format(floatval($v), 0, ",", "."); };

    ob_start();
    ?>
    <!doctype html>
    <html lang="es">
    <head>
      <meta charset="utf-8">
      <title>Comprobante de Compra #<?= htmlspecialchars((string)$pur['id']) ?></title>
      <style>
        body{font-family:monospace;font-size:12px;color:#000;font-weight:700;margin:0;padding:10px;}
        .ticket{max-width:320px;margin:0 auto;}
        .row{display:flex;justify-content:space-between;margin:4px 0;}
        .label{font-weight:bold;}
        .value{text-align:right;}
        .sep{border-top:1px dashed #000;margin:6px 0;}
        .center{text-align:center;font-weight:bold;}
        .items{width:100%;border-collapse:collapse;margin-top:6px;font-weight:700;color:#000;}
        .items td{padding:2px 0;vertical-align:top;font-weight:700;color:#000;}
        .no-print{display:block;}
        @media print {.no-print{display:none}}
      </style>
    </head>
    <body>
      <div class="ticket">
        <?php if ($logoSafe !== ''): ?>
          <div style="text-align:center;margin-bottom:6px;"><img src="<?= htmlspecialchars($logoSafe) ?>" alt="Logo" style="max-width:160px;max-height:60px;"></div>
        <?php endif; ?>
        <div class="center" style="font-weight:900;font-size:14px;"><?= htmlspecialchars($company['name']) ?></div>
        <div class="center" style="font-weight:900;font-size:11px;">NIT: <?= htmlspecialchars($company['nit']) ?></div>
        <div class="center" style="font-weight:900;font-size:11px;"><?= htmlspecialchars($company['address']) ?></div>
        <?php if (!empty($company['phone'])): ?>
          <div class="center" style="font-weight:900;font-size:11px;">Tel: <?= htmlspecialchars($company['phone']) ?></div>
        <?php endif; ?>

        <div class="sep"></div>

        <div class="center" style="font-size:13px;">COMPRA A PROVEEDOR</div>
        <div class="row"><div class="label">Compra #</div><div class="value"><?= htmlspecialchars((string)$pur['id']) ?></div></div>
        <div class="row"><div class="label">Fecha</div><div class="value"><?= htmlspecialchars((string)($pur['purchase_date'] ?? $pur['created_at'] ?? date('Y-m-d'))) ?></div></div>
        <div class="row"><div class="label">Usuario</div><div class="value"><?= htmlspecialchars((string)($pur['usuario_nombre'] ?? 'N/A')) ?></div></div>
        <div class="row"><div class="label">Proveedor</div><div class="value"><?= htmlspecialchars((string)$pur['supplier_name']) ?></div></div>
        <?php if (!empty($pur['invoice_number'])): ?>
        <div class="row"><div class="label">Fact. Ref.</div><div class="value"><?= htmlspecialchars((string)$pur['invoice_number']) ?></div></div>
        <?php endif; ?>

        <div class="sep"></div>

        <?php if (!empty($purchaseItems)): ?>
        <table class="items" style="font-size:10px;">
            <tbody>
            <?php foreach ($purchaseItems as $pi): 
                $qty = floatval($pi['total_units'] ?? $pi['qty_purchased'] ?? 1);
                $unit = floatval($pi['unit_cost'] ?? 0);
                $lineTotal = floatval($pi['line_total'] ?? ($qty * $unit));
                $rawName = (string)($pi['item_name'] ?? 'Producto');
                $nameShort = htmlspecialchars((mb_strlen($rawName) > 28) ? mb_substr($rawName, 0, 25) . '...' : $rawName);
            ?>
                <tr>
                    <td><?= $qty ?>x</td>
                    <td><?= $nameShort ?></td>
                    <td style="text-align:right;"><?= $fmt($lineTotal) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="sep"></div>
        <?php endif; ?>

        <div class="row" style="font-size:13px;"><div class="label">TOTAL COMPRA</div><div class="value"><?= $fmt($pur['total_amount'] ?? 0) ?></div></div>

        <div class="sep"></div>
        <div class="center">Registro de Entrada de Inventario</div>
        <div style="margin-top:10px;text-align:center;" class="no-print">
          <button onclick="window.print()">Imprimir</button>
          <button onclick="window.close()">Cerrar</button>
        </div>
      </div>
      <script>setTimeout(function(){try{window.close();}catch(e){}},60000);</script>
    </body>
    </html>
    <?php
    $html_purchase = ob_get_clean();

    try {
        $stmtSaveP = $pdo->prepare("UPDATE purchases SET printed_invoice_html = ?, printed_at = NOW() WHERE id = ?");
        $stmtSaveP->execute([$html_purchase, $purchaseId]);
    } catch (Exception $e) {}

    echo $html_purchase;
    exit;
}

/* ===========================================================
   BLOQUE: Reporte de Cierre de Caja
   =========================================================== */
$closureId = $sessionId;
if ($closureId > 0) {
    $stmt = $pdo->prepare("
      SELECT c.*, u.name AS user_name, b.name AS branch_name
      FROM cash_sessions c
      LEFT JOIN users u ON u.id = c.user_id
      LEFT JOIN branches b ON b.id = c.branch_id
      WHERE c.id = ?
      LIMIT 1
    ");
    $stmt->execute([$closureId]);
    $c = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$c) {
        http_response_code(404);
        exit('Cierre no encontrado.');
    }

    if (!$isAdmin && (int)($c['branch_id'] ?? 0) !== $currentBranchId) {
        http_response_code(403);
        exit('Acceso denegado.');
    }

    $opening_at = $c['opened_at'] ?? $c['opening_at'] ?? $c['created_at'] ?? date('Y-m-d H:i:s');
    $closing_at = $c['closed_at'] ?? $c['updated_at'] ?? date('Y-m-d H:i:s');

    if (!empty($c['branch_id'])) {
        try {
            $stmtBranchC = $pdo->prepare("SELECT * FROM branches WHERE id = ? LIMIT 1");
            $stmtBranchC->execute([(int)$c['branch_id']]);
            $branchForClosure = $stmtBranchC->fetch(PDO::FETCH_ASSOC);
            if ($branchForClosure) {
                $company['name']    = $branchForClosure['name'] ?? $company['name'];
                $company['nit']     = $branchForClosure['nit'] ?? $company['nit'];
                $company['address'] = $branchForClosure['address'] ?? $company['address'];
                $company['phone']   = $branchForClosure['phone'] ?? $company['phone'];
                $company['logo']    = $branchForClosure['company_logo'] ?? $company['logo'];
                $company['legend']  = $branchForClosure['invoice_legend'] ?? $company['legend'];
            }
        } catch (Exception $e) {}
    }

    $stmt = $pdo->prepare("
      SELECT COALESCE(SUM(total),0) FROM orders
      WHERE branch_id = ? AND status != 'cancelado' AND created_at BETWEEN ? AND ?
    ");
    $stmt->execute([(int)$c['branch_id'], $opening_at, $closing_at]);
    $sales_total = floatval($stmt->fetchColumn());

    // --- FILTRADO CORREGIDO: EXCLUYE EFECTIVO Y FACTURAS CANCELADAS/ANULADAS ---
    // Nota: p.amount contiene exactamente el valor aplicado a la venta (sin el pico devuelto)
    $stmt = $pdo->prepare("
      SELECT COALESCE(SUM(p.amount),0) FROM payments p
      INNER JOIN orders o ON o.id = p.order_id
      WHERE o.branch_id = ? 
        AND LOWER(p.method) != 'efectivo' 
        AND p.status = 'completado' 
        AND o.status != 'cancelado'
        AND o.created_at BETWEEN ? AND ?
    ");
    $stmt->execute([(int)$c['branch_id'], $opening_at, $closing_at]);
    $sales_virtual = floatval($stmt->fetchColumn());

    // --- VUELTOS ENTREGADOS EN EFECTIVO POR PICOS DE TRANSFERENCIAS ---
    $stmt = $pdo->prepare("
      SELECT COALESCE(SUM(p.change_given),0) FROM payments p
      INNER JOIN orders o ON o.id = p.order_id
      WHERE o.branch_id = ? 
        AND LOWER(p.method) != 'efectivo' 
        AND p.status = 'completado' 
        AND o.status != 'cancelado'
        AND o.created_at BETWEEN ? AND ?
    ");
    $stmt->execute([(int)$c['branch_id'], $opening_at, $closing_at]);
    $virtual_cash_change = floatval($stmt->fetchColumn());

    // --- FILTRADO: EXCLUIR GASTOS ADMINISTRATIVOS ---
    $stmt = $pdo->prepare("
      SELECT COALESCE(SUM(valor),0) 
      FROM gastos g
      WHERE g.branch_id = ? 
        AND CONCAT(g.fecha, ' ', g.hora) BETWEEN ? AND ?
        AND COALESCE(g.anulado, 0) = 0
        AND (g.tipo IS NULL OR g.tipo != 'administrativo')
    ");
    $stmt->execute([(int)$c['branch_id'], $opening_at, $closing_at]);
    $sales_expenses = floatval($stmt->fetchColumn());

    // --- Consulta de Compras durante la Sesión (sincronizada por created_at) ---
    $stmt = $pdo->prepare("
      SELECT COALESCE(SUM(total_amount),0) 
      FROM purchases
      WHERE branch_id = ? 
        AND created_at BETWEEN ? AND ?
    ");
    $stmt->execute([(int)$c['branch_id'], $opening_at, $closing_at]);
    $sales_purchases = floatval($stmt->fetchColumn());

    $opening_amount = floatval($c['opening_amount'] ?? 0);
    $closing_amount = floatval($c['closing_amount'] ?? 0);
    $withdraw_amount = $closing_amount - $opening_amount;

    $width = (isset($_GET['width']) && intval($_GET['width']) === 80) ? '80mm' : '58mm';
    $fmt = function($v){ return '$' . number_format(floatval($v), 0, ",", "."); };
    $opening_display = htmlspecialchars($opening_at);
    $closing_display = htmlspecialchars($closing_at);
    $logoSafe = safeMediaUrl($company['logo']);

    // --- FÓRMULA DE DIFERENCIA ---
    $difference = $withdraw_amount + $sales_virtual + $sales_expenses + $sales_purchases - $sales_total;

    ob_start();
    ?>
    <!doctype html>
    <html lang="es">
    <head>
      <meta charset="utf-8">
      <title>Reporte de Cierre - Caja #<?= htmlspecialchars((string)$c['id']) ?></title>
      <meta name="viewport" content="width=device-width,initial-scale=1">
      <style>
        :root { --pad:8px; --small:11px; --mono: "Courier New", Courier, monospace; }
        html,body{margin:0;padding:0;background:#fff;color:#000;font-family:var(--mono);font-size:12px;font-weight:700;}
        .ticket{width:100%;max-width:320px;padding:var(--pad);box-sizing:border-box;font-weight:700;}
        @media print { body{width:<?= $width ?>;} .no-print{display:none;} }

        .title{font-weight:900;text-align:center;font-size:14px;margin-bottom:6px;color:#000;}
        .subtitle{font-weight:800;font-size:12px;text-align:center;margin-bottom:6px;color:#000;}

        .sep{border-top:1px dashed #000;margin:8px 0;}
        .row{display:flex;justify-content:space-between;align-items:flex-start;margin:4px 0;line-height:1.25;font-weight:700;color:#000;}
        .label{flex:1;color:#000;font-size:12px;font-weight:700;}
        .value{flex:1;text-align:right;font-weight:900;color:#000;}
        .small{font-size:var(--small);color:#000;font-weight:900;}

        .meta{display:flex;flex-direction:column;gap:2px;font-size:11px;color:#000;margin-top:6px;font-weight:900;}

        .wrap{white-space:normal;word-break:break-word;font-weight:700;color:#000;}
        .center{ text-align:center;font-weight:800;color:#000; }

        .thanks{margin-top:10px;text-align:center;font-size:12px;font-weight:700;color:#000;}
        .no-print{margin-top:10px;text-align:center;}
        button{padding:8px 12px;border-radius:6px;border:0;background:#0078d4;color:#fff;cursor:pointer;font-weight:700;}
      </style>
    </head>
    <body>
      <div class="ticket">
        <?php if ($logoSafe !== ''): ?>
          <div style="text-align:center;margin-bottom:6px;"><img src="<?= htmlspecialchars($logoSafe) ?>" alt="Logo" style="max-width:160px;max-height:60px;"></div>
        <?php endif; ?>
        <div class="title"><?= htmlspecialchars($company['name']) ?></div>
        <div class="subtitle small">NIT: <?= htmlspecialchars($company['nit']) ?><br><?= htmlspecialchars($company['address']) ?></div>
        <?php if (!empty($company['phone'])): ?>
          <div class="center small">Tel: <?= htmlspecialchars($company['phone']) ?></div>
        <?php endif; ?>

        <div class="sep"></div>

        <div class="title">Reporte de Cierre</div>
        <div class="subtitle">Caja #<?= htmlspecialchars((string)$c['id']) ?></div>

        <div class="row"><div class="label">Usuario</div><div class="value"><?= htmlspecialchars((string)($c['user_name'] ?? '')) ?></div></div>
        <div class="row"><div class="label">Sucursal</div><div class="value"><?= htmlspecialchars((string)($c['branch_name'] ?? '')) ?></div></div>

        <div class="sep"></div>

        <div class="row">
          <div class="label wrap">Apertura registrada</div>
          <div class="value"><?= $fmt($opening_amount) ?></div>
        </div>
        <div class="meta">
          <div class="small"><?= $opening_display ?></div>
        </div>

        <div class="row">
          <div class="label wrap">Cierre contado</div>
          <div class="value"><?= $fmt($closing_amount) ?></div>
        </div>
        <div class="meta">
          <div class="small"><?= $closing_display ?></div>
        </div>

        <div class="sep"></div>

        <div class="row"><div class="label">Valor a retirar</div><div class="value"><?= $fmt($withdraw_amount) ?></div></div>

        <div class="row"><div class="label">Ventas en la sesión</div><div class="value"><?= $fmt($sales_total) ?></div></div>
        <div class="row"><div class="label">Ventas electrónicas/no ef.</div><div class="value"><?= $fmt($sales_virtual) ?></div></div>
        <?php if ($virtual_cash_change > 0): ?>
        <div class="row"><div class="label small">↳ Vueltos transf. (efect.)</div><div class="value small">-<?= $fmt($virtual_cash_change) ?></div></div>
        <?php endif; ?>
        <div class="row"><div class="label">Gastos en la sesión</div><div class="value"><?= $fmt($sales_expenses) ?></div></div>
        <div class="row"><div class="label">Compras en la sesión</div><div class="value"><?= $fmt($sales_purchases) ?></div></div>

        <div class="sep"></div>

        <div class="row">
          <div class="label">Diferencia</div>
          <div class="value"><?= ($difference >= 0 ? '+' : '-') . $fmt(abs($difference)) ?></div>
        </div>

        <div class="thanks">Gracias</div>

        <div class="no-print">
          <div style="display:flex;gap:8px;justify-content:center;margin-top:10px;">
            <button onclick="window.print()">Imprimir</button>
            <button onclick="window.close()">Cerrar</button>
          </div>
        </div>
      </div>
    </body>
    </html>
    <?php

    $html = ob_get_clean();

    try {
        if (!empty($closureId) && $closureId > 0) {
            $stmtSave = $pdo->prepare("UPDATE cash_sessions SET printed_invoice_html = ?, printed_at = NOW() WHERE id = ?");
            $stmtSave->execute([$html, $closureId]);
        }
    } catch (Exception $e) {}

    echo $html;
    exit;
}

/* ===========================================================
   BLOQUE: Cargar e Imprimir Orden de Venta
   =========================================================== */
$orderRow = false;
if ($orderId > 0) {
    try {
        $stmtO = $pdo->prepare("
            SELECT o.id, o.total, o.created_at, o.branch_id, o.user_id,
                   COALESCE(o.customer_name, 'Consumidor Final') AS customer_name,
                   COALESCE(o.customer_doc_type, 'CC') AS customer_doc_type,
                   COALESCE(o.customer_doc_num, '') AS customer_doc_num,
                   COALESCE(o.customer_phone, '') AS customer_phone,
                   COALESCE(o.customer_email, '') AS customer_email,
                   COALESCE(o.customer_address, '') AS customer_address,
                   o.status, o.cancelled_at, o.cancel_reason, o.replacement_order, 
                   u_cashier.name AS cashier_name, u_canc.name AS cancelled_by_name
            FROM orders o
            LEFT JOIN users u_cashier ON u_cashier.id = o.user_id
            LEFT JOIN users u_canc ON u_canc.id = o.cancelled_by
            WHERE o.id = ? 
            LIMIT 1
        ");
        $stmtO->execute([$orderId]);
        $orderRow = $stmtO->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $orderRow = false;
    }

    if (!$orderRow) {
        http_response_code(404);
        exit('Factura no encontrada.');
    }

    // Aislar consulta por sucursal para cajeros (previene IDOR entre sedes)
    if (!$isAdmin && (int)($orderRow['branch_id'] ?? 0) !== $currentBranchId) {
        http_response_code(403);
        exit('Acceso denegado: la factura pertenece a otra sucursal.');
    }

    $invoiceData['number']           = 'O' . $orderRow['id'];
    $invoiceData['date']             = $orderRow['created_at'];
    $invoiceData['cashier']          = $orderRow['cashier_name'] ?: $invoiceData['cashier'];
    $invoiceData['customer_name']    = $orderRow['customer_name'];
    $invoiceData['customer_doc_type']= $orderRow['customer_doc_type'];
    $invoiceData['customer_doc_num'] = $orderRow['customer_doc_num'];
    $invoiceData['customer_phone']   = $orderRow['customer_phone'];
    $invoiceData['customer_email']   = $orderRow['customer_email'];
    $invoiceData['customer_address'] = $orderRow['customer_address'];
    $branchIdForQr                   = $orderRow['branch_id'] ?? null;

    $items = [];
    try {
        $stmtItems = $pdo->prepare("
            SELECT 
                oi.id,
                oi.order_id,
                oi.product_id,
                oi.quantity AS qty,
                oi.price AS unit_price,
                oi.subtotal AS line_total,
                COALESCE(oi.product_name, p.name, CONCAT('Producto ', oi.product_id)) AS product_name
            FROM order_items oi
            LEFT JOIN products p ON oi.product_id = p.id
            WHERE oi.order_id = ?
        ");
        $stmtItems->execute([$orderId]);
        $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $items = [];
    }

    if (empty($items)) {
        $items[] = [
            'product_name' => "Venta #{$orderRow['id']}",
            'qty' => 1,
            'unit_price' => floatval($orderRow['total']),
            'line_total' => floatval($orderRow['total']),
            'product_id' => 0
        ];
    }

    foreach ($items as $it) {
        $cart[] = [
            'qty'        => intval($it['qty'] ?? 1),
            'code'       => isset($it['product_id']) ? (string)$it['product_id'] : '',
            'name'       => $it['product_name'] ?? 'Producto',
            'unit_price' => floatval($it['unit_price'] ?? ($it['line_total'] ?? 0))
        ];
    }
}

// --- Cargar datos de la sucursal desde branches si existe branchIdForQr ---
$taxRate = 0.0;
if ($branchIdForQr) {
    try {
        $stmtBranch = $pdo->prepare("SELECT * FROM branches WHERE id = ? LIMIT 1");
        $stmtBranch->execute([(int)$branchIdForQr]);
        $branch = $stmtBranch->fetch(PDO::FETCH_ASSOC);
        if ($branch) {
            $company = [
                'name'    => $branch['name'] ?? $company['name'],
                'nit'     => $branch['nit'] ?? $company['nit'],
                'address' => $branch['address'] ?? $company['address'],
                'phone'   => $branch['phone'] ?? $company['phone'],
                'legend'  => $branch['invoice_legend'] ?? $company['legend'],
                'logo'    => $branch['company_logo'] ?? $company['logo']
            ];
            $taxRate = isset($branch['tax_rate']) ? floatval($branch['tax_rate']) : $taxRate;
        }
    } catch (Exception $e) {}
}

// --- Items y totales ---
$itemsHtml = '';
$subtotal  = 0;
foreach ($cart as $it) {
    $qty       = intval($it['qty']);
    $rawName   = (string)($it['name'] ?? '');
    $unit      = floatval($it['unit_price']);
    $lineTotal = $qty * $unit;
    $subtotal  += $lineTotal;
    $nameShort = htmlspecialchars((mb_strlen($rawName) > 28) ? mb_substr($rawName, 0, 25) . '...' : $rawName);
    $itemsHtml .= "<tr><td>{$qty}x</td><td>{$nameShort}</td><td style='text-align:right;'>$" . number_format($lineTotal, 0, ",", ".") . "</td></tr>";
}
$tax   = round($subtotal * $taxRate);
$total = $subtotal + $tax;

// --- Detección y Carga de Todos los Métodos de Pago (incluyendo abonos múltiples y vueltos por pico) ---
$paymentsList = [];
$totalPaid = 0.0;
$changeGiven = 0.0;

if ($orderId > 0) {
    try {
        $stmtPay = $pdo->prepare("
            SELECT method, amount, cash_received, change_given, reference 
            FROM payments 
            WHERE order_id = ?
        ");
        $stmtPay->execute([$orderId]);
        $payRows = $stmtPay->fetchAll(PDO::FETCH_ASSOC);

        foreach ($payRows as $r) {
            $methodKey = strtolower(trim($r['method'] ?? 'efectivo'));
            $amount    = floatval($r['amount'] ?? 0);
            $cReceived = floatval($r['cash_received'] ?? $amount);
            $cChange   = floatval($r['change_given'] ?? 0);
            $ref       = trim($r['reference'] ?? '');

            // Sumar cualquier vuelto entregado en efectivo (tanto de pago en efectivo como de pico de transferencia)
            if ($cChange > 0) {
                $changeGiven += $cChange;
            }

            $paymentsList[] = [
                'method'        => $methodKey,
                'amount'        => $amount,
                'cash_received' => $cReceived,
                'change_given'  => $cChange,
                'reference'     => $ref
            ];
            $totalPaid += $amount;
        }
    } catch (Exception $e) {}
}

// --- QR ---
$qrContent = "Factura:".($invoiceData['number'] ?? '')." | Fecha:".($invoiceData['date'] ?? '')." | NIT:".($company['nit'] ?? '');
if ($branchIdForQr) $qrContent .= " | Sucursal:{$branchIdForQr}";
$qrUrl = "https://chart.googleapis.com/chart?chs=150x150&cht=qr&chl=" . rawurlencode($qrContent) . "&choe=UTF-8";
$logoSafe = safeMediaUrl($company['logo'] ?? '');

// --- HTML inicio (fijo a 80mm) ---
$html = "<!doctype html><html lang='es'><head><meta charset='utf-8'><title>Factura</title>";
$html .= "<style>
body{font-family:monospace;margin:0;padding:6px;color:#000;font-weight:700;}
.print-area{max-width:320px;margin:0 auto;font-weight:700;color:#000;}
.items{width:100%;border-collapse:collapse;margin-top:6px;font-weight:700;color:#000;}
.items td{padding:2px 0;vertical-align:top;font-weight:700;color:#000;}
.sep{border-top:1px dashed #000;margin:6px 0;}
.total{font-weight:900;font-size:13px;color:#000;}
.logo{max-width:160px;max-height:60px;margin-bottom:6px;}
.qr{width:70px;height:70px;}
.center{text-align:center;font-weight:800;color:#000;}
.small{font-size:11px;font-weight:900;color:#000;}
.tiny{font-size:10px;font-weight:900;color:#000;}
.no-print{display:block;}
@media print {.no-print{display:none}}
</style>";
$html .= "</head><body>";
$html .= "<div class='print-area'>";

// Encabezado con logo y datos
if ($logoSafe !== '') {
    $logoEsc = htmlspecialchars($logoSafe);
    $html .= "<div class='center'><img src='{$logoEsc}' alt='Logo' class='logo'></div>";
}
$html .= "<div class='center' style='font-weight:bold;font-size:14px;color:#000;'>".htmlspecialchars($company['name'] ?? '')."</div>";
$html .= "<div class='center small' style='color:#000;'>NIT: ".htmlspecialchars($company['nit'] ?? '')."</div>";
$html .= "<div class='center small' style='color:#000;'>".htmlspecialchars($company['address'] ?? '')."</div>";
if (!empty($company['phone'] ?? '')) {
    $html .= "<div class='center small' style='color:#000;'>Tel: ".htmlspecialchars($company['phone'] ?? '')."</div>";
}
$html .= "<div class='center'><img src='{$qrUrl}' alt='QR' class='qr'></div>";

$html .= "<div class='sep'></div>";

// SI LA FACTURA ESTÁ ANULADA: MOSTRAR BANNER DESTACADO
if ($orderRow && ($orderRow['status'] ?? '') === 'cancelado') {
    $html .= "<div class='center' style='font-size:13px; color:#d9534f; border:2px solid #d9534f; padding:4px; margin:4px 0; font-weight:900;'>";
    $html .= "*** FACTURA ANULADA ***";
    $html .= "</div>";
}

$html .= "<div class='small'>Factura: <strong>".htmlspecialchars($invoiceData['number'] ?? '')."</strong></div>";
$html .= "<div class='small'>Fecha: <strong style='color:#000;'>".htmlspecialchars($invoiceData['date'] ?? '')."</strong></div>";
$html .= "<div class='small'>Cajero: <strong style='color:#000;'>".htmlspecialchars($invoiceData['cashier'] ?? '')."</strong></div>";

$html .= "<div class='sep'></div>";

// DATOS DEL CLIENTE (SOPORTE FACTURACIÓN ELECTRÓNICA / DIAN)
$html .= "<div class='small'>Cliente: <strong style='color:#000;'>".htmlspecialchars($invoiceData['customer_name'])."</strong></div>";
if (!empty($invoiceData['customer_doc_num'])) {
    $html .= "<div class='small'>".htmlspecialchars($invoiceData['customer_doc_type']).": <strong style='color:#000;'>".htmlspecialchars($invoiceData['customer_doc_num'])."</strong></div>";
}
if (!empty($invoiceData['customer_phone'])) {
    $html .= "<div class='small'>Teléfono: <strong style='color:#000;'>".htmlspecialchars($invoiceData['customer_phone'])."</strong></div>";
}
if (!empty($invoiceData['customer_email'])) {
    $html .= "<div class='small'>Email: <strong style='color:#000;'>".htmlspecialchars($invoiceData['customer_email'])."</strong></div>";
}
if (!empty($invoiceData['customer_address'])) {
    $html .= "<div class='small'>Dirección: <strong style='color:#000;'>".htmlspecialchars($invoiceData['customer_address'])."</strong></div>";
}

// Items
$html .= "<table class='items tiny'><tbody>{$itemsHtml}</tbody></table>";
$html .= "<div class='sep'></div>";

// Totales
$html .= "<div class='small'>Subtotal: $".number_format($subtotal,0,",",".")."</div>";
if ($taxRate > 0) {
    $html .= "<div class='small'>IVA: $".number_format($tax,0,",",".")."</div>";
}
$html .= "<div class='total'>TOTAL: $".number_format($total,0,",",".")."</div>";

$html .= "<div class='sep'></div>";

// Mostrar Desglose Detallado de Pagos (soporta múltiples transferencias + efectivo + vueltos por pico)
if (!empty($paymentsList)) {
    foreach ($paymentsList as $p) {
        $mKey = $p['method'];
        if ($mKey === 'efectivo') {
            $html .= "<div class='small'>Efectivo recibido: $".number_format($p['cash_received'],0,",",".")."</div>";
        } else if ($mKey === 'pago virtual' || $mKey === 'virtual') {
            // Extraer nombre limpio del remitente desde "BT#12 - Yamel (14:30)" o "BT#12 [Tardía] - Yamel (14:30)"
            $senderLabel = '';
            if (preg_match('/^BT#\d+(?:\s*\[[^\]]+\])?\s*-\s*([^(|]+)/iu', $p['reference'], $m)) {
                $cleanName = trim($m[1]);
                if ($cleanName !== '') {
                    $senderLabel = ' (' . htmlspecialchars(mb_substr($cleanName, 0, 18)) . ')';
                }
            }
            $transferredAmt = ($p['cash_received'] > 0) ? $p['cash_received'] : $p['amount'];
            $html .= "<div class='small'>Transf.{$senderLabel}: $".number_format($transferredAmt,0,",",".")."</div>";
        } else if ($mKey === 'nequi') {
            $html .= "<div class='small'>Pago Nequi: $".number_format($p['amount'],0,",",".")."</div>";
        } else if ($mKey === 'daviplata') {
            $html .= "<div class='small'>Pago DaviPlata: $".number_format($p['amount'],0,",",".")."</div>";
        } else if ($mKey === 'tarjeta') {
            $html .= "<div class='small'>Pago Tarjeta/Transf.: $".number_format($p['amount'],0,",",".")."</div>";
        } else {
            $html .= "<div class='small'>Pago ".htmlspecialchars(ucwords($mKey)).": $".number_format($p['amount'],0,",",".")."</div>";
        }
    }
}

if ($changeGiven > 0) {
    $html .= "<div class='small'>Vuelto (Efectivo): $".number_format($changeGiven,0,",",".")."</div>";
}

// SI LA FACTURA ESTÁ ANULADA: DETALLES DE AUDITORÍA Y MOTIVO CONTABLE
if ($orderRow && ($orderRow['status'] ?? '') === 'cancelado') {
    $html .= "<div class='sep'></div>";
    $html .= "<div class='small' style='color:#d9534f;'><strong>SOPORTE DE ANULACIÓN</strong></div>";
    if (!empty($orderRow['cancelled_at'])) {
        $html .= "<div class='tiny'>Fecha Anulación: ".htmlspecialchars($orderRow['cancelled_at'])."</div>";
    }
    if (!empty($orderRow['cancelled_by_name'])) {
        $html .= "<div class='tiny'>Anulado por: ".htmlspecialchars($orderRow['cancelled_by_name'])."</div>";
    }
    if (!empty($orderRow['cancel_reason'])) {
        $html .= "<div class='tiny'>Motivo: ".htmlspecialchars($orderRow['cancel_reason'])."</div>";
    }
    if (!empty($orderRow['replacement_order'])) {
        $html .= "<div class='tiny'>Cambiación por Factura #: ".htmlspecialchars($orderRow['replacement_order'])."</div>";
    }
}

$html .= "<div class='sep'></div>";
$html .= "<div class='tiny' style='color:#000;'>".htmlspecialchars($company['legend'] ?? '')."</div>";
$html .= "<div style='height:20px;'></div>";

// Botones de acción (ocultos al imprimir)
$html .= "<div class='no-print' style='margin-top:10px; text-align:center;'>
            <button onclick='window.print()' style='padding:10px 14px;border-radius:6px;'>Imprimir Soporte</button>
            <button onclick='window.close()' style='padding:8px 12px;border-radius:6px;'>Cerrar</button>
          </div>";

$html .= "<script>setTimeout(function(){try{window.close();}catch(e){}},60000);</script>";

$html .= "</div>";
$html .= "</body></html>";

// Guardar copia HTML
try {
    if (!empty($orderId) && $orderId > 0) {
        $stmtSaveOrder = $pdo->prepare("UPDATE orders SET printed_invoice_html = ?, printed_at = NOW() WHERE id = ?");
        $stmtSaveOrder->execute([$html, $orderId]);
    }
} catch (Exception $e) {}

// Entregar HTML al navegador
echo $html;
exit;