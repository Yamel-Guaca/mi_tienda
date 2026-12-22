<?php
// admin/reporte_mensual_integral.php
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

// Solo Administradores (1) y Supervisores (2)
require_role([1, 2]);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$pdo = DB::getConnection();
$currentUserId = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);
$currentRoleId = (int)($_SESSION['user']['role_id'] ?? $_SESSION['role_id'] ?? 0);
$isAdmin       = ($currentRoleId === 1);

// ============================================================
// 1. FILTROS: MES Y SUCURSAL (0 = CONSOLIDADO 2 LOCALES)
// ============================================================
$selectedMonth = trim($_GET['mes'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $selectedMonth)) {
    $selectedMonth = date('Y-m');
}

$branches = $pdo->query("SELECT id, name FROM branches ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

if ($isAdmin) {
    $branchId = isset($_GET['branch_id']) ? (int)$_GET['branch_id'] : 0; // 0 = Todas / Consolidado
} else {
    $branchId = (int)($_SESSION['branch_id'] ?? 0);
}

$dateFrom = $selectedMonth . '-01';
$dateTo   = date('Y-m-t', strtotime($dateFrom));
$daysInMonth = (int)date('t', strtotime($dateFrom));

// ============================================================
// 2. GUARDAR VALORES MANUALES (BEMOVIL Y RECAUDO BANCOLOMBIA)
// ============================================================
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_manual'])) {
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        $msg = 'error:Token de seguridad inválido.';
    } else {
        $bemovil            = floatval($_POST['bemovil'] ?? 0);
        $recaudoBancolombia = floatval($_POST['recaudo_bancolombia'] ?? 0);
        $postMonth          = trim($_POST['month_year'] ?? $selectedMonth);
        $postBranch         = $isAdmin ? (int)($_POST['branch_id'] ?? 0) : $branchId;

        try {
            $stmtSave = $pdo->prepare("
                INSERT INTO monthly_manual_adjustments (month_year, branch_id, bemovil, recaudo_bancolombia, updated_by)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    bemovil = VALUES(bemovil),
                    recaudo_bancolombia = VALUES(recaudo_bancolombia),
                    updated_by = VALUES(updated_by)
            ");
            $stmtSave->execute([$postMonth, $postBranch, $bemovil, $recaudoBancolombia, $currentUserId]);
            $msg = 'ok:Valores manuales de Bemovil y Recaudo Bancolombia guardados correctamente.';
            $selectedMonth = $postMonth;
            $branchId = $postBranch;
        } catch (Throwable $e) {
            $msg = 'error:Asegúrate de haber creado la tabla monthly_manual_adjustments. (' . $e->getMessage() . ')';
        }
    }
}

// ============================================================
// 3. CONSULTAR DATOS DIARIOS DE LAS 4 FUENTES
// ============================================================
$dailyData = [];
for ($d = 1; $d <= $daysInMonth; $d++) {
    $dateKey = sprintf('%s-%02d', $selectedMonth, $d);
    $dailyData[$dateKey] = [
        'ventas'         => 0.0,
        'gastos'         => 0.0,
        'gastos_obs'     => [],
        'compras'        => 0.0,
        'compras_obs'    => []
    ];
}

// A) VENTAS DIARIAS (orders)
$sqlVentas = "
    SELECT DATE(created_at) AS fecha, SUM(total) AS total_ventas
    FROM orders
    WHERE DATE(created_at) BETWEEN ? AND ?
      AND (status IS NULL OR status != 'cancelado')
      " . ($branchId > 0 ? " AND branch_id = ?" : "") . "
    GROUP BY DATE(created_at)
";
$paramsV = $branchId > 0 ? [$dateFrom, $dateTo, $branchId] : [$dateFrom, $dateTo];
$stmtV = $pdo->prepare($sqlVentas);
$stmtV->execute($paramsV);
$totalVentasMes = 0.0;
foreach ($stmtV->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $f = $r['fecha'];
    if (isset($dailyData[$f])) {
        $dailyData[$f]['ventas'] = (float)$r['total_ventas'];
        $totalVentasMes += (float)$r['total_ventas'];
    }
}

// B) GASTOS DIARIOS (gastos locales + administrativos si es consolidado)
$sqlGastos = "
    SELECT fecha, valor, descripcion, tipo, branch_id
    FROM gastos
    WHERE fecha BETWEEN ? AND ?
      AND COALESCE(anulado, 0) = 0
      " . ($branchId > 0 ? " AND branch_id = ?" : "") . "
    ORDER BY fecha ASC, id ASC
";
$paramsG = $branchId > 0 ? [$dateFrom, $dateTo, $branchId] : [$dateFrom, $dateTo];
$stmtG = $pdo->prepare($sqlGastos);
$stmtG->execute($paramsG);
$totalGastosMes = 0.0;
$gastosCompartidosMes = 0.0;
foreach ($stmtG->fetchAll(PDO::FETCH_ASSOC) as $g) {
    $f = $g['fecha'];
    $val = (float)$g['valor'];
    if (isset($dailyData[$f])) {
        $dailyData[$f]['gastos'] += $val;
        $tag = ($g['tipo'] === 'administrativo' || empty($g['branch_id'])) ? ' [Admin/Comp.]' : '';
        $dailyData[$f]['gastos_obs'][] = htmlspecialchars($g['descripcion'] . $tag . ' ($' . number_format($val, 0, ',', '.') . ')');
        $totalGastosMes += $val;
    }
}

// C) COMPRAS DIARIAS (purchases)
$sqlCompras = "
    SELECT purchase_date AS fecha, total_amount, provider_name, invoice_number
    FROM purchases
    WHERE purchase_date BETWEEN ? AND ?
      " . ($branchId > 0 ? " AND branch_id = ?" : "") . "
    ORDER BY purchase_date ASC, id ASC
";
$paramsC = $branchId > 0 ? [$dateFrom, $dateTo, $branchId] : [$dateFrom, $dateTo];
$stmtC = $pdo->prepare($sqlCompras);
$stmtC->execute($paramsC);
$totalComprasMes = 0.0;
foreach ($stmtC->fetchAll(PDO::FETCH_ASSOC) as $c) {
    $f = $c['fecha'];
    $val = (float)$c['total_amount'];
    if (isset($dailyData[$f])) {
        $dailyData[$f]['compras'] += $val;
        $dailyData[$f]['compras_obs'][] = htmlspecialchars($c['provider_name'] . ' #' . $c['invoice_number']);
        $totalComprasMes += $val;
    }
}

// D) UTILIDAD DEL SISTEMA (misma lógica de reportes_ganancias.php)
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

$sqlUtilidad = "
    SELECT 
        COALESCE(SUM(oi.subtotal), 0) AS total_ingreso,
        COALESCE(SUM($lineCostSql), 0) AS total_costo
    FROM order_items oi
    INNER JOIN products p ON p.id = oi.product_id
    INNER JOIN orders o ON o.id = oi.order_id
    LEFT JOIN product_prices pp_id ON pp_id.id = oi.tier_id
    LEFT JOIN (
        SELECT product_id, unit_label, MAX(unit_level) AS unit_level, MAX(quantity) AS quantity, MAX(iva_percent) AS iva_percent
        FROM product_prices
        GROUP BY product_id, unit_label
    ) pp_lbl ON pp_id.id IS NULL AND pp_lbl.product_id = oi.product_id AND pp_lbl.unit_label = oi.unit_label
    WHERE o.created_at BETWEEN ? AND ?
      AND (o.status IS NULL OR o.status != 'cancelado')
      " . ($branchId > 0 ? " AND o.branch_id = ?" : "");

$paramsU = $branchId > 0
    ? [$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59', $branchId]
    : [$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59'];

$stmtU = $pdo->prepare($sqlUtilidad);
$stmtU->execute($paramsU);
$utilRow = $stmtU->fetch(PDO::FETCH_ASSOC);
$utilidadSistema = (float)($utilRow['total_ingreso'] ?? 0) - (float)($utilRow['total_costo'] ?? 0);

// E) RECAUDO CORRESPONSAL (corresponsal_closures)
$sqlCorr = "SELECT COALESCE(SUM(recaudo), 0) FROM corresponsal_closures WHERE closure_date BETWEEN ? AND ?";
$paramsCorr = [$dateFrom, $dateTo];
if ($branchId > 0) {
    $sqlCorr .= " AND branch_id = ?";
    $paramsCorr[] = $branchId;
}
$stmtCorr = $pdo->prepare($sqlCorr);
$stmtCorr->execute($paramsCorr);
$recaudoCorresponsal = (float)$stmtCorr->fetchColumn();

// F) VALORES MANUALES (Bemovil y Recaudo Bancolombia)
$bemovil = 0.0;
$recaudoBancolombia = 0.0;
try {
    $stmtMan = $pdo->prepare("SELECT bemovil, recaudo_bancolombia FROM monthly_manual_adjustments WHERE month_year = ? AND branch_id = ? LIMIT 1");
    $stmtMan->execute([$selectedMonth, $branchId]);
    $manRow = $stmtMan->fetch(PDO::FETCH_ASSOC);
    if ($manRow) {
        $bemovil = (float)$manRow['bemovil'];
        $recaudoBancolombia = (float)$manRow['recaudo_bancolombia'];
    }
} catch (Throwable $e) {
    // Tabla aún no creada, queda en 0
}

// ============================================================
// 4. CÁLCULO FINAL DEL CUADRE (IGUAL AL CUADRO VERDE INFERIOR)
// ============================================================
$totalOtrosIngresos = $utilidadSistema + $bemovil + $recaudoCorresponsal + $recaudoBancolombia;
$resultadoFinalNeto = $totalOtrosIngresos - $totalGastosMes;

$branchLabel = 'CONSOLIDADO (TODOS LOS LOCALES)';
foreach ($branches as $b) {
    if ((int)$b['id'] === $branchId) {
        $branchLabel = strtoupper($b['name']);
        break;
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<title>Reporte Mensual Integral - <?= htmlspecialchars($branchLabel) ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
  body { font-family: Arial, Helvetica, sans-serif; background: #f1f5f9; color: #1e293b; margin: 0; padding: 0; }
  header { background: #0B2545; color: #fff; padding: 14px 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
  header h2 { margin: 0; font-size: 18px; }
  header a { color: #EEB902; text-decoration: none; font-weight: 700; font-size: 13px; margin-left: 12px; }
  .container { max-width: 1200px; margin: 18px auto; padding: 0 14px 40px 14px; }
  .card { background: #fff; border-radius: 8px; padding: 16px; box-shadow: 0 2px 10px rgba(0,0,0,0.06); margin-bottom: 16px; }
  .filter-bar { display: flex; gap: 12px; flex-wrap: wrap; align-items: flex-end; }
  .filter-bar label { display: block; font-size: 11px; font-weight: 800; color: #475569; margin-bottom: 4px; text-transform: uppercase; }
  .filter-bar input, .filter-bar select { padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; }
  .btn { padding: 9px 15px; border-radius: 6px; border: none; font-weight: 700; cursor: pointer; font-size: 13px; text-decoration: none; display: inline-block; }
  .btn-primary { background: #0B2545; color: #fff; }
  .btn-success { background: #059669; color: #fff; }
  .btn-print { background: #475569; color: #fff; }
  .alert-ok { background: #dcfce7; color: #166534; padding: 10px 14px; border-radius: 6px; margin-bottom: 14px; font-weight: 700; border: 1px solid #86efac; }
  .alert-err { background: #fee2e2; color: #991b1b; padding: 10px 14px; border-radius: 6px; margin-bottom: 14px; font-weight: 700; border: 1px solid #fca5a5; }

  /* Estilos fieles a tu tabla Excel */
  .excel-table { width: 100%; border-collapse: collapse; font-size: 13px; }
  .excel-table th, .excel-table td { border: 1px solid #334155; padding: 6px 8px; }
  .th-fecha { background: #f8fafc; text-align: center; font-weight: 800; width: 100px; }
  .th-ventas { background: #84cc16; color: #0f172a; text-align: center; font-weight: 800; width: 140px; }
  .th-gastos { background: #dc2626; color: #fff; text-align: center; font-weight: 800; width: 140px; }
  .th-obs { background: #dc2626; color: #fff; text-align: left; font-weight: 800; }
  .th-compras { background: #0284c7; color: #fff; text-align: center; font-weight: 800; width: 160px; }
  .col-ventas { background: #fef3c7; text-align: right; font-weight: 600; }
  .col-gastos { background: #fee2e2; text-align: right; color: #991b1b; font-weight: 600; }
  .col-obs { background: #fff5f5; font-size: 12px; color: #7f1d1d; }
  .col-compras { background: #e0f2fe; text-align: right; color: #075985; font-weight: 600; }
  .row-total-yellow { background: #facc15 !important; font-weight: 900; font-size: 15px; }
  .row-total-red { background: #dc2626 !important; color: #fff !important; font-weight: 900; font-size: 15px; }
  .row-total-blue { background: #0284c7 !important; color: #fff !important; font-weight: 900; font-size: 15px; }

  /* Bloque inferior naranja/verde (Resumen Utilidad) */
  .summary-grid { width: 100%; border-collapse: collapse; margin-top: 16px; font-size: 15px; }
  .summary-grid td { border: 1.5px solid #1e293b; padding: 10px 14px; }
  .bg-orange { background: #ea580c; color: #fff; font-weight: 700; }
  .bg-orange-light { background: #fb923c; color: #0f172a; font-weight: 800; text-align: right; }
  .bg-green-final { background: #4d7c0f; color: #fff; font-weight: 900; font-size: 18px; }
  .manual-input { width: 160px; padding: 6px 8px; border: 2px solid #0B2545; border-radius: 4px; font-size: 15px; font-weight: 800; text-align: right; background: #fff; }

  @media print {
    .no-print { display: none !important; }
    body { background: #fff; }
    .card { box-shadow: none; padding: 0; }
  }
</style>
</head>
<body>

<header class="no-print">
  <div>
    <h2>📊 Reporte Mensual Integral — <?= htmlspecialchars($branchLabel) ?></h2>
    <small style="opacity:.85;">Período: <?= htmlspecialchars($selectedMonth) ?> | Consolidación Automática de Ventas, Gastos, Compras y Corresponsal</small>
  </div>
  <div>
    <a href="dashboard.php">← Dashboard</a>
    <a href="cierre_corresponsal.php">🏦 Corresponsal</a>
    <a href="gastos_administrativos.php">💸 Gastos</a>
  </div>
</header>

<div class="container">

  <?php if ($msg): 
    [$type, $text] = explode(':', $msg, 2);
  ?>
    <div class="<?= $type === 'ok' ? 'alert-ok' : 'alert-err' ?>"><?= htmlspecialchars($text) ?></div>
  <?php endif; ?>

  <!-- Filtros -->
  <div class="card no-print">
    <form method="GET" class="filter-bar">
      <div>
        <label>Mes del Reporte:</label>
        <input type="month" name="mes" value="<?= htmlspecialchars($selectedMonth) ?>" required>
      </div>
      <?php if ($isAdmin): ?>
      <div>
        <label>Sucursal / Vista:</label>
        <select name="branch_id">
          <option value="0" <?= $branchId === 0 ? 'selected' : '' ?>>🌎 CONSOLIDADO (Ambos Locales)</option>
          <?php foreach ($branches as $b): ?>
            <option value="<?= (int)$b['id'] ?>" <?= $branchId === (int)$b['id'] ? 'selected' : '' ?>>
              🏪 <?= htmlspecialchars($b['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>
      <div>
        <button type="submit" class="btn btn-primary">🔍 Generar Reporte</button>
        <button type="button" onclick="window.print()" class="btn btn-print">🖨️ Imprimir</button>
      </div>
    </form>
  </div>

  <!-- Tabla Principal Diaria -->
  <div class="card">
    <table class="excel-table">
      <thead>
        <tr>
          <th class="th-fecha">FECHA</th>
          <th class="th-ventas">Ventas</th>
          <th class="th-gastos">GASTOS LOCAL</th>
          <th class="th-obs">OBSERVACIONES</th>
          <th class="th-compras">TOTAL COMPRAS</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($dailyData as $fecha => $d): 
          $obsGastos = implode(' | ', $d['gastos_obs']);
          $obsCompras = !empty($d['compras_obs']) ? '<br><small style="color:#0369a1;">(' . implode(', ', $d['compras_obs']) . ')</small>' : '';
        ?>
        <tr>
          <td style="text-align:center; font-weight:700;"><?= date('d/m/Y', strtotime($fecha)) ?></td>
          <td class="col-ventas"><?= $d['ventas'] > 0 ? '$' . number_format($d['ventas'], 0, ',', '.') : '' ?></td>
          <td class="col-gastos"><?= $d['gastos'] > 0 ? '$' . number_format($d['gastos'], 0, ',', '.') : '' ?></td>
          <td class="col-obs"><?= $obsGastos ?></td>
          <td class="col-compras">
            <?= $d['compras'] > 0 ? '$' . number_format($d['compras'], 0, ',', '.') . $obsCompras : '' ?>
          </td>
        </tr>
        <?php endforeach; ?>

        <!-- Fila de Totales -->
        <tr>
          <td class="row-total-yellow" style="text-align:center;">Total venta</td>
          <td class="row-total-yellow" style="text-align:right;">$ <?= number_format($totalVentasMes, 0, ',', '.') ?></td>
          <td class="row-total-red" style="text-align:right;">$ <?= number_format($totalGastosMes, 0, ',', '.') ?></td>
          <td class="row-total-red">TOTAL GASTOS DEL MES</td>
          <td class="row-total-blue" style="text-align:right;">$ <?= number_format($totalComprasMes, 0, ',', '.') ?></td>
        </tr>
      </tbody>
    </table>

    <!-- Bloque Inferior: Utilidad Sistema + Manuales (Bemovil / Bancolombia) + Recaudo Corresponsal -->
    <form method="POST">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
      <input type="hidden" name="save_manual" value="1">
      <input type="hidden" name="month_year" value="<?= htmlspecialchars($selectedMonth) ?>">
      <input type="hidden" name="branch_id" value="<?= $branchId ?>">

      <table class="summary-grid">
        <tr>
          <td class="bg-orange" style="width:45%;">Promedio / Utilidad <?= htmlspecialchars($branchLabel) ?> (Sistema)</td>
          <td class="bg-orange-light" style="width:30%; font-size:17px;">$ <?= number_format($utilidadSistema, 0, ',', '.') ?></td>
          <td style="font-size:12px; color:#475569;">Calculado automático desde ventas y costos (+IVA)</td>
        </tr>
        <tr>
          <td class="bg-orange">Bemovil <span style="font-size:11px; font-weight:normal;">(Ingreso Manual)</span></td>
          <td class="bg-orange-light">
            <input type="number" step="0.01" name="bemovil" id="inp_bemovil" class="manual-input" value="<?= htmlspecialchars($bemovil) ?>">
          </td>
          <td class="no-print" style="font-size:12px; color:#475569;">Digita el valor mensual de Bemovil</td>
        </tr>
        <tr>
          <td class="bg-orange">Recaudo Corresponsal (<?= htmlspecialchars($selectedMonth) ?>)</td>
          <td class="bg-orange-light">$ <?= number_format($recaudoCorresponsal, 0, ',', '.') ?></td>
          <td style="font-size:12px; color:#475569;">Jalado automático de Cierre Corresponsal</td>
        </tr>
        <tr>
          <td class="bg-orange">Recaudo Bancolombia <span style="font-size:11px; font-weight:normal;">(Ingreso Manual)</span></td>
          <td class="bg-orange-light">
            <input type="number" step="0.01" name="recaudo_bancolombia" id="inp_bancolombia" class="manual-input" value="<?= htmlspecialchars($recaudoBancolombia) ?>">
          </td>
          <td class="no-print" style="font-size:12px; color:#475569;">Digita el valor mensual de Recaudo Bancolombia</td>
        </tr>
        <tr>
          <td class="bg-green-final">UTILIDAD NETA FINAL (Ingresos + Utilidad − Gastos)</td>
          <td class="bg-green-final" style="text-align:right;" id="display_neto">$ <?= number_format($resultadoFinalNeto, 0, ',', '.') ?></td>
          <td class="no-print" style="text-align:center;">
            <button type="submit" class="btn btn-success">💾 Guardar Valores Manuales</button>
          </td>
        </tr>
      </table>
    </form>
  </div>
</div>

<script>
const UTILIDAD_SISTEMA = <?= json_encode((float)$utilidadSistema) ?>;
const RECAUDO_CORRESP  = <?= json_encode((float)$recaudoCorresponsal) ?>;
const TOTAL_GASTOS     = <?= json_encode((float)$totalGastosMes) ?>;

function recalcularFinal() {
  const bem = parseFloat(document.getElementById('inp_bemovil').value || 0) || 0;
  const ban = parseFloat(document.getElementById('inp_bancolombia').value || 0) || 0;
  const neto = (UTILIDAD_SISTEMA + bem + RECAUDO_CORRESP + ban) - TOTAL_GASTOS;
  const el = document.getElementById('display_neto');
  el.textContent = '$ ' + Math.round(neto).toLocaleString('es-CO');
}

document.getElementById('inp_bemovil').addEventListener('input', recalcularFinal);
document.getElementById('inp_bancolombia').addEventListener('input', recalcularFinal);
</script>

</body>
</html>