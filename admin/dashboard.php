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
$totalProducts  = 0;
$totalStock     = 0;
$salesToday     = 0;
$ordersToday    = 0;
$connectedToday = 0;
$topProducts    = [];
$errorMsg       = '';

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

    $stmt = $pdo->query("SELECT COUNT(*) FROM user_attendance_logs WHERE work_date = CURDATE()");
    $connectedToday = (int)$stmt->fetchColumn();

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
  <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=5">
  <style>
    :root {
      --bg-page: #f4f6f8;
      --bg-card: #ffffff;
      --border: #e2e8f0;
      --text-main: #1e293b;
      --text-muted: #64748b;
      --primary: #2563eb;
      --header-bg: #059669;
      --danger: #dc2626;
      --radius: 10px;
      --shadow: 0 2px 6px rgba(15, 23, 42, 0.06);
      --max-w: 1400px;
    }

    *, *::before, *::after {
      box-sizing: border-box;
    }

    body {
      font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif;
      margin: 0;
      padding: 0;
      background: var(--bg-page);
      color: var(--text-main);
      line-height: 1.45;
      font-size: clamp(14px, 1vw, 16px);
    }

    /* ================= HEADER ================= */
    header {
      background: var(--header-bg);
      color: #fff;
      padding: clamp(12px, 1.5vw, 18px) clamp(14px, 2.5vw, 28px);
      display: flex;
      justify-content: space-between;
      align-items: center;
      flex-wrap: wrap;
      gap: 12px;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12);
    }

    .brand-title {
      font-size: clamp(16px, 1.4vw, 22px);
      font-weight: 600;
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .top-actions {
      display: flex;
      gap: 10px;
      align-items: center;
      flex-wrap: wrap;
    }

    .branch-select {
      margin: 0;
    }

    .branch-select select {
      padding: 8px 12px;
      border-radius: 8px;
      border: 1px solid rgba(255,255,255,0.4);
      background: #fff;
      color: #0f172a;
      font-weight: 700;
      font-size: 0.9rem;
      cursor: pointer;
      min-height: 38px;
    }

    .user-pill {
      font-size: 0.85rem;
      opacity: 0.95;
      background: rgba(255, 255, 255, 0.15);
      padding: 6px 10px;
      border-radius: 6px;
    }

    a.button {
      background: var(--danger);
      color: #fff;
      padding: 8px 14px;
      border-radius: 8px;
      text-decoration: none;
      font-weight: 700;
      font-size: 0.9rem;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
      min-height: 38px;
      transition: background 0.15s ease;
    }
    a.button:hover { background: #b91c1c; }

    /* ================= LAYOUT CONTENEDORES ================= */
    .quick-links-wrapper,
    .container {
      width: 100%;
      max-width: var(--max-w);
      margin: 0 auto;
      padding: clamp(12px, 2vw, 24px);
    }
    .quick-links-wrapper {
      padding-bottom: 0;
    }

    /* ================= MÓDULOS Y ACCESOS RÁPIDOS ================= */
    .area-group {
      background: var(--bg-card);
      border: 1px solid var(--border);
      border-radius: var(--radius);
      padding: clamp(12px, 1.5vw, 18px);
      margin-bottom: 12px;
      box-shadow: var(--shadow);
    }

    .area-group-title {
      font-weight: 700;
      font-size: 0.78rem;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      color: var(--text-muted);
      margin-bottom: 10px;
      display: block;
    }

    .area-buttons {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(190px, 1fr));
      gap: 10px;
    }

    .quick-btn {
      display: inline-flex;
      align-items: center;
      justify-content: flex-start;
      gap: 8px;
      padding: 10px 14px;
      background-color: #f1f5f9;
      color: #1e293b;
      text-decoration: none;
      border-radius: 8px;
      font-size: 0.88rem;
      font-weight: 600;
      border: 1px solid #cbd5e1;
      transition: all 0.15s ease-in-out;
      min-height: 42px;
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

    /* ================= TARJETAS ESTADÍSTICAS ================= */
    .cards {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
      gap: clamp(12px, 1.5vw, 20px);
      margin-bottom: clamp(18px, 2vw, 28px);
    }

    .card {
      background: var(--bg-card);
      padding: clamp(14px, 1.6vw, 22px);
      border-radius: var(--radius);
      border: 1px solid var(--border);
      box-shadow: var(--shadow);
      display: flex;
      flex-direction: column;
      justify-content: center;
    }

    .card h3 {
      margin: 0 0 6px 0;
      font-size: clamp(0.82rem, 0.9vw, 0.95rem);
      color: var(--text-muted);
      font-weight: 600;
    }

    .card p {
      margin: 0;
      font-size: clamp(1.25rem, 1.8vw, 1.85rem);
      font-weight: 800;
      color: #0f172a;
      word-break: break-word;
    }

    /* ================= TABLA RESPONSIVA ================= */
    .section-title {
      font-size: clamp(1.1rem, 1.3vw, 1.4rem);
      margin: 0 0 12px 0;
      color: #0f172a;
    }

    .table-responsive {
      width: 100%;
      overflow-x: auto;
      -webkit-overflow-scrolling: touch;
      background: var(--bg-card);
      border-radius: var(--radius);
      border: 1px solid var(--border);
      box-shadow: var(--shadow);
    }

    table {
      width: 100%;
      min-width: 520px;
      border-collapse: collapse;
    }

    th, td {
      padding: clamp(10px, 1.2vw, 16px) clamp(12px, 1.4vw, 18px);
      border-bottom: 1px solid #f1f5f9;
      text-align: left;
    }

    th {
      background: #f8fafc;
      font-weight: 700;
      color: #334155;
      font-size: 0.9rem;
      white-space: nowrap;
    }

    tbody tr:last-child td {
      border-bottom: none;
    }

    tbody tr:hover {
      background: #f8fafc;
    }

    .small { font-size: 0.88rem; color: var(--text-muted); }
    .error {
      background: #fee2e2;
      border: 1px solid #fecaca;
      color: #991b1b;
      padding: 12px 14px;
      border-radius: 8px;
      margin-bottom: 16px;
      font-weight: 600;
    }

    /* ================= TELEVISORES / PANTALLAS GRANDES (Full HD / 4K) ================= */
    @media (min-width: 1600px) {
      :root {
        --max-w: 1860px;
      }
      body {
        font-size: 18px;
      }
      .cards {
        grid-template-columns: repeat(5, 1fr);
      }
      .area-buttons {
        grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
      }
      .quick-btn {
        font-size: 1rem;
        padding: 13px 16px;
      }
    }

    /* ================= TABLETS ================= */
    @media (max-width: 1024px) {
      .area-buttons {
        grid-template-columns: repeat(auto-fill, minmax(170px, 1fr));
      }
      .cards {
        grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
      }
    }

    /* ================= CELULARES ================= */
    @media (max-width: 640px) {
      header {
        flex-direction: column;
        align-items: stretch;
        text-align: center;
      }
      .brand-title {
        justify-content: center;
      }
      .top-actions {
        flex-direction: column;
        align-items: stretch;
        width: 100%;
      }
      .branch-select select,
      .user-pill,
      a.button {
        width: 100%;
        text-align: center;
      }
      .area-buttons {
        grid-template-columns: 1fr;
      }
      .cards {
        grid-template-columns: 1fr 1fr;
      }
      /* La quinta tarjeta (Personal conectado hoy) ocupa todo el ancho para verse simétrica */
      .cards .card:last-child:nth-child(odd) {
        grid-column: 1 / -1;
      }
    }

    /* ================= CELULARES MUY PEQUEÑOS (< 380px) ================= */
    @media (max-width: 380px) {
      .cards {
        grid-template-columns: 1fr;
      }
    }
  </style>
</head>
<body>
  <header>
    <div class="brand-title">
      <strong>Mi Tienda</strong> <span>— Panel Administrador</span>
    </div>

    <div class="top-actions">
      <form method="POST" action="dashboard.php" class="branch-select">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <select name="branch_id" onchange="this.form.submit()" aria-label="Seleccionar sucursal">
          <?php foreach ($branches as $b): ?>
            <option value="<?= (int)$b['id'] ?>" <?= ((int)$b['id'] === (int)$currentBranchId) ? 'selected' : '' ?>>
              <?= htmlspecialchars($b['name'], ENT_QUOTES, 'UTF-8') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </form>

      <span class="user-pill">Usuario: <strong><?= htmlspecialchars($_SESSION['user']['email'] ?? '---', ENT_QUOTES, 'UTF-8') ?></strong></span>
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
      <div class="card" style="border-left:4px solid #2563eb;">
        <h3>Personal conectado hoy</h3>
        <p>
          <a href="/mi_tienda/admin/dias_laborados.php" style="color:#2563eb;text-decoration:none;">
            <?= intval($connectedToday) ?> empleado(s)
          </a>
        </p>
      </div>
    </div>

    <h2 class="section-title">Productos más vendidos</h2>
    <div class="table-responsive">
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
  </div>
</body>
</html>