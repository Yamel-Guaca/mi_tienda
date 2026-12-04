<?php
// admin/invoices_list.php
session_start();
require_once __DIR__ . '/../includes/db.php';

// Validar sesión iniciada
if (!isset($_SESSION['user'])) {
    header("Location: login.php");
    exit;
}

$pdo = DB::getConnection();

// Datos del usuario logueado
$userRoleId   = (int)($_SESSION['user']['role_id'] ?? 0);
$userBranchId = (int)($_SESSION['branch_id'] ?? $_SESSION['user']['branch_id'] ?? 0);

// --- Paginación y Filtros ---
$limit = 20; // Límite de facturas por página
$page  = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$offset = ($page - 1) * $limit;

$startDate    = trim($_GET['start_date'] ?? '');
$endDate      = trim($_GET['end_date'] ?? '');
$search       = trim($_GET['search'] ?? '');
$methodFilter = trim($_GET['method'] ?? 'all'); // all, efectivo, virtual, mixto

// Construir cláusula WHERE
$where  = [];
$params = [];

// RESTRICCIÓN POR SUCURSAL:
// Si el usuario NO es Administrador (1) ni Supervisor (2), solo ve las facturas de su sucursal
if (!in_array($userRoleId, [1, 2])) {
    $where[] = "o.branch_id = :user_branch_id";
    $params[':user_branch_id'] = $userBranchId;
}

if (!empty($startDate)) {
    $where[] = "DATE(o.created_at) >= :start_date";
    $params[':start_date'] = $startDate;
}

if (!empty($endDate)) {
    $where[] = "DATE(o.created_at) <= :end_date";
    $params[':end_date'] = $endDate;
}

if (!empty($search)) {
    // Extraer solo los números por si el usuario escribe prefijos como "O12786", "#12786", "F-12786"
    $cleanId = preg_replace('/[^0-9]/', '', $search);

    if (!empty($cleanId) && is_numeric($cleanId)) {
        $where[] = "(o.id = :clean_id OR o.customer_name LIKE :search_like)";
        $params[':clean_id'] = (int)$cleanId;
        $params[':search_like'] = '%' . $search . '%';
    } else {
        $where[] = "o.customer_name LIKE :search_like";
        $params[':search_like'] = '%' . $search . '%';
    }
}

if ($methodFilter === 'efectivo') {
    $where[] = "EXISTS (SELECT 1 FROM payments p WHERE p.order_id = o.id AND LOWER(p.method) = 'efectivo')
                AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.order_id = o.id AND LOWER(p.method) != 'efectivo')";
} elseif ($methodFilter === 'virtual') {
    $where[] = "EXISTS (SELECT 1 FROM payments p WHERE p.order_id = o.id AND LOWER(p.method) != 'efectivo')";
} elseif ($methodFilter === 'mixto') {
    $where[] = "(SELECT COUNT(*) FROM payments p WHERE p.order_id = o.id) > 1";
}

$whereClause = !empty($where) ? "WHERE " . implode(" AND ", $where) : "";

// 1. Contar total de registros filtrados
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM orders o $whereClause");
foreach ($params as $key => $val) {
    if ($key === ':clean_id' || $key === ':user_branch_id') {
        $countStmt->bindValue($key, $val, PDO::PARAM_INT);
    } else {
        $countStmt->bindValue($key, $val);
    }
}
$countStmt->execute();
$totalOrders = (int)$countStmt->fetchColumn();
$totalPages  = max(1, (int)ceil($totalOrders / $limit));

if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $limit;
}

// 2. Consultar facturas de la página actual con resumen agrupado de pagos (sin duplicar filas)
$sql = "SELECT 
            o.id, 
            o.customer_name, 
            o.total, 
            o.status, 
            o.created_at, 
            o.branch_id,
            (SELECT GROUP_CONCAT(LOWER(TRIM(p.method)) SEPARATOR ',') FROM payments p WHERE p.order_id = o.id) AS payment_methods,
            (SELECT COUNT(*) FROM payments p WHERE p.order_id = o.id AND LOWER(p.method) IN ('pago virtual', 'virtual')) AS virtual_count,
            (SELECT COALESCE(SUM(p.change_given), 0) FROM payments p WHERE p.order_id = o.id AND LOWER(p.method) IN ('pago virtual', 'virtual')) AS virtual_cash_change
        FROM orders o
        $whereClause 
        ORDER BY o.created_at DESC, o.id DESC 
        LIMIT :limit OFFSET :offset";

$stmt = $pdo->prepare($sql);

foreach ($params as $key => $val) {
    if ($key === ':clean_id' || $key === ':user_branch_id') {
        $stmt->bindValue($key, $val, PDO::PARAM_INT);
    } else {
        $stmt->bindValue($key, $val);
    }
}
$stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);

$stmt->execute();
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Función auxiliar para mantener todos los filtros activos al cambiar de página
function buildPageUrl(int $pageNum, string $start, string $end, string $search, string $method): string {
    $query = ['page' => $pageNum];
    if (!empty($start))  $query['start_date'] = $start;
    if (!empty($end))    $query['end_date']   = $end;
    if (!empty($search)) $query['search']     = $search;
    if ($method !== '' && $method !== 'all') $query['method'] = $method;
    return '?' . http_build_query($query);
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Listado de Facturas</title>
<style>
body { font-family: Arial, sans-serif; margin: 20px; background: #f8fafc; color: #333; }
.container { max-width: 1180px; margin: 0 auto; background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 2px 8px rgba(0,0,0,0.08); }
h1 { margin-top: 0; color: #1e293b; }
table { border-collapse: collapse; width: 100%; margin-top: 15px; }
th, td { border: 1px solid #e2e8f0; padding: 10px; text-align: left; font-size: 14px; }
th { background: #f1f5f9; font-weight: 600; }
.btn { padding: 6px 10px; border-radius: 4px; text-decoration: none; margin-right: 4px; display: inline-block; font-size: 13px; font-weight: 600; }
.btn-danger { background: #d9534f; color: #fff; }
.btn-danger:hover { background: #c9302c; }
.btn-secondary { background: #0078d4; color: #fff; }
.btn-secondary:hover { background: #005a9e; }
.btn-filter { background: #28a745; color: #fff; border: 0; cursor: pointer; padding: 8px 12px; border-radius: 4px; font-weight: 600; }
.btn-clear { background: #6c757d; color: #fff; }

/* Etiquetas de métodos de pago */
.pay-badge { display: inline-block; padding: 3px 8px; border-radius: 12px; font-size: 11px; font-weight: 700; margin: 1px 2px 1px 0; }
.pay-cash { background: #dcfce7; color: #166534; }
.pay-virtual { background: #e0f2fe; color: #075985; }
.pay-other { background: #f3e8ff; color: #6b21a8; }
.pico-note { display: block; font-size: 11px; color: #dc2626; font-weight: 700; margin-top: 2px; }

/* Filtros y Paginación */
.filter-box { background: #f8fafc; border: 1px solid #e2e8f0; padding: 12px; border-radius: 6px; margin-bottom: 15px; display: flex; gap: 12px; align-items: flex-end; flex-wrap: wrap; }
.filter-group { display: flex; flex-direction: column; gap: 4px; }
.filter-group label { font-size: 13px; font-weight: 600; color: #475569; }
.filter-group input, .filter-group select { padding: 7px; border: 1px solid #cbd5e1; border-radius: 4px; font-size: 14px; }

.pagination { display: flex; justify-content: space-between; align-items: center; margin-top: 20px; padding-top: 15px; border-top: 1px solid #e2e8f0; }
.pagination-nav { display: flex; gap: 8px; align-items: center; }
.btn-page { background: #0078d4; color: #fff; padding: 8px 14px; border-radius: 6px; text-decoration: none; font-weight: bold; }
.btn-page.disabled { background: #cbd5e1; color: #94a3b8; pointer-events: none; cursor: default; }
.page-info { font-size: 14px; color: #475569; font-weight: 600; }
</style>
</head>
<body>

<div class="container">
<h1>📋 Listado de Facturas</h1>

<p class="small">
  Enlaces rápidos: 
  <a href="pos.php?mode=tactil" class="btn btn-clear">⬅ Volver al POS</a>
  <a href="reporte_transferencias.php" class="btn btn-secondary">📲 Reporte Transferencias</a>
</p>

<!-- Formulario de Búsqueda y Filtros -->
<form method="GET" class="filter-box">
    <div class="filter-group" style="flex: 1; min-width: 200px;">
        <label for="search">N° Factura / Cliente:</label>
        <input type="text" id="search" name="search" value="<?= htmlspecialchars($search) ?>" placeholder="Ej: O12786, 12786 o nombre cliente" autocomplete="off">
    </div>
    <div class="filter-group">
        <label for="method">Método de Pago:</label>
        <select id="method" name="method">
            <option value="all" <?= $methodFilter === 'all' ? 'selected' : '' ?>>Todos</option>
            <option value="efectivo" <?= $methodFilter === 'efectivo' ? 'selected' : '' ?>>💵 Solo Efectivo</option>
            <option value="virtual" <?= $methodFilter === 'virtual' ? 'selected' : '' ?>>📲 Con Transferencia / Virtual</option>
            <option value="mixto" <?= $methodFilter === 'mixto' ? 'selected' : '' ?>>🔗 Pagos Múltiples / Mixtos</option>
        </select>
    </div>
    <div class="filter-group">
        <label for="start_date">Fecha Desde:</label>
        <input type="date" id="start_date" name="start_date" value="<?= htmlspecialchars($startDate) ?>">
    </div>
    <div class="filter-group">
        <label for="end_date">Fecha Hasta:</label>
        <input type="date" id="end_date" name="end_date" value="<?= htmlspecialchars($endDate) ?>">
    </div>
    <button type="submit" class="btn-filter">🔍 Buscar</button>

    <?php if (!empty($startDate) || !empty($endDate) || !empty($search) || $methodFilter !== 'all'): ?>
        <a href="invoices_list.php" class="btn btn-clear">Limpiar filtros</a>
    <?php endif; ?>
</form>

<table>
  <thead>
    <tr>
      <th>ID</th>
      <th>Cliente</th>
      <th>Total</th>
      <th>Método(s) de Pago</th>
      <th>Estado</th>
      <th>Fecha</th>
      <th>Acciones</th>
    </tr>
  </thead>
  <tbody>
    <?php if (!empty($orders)): ?>
      <?php foreach ($orders as $order): 
        $rawMethods = !empty($order['payment_methods']) ? explode(',', $order['payment_methods']) : [];
        $virtualCount = (int)($order['virtual_count'] ?? 0);
        $virtualChange = (float)($order['virtual_cash_change'] ?? 0);

        $hasCash = in_array('efectivo', $rawMethods, true);
        $otherMethods = array_unique(array_filter($rawMethods, function($m) {
            return $m !== '' && $m !== 'efectivo' && $m !== 'pago virtual' && $m !== 'virtual';
        }));
      ?>
        <tr>
          <td><strong>#<?= htmlspecialchars($order['id']) ?></strong></td>
          <td><?= htmlspecialchars($order['customer_name'] ?? 'Cliente General') ?></td>
          <td><strong>$<?= number_format((float)$order['total'], 2, ",", ".") ?></strong></td>
          <td>
            <?php if ($virtualCount > 0): ?>
              <span class="pay-badge pay-virtual">
                📲 Virtual<?= $virtualCount > 1 ? " (x{$virtualCount})" : '' ?>
              </span>
            <?php endif; ?>
            <?php if ($hasCash): ?>
              <span class="pay-badge pay-cash">💵 Efectivo</span>
            <?php endif; ?>
            <?php foreach ($otherMethods as $om): ?>
              <span class="pay-badge pay-other"><?= htmlspecialchars(ucfirst($om)) ?></span>
            <?php endforeach; ?>
            <?php if (empty($rawMethods)): ?>
              <span style="color:#94a3b8; font-size:12px;">—</span>
            <?php endif; ?>
            <?php if ($virtualChange > 0.01): ?>
              <span class="pico-note">Vuelto gaveta: $<?= number_format($virtualChange, 0, ',', '.') ?></span>
            <?php endif; ?>
          </td>
          <td>
            <?php if ($order['status'] === 'cancelado'): ?>
              <span style="color:#d9534f; font-weight:bold;">Anulada</span>
            <?php else: ?>
              <span style="color:#28a745; font-weight:bold;"><?= htmlspecialchars(ucfirst($order['status'])) ?></span>
            <?php endif; ?>
          </td>
          <td><?= htmlspecialchars($order['created_at']) ?></td>
          <td>
            <!-- Botón de reimpresión -->
            <a href="invoice_print.php?order_id=<?= $order['id'] ?>" 
               target="_blank" 
               class="btn btn-secondary">Reimprimir</a>

            <!-- Botón de anular solo para Administrador (1) o Supervisor (2) -->
            <?php if ($order['status'] !== 'cancelado'): ?>
              <?php if (in_array($userRoleId, [1, 2])): ?>
                <a href="invoice_delete.php?order_id=<?= $order['id'] ?>"
                   onclick="return confirm('¿Seguro que deseas anular la factura #<?= $order['id'] ?>?');"
                   class="btn btn-danger">Anular</a>
              <?php else: ?>
                <span style="color:gray; font-size:12px;">Sin permisos</span>
              <?php endif; ?>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
    <?php else: ?>
      <tr>
        <td colspan="7" style="text-align:center; color:#64748b; padding:20px;">
          No se encontraron facturas que coincidan con la búsqueda o con su sucursal asignada.
        </td>
      </tr>
    <?php endif; ?>
  </tbody>
</table>

<!-- Paginación con Flechas -->
<div class="pagination">
    <div class="page-info">
        Mostrando página <strong><?= $page ?></strong> de <strong><?= $totalPages ?></strong> (Total: <?= $totalOrders ?> facturas)
    </div>
    <div class="pagination-nav">
        <!-- Flecha Izquierda (Anterior) -->
        <a href="<?= buildPageUrl($page - 1, $startDate, $endDate, $search, $methodFilter) ?>" 
           class="btn-page <?= $page <= 1 ? 'disabled' : '' ?>">
            ◀ Anterior
        </a>

        <!-- Flecha Derecha (Siguiente) -->
        <a href="<?= buildPageUrl($page + 1, $startDate, $endDate, $search, $methodFilter) ?>" 
           class="btn-page <?= $page >= $totalPages ? 'disabled' : '' ?>">
            Siguiente ▶
        </a>
    </div>
</div>

</div>

</body>
</html>