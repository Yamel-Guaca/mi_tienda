<?php
// admin/permisos.php
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

// Validar sesión y timeout
require_role([1]);

$currentUserId = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);

// SOLO EL ADMINISTRADOR PRINCIPAL (ID 1) ES LA MÁXIMA AUTORIDAD DE PERMISOS
if ($currentUserId !== 1) {
    http_response_code(403);
    die("Acceso restringido: únicamente el Administrador Principal (ID 1) puede gestionar permisos individuales.");
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$pdo = DB::getConnection();
$catalog = get_system_modules_catalog();

/* ============================================================
   1. PROCESAR CAMBIOS INDIVIDUALES O MASIVOS VÍA AJAX (POST)
   ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');

    $postedCsrf = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'], $postedCsrf)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Token CSRF inválido. Recarga la página.']);
        exit;
    }

    $targetUserId = (int)($_POST['user_id'] ?? 0);
    if ($targetUserId <= 1) {
        echo json_encode(['success' => false, 'error' => 'No se pueden modificar los permisos del Administrador Principal (ID 1).']);
        exit;
    }

    // A) Cambio de un solo interruptor
    if (isset($_POST['toggle_permission'])) {
        $moduleKey = trim((string)($_POST['module_key'] ?? ''));
        $status    = ((int)($_POST['status'] ?? 0)) === 1 ? 1 : 0;

        if (!isset($catalog[$moduleKey])) {
            echo json_encode(['success' => false, 'error' => 'Módulo no válido']);
            exit;
        }

        try {
            $stmt = $pdo->prepare("
                INSERT INTO user_module_permissions (user_id, module_key, allowed, updated_by)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE allowed = VALUES(allowed), updated_by = VALUES(updated_by)
            ");
            $stmt->execute([$targetUserId, $moduleKey, $status, $currentUserId]);
            echo json_encode(['success' => true]);
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }

    // B) Acciones rápidas por usuario (Modo Capacitación / Restaurar Rol / Bloquear Todo)
    if (isset($_POST['preset_action'])) {
        $preset = (string)$_POST['preset_action'];
        try {
            if ($preset === 'reset_role') {
                $stmt = $pdo->prepare("DELETE FROM user_module_permissions WHERE user_id = ?");
                $stmt->execute([$targetUserId]);
            } elseif ($preset === 'training_pos') {
                // Solo habilita POS, Caja, Días Laborados y Manual; bloquea todo lo demás
                $allowedInTraining = ['pos', 'caja', 'dias_laborados', 'manual'];
                $stmt = $pdo->prepare("
                    INSERT INTO user_module_permissions (user_id, module_key, allowed, updated_by)
                    VALUES (?, ?, ?, ?)
                    ON DUPLICATE KEY UPDATE allowed = VALUES(allowed), updated_by = VALUES(updated_by)
                ");
                foreach ($catalog as $mKey => $mInfo) {
                    $val = in_array($mKey, $allowedInTraining, true) ? 1 : 0;
                    $stmt->execute([$targetUserId, $mKey, $val, $currentUserId]);
                }
            } elseif ($preset === 'block_all') {
                $stmt = $pdo->prepare("
                    INSERT INTO user_module_permissions (user_id, module_key, allowed, updated_by)
                    VALUES (?, ?, 0, ?)
                    ON DUPLICATE KEY UPDATE allowed = 0, updated_by = VALUES(updated_by)
                ");
                foreach ($catalog as $mKey => $mInfo) {
                    $stmt->execute([$targetUserId, $mKey, $currentUserId]);
                }
            }
            echo json_encode(['success' => true]);
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
        exit;
    }
}

/* ============================================================
   2. CONSULTAR TODOS LOS USUARIOS ACTIVOS (EXCEPTO ID 1)
   ============================================================ */
$stmtUsers = $pdo->query("
    SELECT u.id, u.name, u.email, u.role_id, COALESCE(r.name, 'Sin Rol') AS role_name, b.name AS branch_name
    FROM users u
    LEFT JOIN roles r ON u.role_id = r.id
    LEFT JOIN branches b ON u.branch_id = b.id
    WHERE u.id != 1 AND u.active = 1
    ORDER BY u.role_id ASC, u.name ASC
");
$users = $stmtUsers->fetchAll(PDO::FETCH_ASSOC);

// Seleccionar usuario activo en pantalla (por GET o el primero de la lista)
$selectedUserId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : (int)($users[0]['id'] ?? 0);
$selectedUser = null;
foreach ($users as $u) {
    if ((int)$u['id'] === $selectedUserId) {
        $selectedUser = $u;
        break;
    }
}
if (!$selectedUser && !empty($users)) {
    $selectedUser = $users[0];
    $selectedUserId = (int)$selectedUser['id'];
}

// Agrupar catálogo por Área funcional
$groupedCatalog = [];
foreach ($catalog as $key => $info) {
    $groupedCatalog[$info['area']][$key] = $info;
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Control de Permisos por Usuario - Mi Tienda</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; margin: 0; background: #f1f5f9; color: #1e293b; }
        header { background: #0f172a; color: #fff; padding: 14px 24px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
        header h2 { margin: 0; font-size: 19px; }
        .btn-back { background: #2563eb; color: #fff; text-decoration: none; padding: 8px 14px; border-radius: 6px; font-weight: 600; font-size: 13px; }
        .container { max-width: 1180px; margin: 22px auto; padding: 0 18px 40px 18px; }
        .layout { display: grid; grid-template-columns: 300px 1fr; gap: 20px; align-items: start; }
        @media (max-width: 860px) { .layout { grid-template-columns: 1fr; } }

        .sidebar { background: #fff; border-radius: 10px; border: 1px solid #e2e8f0; overflow: hidden; box-shadow: 0 2px 6px rgba(0,0,0,0.04); }
        .sidebar-header { background: #f8fafc; padding: 14px 16px; border-bottom: 1px solid #e2e8f0; font-weight: 700; font-size: 14px; }
        .user-item { display: block; padding: 12px 16px; border-bottom: 1px solid #f1f5f9; text-decoration: none; color: #1e293b; transition: background 0.15s; }
        .user-item:hover { background: #f8fafc; }
        .user-item.active { background: #eff6ff; border-left: 4px solid #2563eb; }
        .user-role-tag { display: inline-block; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 99px; background: #e2e8f0; color: #334155; margin-top: 4px; }
        .user-role-tag.role-1 { background: #fef3c7; color: #92400e; }

        .main-card { background: #fff; border-radius: 10px; border: 1px solid #e2e8f0; padding: 22px; box-shadow: 0 2px 6px rgba(0,0,0,0.04); }
        .user-banner { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; padding-bottom: 16px; border-bottom: 1px solid #e2e8f0; margin-bottom: 20px; }
        .preset-actions { display: flex; gap: 8px; flex-wrap: wrap; }
        .btn-preset { border: 1px solid #cbd5e1; background: #f8fafc; color: #1e293b; padding: 7px 12px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; }
        .btn-preset:hover { background: #e2e8f0; }
        .btn-preset.training { background: #fef3c7; border-color: #fcd34d; color: #92400e; }
        .btn-preset.danger { background: #fee2e2; border-color: #fca5a5; color: #991b1b; }

        .area-block { margin-bottom: 24px; }
        .area-title { font-size: 15px; font-weight: 800; color: #0f172a; margin: 0 0 12px 0; padding-bottom: 6px; border-bottom: 2px solid #e2e8f0; }
        .modules-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 12px; }
        .mod-box { border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px 14px; display: flex; justify-content: space-between; align-items: center; gap: 10px; background: #f8fafc; }
        .mod-box.enabled { background: #f0fdf4; border-color: #bbf7d0; }
        .mod-info { font-size: 13px; font-weight: 600; color: #1e293b; }
        .mod-key { display: block; font-size: 11px; color: #64748b; font-weight: normal; font-family: monospace; }

        .switch { position: relative; display: inline-block; width: 46px; height: 24px; flex-shrink: 0; }
        .switch input { opacity: 0; width: 0; height: 0; }
        .slider { position: absolute; cursor: pointer; inset: 0; background-color: #cbd5e1; transition: .25s; border-radius: 24px; }
        .slider:before { position: absolute; content: ""; height: 18px; width: 18px; left: 3px; bottom: 3px; background-color: white; transition: .25s; border-radius: 50%; }
        input:checked + .slider { background-color: #16a34a; }
        input:checked + .slider:before { transform: translateX(22px); }

        .toast { position: fixed; bottom: 20px; right: 20px; background: #0f172a; color: #fff; padding: 10px 16px; border-radius: 8px; font-size: 13px; font-weight: 600; display: none; z-index: 9999; box-shadow: 0 8px 20px rgba(0,0,0,0.2); }
    </style>
</head>
<body>

<header>
    <h2>🛡️ Control Maestro de Permisos por Usuario</h2>
    <div>
        <a href="/mi_tienda/admin/dashboard.php" class="btn-back">← Volver al Dashboard</a>
    </div>
</header>

<div class="container">
    <?php if (empty($users)): ?>
        <div class="main-card">No hay otros usuarios activos registrados para configurar permisos.</div>
    <?php else: ?>
    <div class="layout">
        <!-- LISTA DE USUARIOS -->
        <aside class="sidebar">
            <div class="sidebar-header">👥 Selecciona un Usuario (<?= count($users) ?>)</div>
            <?php foreach ($users as $u):
                $isActiveUser = ((int)$u['id'] === $selectedUserId);
            ?>
                <a href="permisos.php?user_id=<?= (int)$u['id'] ?>" class="user-item <?= $isActiveUser ? 'active' : '' ?>">
                    <strong><?= htmlspecialchars($u['name'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                    <small style="color:#64748b;"><?= htmlspecialchars($u['email'], ENT_QUOTES, 'UTF-8') ?></small><br>
                    <span class="user-role-tag role-<?= (int)$u['role_id'] ?>">
                        <?= htmlspecialchars($u['role_name'], ENT_QUOTES, 'UTF-8') ?>
                    </span>
                    <small style="color:#64748b;margin-left:4px;">· <?= htmlspecialchars($u['branch_name'] ?? 'Sin sede', ENT_QUOTES, 'UTF-8') ?></small>
                </a>
            <?php endforeach; ?>
        </aside>

        <!-- PANEL DE INTERRUPTORES DEL USUARIO SELECCIONADO -->
        <section class="main-card">
            <div class="user-banner">
                <div>
                    <h3 style="margin:0 0 4px 0;font-size:18px;">
                        Permisos de: <?= htmlspecialchars($selectedUser['name'], ENT_QUOTES, 'UTF-8') ?>
                    </h3>
                    <small style="color:#64748b;">
                        Rol actual: <strong><?= htmlspecialchars($selectedUser['role_name'], ENT_QUOTES, 'UTF-8') ?></strong> ·
                        Los cambios se aplican al instante.
                    </small>
                </div>

                <div class="preset-actions">
                    <button type="button" class="btn-preset training" onclick="applyPreset(<?= $selectedUserId ?>, 'training_pos')">
                        🎓 Modo Capacitación POS
                    </button>
                    <button type="button" class="btn-preset" onclick="applyPreset(<?= $selectedUserId ?>, 'reset_role')">
                        🔄 Restaurar a su Rol
                    </button>
                    <button type="button" class="btn-preset danger" onclick="applyPreset(<?= $selectedUserId ?>, 'block_all')">
                        🚫 Bloquear Todo
                    </button>
                </div>
            </div>

            <?php foreach ($groupedCatalog as $areaName => $items): ?>
                <div class="area-block">
                    <h4 class="area-title"><?= htmlspecialchars($areaName, ENT_QUOTES, 'UTF-8') ?></h4>
                    <div class="modules-grid">
                        <?php foreach ($items as $mKey => $mInfo):
                            $allowed = can_user_access_module($selectedUserId, (int)$selectedUser['role_id'], $mKey, $pdo);
                        ?>
                            <div class="mod-box <?= $allowed ? 'enabled' : '' ?>" id="box-<?= htmlspecialchars($mKey, ENT_QUOTES, 'UTF-8') ?>">
                                <div class="mod-info">
                                    <?= $mInfo['icon'] ?> <?= htmlspecialchars($mInfo['label'], ENT_QUOTES, 'UTF-8') ?>
                                    <span class="mod-key"><?= htmlspecialchars($mKey, ENT_QUOTES, 'UTF-8') ?>.php</span>
                                </div>
                                <label class="switch">
                                    <input type="checkbox"
                                           <?= $allowed ? 'checked' : '' ?>
                                           onchange="toggleModule(<?= $selectedUserId ?>, '<?= htmlspecialchars($mKey, ENT_QUOTES, 'UTF-8') ?>', this)">
                                    <span class="slider"></span>
                                </label>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </section>
    </div>
    <?php endif; ?>
</div>

<div class="toast" id="toastMsg">✅ Permiso actualizado</div>

<script>
const CSRF_TOKEN = <?= json_encode($csrfToken) ?>;

function showToast(text, isError = false) {
    const t = document.getElementById('toastMsg');
    t.textContent = text;
    t.style.background = isError ? '#991b1b' : '#0f172a';
    t.style.display = 'block';
    clearTimeout(window._toastTimer);
    window._toastTimer = setTimeout(() => { t.style.display = 'none'; }, 2200);
}

function toggleModule(userId, moduleKey, checkbox) {
    const status = checkbox.checked ? 1 : 0;
    const box = document.getElementById('box-' + moduleKey);

    const fd = new FormData();
    fd.append('csrf_token', CSRF_TOKEN);
    fd.append('toggle_permission', '1');
    fd.append('user_id', userId);
    fd.append('module_key', moduleKey);
    fd.append('status', status);

    fetch('permisos.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                if (box) box.classList.toggle('enabled', status === 1);
                showToast(status === 1 ? '✅ Acceso concedido' : '🔒 Acceso revocado');
            } else {
                checkbox.checked = !checkbox.checked;
                showToast('Error: ' + (data.error || 'No se pudo guardar'), true);
            }
        })
        .catch(() => {
            checkbox.checked = !checkbox.checked;
            showToast('Error de red al guardar permiso', true);
        });
}

function applyPreset(userId, presetAction) {
    const labels = {
        training_pos: '¿Activar MODO CAPACITACIÓN POS (solo deja POS, Caja, Días Laborados y Manual)?',
        reset_role: '¿Restaurar los permisos por defecto según el rol de este usuario?',
        block_all: '¿Bloquear TODOS los módulos de /admin/ para este usuario?'
    };
    if (!confirm(labels[presetAction] || '¿Aplicar esta acción?')) return;

    const fd = new FormData();
    fd.append('csrf_token', CSRF_TOKEN);
    fd.append('preset_action', presetAction);
    fd.append('user_id', userId);

    fetch('permisos.php', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(data => {
            if (data.success) {
                window.location.reload();
            } else {
                alert('Error: ' + (data.error || 'No se pudo aplicar'));
            }
        })
        .catch(() => alert('Error de conexión con el servidor'));
}
</script>

</body>
</html>