<?php
// admin/usuarios.php

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

// Solo Administrador (role_id = 1)
require_role([1]);

header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function verifyUsersCsrf(?string $token): bool {
    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

$pdo = DB::getConnection();

$currentUserId     = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);
$currentBranchId   = $_SESSION['branch_id'] ?? null;
$currentBranchName = $_SESSION['branch_name'] ?? 'Principal';

if (!$currentBranchId) {
    header('Location: /mi_tienda/admin/dashboard.php');
    exit;
}

// ============================================================
// 1. CARGAR SUCURSALES ACTIVAS PARA SELECT
// ============================================================
$hasActiveCol = (bool)$pdo->query("SHOW COLUMNS FROM branches LIKE 'active'")->fetch(PDO::FETCH_ASSOC);
$sqlBranches  = $hasActiveCol
    ? "SELECT id, name FROM branches WHERE active = 1 ORDER BY name"
    : "SELECT id, name FROM branches ORDER BY name";
$branches = $pdo->query($sqlBranches)->fetchAll(PDO::FETCH_ASSOC);

// ============================================================
// 2. ACCIONES CRUD DE USUARIOS
// ============================================================
$action  = $_GET['action'] ?? null;
$id      = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$msg     = "";
$msgType = "success";

// Crear usuario (POST + CSRF)
if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyUsersCsrf($_POST['csrf_token'] ?? '')) {
        $msg = "Token de seguridad inválido. Recarga la página.";
        $msgType = "error";
    } else {
        $name      = trim((string)($_POST['name'] ?? ''));
        $email     = trim((string)($_POST['email'] ?? ''));
        $role      = (int)($_POST['role_id'] ?? 0);
        $pass      = (string)($_POST['password'] ?? '');
        $branch_id = (int)($_POST['branch_id'] ?? 0);

        if ($name !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && $role > 0 && strlen($pass) >= 4 && $branch_id > 0) {
            $stmtChk = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
            $stmtChk->execute([$email]);
            if ($stmtChk->fetchColumn()) {
                $msg = "Ya existe un usuario registrado con ese correo electrónico.";
                $msgType = "error";
            } else {
                $hash = password_hash($pass, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("
                    INSERT INTO users (name, email, password_hash, role_id, branch_id, active)
                    VALUES (?,?,?,?,?,1)
                ");
                $stmt->execute([$name, $email, $hash, $role, $branch_id]);
                $msg = "Usuario creado correctamente.";
            }
        } else {
            $msg = "Complete todos los campos correctamente (contraseña mínimo 4 caracteres).";
            $msgType = "error";
        }
    }
}

// Editar usuario (POST + CSRF)
if ($action === 'edit' && $id > 0 && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyUsersCsrf($_POST['csrf_token'] ?? '')) {
        $msg = "Token de seguridad inválido. Recarga la página.";
        $msgType = "error";
    } else {
        $name      = trim((string)($_POST['name'] ?? ''));
        $email     = trim((string)($_POST['email'] ?? ''));
        $role      = (int)($_POST['role_id'] ?? 0);
        $pass      = (string)($_POST['password'] ?? '');
        $branch_id = (int)($_POST['branch_id'] ?? 0);

        if ($name !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) && $role > 0 && $branch_id > 0) {
            $stmtChk = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ? LIMIT 1");
            $stmtChk->execute([$email, $id]);
            if ($stmtChk->fetchColumn()) {
                $msg = "Otro usuario ya utiliza ese correo electrónico.";
                $msgType = "error";
            } else {
                if ($pass !== '') {
                    $hash = password_hash($pass, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare("
                        UPDATE users SET name=?, email=?, role_id=?, branch_id=?, password_hash=? WHERE id=?
                    ");
                    $stmt->execute([$name, $email, $role, $branch_id, $hash, $id]);
                } else {
                    $stmt = $pdo->prepare("
                        UPDATE users SET name=?, email=?, role_id=?, branch_id=? WHERE id=?
                    ");
                    $stmt->execute([$name, $email, $role, $branch_id, $id]);
                }
                $msg = "Usuario actualizado correctamente.";
                $action = null;
            }
        } else {
            $msg = "Nombre, correo válido, rol y sucursal son obligatorios.";
            $msgType = "error";
        }
    }
}

// Activar / desactivar (POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['post_action'] ?? '') === 'toggle') {
    $targetId = (int)($_POST['target_id'] ?? 0);
    if (!verifyUsersCsrf($_POST['csrf_token'] ?? '')) {
        $msg = "Token de seguridad inválido.";
        $msgType = "error";
    } elseif ($targetId === $currentUserId) {
        $msg = "No puedes desactivar tu propio usuario administrador mientras tienes la sesión abierta.";
        $msgType = "error";
    } elseif ($targetId > 0) {
        $stmt = $pdo->prepare("UPDATE users SET active = IF(active=1,0,1) WHERE id=?");
        $stmt->execute([$targetId]);
        $msg = "Estado del usuario actualizado.";
    }
}

// Eliminar usuario (POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['post_action'] ?? '') === 'delete') {
    $targetId = (int)($_POST['target_id'] ?? 0);
    if (!verifyUsersCsrf($_POST['csrf_token'] ?? '')) {
        $msg = "Token de seguridad inválido.";
        $msgType = "error";
    } elseif ($targetId === $currentUserId) {
        $msg = "No puedes eliminar tu propio usuario en sesión.";
        $msgType = "error";
    } elseif ($targetId > 0) {
        try {
            $stmt = $pdo->prepare("DELETE FROM users WHERE id=?");
            $stmt->execute([$targetId]);
            $msg = "Usuario eliminado.";
        } catch (PDOException $e) {
            $msg = "No se puede eliminar este usuario porque tiene facturas o días laborados asociados. Usa 'Activar/Desactivar' para ocultarlo.";
            $msgType = "error";
        }
    }
}

// Obtener roles
$roles = $pdo->query("SELECT id, name FROM roles ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);

// Obtener usuarios con sucursal (activos primero)
$users = $pdo->query("
    SELECT 
        u.*, 
        r.name AS role_name,
        b.name AS branch_name
    FROM users u
    JOIN roles r ON u.role_id = r.id
    LEFT JOIN branches b ON b.id = u.branch_id
    ORDER BY u.active DESC, u.id DESC
")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<title>Gestión de Usuarios - Mi Tienda</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
    body { font-family: Arial, sans-serif; background:#f4f6f8; margin:0; padding:0; color:#222; }
    header { background:#0a6; color:#fff; padding:14px 24px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; }
    header h2 { margin:0; font-size:20px; }
    .branch { font-size:14px; opacity:0.95; }
    .btn-back { background:#ffffff; color:#065f46; padding:7px 14px; border-radius:6px; text-decoration:none; font-weight:bold; font-size:13px; }
    .btn-back:hover { background:#e2e8f0; }
    .container { max-width:1120px; margin:20px auto; background:#fff; padding:22px; border-radius:8px; box-shadow:0 2px 8px rgba(0,0,0,0.06); }
    table { width:100%; border-collapse:collapse; margin-top:16px; }
    th, td { padding:10px 12px; border-bottom:1px solid #e5e7eb; text-align:left; font-size:14px; }
    th { background:#f8fafc; font-weight:700; color:#334155; }
    tr.inactive-row { background:#f8fafc; color:#94a3b8; }
    .btn { padding:6px 11px; border-radius:5px; text-decoration:none; color:#fff; border:0; cursor:pointer; font-size:12px; font-weight:600; display:inline-block; }
    .btn-edit { background:#2563eb; }
    .btn-delete { background:#dc2626; }
    .btn-toggle { background:#0284c7; }
    .btn-create { background:#059669; padding:9px 15px; font-size:14px; margin-bottom:15px; }
    .msg { background:#dcfce7; color:#166534; border:1px solid #bbf7d0; padding:10px 14px; border-radius:6px; margin-bottom:14px; font-weight:600; }
    .msg.error { background:#fee2e2; color:#991b1b; border-color:#fecaca; }
    .form-card { background:#f8fafc; border:1px solid #e2e8f0; padding:18px; border-radius:8px; margin-bottom:20px; max-width:520px; }
    .form-card label { display:block; font-size:13px; font-weight:600; margin-bottom:4px; color:#334155; }
    .form-card input, .form-card select { padding:9px 10px; width:100%; box-sizing:border-box; margin-bottom:12px; border:1px solid #cbd5e1; border-radius:6px; font-size:14px; }
</style>
</head>
<body>

<header>
    <div>
        <h2>👥 Gestión de Usuarios</h2>
        <div class="branch">Sucursal actual: <strong><?= htmlspecialchars($currentBranchName, ENT_QUOTES, 'UTF-8') ?></strong></div>
    </div>
    <div>
        <a href="/mi_tienda/admin/dashboard.php" class="btn-back">← Volver al Dashboard</a>
    </div>
</header>

<div class="container">

<?php if ($msg): ?>
    <div class="msg <?= $msgType === 'error' ? 'error' : '' ?>"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>

<a href="/mi_tienda/admin/usuarios.php?action=new" class="btn btn-create">+ Crear Usuario</a>

<?php if ($action === 'new'): ?>
    <div class="form-card">
        <h3 style="margin-top:0;">Nuevo Usuario</h3>
        <form method="POST" action="/mi_tienda/admin/usuarios.php?action=create">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <label>Nombre completo</label>
            <input type="text" name="name" placeholder="Ej: Julieth Hernández" required>

            <label>Correo electrónico</label>
            <input type="email" name="email" placeholder="Ej: julieth@mitienda.local" required>

            <label>Rol</label>
            <select name="role_id" required>
                <option value="">Seleccione rol...</option>
                <?php foreach ($roles as $r): ?>
                    <option value="<?= (int)$r['id'] ?>"><?= htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>

            <label>Sucursal habitual</label>
            <select name="branch_id" required>
                <option value="">Seleccione sucursal...</option>
                <?php foreach ($branches as $b): ?>
                    <option value="<?= (int)$b['id'] ?>"><?= htmlspecialchars($b['name'], ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>

            <label>Contraseña</label>
            <input type="password" name="password" placeholder="Mínimo 4 caracteres" required>

            <button type="submit" class="btn btn-create" style="margin-bottom:0;">Guardar Usuario</button>
            <a href="/mi_tienda/admin/usuarios.php" class="btn" style="background:#64748b;">Cancelar</a>
        </form>
    </div>
<?php endif; ?>

<?php if ($action === 'edit' && $id > 0): 
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$id]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($u):
?>
    <div class="form-card">
        <h3 style="margin-top:0;">Editar Usuario #<?= (int)$u['id'] ?></h3>
        <form method="POST" action="/mi_tienda/admin/usuarios.php?action=edit&id=<?= (int)$id ?>">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <label>Nombre completo</label>
            <input type="text" name="name" value="<?= htmlspecialchars($u['name'], ENT_QUOTES, 'UTF-8') ?>" required>

            <label>Correo electrónico</label>
            <input type="email" name="email" value="<?= htmlspecialchars($u['email'], ENT_QUOTES, 'UTF-8') ?>" required>

            <label>Rol</label>
            <select name="role_id" required>
                <?php foreach ($roles as $r): ?>
                    <option value="<?= (int)$r['id'] ?>" <?= (int)$r['id'] === (int)$u['role_id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($r['name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <label>Sucursal habitual</label>
            <select name="branch_id" required>
                <?php foreach ($branches as $b): ?>
                    <option value="<?= (int)$b['id'] ?>" <?= (int)$b['id'] === (int)$u['branch_id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($b['name'], ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <label>Nueva contraseña (dejar en blanco para mantener la actual)</label>
            <input type="password" name="password" placeholder="Nueva contraseña (opcional)">

            <button type="submit" class="btn btn-create" style="margin-bottom:0;">Actualizar</button>
            <a href="/mi_tienda/admin/usuarios.php" class="btn" style="background:#64748b;">Cancelar</a>
        </form>
    </div>
<?php endif; endif; ?>

<h3>Lista de Usuarios</h3>
<table>
    <thead>
        <tr>
            <th>ID</th>
            <th>Nombre</th>
            <th>Email</th>
            <th>Rol</th>
            <th>Sucursal Habitual</th>
            <th>Estado</th>
            <th>Acciones</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($users as $u): ?>
        <tr class="<?= !$u['active'] ? 'inactive-row' : '' ?>">
            <td><?= (int)$u['id'] ?></td>
            <td><strong><?= htmlspecialchars($u['name'], ENT_QUOTES, 'UTF-8') ?></strong></td>
            <td><?= htmlspecialchars($u['email'], ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= htmlspecialchars($u['role_name'], ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= htmlspecialchars($u['branch_name'] ?? 'Sin sucursal', ENT_QUOTES, 'UTF-8') ?></td>
            <td><?= $u['active'] ? '✅ Activo' : '❌ Inactivo' ?></td>
            <td style="display:flex;gap:5px;flex-wrap:wrap;">
                <a class="btn btn-edit" href="/mi_tienda/admin/usuarios.php?action=edit&id=<?= (int)$u['id'] ?>">Editar</a>

                <?php if ((int)$u['id'] !== $currentUserId): ?>
                <form method="POST" action="/mi_tienda/admin/usuarios.php" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="post_action" value="toggle">
                    <input type="hidden" name="target_id" value="<?= (int)$u['id'] ?>">
                    <button type="submit" class="btn btn-toggle">
                        <?= $u['active'] ? 'Desactivar' : 'Activar' ?>
                    </button>
                </form>

                <form method="POST" action="/mi_tienda/admin/usuarios.php" style="display:inline;" onsubmit="return confirm('¿Eliminar usuario definitivamente? Si tiene historial de ventas, es mejor usar Desactivar.')">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="post_action" value="delete">
                    <input type="hidden" name="target_id" value="<?= (int)$u['id'] ?>">
                    <button type="submit" class="btn btn-delete">Eliminar</button>
                </form>
                <?php endif; ?>
            </td>
        </tr>
        <?php endforeach; ?>
    </tbody>
</table>

</div>

</body>
</html>