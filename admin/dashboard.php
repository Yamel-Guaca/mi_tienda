<?php
// admin/dashboard.php

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

// Validar sesión, rol Administrador (1) y cierre por inactividad (30 min)
require_role([1]);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken     = $_SESSION['csrf_token'];
$currentUserId = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);

$pdo = DB::getConnection();

/* ============================================================
1. CARGAR SUCURSALES Y MANEJAR SELECCIÓN
============================================================ */
$branches = [];
try {
    $hasActiveCol = (bool)$pdo->query("SHOW COLUMNS FROM branches LIKE 'active'")->fetch(PDO::FETCH_ASSOC);
    $sqlBranches  = $hasActiveCol
        ? "SELECT id, name FROM branches WHERE active = 1 ORDER BY name"
        : "SELECT id, name FROM branches ORDER BY name";
    $branches = $pdo->query($sqlBranches)->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Dashboard branches error: ' . $e->getMessage());
}

$currentBranchId = $_SESSION['branch_id'] ?? null;

// Si el admin cambia la sucursal
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['branch_id'])) {
    if (hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        $branchId = (int)$_POST['branch_id'];

        $stmt = $pdo->prepare("SELECT id, name FROM branches WHERE id = ? LIMIT 1");
        $stmt->execute([$branchId]);
        $branchRow = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($branchRow) {
            $_SESSION['branch_id']   = (int)$branchRow['id'];
            $_SESSION['branch_name'] = $branchRow['name'];
            $currentBranchId         = (int)$branchRow['id'];
        }
    }

    header("Location: dashboard.php");
    exit;
}

if ($currentBranchId === null && !empty($branches)) {
    $_SESSION['branch_id']   = (int)$branches[0]['id'];
    $_SESSION['branch_name'] = $branches[0]['name'];
    $currentBranchId         = (int)$branches[0]['id'];
}

/* ============================================================
2. CONSULTAS PARA ESTADÍSTICAS
============================================================ */
$totalProducts = 0;
$totalStock    = 0;
$salesToday    = 0;
$ordersToday   = 0;
$topProducts   = [];
$errorMsg      = '';

try {
    $stmt = $pdo->query("SELECT COUNT(*) AS total_products FROM products WHERE active = 1");
    $totalProducts = $stmt->fetchColumn();

    $stmt = $pdo->query("SELECT IFNULL(SUM(quantity),0) AS total_stock FROM inventory");
    $totalStock = $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT IFNULL(SUM(total),0) AS sales_today FROM orders WHERE DATE(created_at) = CURDATE() AND status != 'cancelado'");
    $stmt->execute();
    $salesToday = $stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) AS orders_today FROM orders WHERE DATE(created_at) = CURDATE()");
    $stmt->execute();
    $ordersToday = $stmt->fetchColumn();

    $stmt = $pdo->query("
        SELECT p.id, p.name, p.sku, IFNULL(SUM(oi.quantity),0) AS sold_qty, IFNULL(SUM(oi.subtotal),0) AS revenue
        FROM products p
        LEFT JOIN order_items oi ON p.id = oi.product_id
        LEFT JOIN orders o ON oi.order_id = o.id AND o.status != 'cancelado'
        GROUP BY p.id
        ORDER BY sold_qty DESC
        LIMIT 5
    ");
    $topProducts = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    error_log('Dashboard stats error: ' . $e->getMessage());
    $errorMsg = $e->getMessage();
}

// Cargar catálogo y agrupar solo los módulos habilitados para este usuario
$catalog = get_system_modules_catalog();
$allowedByArea = [];
foreach ($catalog as $modKey => $modInfo) {
    if (can_access_module($modKey)) {
        $allowedByArea[$modInfo['area']][$modKey] = $modInfo;
    }
}
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <title>Dashboard Administrador - Mi Tienda</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <style>
    body { font-family: Arial, sans-serif; margin: 0; padding: 0; background:#f4f6f8; color:#222; }
    header { background:#0a6; color:#fff; padding:12px 20px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
    .container { padding:20px; max-width:1100px; margin:0 auto; }
    .cards { display:flex; gap:16px; flex-wrap:wrap; margin-bottom:20px; }
    .card { background:#fff; padding:16px; border-radius:8px; box-shadow:0 1px 4px rgba(0,0,0,0.08); flex:1 1 220px; min-width:180px; }
    .card h3 { margin:0 0 8px 0; font-size:14px; color:#666; }
    .card p { margin:0; font-size:20px; font-weight:700; }
    table { width:100%; border-collapse:collapse; background:#fff; border-radius:8px; overflow:hidden; box-shadow:0 1px 4px rgba(0,0,0,0.06); }
    th, td { padding:10px 12px; border-bottom:1px solid #eee; text-align:left; }
    th { background:#fafafa; font-weight:600; }
    .small { font-size:13px; color:#666; }
    .top-actions { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
    a.button { background:#dc2626; color:#fff; padding:8px 12px; border-radius:6px; text-decoration:none; font-weight:bold; }
    .error { background:#ffe6e6; color:#900; padding:10px; border-radius:6px; margin-bottom:12px; }
    .branch-select { margin-right:10px; }
    .branch-select select { padding:6px 10px; border-radius:6px; border:1px solid #ccc; font-weight:bold; }

    .quick-links-wrapper {
        max-width: 1100px;
        margin: 16px auto 0 auto;
        padding: 0 20px;
        font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    }
    .area-group {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 8px;
        padding: 12px 14px;
        margin-bottom: 10px;
    }
    .area-group-title {
        font-weight: 700;
        font-size: 12px;
        text-transform: uppercase;
        letter-spacing: 0.4px;
        color: #64748b;
        margin-bottom: 8px;
        display: block;
    }
    .area-buttons {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
    }
    .quick-btn {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 7px 12px;
        background-color: #f1f5f9;
        color: #1e293b;
        text-decoration: none;
        border-radius: 6px;
        font-size: 13px;
        font-weight: 600;
        border: 1px solid #cbd5e1;
        transition: all 0.15s ease-in-out;
    }
    .quick-btn:hover {
        background-color: #e2e8f0;
        color: #0f172a;
        border-color: #94a3b8;
        transform: translateY(-1px);
    }
    .quick-btn-primary { background-color: #2563eb; color: #ffffff; border-color: #1d4ed8; }
    .quick-btn-primary:hover { background-color: #1d4ed8; color: #ffffff; }
    .quick-btn-success { background-color: #059669; color: #ffffff; border-color: #047857; }
    .quick-btn-success:hover { background-color: #047857; color: #ffffff; }
    .quick-btn-danger  { background-color: #dc2626; color: #ffffff; border-color: #b91c1c; }
    .quick-btn-danger:hover  { background-color: #b91c1c; color: #ffffff; }
    .quick-btn-master  { background-color: #7c3aed; color: #ffffff; border-color: #6d28d9; }
    .quick-btn-master:hover  { background-color: #6d28d9; color: #ffffff; }
  </style>
</head>
<body>
  <header>
    <div>
      <strong>Mi Tienda</strong> — Panel Administrador
    </div>

    <div class="top-actions">
      <form method="POST" action="dashboard.php" class="branch-select">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <select name="branch_id" onchange="this.form.submit()">
          <?php foreach ($branches as $b): ?>
            <option value="<?= (int)$b['id'] ?>" <?= ((int)$b['id'] === (int)$currentBranchId) ? 'selected' : '' ?>>
              <?= htmlspecialchars($b['name'], ENT_QUOTES, 'UTF-8') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </form>

      <span class="small">Usuario: <strong><?= htmlspecialchars($_SESSION['user']['email'] ?? '---', ENT_QUOTES, 'UTF-8') ?></strong></span>
      <a class="button" href="/mi_tienda/admin/login.php?logout=1">🚪 Cerrar sesión</a>
    </div>
  </header>

  <div class="quick-links-wrapper">
      <?php if ($currentUserId === 1): ?>
      <div class="area-group" style="border-left:4px solid #7c3aed;">
          <span class="area-group-title">Autoridad Máxima (Administrador Principal)</span>
          <div class="area-buttons">
              <a href="/mi_tienda/admin/permisos.php" class="quick-btn quick-btn-master">🛡️ Control de Permisos por Usuario</a>
              <a href="/mi_tienda/admin/configuracion_turnos.php" class="quick-btn quick-btn-master">⏱️ Configurar Horas de Turno</a>
          </div>
      </div>
      <?php endif; ?>

      <?php foreach ($allowedByArea as $areaTitle => $modulesInArea): ?>
      <div class="area-group">
          <span class="area-group-title"><?= htmlspecialchars($areaTitle, ENT_QUOTES, 'UTF-8') ?></span>
          <div class="area-buttons">
              <?php foreach ($modulesInArea as $mInfo): ?>
                  <a href="<?= htmlspecialchars($mInfo['url'], ENT_QUOTES, 'UTF-8') ?>"
                     class="quick-btn <?= htmlspecialchars($mInfo['btn_class'], ENT_QUOTES, 'UTF-8') ?>">
                      <?= $mInfo['icon'] ?> <?= htmlspecialchars($mInfo['label'], ENT_QUOTES, 'UTF-8') ?>
                  </a>
              <?php endforeach; ?>
          </div>
      </div>
      <?php endforeach; ?>
  </div>

  <div class="container">
    <?php if (!empty($errorMsg)): ?>
      <div class="error">Error al cargar estadísticas: <?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <div class="cards">
      <div class="card">
        <h3>Total de productos activos</h3>
        <p><?= intval($totalProducts) ?></p>
      </div>
      <div class="card">
        <h3>Stock total</h3>
        <p><?= intval($totalStock) ?></p>
      </div>
      <div class="card">
        <h3>Ventas hoy</h3>
        <p>$<?= number_format((float)$salesToday, 2, '.', ',') ?></p>
      </div>
      <div class="card">
        <h3>Pedidos hoy</h3>
        <p><?= intval($ordersToday) ?></p>
      </div>
    </div>

    <h2>Productos más vendidos</h2>
    <table>
      <thead>
        <tr>
          <th>Producto</th>
          <th>SKU</th>
          <th>Cantidad vendida</th>
          <th>Ingresos</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!empty($topProducts)): ?>
          <?php foreach ($topProducts as $p): ?>
            <tr>
              <td><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?></td>
              <td><?= htmlspecialchars($p['sku'], ENT_QUOTES, 'UTF-8') ?></td>
              <td><?= intval($p['sold_qty']) ?></td>
              <td>$<?= number_format((float)$p['revenue'], 2, '.', ',') ?></td>
            </tr>
          <?php endforeach; ?>
        <?php else: ?>
          <tr><td colspan="4" class="small">No hay datos de ventas aún.</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</body>
</html>