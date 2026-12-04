<?php
// =========================================================================
// 0. SEGURIDAD Y CONFIGURACIÓN DE SESIÓN / ERRORES
// =========================================================================
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Strict',
        'cookie_secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
    ]);
}

// Cabeceras de seguridad HTTP contra Clickjacking, XSS y MIME-sniffing
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none';");

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

// Verificación estricta de rol (Solo administrador)
require_role([1]);

$pdo = DB::getConnection();

// Validación estricta de sucursal en sesión
$currentBranchId = isset($_SESSION['branch_id']) ? (int)$_SESSION['branch_id'] : 0;
if ($currentBranchId <= 0) {
    http_response_code(403);
    exit('Acceso denegado: no hay una sucursal válida seleccionada en la sesión.');
}
$currentBranchName = (string)($_SESSION['branch_name'] ?? 'No seleccionada');

// =========================================================================
// 1. VALIDACIÓN ESTRICTA DE PARÁMETROS DE ENTRADA (FECHAS)
// =========================================================================
function validateDateYmd(?string $dateStr, string $fallback): string {
    if (!is_string($dateStr) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateStr)) {
        return $fallback;
    }
    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $dateStr);
    return ($dt && $dt->format('Y-m-d') === $dateStr) ? $dateStr : $fallback;
}

$hoy   = date('Y-m-d');
$desde = validateDateYmd($_GET['desde'] ?? null, $hoy);
$hasta = validateDateYmd($_GET['hasta'] ?? null, $hoy);

if ($desde > $hasta) {
    [$desde, $hasta] = [$hasta, $desde];
}

$desdeInicio = $desde . ' 00:00:00';
$hastaFin    = $hasta . ' 23:59:59';

// =========================================================================
// 2. CONSULTA PRINCIPAL (PRIORIZA COSTO CONGELADO + RESCATE HISTÓRICO)
// =========================================================================
$rows = [];
$dbError = false;

// Expresión reutilizable para el costo por línea (usa oi.total_cost si ya fue congelado en venta; si no, calcula con rescate de presentaciones)
$lineCostSql = "
    CASE
        WHEN COALESCE(oi.total_cost, 0) > 0 THEN oi.total_cost
        ELSE (
            (
                CASE 
                    WHEN COALESCE(pp_id.unit_level, pp_lbl.unit_level) = 'individual' 
                         AND p.has_inner_units = 1 
                         AND COALESCE(p.inner_unit_qty, 0) > 0 THEN
                        (COALESCE(p.cost_initial, 0) / GREATEST(COALESCE(p.packaging_qty, 1), 1)) / p.inner_unit_qty
                    ELSE
                        (COALESCE(p.cost_initial, 0) / GREATEST(COALESCE(p.packaging_qty, 1), 1))
                END
                * GREATEST(
                    COALESCE(
                        pp_id.quantity,
                        pp_lbl.quantity,
                        CASE 
                            WHEN p.price > 0 AND oi.price > p.price THEN ROUND(oi.price / p.price)
                            ELSE 1
                        END,
                        1
                    ),
                    1
                )
                * (1 + (
                    CASE 
                        WHEN COALESCE(pp_id.iva_percent, pp_lbl.iva_percent, 0) > 0 
                            THEN COALESCE(pp_id.iva_percent, pp_lbl.iva_percent)
                        ELSE COALESCE(p.iva_percent, 0) 
                    END / 100
                ))
            ) * oi.quantity
        )
    END
";

try {
    $stmt = $pdo->prepare("
        SELECT 
            p.id,
            p.name,
            p.deleted_at,
            SUM(oi.quantity) AS total_qty,
            SUM(oi.subtotal) AS total_ingreso,
            SUM($lineCostSql) AS total_costo,
            (SUM(oi.subtotal) - SUM($lineCostSql)) AS ganancia,
            ROUND(
                (SUM(oi.subtotal) - SUM($lineCostSql)) / NULLIF(SUM(oi.subtotal), 0) * 100,
                2
            ) AS margen
        FROM order_items oi
        INNER JOIN products p ON p.id = oi.product_id
        INNER JOIN orders o ON o.id = oi.order_id
        LEFT JOIN product_prices pp_id ON pp_id.id = oi.tier_id
        LEFT JOIN (
            SELECT 
                product_id, 
                unit_label, 
                MAX(unit_level) AS unit_level, 
                MAX(quantity) AS quantity, 
                MAX(iva_percent) AS iva_percent
            FROM product_prices
            GROUP BY product_id, unit_label
        ) pp_lbl ON pp_id.id IS NULL 
            AND pp_lbl.product_id = oi.product_id 
            AND pp_lbl.unit_label = oi.unit_label
        WHERE o.created_at BETWEEN :desde AND :hasta
          AND o.branch_id = :branch_id
          AND (o.status IS NULL OR o.status != 'cancelado')
        GROUP BY p.id, p.name, p.deleted_at
        ORDER BY ganancia DESC
    ");

    $stmt->execute([
        ':desde'     => $desdeInicio,
        ':hasta'     => $hastaFin,
        ':branch_id' => $currentBranchId,
    ]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Error en reporte de ganancias: ' . $e->getMessage());
    $dbError = true;
}

// =========================================================================
// 3. CÁLCULO DE TOTALES GENERALES
// =========================================================================
$total_ingreso  = 0.0;
$total_costo    = 0.0;
$total_ganancia = 0.0;
$total_cantidad = 0;

foreach ($rows as $r) {
    $total_ingreso  += (float)$r['total_ingreso'];
    $total_costo    += (float)$r['total_costo'];
    $total_ganancia += (float)$r['ganancia'];
    $total_cantidad += (int)$r['total_qty'];
}

$total_margen = ($total_ingreso > 0) ? (($total_ganancia / $total_ingreso) * 100) : 0.0;

function e(mixed $val): string {
    return htmlspecialchars((string)$val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reporte de Ganancias</title>
    <link rel="stylesheet" href="../public/css/admin.css">
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background: #f4f6f9;
            color: #333;
            margin: 0;
            padding: 20px;
        }
        .container {
            max-width: 1200px;
            margin: 0 auto;
            background: #ffffff;
            padding: 24px;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.05);
        }
        .header-title {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            border-bottom: 1px solid #e9ecef;
            padding-bottom: 12px;
            flex-wrap: wrap;
            gap: 12px;
        }
        .header-title h2 { margin: 0; color: #1a1a1a; }
        .branch-badge {
            background: #e0f2fe;
            color: #0369a1;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 14px;
            font-weight: 600;
        }
        .btn-back {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 16px;
            background-color: #f3f4f6;
            color: #374151;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            font-size: 14px;
            font-weight: 600;
            text-decoration: none;
            transition: background-color 0.2s, border-color 0.2s;
        }
        .btn-back:hover { background-color: #e5e7eb; border-color: #9ca3af; }
        .alert-error {
            background: #fee2e2;
            border: 1px solid #fca5a5;
            color: #991b1b;
            padding: 12px 16px;
            border-radius: 6px;
            margin-bottom: 20px;
            font-weight: 600;
        }
        .filter-card {
            background: #f8f9fa;
            border: 1px solid #e9ecef;
            border-radius: 8px;
            padding: 16px;
            margin-bottom: 24px;
        }
        .filter-form { display: flex; gap: 16px; align-items: flex-end; flex-wrap: wrap; }
        .form-group { display: flex; flex-direction: column; gap: 6px; }
        .form-group label { font-size: 13px; font-weight: 600; color: #4b5563; }
        .form-group input {
            padding: 8px 12px;
            border: 1px solid #d1d5db;
            border-radius: 6px;
            font-size: 14px;
            outline: none;
        }
        .form-group input:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 2px rgba(37, 99, 235, 0.2);
        }
        .btn-filter {
            background: #2563eb;
            color: #ffffff;
            border: none;
            padding: 9px 18px;
            border-radius: 6px;
            font-weight: 600;
            cursor: pointer;
            transition: background 0.2s;
        }
        .btn-filter:hover { background: #1d4ed8; }
        .totals-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 16px;
            margin-bottom: 28px;
        }
        .summary-card {
            background: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 8px;
            padding: 18px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.05);
        }
        .summary-card .title {
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
            color: #6b7280;
            letter-spacing: 0.5px;
        }
        .summary-card .value {
            font-size: 22px;
            font-weight: 700;
            color: #111827;
            margin-top: 8px;
        }
        .summary-card.positive .value { color: #16a34a; }
        .table-responsive { overflow-x: auto; }
        table.styled-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 8px;
            font-size: 14px;
        }
        table.styled-table thead tr {
            background-color: #f8fafc;
            color: #475569;
            text-align: left;
            font-weight: 600;
            border-bottom: 2px solid #e2e8f0;
        }
        table.styled-table th, table.styled-table td { padding: 12px 16px; }
        table.styled-table tbody tr {
            border-bottom: 1px solid #e2e8f0;
            transition: background 0.15s;
        }
        table.styled-table tbody tr:hover { background-color: #f1f5f9; }
        table.styled-table tbody tr.row-margin-alert { background-color: #fef2f2; }
        table.styled-table tbody tr.row-margin-alert:hover { background-color: #fee2e2; }
        .badge-blacklist {
            display: inline-block;
            margin-left: 6px;
            padding: 2px 6px;
            font-size: 11px;
            font-weight: 700;
            background: #fee2e2;
            color: #991b1b;
            border-radius: 4px;
        }
        .badge-margin-warn {
            display: inline-block;
            background: #dc2626;
            color: #fff;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: 700;
        }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .text-positive { color: #16a34a; font-weight: 600; }
        .text-negative { color: #dc2626; font-weight: 600; }
        @media print {
            .filter-card, .btn-back { display: none; }
            body { background: #fff; padding: 0; }
            .container { box-shadow: none; padding: 0; }
        }
    </style>
</head>
<body>

<div class="container">

    <div class="header-title">
        <h2>📊 Reporte de Ganancias</h2>
        <span class="branch-badge">Sucursal: <?= e($currentBranchName) ?></span>
        <a href="../admin/dashboard.php" class="btn-back">← Ir a la Tienda</a>
    </div>

    <?php if ($dbError): ?>
        <div class="alert-error">
            Ocurrió un error interno al generar el reporte. Por favor, intente nuevamente más tarde.
        </div>
    <?php endif; ?>

    <!-- Filtros de Fecha -->
    <div class="filter-card">
        <form method="GET" class="filter-form">
            <div class="form-group">
                <label for="desde">Desde:</label>
                <input type="date" id="desde" name="desde" value="<?= e($desde) ?>" required>
            </div>

            <div class="form-group">
                <label for="hasta">Hasta:</label>
                <input type="date" id="hasta" name="hasta" value="<?= e($hasta) ?>" required>
            </div>

            <button type="submit" class="btn-filter">Filtrar</button>
        </form>
    </div>

    <!-- Casillas de Resumen (Totales) -->
    <div class="totals-grid">
        <div class="summary-card">
            <div class="title">Total Ingreso</div>
            <div class="value">$<?= number_format($total_ingreso, 2) ?></div>
        </div>

        <div class="summary-card">
            <div class="title">Total Costo (+IVA)</div>
            <div class="value">$<?= number_format($total_costo, 2) ?></div>
        </div>

        <div class="summary-card positive">
            <div class="title">Ganancia Total</div>
            <div class="value">$<?= number_format($total_ganancia, 2) ?></div>
        </div>

        <div class="summary-card">
            <div class="title">Margen % Promedio</div>
            <div class="value"><?= number_format($total_margen, 2) ?>%</div>
        </div>
    </div>

    <!-- Tabla Detallada -->
    <div class="table-responsive">
        <table class="styled-table">
            <thead>
                <tr>
                    <th>Producto</th>
                    <th class="text-center">Cant.</th>
                    <th class="text-right">Ingreso</th>
                    <th class="text-right">Costo (+IVA)</th>
                    <th class="text-right">Ganancia</th>
                    <th class="text-right">Margen %</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($rows)): ?>
                    <?php foreach ($rows as $r): 
                        $margenVal = (float)($r['margen'] ?? 0);
                        $isMarginOut = ($margenVal < 5 || $margenVal > 70);
                    ?>
                    <tr class="<?= $isMarginOut ? 'row-margin-alert' : '' ?>">
                        <td>
                            <strong><?= e($r['name']) ?></strong>
                            <?php if (!empty($r['deleted_at'])): ?>
                                <span class="badge-blacklist" title="Producto en Lista Negra">Lista Negra</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center"><?= (int)$r['total_qty'] ?></td>
                        <td class="text-right">$<?= number_format((float)$r['total_ingreso'], 2) ?></td>
                        <td class="text-right">$<?= number_format((float)$r['total_costo'], 2) ?></td>
                        <td class="text-right <?= ((float)$r['ganancia'] >= 0) ? 'text-positive' : 'text-negative' ?>">
                            $<?= number_format((float)$r['ganancia'], 2) ?>
                        </td>
                        <td class="text-right">
                            <?php if ($isMarginOut): ?>
                                <span class="badge-margin-warn" title="Margen fuera del rango 5% - 70%">⚠️ <?= number_format($margenVal, 2) ?>%</span>
                            <?php else: ?>
                                <?= number_format($margenVal, 2) ?>%
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="6" class="text-center" style="padding: 24px; color: #6b7280;">
                            No se encontraron registros de ventas para el período seleccionado.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
            <?php if (!empty($rows)): ?>
            <tfoot>
                <tr style="font-weight: 700; background: #f8fafc; border-top: 2px solid #e2e8f0;">
                    <td>TOTALES</td>
                    <td class="text-center"><?= $total_cantidad ?></td>
                    <td class="text-right">$<?= number_format($total_ingreso, 2) ?></td>
                    <td class="text-right">$<?= number_format($total_costo, 2) ?></td>
                    <td class="text-right text-positive">$<?= number_format($total_ganancia, 2) ?></td>
                    <td class="text-right"><?= number_format($total_margen, 2) ?>%</td>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>

</div>

</body>
</html>