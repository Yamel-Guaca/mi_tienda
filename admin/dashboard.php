<?php
// admin/dashboard.php

// Mostrar errores solo en desarrollo; quítalo en producción
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// ✅ NO usar session_start() aquí (ya está en auth_functions.php)
require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

// ✅ Validar sesión iniciada
if (!isset($_SESSION['user'])) {
    header("Location: login.php");
    exit;
}

// ✅ Restringir acceso: solo Administrador (role_id = 1)
if ((int)($_SESSION['user']['role_id'] ?? 0) !== 1) {
    die("Acceso denegado. Solo el Administrador puede entrar al Dashboard.");
}

// Conexión PDO
$pdo = DB::getConnection();

/* ============================================================
   1. CARGAR SUCURSALES Y MANEJAR SELECCIÓN
============================================================ */

// Obtener sucursales activas
$stmt = $pdo->query("SELECT id, name FROM branches WHERE active = 1 ORDER BY name");
$branches = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Sucursal actual en sesión
$currentBranchId = $_SESSION['branch_id'] ?? null;

// Si el admin cambia la sucursal
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['branch_id'])) {
    $branchId = (int) $_POST['branch_id'];

    // Validar que exista
    $stmt = $pdo->prepare("SELECT id FROM branches WHERE id = ?");
    $stmt->execute([$branchId]);

    if ($stmt->fetch()) {
        $_SESSION['branch_id'] = $branchId;
        $currentBranchId = $branchId;
    }

    header("Location: dashboard.php");
    exit;
}

// Si no hay sucursal seleccionada, asignar la primera
if ($currentBranchId === null && !empty($branches)) {
    $_SESSION['branch_id'] = $branches[0]['id'];
    $currentBranchId = $branches[0]['id'];
}

/* ============================================================
   2. CONSULTAS PARA ESTADÍSTICAS (NO SE TOCAN)
============================================================ */

try {
    // Total de productos
    $stmt = $pdo->query("SELECT COUNT(*) AS total_products FROM products WHERE active = 1");
    $totalProducts = $stmt->fetchColumn();

    // Stock total (suma de inventory.quantity)
    $stmt = $pdo->query("SELECT IFNULL(SUM(quantity),0) AS total_stock FROM inventory");
    $totalStock = $stmt->fetchColumn();

    // Ventas del día
    $stmt = $pdo->prepare("SELECT IFNULL(SUM(total),0) AS sales_today FROM orders WHERE DATE(created_at) = CURDATE() AND status != 'cancelado'");
    $stmt->execute();
    $salesToday = $stmt->fetchColumn();

    // Pedidos del día
    $stmt = $pdo->prepare("SELECT COUNT(*) AS orders_today FROM orders WHERE DATE(created_at) = CURDATE()");
    $stmt->execute();
    $ordersToday = $stmt->fetchColumn();

    // Top productos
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

} catch (Exception $e) {
    $errorMsg = $e->getMessage();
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
    header { background:#0a6; color:#fff; padding:12px 20px; display:flex; justify-content:space-between; align-items:center; }
    .container { padding:20px; max-width:1100px; margin:0 auto; }
    .cards { display:flex; gap:16px; flex-wrap:wrap; margin-bottom:20px; }
    .card { background:#fff; padding:16px; border-radius:8px; box-shadow:0 1px 4px rgba(0,0,0,0.08); flex:1 1 220px; min-width:180px; }
    .card h3 { margin:0 0 8px 0; font-size:14px; color:#666; }
    .card p { margin:0; font-size:20px; font-weight:700; }
    table { width:100%; border-collapse:collapse; background:#fff; border-radius:8px; overflow:hidden; box-shadow:0 1px 4px rgba(0,0,0,0.06); }
    th, td { padding:10px 12px; border-bottom:1px solid #eee; text-align:left; }
    th { background:#fafafa; font-weight:600; }
    .small { font-size:13px; color:#666; }
    .top-actions { display:flex; gap:8px; align-items:center; }
    a.button { background:#0a6; color:#fff; padding:8px 12px; border-radius:6px; text-decoration:none; }
    .error { background:#ffe6e6; color:#900; padding:10px; border-radius:6px; margin-bottom:12px; }
    .branch-select { margin-right:20px; }
    .branch-select select { padding:6px; border-radius:6px; border:1px solid #ccc; }
  </style>
</head>
<body>
  <header>
    <div>
      <strong>Mi Tienda</strong> — Panel Administrador      
    </div>

    <div class="top-actions">

      <!-- ✅ SELECTOR DE SUCURSAL -->
      <form method="POST" action="dashboard.php" class="branch-select">
        <select name="branch_id" onchange="this.form.submit()">
          <?php foreach ($branches as $b): ?>
            <option value="<?= $b['id'] ?>" <?= ($b['id'] == $currentBranchId) ? 'selected' : '' ?>>
              <?= htmlspecialchars($b['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </form>

      <span class="small">Usuario: <strong><?=htmlspecialchars($_SESSION['user']['email'] ?? '---')?></strong></span>
      <a class="button" href="/mi_tienda/admin/login.php?logout=1" onclick="event.preventDefault(); document.getElementById('logout-form').submit();">Cerrar sesión</a>
      <form id="logout-form" method="post" action="/mi_tienda/admin/login.php" style="display:none;">
        <input type="hidden" name="logout" value="1">
      </form>
    </div>
  </header>

  <!-- ✅ ENLACES RÁPIDOS COMPLETOS -->
<div class="quick-links-container">
    <span class="quick-links-title">Enlaces rápidos:</span>
    <a href="/mi_tienda/admin/productos.php" class="quick-btn">📦 Gestión de productos</a>
    <a href="/mi_tienda/admin/inventario.php" class="quick-btn">📋 Inventario</a>
    <a href="/mi_tienda/admin/inventario_bajo.php" class="quick-btn">⚠️ Inventario bajo</a>
    <a href="/mi_tienda/admin/kardex.php" class="quick-btn">🔄 Kardex</a>
    <a href="/mi_tienda/admin/categorias.php" class="quick-btn">🏷️ Categorías</a>
    <a href="/mi_tienda/admin/subcategorias.php" class="quick-btn">🔖 Subcategorías</a>
    <a href="/mi_tienda/admin/pedidos.php" class="quick-btn">🚚 Pedidos</a>
    <a href="/mi_tienda/admin/cierres_diarios.php" class="quick-btn">🔒 Cierres diarios</a>
    <a href="/mi_tienda/admin/usuarios.php" class="quick-btn">👥 Usuarios</a>
    <a href="/mi_tienda/admin/sucursales.php" class="quick-btn">🏢 Sucursales</a>
    <a href="/mi_tienda/admin/caja.php" class="quick-btn">💵 Caja</a>
    <a href="/mi_tienda/admin/reportes.php" class="quick-btn">📊 Reportes</a>
    <a href="/mi_tienda/admin/pos.php" class="quick-btn quick-btn-primary">🖥️ POS</a>
    <a href="/mi_tienda/admin/reportes_ganancias.php" class="quick-btn">📈 Reporte de Ganancias</a>
    <a href="/mi_tienda/admin/invoices_list.php" class="quick-btn quick-btn-danger">🗑️ Borrar Factura</a>
    <a href="/mi_tienda/admin/branch_visibility.php" class="quick-btn">👁️ Visibilidad por Sucursal</a>
    <a href="/mi_tienda/admin/invoice_template.php" class="quick-btn">📄 Plantilla Factura</a>
    <a href="/mi_tienda/admin/gastos.php" class="quick-btn">💸 Gastos</a>
    <a href="/mi_tienda/admin/gastos_list.php" class="quick-btn">📜 Lista de Gastos</a>
    <a href="/mi_tienda/admin/compras.php" class="quick-btn quick-btn-success">🛒 Ir a Compras</a>
    <a href="/mi_tienda/admin/permisos.php" class="quick-btn quick-btn-success">Ir a Permisos</a>
    <a href="/mi_tienda/admin/gastos_administrativos.php" class="quick-btn quick-btn-success">Gastos Administrativos</a>
    <a href="/mi_tienda/admin/categorias_web.php" class="quick-btn quick-btn-success">Categorias Web</a>
    <a href="/mi_tienda/admin/cierre_corresponsal.php" class="quick-btn quick-btn-success">Cierre Corresponsal</a>
    <a href="/mi_tienda/admin/reporte_corresponsal.php" class="quick-btn quick-btn-success">Reporte Corresponsal</a>
    <a href="/mi_tienda/admin/banners.php" class="quick-btn quick-btn-success">Fotos del Banner Carrusel</a>
    <a href="/mi_tienda/admin/reporte_transferencias.php" class="quick-btn quick-btn-success"> Auditoría de Pagos Virtuales</a>
    
    
</div>

<style>
.quick-links-container {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    align-items: center;
    margin-top: 15px;
    margin-bottom: 20px;
    font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
}

.quick-links-title {
    font-weight: 700;
    font-size: 14px;
    color: #334155;
    margin-right: 4px;
    width: 100%;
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
    transition: all 0.2s ease-in-out;
}

.quick-btn:hover {
    background-color: #e2e8f0;
    color: #0f172a;
    border-color: #94a3b8;
    transform: translateY(-1px);
}

/* Colores destacados para acciones clave */
.quick-btn-primary {
    background-color: #2563eb;
    color: #ffffff;
    border-color: #1d4ed8;
}
.quick-btn-primary:hover {
    background-color: #1d4ed8;
    color: #ffffff;
}

.quick-btn-success {
    background-color: #059669;
    color: #ffffff;
    border-color: #047857;
}
.quick-btn-success:hover {
    background-color: #047857;
    color: #ffffff;
}

.quick-btn-danger {
    background-color: #dc2626;
    color: #ffffff;
    border-color: #b91c1c;
}
.quick-btn-danger:hover {
    background-color: #b91c1c;
    color: #ffffff;
}
</style>
    </p>

  <div class="container">
    <?php if (!empty($errorMsg)): ?>
      <div class="error">Error al cargar estadísticas: <?=htmlspecialchars($errorMsg)?></div>
    <?php endif; ?>

    <div class="cards">
      <div class="card">
        <h3>Total de productos activos</h3>
        <p><?=intval($totalProducts)?></p>
      </div>
      <div class="card">
        <h3>Stock total</h3>
        <p><?=intval($totalStock)?></p>
      </div>
      <div class="card">
        <h3>Ventas hoy</h3>
        <p>$<?=number_format((float)$salesToday,2,'.',',')?></p>
      </div>
      <div class="card">
        <h3>Pedidos hoy</h3>
        <p><?=intval($ordersToday)?></p>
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
              <td><?=htmlspecialchars($p['name'])?></td>
              <td><?=htmlspecialchars($p['sku'])?></td>
              <td><?=intval($p['sold_qty'])?></td>
              <td>$<?=number_format((float)$p['revenue'],2,'.',',')?></td>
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
