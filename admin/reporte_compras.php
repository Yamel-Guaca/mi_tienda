<?php
// admin/reporte_compras.php

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

// 1. Validar sesión, inactividad y roles permitidos (Admin 1, Supervisor 2, Bodega 4, Contabilidad 6)
require_role([1, 2, 4, 6]);

// 2. Validar permiso granular del módulo 'compras' (respeta user_module_permissions)
require_module('compras');

$pdo = DB::getConnection();

$currentUserId   = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);
$currentUserRole = (int)($_SESSION['user']['role_id'] ?? $_SESSION['role_id'] ?? 0);
$userBranchId    = (int)($_SESSION['branch_id'] ?? $_SESSION['user']['branch_id'] ?? 0);
$isAdmin         = ($currentUserRole === 1 || $currentUserId === 1);

/* ============================================================
   3. ENDPOINT AJAX PARA OBTENER EL DETALLE DE UNA COMPRA
   ============================================================ */
if (isset($_GET['action']) && $_GET['action'] === 'get_detail') {
    header('Content-Type: application/json; charset=utf-8');
    $purchaseId = (int)($_GET['purchase_id'] ?? 0);

    if ($purchaseId <= 0) {
        echo json_encode(['ok' => false, 'error' => 'ID inválido']);
        exit;
    }

    try {
        // Verificar que la compra exista (y pertenezca a la sucursal si no es admin)
        $sqlHead = "SELECT p.*, b.name AS branch_name, u.name AS user_name
                    FROM purchases p
                    LEFT JOIN branches b ON p.branch_id = b.id
                    LEFT JOIN users u ON p.user_id = u.id
                    WHERE p.id = ?";
        $paramsHead = [$purchaseId];

        if (!$isAdmin && $userBranchId > 0) {
            $sqlHead .= " AND p.branch_id = ?";
            $paramsHead[] = $userBranchId;
        }

        $stmtH = $pdo->prepare($sqlHead);
        $stmtH->execute($paramsHead);
        $purchase = $stmtH->fetch(PDO::FETCH_ASSOC);

        if (!$purchase) {
            echo json_encode(['ok' => false, 'error' => 'Compra no encontrada o sin permiso para verla.']);
            exit;
        }

        $stmtI = $pdo->prepare("
            SELECT pi.*, pr.name AS product_name, pr.sku
            FROM purchase_items pi
            LEFT JOIN products pr ON pi.product_id = pr.id
            WHERE pi.purchase_id = ?
            ORDER BY pi.id ASC
        ");
        $stmtI->execute([$purchaseId]);
        $items = $stmtI->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode([
            'ok'       => true,
            'purchase' => $purchase,
            'items'    => $items
        ]);
    } catch (Throwable $e) {
        error_log('Error detalle compra: ' . $e->getMessage());
        echo json_encode(['ok' => false, 'error' => 'Error al consultar el detalle.']);
    }
    exit;
}

/* ============================================================
   4. CARGAR SUCURSALES Y FILTROS
   ============================================================ */
$branches = [];
try {
    $hasActiveCol = (bool)$pdo->query("SHOW COLUMNS FROM branches LIKE 'active'")->fetch(PDO::FETCH_ASSOC);
    $sqlBranches  = $hasActiveCol
        ? "SELECT id, name FROM branches WHERE active = 1 ORDER BY name"
        : "SELECT id, name FROM branches ORDER BY name";
    $branches = $pdo->query($sqlBranches)->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Reporte compras branches error: ' . $e->getMessage());
}

// Valores de filtro
$dateFrom = $_GET['date_from'] ?? date('Y-m-01');
$dateTo   = $_GET['date_to'] ?? date('Y-m-d');
$search   = trim($_GET['search'] ?? '');

if ($isAdmin) {
    $filterBranchId = isset($_GET['branch_id']) ? (int)$_GET['branch_id'] : 0; // 0 = todas
} else {
    $filterBranchId = $userBranchId; // Fijado por seguridad
}

/* ============================================================
   5. CONSULTAR COMPRAS Y ESTADÍSTICAS
   ============================================================ */
$purchases = [];
$stats = [
    'total_facturas' => 0,
    'total_invertido' => 0,
    'total_unidades' => 0
];
$errorMsg = '';

try {
    $where = ["p.purchase_date BETWEEN ? AND ?"];
    $params = [$dateFrom, $dateTo];

    if ($filterBranchId > 0) {
        $where[] = "p.branch_id = ?";
        $params[] = $filterBranchId;
    }

    if ($search !== '') {
        $where[] = "(p.provider_name LIKE ? OR p.invoice_number LIKE ?)";
        $like = '%' . $search . '%';
        $params[] = $like;
        $params[] = $like;
    }

    $whereSql = implode(' AND ', $where);

    $sql = "
        SELECT 
            p.id,
            p.branch_id,
            b.name AS branch_name,
            u.name AS user_name,
            p.provider_name,
            p.invoice_number,
            p.purchase_date,
            p.total_amount,
            COALESCE(SUM(pi.total_units), 0) AS total_units_in,
            COUNT(pi.id) AS items_count
        FROM purchases p
        LEFT JOIN branches b ON p.branch_id = b.id
        LEFT JOIN users u ON p.user_id = u.id
        LEFT JOIN purchase_items pi ON p.id = pi.purchase_id
        WHERE {$whereSql}
        GROUP BY p.id
        ORDER BY p.purchase_date DESC, p.id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $purchases = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($purchases as $row) {
        $stats['total_facturas']++;
        $stats['total_invertido'] += (float)$row['total_amount'];
        $stats['total_unidades']  += (int)$row['total_units_in'];
    }
} catch (Throwable $e) {
    error_log('Error reporte compras: ' . $e->getMessage());
    $errorMsg = 'Ocurrió un error al consultar las compras.';
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Reporte de Compras - Mi Tienda</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        body { font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; margin: 0; background: #f4f6f8; color: #1e293b; }
        header { background: #0a6; color: #fff; padding: 12px 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
        .container { max-width: 1200px; margin: 20px auto; padding: 0 20px; }
        .top-bar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 16px; }
        .btn { display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; border-radius: 6px; text-decoration: none; font-weight: 600; font-size: 13px; border: none; cursor: pointer; transition: opacity 0.15s; }
        .btn:hover { opacity: 0.9; }
        .btn-primary { background: #2563eb; color: #fff; }
        .btn-success { background: #059669; color: #fff; }
        .btn-secondary { background: #475569; color: #fff; }
        .btn-sm { padding: 5px 10px; font-size: 12px; }
        .btn-outline { background: #fff; color: #1e293b; border: 1px solid #cbd5e1; }
        
        .cards { display: flex; gap: 16px; flex-wrap: wrap; margin-bottom: 20px; }
        .card { background: #fff; padding: 16px; border-radius: 8px; box-shadow: 0 1px 4px rgba(0,0,0,0.06); flex: 1 1 200px; border-left: 4px solid #2563eb; }
        .card.green { border-left-color: #059669; }
        .card.amber { border-left-color: #d97706; }
        .card h3 { margin: 0 0 6px 0; font-size: 13px; color: #64748b; text-transform: uppercase; }
        .card p { margin: 0; font-size: 22px; font-weight: 700; color: #0f172a; }

        .filter-box { background: #fff; padding: 16px; border-radius: 8px; box-shadow: 0 1px 4px rgba(0,0,0,0.06); margin-bottom: 20px; }
        .filter-form { display: flex; gap: 12px; flex-wrap: wrap; align-items: flex-end; }
        .form-group { display: flex; flex-direction: column; flex: 1 1 160px; }
        .form-group label { font-size: 12px; font-weight: 600; color: #475569; margin-bottom: 4px; }
        .form-group input, .form-group select { padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; }

        .table-wrap { background: #fff; border-radius: 8px; box-shadow: 0 1px 4px rgba(0,0,0,0.06); overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; min-width: 800px; }
        th, td { padding: 11px 12px; border-bottom: 1px solid #e2e8f0; text-align: left; font-size: 14px; }
        th { background: #f8fafc; font-weight: 600; color: #475569; }
        tr:hover td { background: #f8fafc; }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .badge { display: inline-block; padding: 3px 8px; border-radius: 12px; font-size: 12px; font-weight: 600; background: #e2e8f0; color: #334155; }
        .badge-gift { background: #fef3c7; color: #92400e; }
        .error { background: #fee2e2; color: #991b1b; padding: 12px; border-radius: 6px; margin-bottom: 16px; }

        /* Modal */
        .modal-overlay { display: none; position: fixed; inset: 0; background: rgba(15,23,42,0.55); z-index: 999; align-items: center; justify-content: center; padding: 20px; }
        .modal-content { background: #fff; border-radius: 10px; max-width: 850px; width: 100%; max-height: 90vh; overflow-y: auto; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
        .modal-header { padding: 16px 20px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; }
        .modal-header h3 { margin: 0; }
        .modal-body { padding: 20px; }
        .modal-close { background: none; border: none; font-size: 22px; cursor: pointer; color: #64748b; }
        .meta-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px; background: #f8fafc; padding: 12px; border-radius: 6px; margin-bottom: 16px; font-size: 13px; }
    </style>
</head>
<body>

<header>
    <div><strong>Mi Tienda</strong> — Reporte de Compras</div>
    <div style="display:flex; gap:10px; align-items:center;">
        <span style="font-size:13px;">Usuario: <strong><?= htmlspecialchars($_SESSION['user']['name'] ?? $_SESSION['user']['email'] ?? '', ENT_QUOTES, 'UTF-8') ?></strong></span>
        <a href="/mi_tienda/admin/login.php?logout=1" class="btn" style="background:#dc2626; color:#fff;">🚪 Salir</a>
    </div>
</header>

<div class="container">
    <div class="top-bar">
        <h2 style="margin:0;">Historial y Reporte de Compras</h2>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <?php if ($isAdmin): ?>
                <a href="/mi_tienda/admin/dashboard.php" class="btn btn-secondary">← Dashboard</a>
            <?php else: ?>
                <a href="/mi_tienda/admin/pos.php" class="btn btn-secondary">← Volver al POS</a>
            <?php endif; ?>
            <a href="/mi_tienda/admin/compras.php" class="btn btn-success">➕ Nueva Compra</a>
        </div>
    </div>

    <?php if ($errorMsg): ?>
        <div class="error"><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <!-- Tarjetas Resumen -->
    <div class="cards">
        <div class="card">
            <h3>Facturas en el periodo</h3>
            <p><?= number_format($stats['total_facturas']) ?></p>
        </div>
        <div class="card green">
            <h3>Total invertido</h3>
            <p>$<?= number_format($stats['total_invertido'], 2, '.', ',') ?></p>
        </div>
        <div class="card amber">
            <h3>Unidades ingresadas</h3>
            <p><?= number_format($stats['total_unidades']) ?></p>
        </div>
    </div>

    <!-- Filtros -->
    <div class="filter-box">
        <form method="GET" class="filter-form">
            <div class="form-group">
                <label>Desde</label>
                <input type="date" name="date_from" value="<?= htmlspecialchars($dateFrom, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div class="form-group">
                <label>Hasta</label>
                <input type="date" name="date_to" value="<?= htmlspecialchars($dateTo, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <?php if ($isAdmin): ?>
            <div class="form-group">
                <label>Sucursal</label>
                <select name="branch_id">
                    <option value="0">Todas las sucursales</option>
                    <?php foreach ($branches as $b): ?>
                        <option value="<?= (int)$b['id'] ?>" <?= ((int)$b['id'] === $filterBranchId) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($b['name'], ENT_QUOTES, 'UTF-8') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="form-group" style="flex: 2 1 220px;">
                <label>Buscar (Proveedor o N° Factura)</label>
                <input type="text" name="search" placeholder="Ej: FCT-00192 o Distribuidora..." value="<?= htmlspecialchars($search, ENT_QUOTES, 'UTF-8') ?>">
            </div>
            <div style="display:flex; gap:6px;">
                <button type="submit" class="btn btn-primary">🔍 Filtrar</button>
                <a href="reporte_compras.php" class="btn btn-outline">Limpiar</a>
            </div>
        </form>
    </div>

    <!-- Tabla de Compras -->
    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Fecha</th>
                    <th>N° Factura</th>
                    <th>Proveedor</th>
                    <th>Sucursal</th>
                    <th>Registró</th>
                    <th class="text-center">Ítems</th>
                    <th class="text-center">Unidades</th>
                    <th class="text-right">Total Pagado</th>
                    <th class="text-center">Acciones</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!empty($purchases)): ?>
                    <?php foreach ($purchases as $p): ?>
                        <tr>
                            <td>#<?= (int)$p['id'] ?></td>
                            <td><?= htmlspecialchars($p['purchase_date'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><strong><?= htmlspecialchars($p['invoice_number'], ENT_QUOTES, 'UTF-8') ?></strong></td>
                            <td><?= htmlspecialchars($p['provider_name'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><span class="badge"><?= htmlspecialchars($p['branch_name'] ?? 'N/A', ENT_QUOTES, 'UTF-8') ?></span></td>
                            <td><?= htmlspecialchars($p['user_name'] ?? 'N/A', ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="text-center"><?= (int)$p['items_count'] ?></td>
                            <td class="text-center"><?= number_format((int)$p['total_units_in']) ?></td>
                            <td class="text-right"><strong>$<?= number_format((float)$p['total_amount'], 2, '.', ',') ?></strong></td>
                            <td class="text-center" style="white-space:nowrap;">
                                <button type="button" class="btn btn-primary btn-sm" onclick="viewDetail(<?= (int)$p['id'] ?>)">👁️ Ver</button>
                                <a href="/mi_tienda/admin/invoice_print.php?purchase_id=<?= (int)$p['id'] ?>" target="_blank" class="btn btn-outline btn-sm">🖨️ Imprimir</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php else: ?>
                    <tr>
                        <td colspan="10" class="text-center" style="padding:24px; color:#64748b;">
                            No se encontraron compras con los filtros seleccionados.
                        </td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Modal Detalle -->
<div class="modal-overlay" id="detailModal">
    <div class="modal-content">
        <div class="modal-header">
            <h3 id="modalTitle">Detalle de Compra</h3>
            <button type="button" class="modal-close" onclick="closeModal()">&times;</button>
        </div>
        <div class="modal-body" id="modalBody">
            Cargando...
        </div>
    </div>
</div>

<script>
function escapeHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function viewDetail(purchaseId) {
    const modal = document.getElementById('detailModal');
    const body  = document.getElementById('modalBody');
    const title = document.getElementById('modalTitle');

    title.textContent = 'Detalle de Compra #' + purchaseId;
    body.innerHTML = '<p>Cargando información...</p>';
    modal.style.display = 'flex';

    fetch('reporte_compras.php?action=get_detail&purchase_id=' + purchaseId)
        .then(res => res.json())
        .then(data => {
            if (!data.ok) {
                body.innerHTML = '<div class="error">' + escapeHtml(data.error) + '</div>';
                return;
            }
            const p = data.purchase;
            const items = data.items || [];

            let html = `
                <div class="meta-grid">
                    <div><strong>Proveedor:</strong><br>${escapeHtml(p.provider_name)}</div>
                    <div><strong>N° Factura:</strong><br>${escapeHtml(p.invoice_number)}</div>
                    <div><strong>Fecha:</strong><br>${escapeHtml(p.purchase_date)}</div>
                    <div><strong>Sucursal:</strong><br>${escapeHtml(p.branch_name || 'N/A')}</div>
                    <div><strong>Registrado por:</strong><br>${escapeHtml(p.user_name || 'N/A')}</div>
                    <div><strong>Total Pagado:</strong><br><strong style="color:#059669;">$${Number(p.total_amount).toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2})}</strong></div>
                </div>
                <table style="min-width:100%;">
                    <thead>
                        <tr>
                            <th>Producto</th>
                            <th class="text-center">Cant.</th>
                            <th class="text-center">Embalaje</th>
                            <th class="text-center">Unid. Totales</th>
                            <th class="text-right">Costo Unit.</th>
                            <th class="text-center">IVA</th>
                            <th class="text-right">Subtotal</th>
                        </tr>
                    </thead>
                    <tbody>
            `;

            items.forEach(it => {
                const isGift = parseInt(it.is_gift, 10) === 1;
                html += `
                    <tr>
                        <td>
                            ${escapeHtml(it.product_name || 'Producto #' + it.product_id)}
                            ${it.sku ? `<br><small style="color:#64748b;">SKU: ${escapeHtml(it.sku)}</small>` : ''}
                            ${isGift ? ` <span class="badge badge-gift">🎁 Obsequio</span>` : ''}
                        </td>
                        <td class="text-center">${it.qty_purchased}</td>
                        <td class="text-center">${it.packaging_qty}</td>
                        <td class="text-center"><strong>${it.total_units}</strong></td>
                        <td class="text-right">$${Number(it.unit_cost).toFixed(2)}</td>
                        <td class="text-center">${Number(it.iva_percent)}%</td>
                        <td class="text-right"><strong>$${Number(it.line_total).toFixed(2)}</strong></td>
                    </tr>
                `;
            });

            html += `
                    </tbody>
                </table>
                <div style="margin-top:16px; text-align:right;">
                    <a href="/mi_tienda/admin/invoice_print.php?purchase_id=${p.id}" target="_blank" class="btn btn-primary">🖨️ Imprimir Soporte</a>
                </div>
            `;
            body.innerHTML = html;
        })
        .catch(() => {
            body.innerHTML = '<div class="error">Error de conexión al cargar el detalle.</div>';
        });
}

function closeModal() {
    document.getElementById('detailModal').style.display = 'none';
}

window.addEventListener('click', function(e) {
    const modal = document.getElementById('detailModal');
    if (e.target === modal) closeModal();
});
</script>

</body>
</html>