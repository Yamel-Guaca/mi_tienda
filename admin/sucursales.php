<?php
// admin/sucursales.php

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

// Solo Administrador
require_role([1, 2]);

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$pdo = DB::getConnection();
$msg = '';
$msgType = 'success';
$action = $_GET['action'] ?? null;
$id     = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// ============================================================
// 1. ASEGURAR BODEGAS POR DEFECTO (ESTÁNDAR DEL SISTEMA)
// ============================================================
$defaultBranches = ['Bodega Principal', 'Sucursal Virtual'];

foreach ($defaultBranches as $defName) {
    $stmtCheck = $pdo->prepare("SELECT id FROM branches WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) LIMIT 1");
    $stmtCheck->execute([$defName]);
    if (!$stmtCheck->fetchColumn()) {
        $stmtIns = $pdo->prepare("INSERT INTO branches (name, active) VALUES (?, 1)");
        $stmtIns->execute([$defName]);
    }
}

function isProtectedBranch(string $name): bool {
    $n = mb_strtolower(trim($name), 'UTF-8');
    return in_array($n, ['bodega principal', 'sucursal virtual'], true);
}

// ============================================================
// 2. ACCIONES CRUD
// ============================================================

// Crear sucursal
if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $msg = 'Token de seguridad inválido.';
        $msgType = 'error';
    } else {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name !== '') {
            $stmt = $pdo->prepare("INSERT INTO branches (name, active) VALUES (?, 1)");
            $stmt->execute([$name]);
            $msg = 'Sucursal creada correctamente.';
        } else {
            $msg = 'El nombre es obligatorio.';
            $msgType = 'error';
        }
    }
}

// Editar sucursal
if ($action === 'edit' && $_SERVER['REQUEST_METHOD'] === 'POST' && $id > 0) {
    if (!hash_equals($csrfToken, (string)($_POST['csrf_token'] ?? ''))) {
        $msg = 'Token de seguridad inválido.';
        $msgType = 'error';
    } else {
        $stmtOld = $pdo->prepare("SELECT name FROM branches WHERE id = ? LIMIT 1");
        $stmtOld->execute([$id]);
        $oldName = (string)$stmtOld->fetchColumn();

        $name = trim((string)($_POST['name'] ?? ''));
        if (isProtectedBranch($oldName)) {
            $msg = 'Esta bodega es estándar del sistema y no se puede renombrar.';
            $msgType = 'error';
        } elseif ($name !== '') {
            $stmt = $pdo->prepare("UPDATE branches SET name = ? WHERE id = ?");
            $stmt->execute([$name, $id]);
            $msg = 'Sucursal actualizada correctamente.';
        } else {
            $msg = 'El nombre es obligatorio.';
            $msgType = 'error';
        }
    }
}

// Activar / desactivar
if ($action === 'toggle' && $id > 0) {
    $stmtOld = $pdo->prepare("SELECT name FROM branches WHERE id = ? LIMIT 1");
    $stmtOld->execute([$id]);
    $oldName = (string)$stmtOld->fetchColumn();

    if (isProtectedBranch($oldName)) {
        $msg = 'Esta bodega es estándar del sistema y debe permanecer activa.';
        $msgType = 'error';
    } else {
        $stmt = $pdo->prepare("UPDATE branches SET active = IF(active = 1, 0, 1) WHERE id = ?");
        $stmt->execute([$id]);
        $msg = 'Estado actualizado.';
    }
}

// Eliminar sucursal
if ($action === 'delete' && $id > 0) {
    $stmtOld = $pdo->prepare("SELECT name FROM branches WHERE id = ? LIMIT 1");
    $stmtOld->execute([$id]);
    $oldName = (string)$stmtOld->fetchColumn();

    if (isProtectedBranch($oldName)) {
        $msg = 'No se puede eliminar una bodega estándar del sistema.';
        $msgType = 'error';
    } else {
        $stmt = $pdo->prepare("DELETE FROM branches WHERE id = ?");
        $stmt->execute([$id]);
        $msg = 'Sucursal eliminada.';
    }
}

// Obtener sucursales
$branches = $pdo->query("SELECT * FROM branches ORDER BY id DESC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<title>Gestión de Sucursales - Mi Tienda</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
    body { font-family: Arial, sans-serif; background:#f4f4f4; margin:0; padding:0; }
    header { background:#0a6; color:#fff; padding:12px 20px; }
    header a { color:#fff; font-weight:bold; }
    .container { max-width:1100px; margin:20px auto; background:#fff; padding:20px; border-radius:8px; box-shadow:0 2px 8px rgba(0,0,0,0.06); }
    table { width:100%; border-collapse:collapse; margin-top:20px; }
    th, td { padding:10px; border-bottom:1px solid #ddd; text-align:left; }
    th { background:#eee; }
    .btn { padding:6px 10px; border-radius:4px; text-decoration:none; color:#fff; display:inline-block; font-size:13px; border:none; cursor:pointer; }
    .btn-edit { background:#007bff; }
    .btn-delete { background:#d9534f; }
    .btn-toggle { background:#5bc0de; }
    .btn-create { background:#5cb85c; margin-bottom:15px; display:inline-block; padding:8px 14px; font-weight:bold; }
    .badge-sys { background:#eef2ff; color:#3730a3; border:1px solid #c7d2fe; font-size:11px; padding:2px 8px; border-radius:12px; font-weight:bold; margin-left:6px; }
    .msg { background:#dff0d8; color:#166534; padding:10px; border-radius:6px; margin-bottom:10px; font-weight:bold; }
    .msg.error { background:#fee2e2; color:#991b1b; }
    form { margin-top:20px; }
    input[type="text"] { padding:8px; width:100%; max-width:420px; margin-bottom:10px; border:1px solid #ccc; border-radius:4px; box-sizing:border-box; }
    .table-responsive { overflow-x:auto; }
</style>
</head>
<body>

<header>
    <h2 style="margin:0 0 6px 0;">Gestión de Sucursales</h2>
    <p style="margin:0; font-size:14px;">Enlaces rápidos: <a href="/mi_tienda/admin/dashboard.php">Salir al Dashboard</a></p>
</header>

<div class="container">

<?php if ($msg): ?>
    <div class="msg <?= $msgType === 'error' ? 'error' : '' ?>"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>

<a href="/mi_tienda/admin/sucursales.php?action=new" class="btn btn-create">+ Crear Sucursal</a>

<?php if ($action === 'new'): ?>
    <h3>Nueva Sucursal</h3>
    <form method="POST" action="/mi_tienda/admin/sucursales.php?action=create">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="text" name="name" placeholder="Nombre de la sucursal" required>
        <br>
        <button type="submit" class="btn btn-create">Guardar</button>
    </form>
<?php endif; ?>

<?php if ($action === 'edit' && $id > 0):
    $stmt = $pdo->prepare("SELECT * FROM branches WHERE id = ?");
    $stmt->execute([$id]);
    $b = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($b && !isProtectedBranch($b['name'])):
?>
    <h3>Editar Sucursal</h3>
    <form method="POST" action="/mi_tienda/admin/sucursales.php?action=edit&id=<?= (int)$id ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="text" name="name" value="<?= htmlspecialchars($b['name'], ENT_QUOTES, 'UTF-8') ?>" required>
        <br>
        <button type="submit" class="btn btn-create">Actualizar</button>
    </form>
<?php endif; endif; ?>

<h3>Lista de Sucursales</h3>
<div class="table-responsive">
<table>
    <thead>
        <tr>
            <th>ID</th>
            <th>Nombre</th>
            <th>Activa</th>
            <th>Acciones</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($branches as $b):
            $protected = isProtectedBranch($b['name']);
        ?>
        <tr>
            <td><?= (int)$b['id'] ?></td>
            <td>
                <?= htmlspecialchars($b['name'], ENT_QUOTES, 'UTF-8') ?>
                <?php if ($protected): ?>
                    <span class="badge-sys">Estándar del sistema</span>
                <?php endif; ?>
            </td>
            <td><?= $b['active'] ? '✅' : '❌' ?></td>
            <td>
                <?php if ($protected): ?>
                    <span style="color:#64748b; font-size:12px;">🔒 Protegida</span>
                <?php else: ?>
                    <a class="btn btn-edit" href="/mi_tienda/admin/sucursales.php?action=edit&id=<?= (int)$b['id'] ?>">Editar</a>
                    <a class="btn btn-toggle" href="/mi_tienda/admin/sucursales.php?action=toggle&id=<?= (int)$b['id'] ?>">Activar/Desactivar</a>
                    <a class="btn btn-delete" href="/mi_tienda/admin/sucursales.php?action=delete&id=<?= (int)$b['id'] ?>" onclick="return confirm('¿Eliminar sucursal?')">Eliminar</a>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>
</div>

</div>

</body>
</html>