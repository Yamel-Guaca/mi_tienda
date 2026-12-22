<?php
/**
 * =====================================================================================
 * MANUAL INTERACTIVO DE USUARIO, VIDEOS DE CAPACITACIÓN POR PERFIL (admin/manual.php)
 * Plásticos y Desechables Fress-Bolsa
 * =====================================================================================
 */

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

// Todos los roles operativos y administrativos (1 a 6) pueden consultar el manual
require_role([1, 2, 3, 4, 5, 6]);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Cabeceras de seguridad HTTP (permite iframes de YouTube en esta vista)
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function verifyManualCsrf(?string $token): bool {
    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Extrae el ID de 11 caracteres de cualquier URL válida de YouTube
 */
function extractYoutubeId(string $url): ?string {
    $url = trim($url);
    if ($url === '') return null;

    if (preg_match('/^[a-zA-Z0-9_-]{11}$/', $url)) {
        return $url;
    }

    $pattern = '%(?:youtube(?:-nocookie)?\.com/(?:[^/]+/.+/|(?:v|e(?:mbed)?|shorts|live)/|.*[?&]v=)|youtu\.be/)([^"&?/ ]{11})%i';
    if (preg_match($pattern, $url, $matches)) {
        return $matches[1];
    }

    return null;
}

$pdo = DB::getConnection();

$user_id         = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);
$user_name       = $_SESSION['user']['name'] ?? $_SESSION['user_name'] ?? 'Usuario';
$user_role       = (int)($_SESSION['user']['role_id'] ?? $_SESSION['role_id'] ?? 3);
$is_master_admin = ($user_id === 1); // Solo el propietario principal gestiona videos y ve guías maestras

// Helper seguro compatible con cualquier firma de can_access_module() en auth_functions.php
$hasMod = function (string $moduleKey, array $fallbackRoles) use ($pdo, $user_id, $user_role, $is_master_admin): bool {
    if ($is_master_admin) return true;
    try {
        if (function_exists('can_access_module')) {
            $ref = new ReflectionFunction('can_access_module');
            $numParams = $ref->getNumberOfParameters();
            if ($numParams === 4) {
                return (bool)can_access_module($pdo, $user_id, $user_role, $moduleKey);
            } elseif ($numParams === 3) {
                return (bool)can_access_module($pdo, $user_id, $moduleKey);
            } elseif ($numParams === 2) {
                return (bool)can_access_module($user_id, $moduleKey);
            } elseif ($numParams === 1) {
                return (bool)can_access_module($moduleKey);
            }
        }
    } catch (Throwable $e) {
        error_log('manual.php hasMod error: ' . $e->getMessage());
    }
    return in_array($user_role, $fallbackRoles, true);
};

$canSeePos        = $hasMod('pos', [1, 2, 3]);
$canSeeCaja       = $hasMod('caja', [1, 2, 3]);
$canSeeInvoices   = $hasMod('invoices', [1, 2, 3, 6]);
$canSeeTransfers  = $hasMod('reporte_transferencias', [1, 2, 3, 6]);
$canSeeInventory  = $hasMod('inventario', [1, 2, 4]) || $hasMod('compras', [1, 2, 4]);
$canSeePedidos    = $hasMod('pedidos', [1, 2, 4, 5]);
$canSeeWebStore   = $hasMod('tienda_web', [1, 2, 4]) || $hasMod('pedidos_web', [1, 2, 4]);
$canSeeAccounting = $hasMod('reporte_mensual_integral', [1, 2, 6]) || $hasMod('gastos_administrativos', [1, 2, 6]);
$canSeeAdminUsers = $hasMod('usuarios', [1, 2]) || $user_role === 1;

// Crear/actualizar estructura de la tabla únicamente cuando entra el Administrador Principal
if ($is_master_admin) {
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS training_videos (
                id INT AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(150) NOT NULL,
                description VARCHAR(255) DEFAULT NULL,
                category VARCHAR(60) DEFAULT 'General',
                target_audience VARCHAR(30) NOT NULL DEFAULT 'todos',
                youtube_id VARCHAR(20) NOT NULL,
                youtube_url VARCHAR(255) NOT NULL,
                created_by INT DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $colCheck = $pdo->query("SHOW COLUMNS FROM training_videos LIKE 'target_audience'")->fetch(PDO::FETCH_ASSOC);
        if (!$colCheck) {
            $pdo->exec("ALTER TABLE training_videos ADD COLUMN target_audience VARCHAR(30) NOT NULL DEFAULT 'todos' AFTER category");
        }
    } catch (Throwable $e) {
        error_log('training_videos table init error: ' . $e->getMessage());
    }
}

$flashSuccess = '';
$flashError   = '';

$audienceLabels = [
    'todos'  => '👥 Todo el Personal',
    'pos'    => '🛒 Cajero / POS / Domicilios',
    'bodega' => '📦 Logística / Bodega',
    'web'    => '🌐 Encargado Tienda Web',
    'admin'  => '🧭 Supervisión / Admin / Contabilidad'
];

// =========================================================================
// ACCIONES POST (EXCLUSIVO ADMINISTRADOR PRINCIPAL): AGREGAR O ELIMINAR VIDEOS
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['form_action'] ?? '';

    if (!verifyManualCsrf($_POST['csrf_token'] ?? '')) {
        $flashError = 'Token de seguridad inválido (CSRF). Recargue la página e intente de nuevo.';
    } elseif (!$is_master_admin) {
        $flashError = 'Acceso denegado: solo el Administrador Principal puede agregar o quitar videos de capacitación.';
    } elseif ($action === 'add_video') {
        $title       = mb_substr(trim((string)($_POST['video_title'] ?? '')), 0, 150, 'UTF-8');
        $description = mb_substr(trim((string)($_POST['video_desc'] ?? '')), 0, 255, 'UTF-8');
        $category    = mb_substr(trim((string)($_POST['video_category'] ?? 'Operación POS')), 0, 60, 'UTF-8');
        $audience    = trim((string)($_POST['target_audience'] ?? 'todos'));
        if (!array_key_exists($audience, $audienceLabels)) {
            $audience = 'todos';
        }
        $rawUrl = mb_substr(trim((string)($_POST['youtube_url'] ?? '')), 0, 255, 'UTF-8');
        $ytId   = extractYoutubeId($rawUrl);

        if ($title === '') {
            $flashError = 'Debe escribir un título para el video de capacitación.';
        } elseif ($ytId === null) {
            $flashError = 'La URL de YouTube ingresada no es válida. Copie el enlace completo del video.';
        } else {
            try {
                $stmtIns = $pdo->prepare("
                    INSERT INTO training_videos (title, description, category, target_audience, youtube_id, youtube_url, created_by, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                ");
                $stmtIns->execute([
                    $title,
                    $description !== '' ? $description : null,
                    $category !== '' ? $category : 'General',
                    $audience,
                    $ytId,
                    $rawUrl,
                    $user_id ?: null
                ]);
                $flashSuccess = "✅ Video de capacitación \"{$title}\" agregado correctamente.";
            } catch (Throwable $e) {
                error_log('add_video error: ' . $e->getMessage());
                $flashError = 'No se pudo guardar el video en la base de datos.';
            }
        }
    } elseif ($action === 'delete_video') {
        $videoId = (int)($_POST['video_id'] ?? 0);
        if ($videoId <= 0) {
            $flashError = 'Video no válido.';
        } else {
            try {
                $stmtDel = $pdo->prepare("DELETE FROM training_videos WHERE id = ?");
                $stmtDel->execute([$videoId]);
                $flashSuccess = '🗑️ Video de capacitación eliminado correctamente.';
            } catch (Throwable $e) {
                error_log('delete_video error: ' . $e->getMessage());
                $flashError = 'No se pudo eliminar el video.';
            }
        }
    }
}

// Filtrar videos visibles según el rol / módulos del usuario actual
$allowedAudiences = ['todos'];
if ($canSeePos || $canSeeCaja || $user_role === 5) {
    $allowedAudiences[] = 'pos';
}
if ($canSeeInventory || $canSeePedidos || $user_role === 4 || $user_role === 5) {
    $allowedAudiences[] = 'bodega';
}
if ($canSeeWebStore || $user_role === 1 || $user_role === 2) {
    $allowedAudiences[] = 'web';
}
if ($user_role === 1 || $user_role === 2 || $user_role === 6 || $canSeeAdminUsers || $canSeeAccounting) {
    $allowedAudiences[] = 'admin';
}

$trainingVideos = [];
try {
    if ($is_master_admin) {
        $stmtVid = $pdo->query("SELECT id, title, description, category, target_audience, youtube_id, youtube_url, created_at FROM training_videos ORDER BY id DESC");
        $trainingVideos = $stmtVid->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $placeholders = implode(',', array_fill(0, count($allowedAudiences), '?'));
        $stmtVid = $pdo->prepare("
            SELECT id, title, description, category, target_audience, youtube_id, youtube_url, created_at
            FROM training_videos
            WHERE target_audience IN ({$placeholders})
            ORDER BY id DESC
        ");
        $stmtVid->execute($allowedAudiences);
        $trainingVideos = $stmtVid->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    try {
        $stmtFallback = $pdo->query("SELECT id, title, description, category, 'todos' AS target_audience, youtube_id, youtube_url, created_at FROM training_videos ORDER BY id DESC");
        $trainingVideos = $stmtFallback->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e2) {
        $trainingVideos = [];
    }
}

$roleNames = [
    1 => 'Administrador',
    2 => 'Supervisor',
    3 => 'Cajero POS',
    4 => 'Auxiliar / Bodega',
    5 => 'Domiciliario / Repartidor',
    6 => 'Contador'
];
$currentRoleLabel = $roleNames[$user_role] ?? 'Operativo';
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manual de Operación y Capacitación - Fress-Bolsa</title>
    <style>
        :root {
            --primary: #2563eb;
            --primary-hover: #1d4ed8;
            --success: #16a34a;
            --warning: #d97706;
            --danger: #dc2626;
            --dark: #1e293b;
            --light-bg: #f8fafc;
            --border: #e2e8f0;
        }

        body { font-family: system-ui, -apple-system, sans-serif; background-color: #f1f5f9; color: #334155; margin: 0; padding: 0; }
        header { background: #0f172a; color: #fff; padding: 16px 24px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1); flex-wrap: wrap; gap: 12px; }
        header h1 { margin: 0; font-size: 20px; display: flex; align-items: center; gap: 10px; }
        .header-actions { display: flex; gap: 10px; align-items: center; flex-wrap: wrap; }
        .back-btn { background: var(--primary); color: #fff; text-decoration: none; padding: 8px 16px; border-radius: 6px; font-weight: 600; font-size: 14px; transition: background 0.2s; }
        .back-btn:hover { background: var(--primary-hover); }
        .back-btn.secondary { background: #334155; }
        .back-btn.secondary:hover { background: #475569; }
        .back-btn.web { background: #0B2545; border: 1px solid #EEB902; color: #EEB902; }
        .back-btn.web:hover { background: #163b69; }
        .back-btn.accounting { background: #065f46; border: 1px solid #34d399; color: #ecfdf5; }
        .back-btn.accounting:hover { background: #047857; }
        .container { max-width: 1200px; margin: 30px auto; padding: 0 20px 40px 20px; }
        .alert-success { background: #dcfce7; border: 1px solid #86efac; color: #166534; padding: 12px 16px; border-radius: 8px; margin-bottom: 18px; font-weight: 600; }
        .alert-error { background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b; padding: 12px 16px; border-radius: 8px; margin-bottom: 18px; font-weight: 600; }
        .hero { background: #fff; padding: 22px 25px; border-radius: 12px; box-shadow: 0 2px 8px rgba(0,0,0,0.05); margin-bottom: 22px; border-left: 5px solid var(--primary); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; }
        .hero h2 { margin: 0 0 6px 0; color: var(--dark); }
        .hero p { margin: 0; color: #64748b; line-height: 1.5; max-width: 780px; }
        .role-pill { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; padding: 6px 12px; border-radius: 999px; font-size: 12px; font-weight: 700; white-space: nowrap; }
        .search-bar { margin-bottom: 25px; }
        .search-bar input { width: 100%; padding: 14px 18px; border-radius: 8px; border: 1px solid var(--border); font-size: 15px; box-sizing: border-box; outline: none; }
        .search-bar input:focus { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(37,99,235,0.15); }

        /* VIDEOS */
        .videos-section { background: #fff; border-radius: 12px; border: 1px solid var(--border); padding: 22px; margin-bottom: 28px; box-shadow: 0 2px 8px rgba(0,0,0,0.04); border-top: 4px solid #dc2626; }
        .videos-header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid var(--border); }
        .videos-header h3 { margin: 0; font-size: 19px; color: var(--dark); display: flex; align-items: center; gap: 8px; }
        .btn-add-video { background: #dc2626; color: #fff; border: none; padding: 9px 15px; border-radius: 6px; font-size: 13px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; }
        .btn-add-video:hover { background: #b91c1c; }
        .videos-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 18px; }
        .video-card { border: 1px solid var(--border); border-radius: 10px; overflow: hidden; background: #f8fafc; display: flex; flex-direction: column; justify-content: space-between; transition: transform 0.2s, box-shadow 0.2s; }
        .video-card:hover { transform: translateY(-2px); box-shadow: 0 8px 16px rgba(0,0,0,0.08); }
        .video-thumb-wrap { position: relative; width: 100%; aspect-ratio: 16 / 9; background: #0f172a; cursor: pointer; overflow: hidden; }
        .video-thumb-wrap img { width: 100%; height: 100%; object-fit: cover; opacity: 0.9; transition: opacity 0.2s, transform 0.2s; }
        .video-thumb-wrap:hover img { opacity: 1; transform: scale(1.03); }
        .play-overlay-btn { position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); width: 56px; height: 40px; background: rgba(220,38,38,0.92); border-radius: 10px; display: flex; align-items: center; justify-content: center; color: #fff; font-size: 20px; box-shadow: 0 4px 12px rgba(0,0,0,0.35); }
        .video-cat-badge { position: absolute; top: 10px; left: 10px; background: rgba(15,23,42,0.85); color: #fff; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 6px; }
        .video-aud-badge { position: absolute; bottom: 8px; right: 8px; background: rgba(37,99,235,0.92); color: #fff; font-size: 10px; font-weight: 700; padding: 2px 7px; border-radius: 5px; }
        .video-body { padding: 14px; display: flex; flex-direction: column; gap: 8px; flex: 1; }
        .video-title { margin: 0; font-size: 16px; font-weight: 700; color: var(--dark); }
        .video-desc { margin: 0; font-size: 13px; color: #64748b; line-height: 1.45; flex: 1; }
        .video-actions { display: flex; gap: 8px; margin-top: 6px; }
        .btn-watch { flex: 1; background: #0f172a; color: #fff; border: none; padding: 8px 12px; border-radius: 6px; font-size: 13px; font-weight: 600; cursor: pointer; }
        .btn-watch:hover { background: #1e293b; }
        .btn-del-video { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; padding: 8px 11px; border-radius: 6px; font-size: 13px; font-weight: 700; cursor: pointer; }
        .empty-videos-box { text-align: center; padding: 24px; color: #64748b; background: #f8fafc; border-radius: 8px; border: 1px dashed #cbd5e1; font-size: 14px; }
        .video-player-container { position: relative; width: 100%; padding-bottom: 56.25%; background: #000; border-radius: 8px; overflow: hidden; }
        .video-player-container iframe { position: absolute; top: 0; left: 0; width: 100%; height: 100%; border: 0; }

        /* CARDS Y MODALES */
        .section-heading { font-size: 18px; color: var(--dark); margin: 28px 0 16px 0; display: flex; align-items: center; gap: 8px; }
        .modules-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 20px; }
        .card { background: #fff; border-radius: 10px; border: 1px solid var(--border); padding: 20px; display: flex; flex-direction: column; justify-content: space-between; transition: transform 0.2s, box-shadow 0.2s; position: relative; }
        .card:hover { transform: translateY(-3px); box-shadow: 0 10px 15px -3px rgba(0,0,0,0.1); }
        .card.web-card { border-top: 3px solid #EEB902; }
        .card.accounting-card { border-top: 3px solid #059669; }
        .card-badge { position: absolute; top: 14px; right: 14px; font-size: 11px; font-weight: 700; padding: 3px 8px; border-radius: 12px; text-transform: uppercase; }
        .badge-new { background: #dcfce7; color: #166534; }
        .badge-updated { background: #dbeafe; color: #1e40af; }
        .badge-admin { background: #f3e8ff; color: #6b21a8; }
        .badge-web { background: #fef3c7; color: #92400e; }
        .badge-accounting { background: #d1fae5; color: #065f46; }
        .card-header { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; }
        .card-icon { font-size: 28px; background: #eff6ff; padding: 10px; border-radius: 8px; display: flex; align-items: center; justify-content: center; width: 48px; height: 48px; flex-shrink: 0; }
        .card.web-card .card-icon { background: #fef9c3; }
        .card.accounting-card .card-icon { background: #d1fae5; }
        .card-title { font-size: 18px; font-weight: 700; color: var(--dark); margin: 0; padding-right: 72px; }
        .card-desc { font-size: 14px; color: #64748b; line-height: 1.5; margin-bottom: 20px; }
        .btn-open { background: var(--primary); color: #fff; border: none; padding: 10px 16px; border-radius: 6px; font-size: 14px; font-weight: 600; cursor: pointer; width: 100%; transition: background 0.2s; display: flex; justify-content: center; align-items: center; gap: 8px; }
        .btn-open:hover { background: var(--primary-hover); }
        .btn-open.web-btn { background: #0B2545; color: #EEB902; }
        .btn-open.web-btn:hover { background: #001529; }
        .btn-open.accounting-btn { background: #059669; color: #fff; }
        .btn-open.accounting-btn:hover { background: #047857; }
        .modal-overlay { position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(15,23,42,0.65); display: none; justify-content: center; align-items: center; z-index: 1000; padding: 20px; backdrop-filter: blur(2px); }
        .modal-content { background: #fff; border-radius: 12px; max-width: 820px; width: 100%; max-height: 88vh; overflow-y: auto; box-shadow: 0 20px 25px -5px rgba(0,0,0,0.2); }
        .modal-header { padding: 18px 24px; border-bottom: 1px solid var(--border); display: flex; justify-content: space-between; align-items: center; position: sticky; top: 0; background: #fff; z-index: 10; }
        .modal-header h3 { margin: 0; font-size: 19px; color: var(--dark); display: flex; align-items: center; gap: 10px; }
        .modal-close { background: none; border: none; font-size: 26px; cursor: pointer; color: #94a3b8; padding: 0; line-height: 1; }
        .modal-body { padding: 22px 24px; line-height: 1.7; color: #334155; }
        .form-group { margin-bottom: 14px; }
        .form-group label { display: block; font-size: 12px; font-weight: 700; color: #334155; margin-bottom: 5px; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 9px 12px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; box-sizing: border-box; font-family: inherit; }
        .step-list { padding-left: 20px; margin-bottom: 20px; }
        .step-list li { margin-bottom: 12px; }
        .step-list strong { color: var(--dark); }
        .tip-box { background: #eff6ff; border-left: 4px solid var(--primary); padding: 12px 16px; border-radius: 0 6px 6px 0; margin: 15px 0; font-size: 13px; color: #1e40af; }
        .success-box { background: #f0fdf4; border-left: 4px solid var(--success); padding: 12px 16px; border-radius: 0 6px 6px 0; margin: 15px 0; font-size: 13px; color: #166534; }
        .warn-box { background: #fef2f2; border-left: 4px solid #ef4444; padding: 12px 16px; border-radius: 0 6px 6px 0; margin: 15px 0; font-size: 13px; color: #991b1b; }
        .no-results { display: none; text-align: center; background: #fff; padding: 30px; border-radius: 10px; border: 1px solid var(--border); color: #64748b; grid-column: 1 / -1; }
    </style>
</head>
<body>

<header>
    <h1>📖 Guía Rápida y Capacitación — Fress-Bolsa</h1>
    <div class="header-actions">
        <?php if ($user_role === 1 || $user_role === 2 || $user_role === 4 || $user_role === 6): ?>
            <a href="dashboard.php" class="back-btn secondary">📊 Dashboard</a>
        <?php endif; ?>
        <?php if ($canSeeAccounting): ?>
            <a href="reporte_mensual_integral.php" class="back-btn accounting">📑 Reporte Mensual</a>
        <?php endif; ?>
        <?php if ($canSeeWebStore): ?>
            <a href="pedidos_web.php" class="back-btn web">🌐 Pedidos Web</a>
        <?php endif; ?>
        <a href="dias_laborados.php" class="back-btn secondary">📅 Mis Días Laborados</a>
        <?php if ($canSeeTransfers): ?>
            <a href="reporte_transferencias.php" class="back-btn secondary">📲 Reporte Bancario</a>
        <?php endif; ?>
        <?php if ($canSeeInvoices): ?>
            <a href="invoices_list.php" class="back-btn secondary">📋 Facturas</a>
        <?php endif; ?>
        <?php if ($canSeePos): ?>
            <a href="pos.php?mode=tactil" class="back-btn">🛒 Volver al POS</a>
        <?php endif; ?>
    </div>
</header>

<div class="container">

    <?php if ($flashSuccess !== ''): ?>
        <div class="alert-success"><?= htmlspecialchars($flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($flashError !== ''): ?>
        <div class="alert-error"><?= htmlspecialchars($flashError) ?></div>
    <?php endif; ?>

    <div class="hero">
        <div>
            <h2>Hola, <?= htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8') ?> 👋</h2>
            <p>Este manual está adaptado automáticamente a tus funciones asignadas. Aquí tienes los videos de capacitación y guías paso a paso para operar en punto físico, <strong>Tienda Virtual</strong> y <strong>Contabilidad Mensual Consolidada</strong>.</p>
        </div>
        <span class="role-pill">👤 Perfil: <?= htmlspecialchars($currentRoleLabel, ENT_QUOTES, 'UTF-8') ?></span>
    </div>

    <div class="search-bar">
        <input type="text" id="manualSearch" placeholder="🔍 ¿Qué necesitas aprender? (ej: reporte mensual, bemovil, bancolombia, corresponsal, 2 locales, pedidos web, wompi, cierre de caja)..." onkeyup="filterModules()">
    </div>

    <!-- =========================================================================
         SECCIÓN DE VIDEOS DE CAPACITACIÓN (FILTRADOS POR PERFIL)
         ========================================================================= -->
    <div class="videos-section" id="videos-section">
        <div class="videos-header">
            <div>
                <h3>🎥 Videos de Capacitación para tu Rol</h3>
                <small style="color:#64748b;">Haz clic en cualquier video para verlo aquí mismo sin salir del sistema.</small>
            </div>
            <?php if ($is_master_admin): ?>
                <button type="button" class="btn-add-video" onclick="openModal('modal-add-video')">
                    ➕ Agregar Video de YouTube
                </button>
            <?php endif; ?>
        </div>

        <?php if (empty($trainingVideos)): ?>
            <div class="empty-videos-box">
                Aún no hay videos de capacitación publicados para tu perfil.
                <?php if ($is_master_admin): ?>
                    <br>Haz clic en <strong>"➕ Agregar Video de YouTube"</strong> para publicar tutoriales por perfil.
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="videos-grid">
                <?php foreach ($trainingVideos as $vid):
                    $vidId    = (int)$vid['id'];
                    $ytId     = htmlspecialchars($vid['youtube_id'], ENT_QUOTES, 'UTF-8');
                    $vTitle   = htmlspecialchars($vid['title'], ENT_QUOTES, 'UTF-8');
                    $vDesc    = htmlspecialchars((string)($vid['description'] ?? ''), ENT_QUOTES, 'UTF-8');
                    $vCat     = htmlspecialchars((string)($vid['category'] ?? 'General'), ENT_QUOTES, 'UTF-8');
                    $audKey   = $vid['target_audience'] ?? 'todos';
                    $audText  = htmlspecialchars($audienceLabels[$audKey] ?? '👥 Todo el Personal', ENT_QUOTES, 'UTF-8');
                    $keywords = htmlspecialchars(mb_strtolower($vid['title'] . ' ' . ($vid['description'] ?? '') . ' ' . ($vid['category'] ?? '') . ' video capacitacion youtube', 'UTF-8'), ENT_QUOTES, 'UTF-8');
                ?>
                    <div class="video-card searchable-item" data-keywords="<?= $keywords ?>">
                        <div class="video-thumb-wrap" onclick="playYoutubeVideo('<?= $ytId ?>', '<?= htmlspecialchars(addslashes($vid['title']), ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars(addslashes((string)($vid['description'] ?? '')), ENT_QUOTES, 'UTF-8') ?>')">
                            <img src="https://i.ytimg.com/vi/<?= $ytId ?>/hqdefault.jpg" alt="<?= $vTitle ?>" loading="lazy">
                            <span class="video-cat-badge"><?= $vCat ?></span>
                            <?php if ($is_master_admin): ?>
                                <span class="video-aud-badge"><?= $audText ?></span>
                            <?php endif; ?>
                            <div class="play-overlay-btn">▶</div>
                        </div>
                        <div class="video-body">
                            <h4 class="video-title"><?= $vTitle ?></h4>
                            <?php if ($vDesc !== ''): ?>
                                <p class="video-desc"><?= $vDesc ?></p>
                            <?php endif; ?>
                            <div class="video-actions">
                                <button type="button" class="btn-watch" onclick="playYoutubeVideo('<?= $ytId ?>', '<?= htmlspecialchars(addslashes($vid['title']), ENT_QUOTES, 'UTF-8') ?>', '<?= htmlspecialchars(addslashes((string)($vid['description'] ?? '')), ENT_QUOTES, 'UTF-8') ?>')">
                                    ▶ Ver Capacitación
                                </button>
                                <?php if ($is_master_admin): ?>
                                    <form method="POST" style="margin:0;" onsubmit="return confirm('¿Seguro que deseas quitar este video de capacitación del manual?');">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="form_action" value="delete_video">
                                        <input type="hidden" name="video_id" value="<?= $vidId ?>">
                                        <button type="submit" class="btn-del-video" title="Quitar video">🗑️</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- =========================================================================
         BLOQUE NUEVO: CONTABILIDAD, GASTOS, CORRESPONSAL Y REPORTE MENSUAL INTEGRAL
         ========================================================================= -->
    <?php if ($canSeeAccounting || $is_master_admin || $user_role === 6): ?>
    <h3 class="section-heading">📊 Contabilidad, Gastos y Reporte Mensual Integral</h3>

    <div class="modules-grid">

        <div class="card accounting-card searchable-item" data-keywords="reporte mensual integral contabilidad excel ventas gastos compras utilidad sistema bemovil recaudo bancolombia corresponsal neto">
            <span class="card-badge badge-accounting">Nuevo</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">📑</div>
                    <h3 class="card-title">Reporte Mensual Integral (Tipo Excel)</h3>
                </div>
                <p class="card-desc">Cómo generar el consolidado mensual automático de ventas, gastos, compras, utilidad del sistema y corresponsal, más los ingresos manuales de Bemovil y Recaudo Bancolombia.</p>
            </div>
            <button class="btn-open accounting-btn" onclick="openModal('modal-reporte-integral')">Ver Guía Contable ➔</button>
        </div>

        <div class="card accounting-card searchable-item" data-keywords="dos locales 2 sucursales contabilidad separada unida consolidado modelo hibrido danubio veredita gastos compartidos admin">
            <span class="card-badge badge-accounting">Estrategia</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">🏪</div>
                    <h3 class="card-title">Contabilidad de los 2 Locales (Modelo Híbrido)</h3>
                </div>
                <p class="card-desc">Qué movimientos deben ir separados por local (ventas, gastos locales) y cuáles van unidos en la vista consolidada (compras globales y gastos compartidos).</p>
            </div>
            <button class="btn-open accounting-btn" onclick="openModal('modal-dos-locales')">Ver Regla de Sedes ➔</button>
        </div>

        <div class="card accounting-card searchable-item" data-keywords="corresponsal cierre recaudo gastos administrativos oficina central global compartido soat tecnomecanica">
            <span class="card-badge badge-accounting">Actualizado</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">🏦</div>
                    <h3 class="card-title">Gastos Globales y Cierre de Corresponsal</h3>
                </div>
                <p class="card-desc">Cómo registrar gastos administrativos compartidos (ej. mantenimiento de vehículo, tarjetas, Cámara de Comercio) y cómo se suma el recaudo del corresponsal al mes.</p>
            </div>
            <button class="btn-open accounting-btn" onclick="openModal('modal-gastos-corresponsal')">Ver Pasos ➔</button>
        </div>

    </div>
    <?php endif; ?>

    <!-- =========================================================================
         BLOQUE WEB: TIENDA VIRTUAL, PEDIDOS ONLINE Y WOMPI
         ========================================================================= -->
    <?php if ($canSeeWebStore || $canSeePedidos || $is_master_admin): ?>
    <h3 class="section-heading">🌐 Gestión de Tienda Virtual, Catálogo y Pedidos Web</h3>

    <div class="modules-grid">

        <div class="card web-card searchable-item" data-keywords="pedidos web ordenes online wompi pagado pendiente preparar despacho danubio veredita whatsapp inventario">
            <span class="card-badge badge-web">Tienda Web</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">🛍️</div>
                    <h3 class="card-title">Atención y Despacho de Pedidos Web</h3>
                </div>
                <p class="card-desc">Cómo revisar órdenes que entran por la página, identificar pagos aprobados por Wompi, preparar paquetes y actualizar estados de entrega.</p>
            </div>
            <button class="btn-open web-btn" onclick="openModal('modal-web-orders')">Ver Guía Web ➔</button>
        </div>

        <div class="card web-card searchable-item" data-keywords="catalogo web publicar producto visible_web fotos presentaciones paquete caja banners navidad promociones black friday categorias">
            <span class="card-badge badge-web">Catálogo</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">🖼️</div>
                    <h3 class="card-title">Catálogo, Precios x Mayor y Banners</h3>
                </div>
                <p class="card-desc">Cómo subir productos a la tienda virtual, activar precios por paquete o caja y publicar banners promocionales (Navidad, descuentos, temporadas).</p>
            </div>
            <button class="btn-open web-btn" onclick="openModal('modal-web-catalog')">Ver Guía Web ➔</button>
        </div>

        <div class="card web-card searchable-item" data-keywords="envios domicilio soacha bogota gratis 80000 recogida sede danubio veredita politicas retracto garantia whatsapp carrito">
            <span class="card-badge badge-web">Logística Web</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">🚚</div>
                    <h3 class="card-title">Envíos, Sedes y Atención al Cliente Web</h3>
                </div>
                <p class="card-desc">Tarifas automáticas de domicilio en Soacha y Bogotá, envío gratis por compras superiores a $80.000, recogida en tienda y manejo de pedidos por WhatsApp.</p>
            </div>
            <button class="btn-open web-btn" onclick="openModal('modal-web-shipping')">Ver Guía Web ➔</button>
        </div>

        <?php if ($is_master_admin || $user_role === 1 || $user_role === 2): ?>
        <div class="card web-card searchable-item" data-keywords="wompi configuracion webhook llaves sandbox produccion sha256 inventario automatico seguridad pasarela">
            <span class="card-badge badge-admin">Configuración</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">💳</div>
                    <h3 class="card-title">Pasarela Wompi y Descuento Automático</h3>
                </div>
                <p class="card-desc">Cómo funciona la validación automática de pagos con Wompi, el descuento de inventario en tiempo real y el cambio entre pruebas y producción.</p>
            </div>
            <button class="btn-open web-btn" onclick="openModal('modal-web-wompi')">Ver Guía Técnica ➔</button>
        </div>
        <?php endif; ?>

    </div>
    <?php endif; ?>

    <!-- =========================================================================
         BLOQUE 1: ACCESO, TURNOS Y ASISTENCIA (VISIBLE PARA TODOS LOS ROLES)
         ========================================================================= -->
    <h3 class="section-heading">🔐 Acceso al Sistema, Turnos y Días Laborados</h3>

    <div class="modules-grid">

        <div class="card searchable-item" data-keywords="login iniciar sesion confirmar sucursal alerta aviso sede habitual seguridad timeout inactividad cerrar sesion">
            <span class="card-badge badge-new">Esencial</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">🔐</div>
                    <h3 class="card-title">Inicio de Sesión y Confirmación de Sede</h3>
                </div>
                <p class="card-desc">Cómo funciona el aviso grande de verificación de sucursal antes de entrar al sistema y el cierre automático por seguridad.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-login')">Ver Pasos ➔</button>
        </div>

        <div class="card searchable-item" data-keywords="supernumerario volante cubrir descanso otra sucursal apoyo en turno dos cajeros una caja">
            <span class="card-badge badge-new">Nuevo</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">🤝</div>
                    <h3 class="card-title">Apoyo en Turno y Supernumerarios</h3>
                </div>
                <p class="card-desc">Cómo registrar tu entrada y salida cuando apoyas en una caja ya abierta o cuando cubres descanso en otra sede.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-supernumerarios')">Ver Pasos ➔</button>
        </div>

        <div class="card searchable-item" data-keywords="dias laborados asistencia horas medio dia dia completo pago nomina almuerzo jornada">
            <span class="card-badge badge-new">Actualizado</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">📅</div>
                    <h3 class="card-title">Asistencia y Días Laborados</h3>
                </div>
                <p class="card-desc">Cómo el sistema cuenta tus horas trabajadas (medio día vs. día completo) y cómo consultar tus días acumulados y pagados.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-dias')">Ver Pasos ➔</button>
        </div>

        <?php if ($canSeeAdminUsers || $is_master_admin): ?>
        <div class="card searchable-item" data-keywords="usuarios crear editar desactivar roles dashboard panel control permisos horas turno administrador">
            <span class="card-badge badge-admin">Admin</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">🧭</div>
                    <h3 class="card-title">Control de Usuarios, Permisos y Turnos</h3>
                </div>
                <p class="card-desc">Regla de perfil único, activación individual de módulos por usuario y ajuste de horas de turno (jornada corrida o con 2h de almuerzo).</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-admin-panel')">Ver Pasos ➔</button>
        </div>
        <?php endif; ?>

    </div>

    <!-- =========================================================================
         BLOQUE 2: OPERACIÓN POS Y CAJA (SOLO SI TIENE PERMISO DE POS / CAJA / FACTURAS)
         ========================================================================= -->
    <?php if ($canSeePos || $canSeeCaja || $canSeeInvoices || $canSeeTransfers): ?>
    <h3 class="section-heading">🛒 Operación en Punto de Venta (POS) y Caja</h3>

    <div class="modules-grid">

        <?php if ($canSeePos): ?>
        <div class="card searchable-item" data-keywords="pos ventas caja productos facturacion cobrar efectivo nequi daviplata bancolombia transferencia pago virtual mixto">
            <span class="card-badge badge-updated">Esencial</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">🛒</div>
                    <h3 class="card-title">Cómo Realizar una Venta</h3>
                </div>
                <p class="card-desc">Paso a paso para buscar productos, armar el pedido del cliente y cobrar en efectivo, transferencia o pagos combinados.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-pos')">Ver Pasos ➔</button>
        </div>

        <div class="card searchable-item" data-keywords="transferencia nequi bancolombia daviplata pago virtual varias transferencias abonos multiples vuelto pico excedente 180 segundos">
            <span class="card-badge badge-updated">Actualizado</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">📲</div>
                    <h3 class="card-title">Transferencias Múltiples y Vueltos</h3>
                </div>
                <p class="card-desc">Cómo cobrar varias transferencias en una misma factura, usar el botón manual tras 180s y devolver excedentes ("picos").</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-transferencias')">Ver Pasos ➔</button>
        </div>

        <div class="card searchable-item" data-keywords="clientes cliente crear registrar pos cedula nit consumidor final correo telefono direccion factura">
            <div>
                <div class="card-header">
                    <div class="card-icon">👤</div>
                    <h3 class="card-title">Registrar Datos de Clientes</h3>
                </div>
                <p class="card-desc">Cómo buscar un cliente frecuente o crear uno nuevo con su Cédula o NIT antes de imprimir su factura.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-clientes')">Ver Pasos ➔</button>
        </div>
        <?php endif; ?>

        <?php if ($canSeeCaja): ?>
        <div class="card searchable-item" data-keywords="caja arqueo apertura cierre efectivo billetes monedas dinero reporte descuadre sobrante faltante pico vuelto transferencia">
            <span class="card-badge badge-updated">Actualizado</span>
            <div>
                <div class="card-header">
                    <div class="card-icon">💵</div>
                    <h3 class="card-title">Apertura y Cierre de Caja</h3>
                </div>
                <p class="card-desc">Cómo iniciar tu turno con la base, contar los billetes al cierre y entender cómo se descuentan los vueltos dados por transferencias.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-caja')">Ver Pasos ➔</button>
        </div>
        <?php endif; ?>

        <?php if ($canSeeInvoices || $canSeeTransfers): ?>
        <div class="card searchable-item" data-keywords="anular factura cancelar listado facturas liberar transferencia disponible reporte bancario auditoria devuelta cliente">
            <div>
                <div class="card-header">
                    <div class="card-icon">📋</div>
                    <h3 class="card-title">Facturas, Anulaciones y Reporte</h3>
                </div>
                <p class="card-desc">Cómo filtrar facturas por método de pago, anular una venta liberando automáticamente sus transferencias y auditar ingresos bancarios.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-anulaciones')">Ver Pasos ➔</button>
        </div>
        <?php endif; ?>

        <?php if ($canSeePos || $canSeeCaja): ?>
        <div class="card searchable-item" data-keywords="impresion reimpresion tirilla ticket recibo factura soporte gasto anulada remitente vuelto">
            <div>
                <div class="card-header">
                    <div class="card-icon">🖨️</div>
                    <h3 class="card-title">Impresión y Reimpresiones</h3>
                </div>
                <p class="card-desc">Cómo leer el desglose de transferencias y vueltos en la tirilla impresa, reimprimir recibos y reconocer comprobantes anulados.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-impresion')">Ver Pasos ➔</button>
        </div>
        <?php endif; ?>

    </div>
    <?php endif; ?>

    <!-- =========================================================================
         BLOQUE 3: INVENTARIO, BODEGA Y COMPRAS (VISIBLE PARA POS Y BODEGA/LOGÍSTICA)
         ========================================================================= -->
    <?php if ($canSeePos || $canSeeInventory || $canSeePedidos): ?>
    <h3 class="section-heading">📦 Catálogo, Inventario y Recepción de Compras</h3>

    <div class="modules-grid">

        <div class="card searchable-item" data-keywords="producto no aparece buscador catalogo lista negra descontinuado agotado presentacion paquete unidad">
            <div>
                <div class="card-header">
                    <div class="card-icon">🏷️</div>
                    <h3 class="card-title">Búsqueda y Presentaciones</h3>
                </div>
                <p class="card-desc">Cómo elegir entre unidad, paquete o caja al vender, y por qué algunos productos descontinuados ya no salen en el buscador.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-productos')">Ver Pasos ➔</button>
        </div>

        <?php if ($canSeeInventory): ?>
        <div class="card searchable-item" data-keywords="compras proveedores facturas mercancia inventario cajas unidades recibo bodega">
            <div>
                <div class="card-header">
                    <div class="card-icon">📦</div>
                    <h3 class="card-title">Ingreso de Compras</h3>
                </div>
                <p class="card-desc">Cómo registrar las facturas cuando llega pedido de un proveedor para que se sume al inventario y se descuente del efectivo.</p>
            </div>
            <button class="btn-open" onclick="openModal('modal-compras')">Ver Pasos ➔</button>
        </div>
        <?php endif; ?>

    </div>
    <?php endif; ?>

    <div id="noResultsBox" class="no-results" style="margin-top:20px;">
        No encontramos resultados para tu búsqueda. Prueba buscando con otra palabra (ejemplo: <strong>reporte mensual</strong>, <strong>bemovil</strong>, <strong>2 locales</strong>, <strong>pedidos web</strong> o <strong>cierre</strong>).
    </div>

</div>

<!-- =========================================================================
     MODAL REPRODUCTOR DE VIDEO YOUTUBE
     ========================================================================= -->
<div id="modal-video-player" class="modal-overlay">
    <div class="modal-content" style="max-width: 880px;">
        <div class="modal-header">
            <h3 id="player-video-title">🎥 Video de Capacitación</h3>
            <button class="modal-close" onclick="closeVideoPlayer()">&times;</button>
        </div>
        <div class="modal-body">
            <div class="video-player-container">
                <iframe id="youtube-iframe" src="" title="Video de Capacitación" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" allowfullscreen></iframe>
            </div>
            <p id="player-video-desc" style="margin-top:14px; margin-bottom:0; color:#475569; font-size:14px;"></p>
        </div>
    </div>
</div>

<?php if ($is_master_admin): ?>
<!-- =========================================================================
     MODAL AGREGAR VIDEO DE YOUTUBE (SOLO ADMINISTRADOR PRINCIPAL)
     ========================================================================= -->
<div id="modal-add-video" class="modal-overlay">
    <div class="modal-content" style="max-width: 540px;">
        <div class="modal-header">
            <h3>➕ Agregar Video de Capacitación (YouTube)</h3>
            <button class="modal-close" onclick="closeModal('modal-add-video')">&times;</button>
        </div>
        <div class="modal-body">
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="form_action" value="add_video">

                <div class="form-group">
                    <label for="video_title">Título del Video (Obligatorio):</label>
                    <input type="text" id="video_title" name="video_title" maxlength="150" required placeholder="Ej: Cómo sacar el Reporte Mensual Integral">
                </div>

                <div class="form-group">
                    <label for="target_audience">¿Quiénes deben ver este video?</label>
                    <select id="target_audience" name="target_audience">
                        <option value="todos">👥 Todo el Personal (Login, Turnos y Asistencia)</option>
                        <option value="admin">🧭 Supervisores, Contabilidad y Administración</option>
                        <option value="web">🌐 Encargado de Tienda Virtual y Pedidos Web</option>
                        <option value="pos">🛒 Cajeros POS, Caja y Domicilios</option>
                        <option value="bodega">📦 Logística, Inventario y Compras</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="youtube_url">Enlace / URL de YouTube (Obligatorio):</label>
                    <input type="url" id="youtube_url" name="youtube_url" maxlength="255" required placeholder="https://www.youtube.com/watch?v=... o https://youtu.be/...">
                    <small style="color:#64748b; display:block; margin-top:4px;">Puedes subir tu video a YouTube en modo <strong>"Oculto / No listado"</strong> para que solo lo vean quienes entren a este manual.</small>
                </div>

                <div class="form-group">
                    <label for="video_category">Etiqueta / Módulo:</label>
                    <select id="video_category" name="video_category">
                        <option value="Contabilidad y Reportes">📊 Contabilidad y Reportes</option>
                        <option value="Tienda Virtual y Pedidos Web">🌐 Tienda Virtual y Pedidos Web</option>
                        <option value="Login y Asistencia">🔐 Login, Turnos y Asistencia</option>
                        <option value="Operación POS">🛒 Operación POS y Ventas</option>
                        <option value="Transferencias y Pagos">📲 Transferencias y Pagos Virtuales</option>
                        <option value="Cierre de Caja">💵 Apertura y Cierre de Caja</option>
                        <option value="Inventario y Compras">📦 Inventario y Compras</option>
                        <option value="Administración">🧭 Administración y Permisos</option>
                        <option value="General">📖 Capacitación General</option>
                    </select>
                </div>

                <div class="form-group">
                    <label for="video_desc">Descripción breve (Opcional):</label>
                    <textarea id="video_desc" name="video_desc" rows="2" maxlength="255" placeholder="Ej: Explica cómo consolidar los 2 locales y digitar Bemovil / Recaudo Bancolombia."></textarea>
                </div>

                <div style="display:flex; justify-content:flex-end; gap:10px; margin-top:16px;">
                    <button type="button" class="back-btn secondary" style="border:none; cursor:pointer;" onclick="closeModal('modal-add-video')">Cancelar</button>
                    <button type="submit" class="btn-add-video">Guardar Video</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- ================= MODALES NUEVOS DE CONTABILIDAD ================= -->

<!-- MODAL CONTABILIDAD 1: REPORTE MENSUAL INTEGRAL -->
<div id="modal-reporte-integral" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>📑 Reporte Mensual Integral (<code>reporte_mensual_integral.php</code>)</h3>
            <button class="modal-close" onclick="closeModal('modal-reporte-integral')">&times;</button>
        </div>
        <div class="modal-body">
            <p>Este módulo reemplaza la hoja manual de Excel consolidando automáticamente día por día los movimientos del mes seleccionado.</p>

            <h4>1. Datos que el sistema jala de forma automática</h4>
            <ul class="step-list">
                <li><strong>Ventas diarias:</strong> Sumatoria desde <code>orders</code> (excluyendo pedidos cancelados).</li>
                <li><strong>Gastos locales y administrativos:</strong> Desde <code>gastos</code> (excluyendo anulados), con el detalle de cada concepto en la columna de observaciones.</li>
                <li><strong>Total Compras:</strong> Desde <code>purchases</code> mostrando el proveedor y número de factura.</li>
                <li><strong>Utilidad del Sistema:</strong> Calculada con el costo congelado + IVA (la misma fórmula exacta de <code>reportes_ganancias.php</code>).</li>
                <li><strong>Recaudo Corresponsal:</strong> Tomado automáticamente de los cierres registrados en <code>cierre_corresponsal.php</code>.</li>
            </ul>

            <h4>2. Campos Manuales (Bemovil y Recaudo Bancolombia)</h4>
            <ol class="step-list">
                <li>En la parte inferior encontrarás las casillas editables para <strong>Bemovil</strong> y <strong>Recaudo Bancolombia</strong>.</li>
                <li>Al escribir los valores, la <strong>UTILIDAD NETA FINAL</strong> se recalcula al instante: <code>(Utilidad Sistema + Bemovil + Recaudo Corresponsal + Recaudo Bancolombia) − Total Gastos</code>.</li>
                <li>Haz clic en <strong>💾 Guardar Valores Manuales</strong> para que queden almacenados por mes y sucursal (tabla <code>monthly_manual_adjustments</code>).</li>
            </ol>

            <div class="success-box">
                ✅ Puedes usar el botón <strong>🖨️ Imprimir</strong> para sacar el resumen mensual limpio en papel o PDF (los filtros y botones se ocultan automáticamente al imprimir).
            </div>
        </div>
    </div>
</div>

<!-- MODAL CONTABILIDAD 2: MODELO HÍBRIDO PARA 2 LOCALES -->
<div id="modal-dos-locales" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🏪 Cómo Llevar la Contabilidad de los 2 Locales</h3>
            <button class="modal-close" onclick="closeModal('modal-dos-locales')">&times;</button>
        </div>
        <div class="modal-body">
            <p>El sistema aplica un <strong>modelo híbrido</strong> que te permite ver el rendimiento real de cada sede sin duplicar registros:</p>

            <h4>¿Qué va SEPARADO por sucursal?</h4>
            <ul class="step-list">
                <li><strong>Ventas e ingresos (<code>orders</code>):</strong> Cada local registra lo que vende para saber exactamente cuál genera ganancia y cuál requiere ajuste.</li>
                <li><strong>Gastos locales (<code>tipo = 'local'</code>):</strong> Arriendo, servicios, papelería y pagos de turno propios de esa sede se restan únicamente a ese local.</li>
            </ul>

            <h4>¿Qué va UNIDO (Consolidado)?</h4>
            <ul class="step-list">
                <li><strong>Compras grandes de proveedor (<code>purchases</code>):</strong> Una sola factura que luego se distribuye entre las sedes.</li>
                <li><strong>Gastos compartidos / administrativos:</strong> Al registrar un gasto dejando la sucursal en <em>"-- Oficina Central / Gasto Global --"</em>, este solo se descuenta en la vista <strong>🌎 CONSOLIDADO (Ambos Locales)</strong>.</li>
                <li><strong>Bemovil, Corresponsal y Recaudo Bancolombia:</strong> Consolidan el flujo financiero general del negocio.</li>
            </ul>

            <div class="tip-box">
                💡 En el filtro superior de <strong>Reporte Mensual Integral</strong>, el Administrador puede alternar entre <strong>CONSOLIDADO</strong> o cada local individual con un solo clic.
            </div>
        </div>
    </div>
</div>

<!-- MODAL CONTABILIDAD 3: GASTOS GLOBALES Y CORRESPONSAL -->
<div id="modal-gastos-corresponsal" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🏦 Gastos Administrativos y Cierre de Corresponsal</h3>
            <button class="modal-close" onclick="closeModal('modal-gastos-corresponsal')">&times;</button>
        </div>
        <div class="modal-body">
            <ol class="step-list">
                <li><strong>Gastos compartidos o administrativos (<code>gastos_administrativos.php</code>):</strong> Cuando pagues conceptos que benefician a ambos locales (ej. SOAT/Tecnomecánica del vehículo, Cámara de Comercio, cuotas bancarias), clasifícalos como <code>administrativo</code> y sin asignar una sola sede (<code>branch_id</code> vacío / global).</li>
                <li><strong>Recaudo Corresponsal (<code>cierre_corresponsal.php</code>):</strong> Registra el cierre diario del corresponsal; el <strong>Reporte Mensual Integral</strong> sumará automáticamente el total de la columna <code>recaudo</code> del mes seleccionado.</li>
            </ol>
        </div>
    </div>
</div>

<!-- ================= MODALES DE CONTENIDO WEB ================= -->

<!-- MODAL WEB 1: GESTIÓN DE PEDIDOS WEB -->
<div id="modal-web-orders" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🛍️ Atención y Despacho de Pedidos Web (<code>pedidos_web.php</code>)</h3>
            <button class="modal-close" onclick="closeModal('modal-web-orders')">&times;</button>
        </div>
        <div class="modal-body">
            <p>Cada vez que un cliente realiza una compra desde la tienda virtual (<code>catalogo.php</code>), la orden queda registrada en el módulo <strong>🌐 Pedidos Web</strong> asignada automáticamente a la sede correspondiente (<strong>Danubio</strong> o <strong>Veredita</strong>).</p>

            <h4>1. Estados de Pago y Descuento de Inventario</h4>
            <ul class="step-list">
                <li><strong>🟢 PAGADO (Wompi):</strong> Cuando el cliente paga en línea (Nequi, PSE, Bancolombia o Tarjeta) y Wompi aprueba la transacción, el sistema marca el pedido como <strong>Pagado</strong> y <strong>descuenta el inventario automáticamente</strong> en ese instante. Puedes alistarlo de inmediato.</li>
                <li><strong>🟡 PENDIENTE:</strong> El cliente inició el enlace de pago pero aún no lo ha completado (o pidió pagar por WhatsApp/transferencia directa). <strong>No descuenta inventario</strong> hasta que se confirme el pago.</li>
                <li><strong>🔴 RECHAZADO / ANULADO:</strong> El pago fue declinado por el banco o cancelado.</li>
            </ul>

            <h4>2. Flujo de Alistamiento y Entrega (Cumplimiento)</h4>
            <ol class="step-list">
                <li><strong>Revisa el detalle del pedido:</strong> Verifica productos, presentaciones (unidad, paquete o caja), sede asignada y dirección de entrega.</li>
                <li><strong>Alista la mercancía:</strong> Cambia el estado logístico a <em>"En preparación"</em> mientras empacas.</li>
                <li><strong>Notifica al cliente por WhatsApp:</strong> Usa el botón directo de WhatsApp en la fila del pedido para avisarle que su pedido está listo para recoger en sede o que ya salió el domiciliario.</li>
                <li><strong>Cierra la entrega:</strong> Una vez recibido por el cliente, márcalo como <strong>Entregado</strong>.</li>
            </ol>

            <div class="warn-box">
                ⚠️ <strong>Importante:</strong> Nunca despaches un pedido que figure en estado <em>Pendiente</em> sin haber verificado primero el ingreso real del dinero en la cuenta bancaria o en el panel de Wompi.
            </div>
        </div>
    </div>
</div>

<!-- MODAL WEB 2: CATÁLOGO VIRTUAL, PRECIOS X MAYOR Y BANNERS -->
<div id="modal-web-catalog" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🖼️ Catálogo Virtual, Precios x Mayor y Banners Promocionales</h3>
            <button class="modal-close" onclick="closeModal('modal-web-catalog')">&times;</button>
        </div>
        <div class="modal-body">
            <h4>1. Publicar Productos y Fotos en la Web</h4>
            <ul class="step-list">
                <li>Para que un producto aparezca en la tienda virtual debe tener activas las opciones <strong>Activo</strong> y <strong>Visible en Web</strong> (<code>visible_web = 1</code>) y tener su categoría web asignada.</li>
                <li>Sube fotos nítidas y marca una como <strong>Imagen Principal</strong> (<code>is_main = 1</code>); si subes varias fotos del mismo artículo, el cliente podrá deslizarlas directamente desde la tarjeta.</li>
                <li>Si el inventario llega a <strong>0</strong>, la página muestra automáticamente la etiqueta roja <strong>"Agotado"</strong> y bloquea el botón de compra para evitar ventas sin existencias.</li>
            </ul>

            <h4>2. Presentaciones por Unidad, Paquete y Caja (<code>product_prices</code>)</h4>
            <ul class="step-list">
                <li>El catálogo toma el precio unitario base y, si el producto tiene presentaciones mayoristas configuradas (ej. <em>Paquete x 50</em>, <em>Paca x 10</em>, <em>Caja x 1.000</em>), muestra un desplegable directamente en la tarjeta para que el cliente elija y vea el precio actualizado al instante.</li>
            </ul>

            <h4>3. Carrusel de Banners Promocionales (Navidad, Descuentos, Temporadas)</h4>
            <ol class="step-list">
                <li><strong>Medida recomendada:</strong> Diseña las imágenes en tamaño <strong>1200 x 340 píxeles</strong> (formato JPG o PNG ligero) con letras grandes y legibles desde celular.</li>
                <li><strong>Enlace directo:</strong> En el campo <code>link_url</code> puedes poner un enlace para que al tocar el banner filtre productos automáticamente (por ejemplo: <code>catalogo.php?q=navidad</code> o <code>catalogo.php?cat=3</code>).</li>
            </ol>
            <div class="tip-box">
                💡 Si desactivas todos los banners en el administrador, el catálogo mostrará automáticamente dos banners institucionales de respaldo de <strong>Fress-Bolsa</strong> para que la cabecera nunca se vea vacía.
            </div>
        </div>
    </div>
</div>

<!-- MODAL WEB 3: ENVÍOS, SEDES Y ATENCIÓN AL CLIENTE -->
<div id="modal-web-shipping" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🚚 Tarifas de Envío, Sedes y Políticas Web</h3>
            <button class="modal-close" onclick="closeModal('modal-web-shipping')">&times;</button>
        </div>
        <div class="modal-body">
            <h4>1. Modalidades de Entrega en el Carrito (<code>carrito.php</code>)</h4>
            <ul class="step-list">
                <li><strong>🏪 Recogida en Sede Danubio ($0):</strong> El cliente recoge sin costo en la sede principal Danubio.</li>
                <li><strong>🏪 Recogida en Sede Veredita ($0):</strong> El pedido se enruta automáticamente a la sucursal Veredita para que el equipo de esa sede lo aliste.</li>
                <li><strong>🛵 Domicilio en Soacha ($5.000 / GRATIS desde $80.000):</strong> Si la compra en productos suma <strong>$80.000 COP o más</strong>, el sistema descuenta el domicilio automáticamente.</li>
                <li><strong>🚚 Envío Bogotá y alrededores ($10.000):</strong> Tarifa fija base para despachos fuera de Soacha.</li>
            </ul>

            <h4>2. Opción de Pedido por WhatsApp</h4>
            <p>Si un cliente prefiere asesoría personalizada, pedidos voluminosos por pacas o coordinar un envío especial, el carrito incluye el botón <strong>"Enviar pedido por WhatsApp"</strong>, el cual arma el resumen completo con cantidades, precios y datos de entrega listo para enviar a nuestra línea <strong>+57 316 376 6890</strong>.</p>

            <h4>3. Cambios, Garantías y Protección de Datos (<code>politicas.php</code>)</h4>
            <div class="success-box">
                ✅ La tienda cuenta con página pública de políticas conforme a la legislación colombiana (Ley 1480 - Estatuto del Consumidor y Ley 1581 - Habeas Data): 48 horas para reportar defectos de fábrica y restricción sanitaria en paquetes de desechables que hayan sido abiertos.
            </div>
        </div>
    </div>
</div>

<!-- MODAL WEB 4: PASARELA WOMPI Y SEGURIDAD -->
<div id="modal-web-wompi" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>💳 Pasarela de Pagos Wompi y Descuento Automático de Stock</h3>
            <button class="modal-close" onclick="closeModal('modal-web-wompi')">&times;</button>
        </div>
        <div class="modal-body">
            <h4>1. ¿Cómo se comunica Wompi con el sistema?</h4>
            <ol class="step-list">
                <li>Al confirmar el carrito, <code>process_order.php</code> valida los precios reales directamente desde la base de datos (ignorando cualquier manipulación en el navegador), crea la orden en estado <em>pendiente</em> y genera un enlace único de pago en Wompi.</li>
                <li>Cuando el cliente termina de pagar, Wompi envía una notificación oculta (Webhook) a <code>public/wompi_webhook.php</code> firmada criptográficamente (SHA256).</li>
                <li>El sistema verifica la firma, marca la orden como <strong>pagado</strong> y descuenta las cantidades vendidas de la tabla <code>inventory</code>. Si Wompi reenvía la misma notificación dos veces, el sistema la ignora para no descontar doble.</li>
            </ol>

            <h4>2. Archivo de Configuración (<code>includes/wompi_config.php</code>)</h4>
            <ul class="step-list">
                <li><strong>Modo Pruebas (<code>'env' => 'sandbox'</code>):</strong> Usa llaves <code>prv_test_...</code> para simular pagos sin dinero real.</li>
                <li><strong>Modo Real (<code>'env' => 'production'</code>):</strong> Usa llaves <code>prv_prod_...</code> y el secreto de eventos de producción configurado en el panel de comercios de Wompi.</li>
            </ul>
        </div>
    </div>
</div>

<!-- ================= MODALES DE CONTENIDO OPERATIVO ================= -->

<!-- MODAL A: INICIO DE SESIÓN Y CONFIRMACIÓN DE SUCURSAL -->
<div id="modal-login" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🔐 Inicio de Sesión y Confirmación de Sede</h3>
            <button class="modal-close" onclick="closeModal('modal-login')">&times;</button>
        </div>
        <div class="modal-body">
            <p>Para evitar que un cajero o auxiliar entre y marque asistencia en la sucursal equivocada, el ingreso funciona en <strong>2 pasos obligatorios</strong>:</p>
            <ol class="step-list">
                <li><strong>Paso 1 — Correo y Contraseña:</strong> Escribe tus credenciales y pulsa <strong>"Entrar"</strong>. Si hoy trabajas en tu sede normal, deja el campo de sucursal en <em>"-- Mi sucursal habitual --"</em>.</li>
                <li><strong>Paso 2 — Aviso Grande de Verificación:</strong> Aparecerá una pantalla resaltando el nombre de la sede a la que vas a ingresar.</li>
                <li><strong>Confirmar o Corregir:</strong> Haz clic en <strong>"✅ Aceptar y entrar a..."</strong> si es correcta, o en <strong>"← Cambiar sucursal"</strong> si elegiste otra por error.</li>
            </ol>
            <div class="warn-box">
                ⚠️ <strong>Cierre por inactividad:</strong> Si dejas el computador sin actividad durante un tiempo prolongado, el sistema cerrará tu sesión automáticamente por seguridad.
            </div>
        </div>
    </div>
</div>

<!-- MODAL B: APOYO EN TURNO Y SUPERNUMERARIOS -->
<div id="modal-supernumerarios" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🤝 Apoyo en Turno (2 Cajeros en 1 Caja) y Supernumerarios</h3>
            <button class="modal-close" onclick="closeModal('modal-supernumerarios')">&times;</button>
        </div>
        <div class="modal-body">
            <h4>1. Cuando hay 2 cajeros en el mismo local con 1 sola caja abierta</h4>
            <p>El cajero titular mantiene su caja abierta sin interrupción, y el cajero o auxiliar de apoyo registra su jornada desde el botón morado <strong>🤝 Apoyo en Turno</strong> en la barra superior del POS:</p>
            <ol class="step-list">
                <li><strong>Al llegar a apoyar:</strong> Pulsa <strong>🤝 Apoyo en Turno</strong>, elige <em>"🟢 Marcar ENTRADA de Apoyo"</em>, selecciona tu nombre y digita tu contraseña.</li>
                <li><strong>Al terminar tu jornada:</strong> Pulsa nuevamente <strong>🤝 Apoyo en Turno</strong>, elige <em>"🔴 Marcar SALIDA de Apoyo"</em> y digita tu contraseña. El sistema calculará tus horas y acreditará automáticamente tu <strong>Medio Día</strong> o <strong>Día Completo</strong>.</li>
            </ol>

            <h4>2. Cuando cubres turno en otra sucursal (Supernumerario)</h4>
            <ol class="step-list">
                <li>En la pantalla de Login, escribe tu <strong>correo y contraseña habituales</strong> (no necesitas dos usuarios distintos).</li>
                <li>En el desplegable <strong>"Sucursal de turno"</strong>, selecciona la sede donde vas a trabajar hoy y confirma en el aviso grande.</li>
            </ol>

            <div class="success-box">
                ✅ Si cubres medio turno en una sede y medio turno en otra el mismo día, el sistema suma las horas de ambas sedes automáticamente.
            </div>
        </div>
    </div>
</div>

<!-- MODAL C: ASISTENCIA Y DÍAS LABORADOS -->
<div id="modal-dias" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>📅 Asistencia y Días Laborados</h3>
            <button class="modal-close" onclick="closeModal('modal-dias')">&times;</button>
        </div>
        <div class="modal-body">
            <p>El sistema lleva el registro automático de tu asistencia desde tu entrada hasta tu salida:</p>
            <ul class="step-list">
                <li><strong>Acreditación automática según jornada configurada:</strong> Según el horario activo del día (jornada continua de 4h/7h o jornada con 2 horas de almuerzo de 6h/9h), el sistema acredita <strong>Medio Día (0.5)</strong> o <strong>Día Completo (1.0)</strong>.</li>
                <li><strong>Consulta de tus días:</strong> Entra a <strong>📅 Días Laborados</strong> para revisar tus fechas trabajadas, horas acumuladas, apoyos en turno y días ya marcados como <strong>Pagados</strong> o <strong>Pendientes</strong>.</li>
            </ul>
            <div class="tip-box">
                💡 <strong>Importante:</strong> Recuerda siempre cerrar tu sesión (o marcar tu salida en <em>Apoyo en Turno</em>) al terminar para registrar la hora exacta de salida.
            </div>
        </div>
    </div>
</div>

<!-- MODAL D: GESTIÓN DE USUARIOS, PERMISOS Y TURNOS (ADMIN) -->
<div id="modal-admin-panel" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🧭 Control de Usuarios, Permisos y Turnos (Admin)</h3>
            <button class="modal-close" onclick="closeModal('modal-admin-panel')">&times;</button>
        </div>
        <div class="modal-body">
            <h4>1. Regla de Perfil Único por Empleado (<code>usuarios.php</code>)</h4>
            <ul class="step-list">
                <li><strong>Un empleado = Un solo usuario:</strong> No crees cuentas repetidas por sucursal. Asígnale su sede habitual; si apoya en otra sede, lo hace desde Login o el botón <em>Apoyo en Turno</em>.</li>
                <li><strong>Usa "Desactivar" en lugar de "Eliminar":</strong> Así conservas intacto su historial de facturas, cierres y días laborados.</li>
            </ul>

            <h4>2. Control Individual de Permisos (<code>permisos.php</code>)</h4>
            <ul class="step-list">
                <li>Exclusivo del Administrador Principal: permite encender o apagar módulos específicos por usuario (ideal para administradores en capacitación, encargados de tienda web o roles híbridos).</li>
            </ul>

            <h4>3. Configuración de Horas de Turno (<code>configuracion_turnos.php</code>)</h4>
            <ul class="step-list">
                <li>Permite cambiar con un clic entre <strong>jornada de corrido (4h / 7h)</strong> y <strong>jornada con 2 horas de almuerzo (6h / 9h)</strong>, ya sea de forma permanente o como excepción solo para el día de hoy.</li>
            </ul>
        </div>
    </div>
</div>

<!-- MODAL 1: CÓMO REALIZAR UNA VENTA -->
<div id="modal-pos" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🛒 Cómo Realizar una Venta</h3>
            <button class="modal-close" onclick="closeModal('modal-pos')">&times;</button>
        </div>
        <div class="modal-body">
            <ol class="step-list">
                <li><strong>Verifica la apertura:</strong> Antes de atender al primer cliente, asegúrate de haber abierto tu turno en caja.</li>
                <li><strong>Busca los productos:</strong> Escribe el nombre o código en la barra de búsqueda, o pasa el producto por el lector de código de barras.</li>
                <li><strong>Revisa cantidades y presentación:</strong> Confirma si el cliente lleva unidades sueltas, paquetes o cajas completas.</li>
                <li><strong>Asigna el cliente:</strong> Si el cliente no pide factura a su nombre, déjalo como <strong>Consumidor Final</strong>. Si pide sus datos, búscalo o créalo en <strong>"+ Nuevo"</strong>.</li>
                <li><strong>Elige cómo paga el cliente:</strong> Ingresa el efectivo recibido o espera la detección automática de la transferencia virtual.</li>
                <li><strong>Finaliza la venta:</strong> Presiona <strong>"Confirmar Venta"</strong> para guardar el pedido, descontar la mercancía del inventario e imprimir el recibo.</li>
            </ol>
        </div>
    </div>
</div>

<!-- MODAL 2: PAGOS CON TRANSFERENCIA MÚLTIPLES Y EXCEDENTES -->
<div id="modal-transferencias" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>📲 Transferencias Múltiples, Tardías y Vueltos</h3>
            <button class="modal-close" onclick="closeModal('modal-transferencias')">&times;</button>
        </div>
        <div class="modal-body">
            <h4>1. Detección automática y selección manual tras 180 segundos</h4>
            <ul class="step-list">
                <li>Al abrir el panel de cobro, el sistema escucha automáticamente las transferencias entrantes. Si el cliente paga con varias transferencias, se irán sumando una tras otra.</li>
                <li>Si una transferencia ya había llegado antes de abrir el panel de cobro, espera a que el cronómetro de <strong>180 segundos (3 minutos)</strong> llegue a cero para habilitar el botón <strong>📋 Seleccionar transferencia manual</strong> (vigente hasta 1 hora).</li>
            </ul>
            <h4>2. Excedentes ("Picos") en transferencias</h4>
            <p>Si el cliente transfiere un valor mayor al de la cuenta, el sistema calcula automáticamente cuánto debes <strong>devolver en efectivo de la gaveta</strong> y lo descuenta en tu cierre de caja.</p>
        </div>
    </div>
</div>

<!-- MODAL 3: APERTURA Y CIERRE DE CAJA -->
<div id="modal-caja" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>💵 Apertura y Cierre de Caja</h3>
            <button class="modal-close" onclick="closeModal('modal-caja')">&times;</button>
        </div>
        <div class="modal-body">
            <ol class="step-list">
                <li><strong>Al iniciar tu turno:</strong> Entra a <strong>Caja</strong>, cuenta el dinero base del cajón, digita el valor exacto y presiona <strong>"Abrir Caja"</strong>.</li>
                <li><strong>Al terminar tu turno:</strong> Cuenta todos los billetes y monedas físicos, anota cada denominación y presiona <strong>"Cerrar Caja"</strong>.</li>
            </ol>
            <div class="tip-box">
                💡 El reporte de cierre descuenta automáticamente los vueltos entregados en efectivo por excedentes de transferencias y los gastos/compras registrados en caja.
            </div>
        </div>
    </div>
</div>

<!-- MODAL 4: HISTORIAL, ANULACIONES Y AUDITORÍA -->
<div id="modal-anulaciones" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>📋 Listado de Facturas, Anulaciones y Reporte Bancario</h3>
            <button class="modal-close" onclick="closeModal('modal-anulaciones')">&times;</button>
        </div>
        <div class="modal-body">
            <ul class="step-list">
                <li>En <strong>Facturas</strong> puedes filtrar por número, cliente, fechas o método de pago y reimprimir tirillas.</li>
                <li>Al anular una factura (con permiso autorizado), el inventario regresa automáticamente y cualquier transferencia vinculada vuelve a quedar <strong>Disponible</strong>.</li>
                <li>En <strong>Reporte Bancario</strong> se audita cada ingreso SMS y se pueden vincular transferencias tardías (&lt; 1 hora).</li>
            </ul>
        </div>
    </div>
</div>

<!-- MODAL 5: REGISTRAR DATOS DE CLIENTES -->
<div id="modal-clientes" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>👤 Registrar Datos de Clientes</h3>
            <button class="modal-close" onclick="closeModal('modal-clientes')">&times;</button>
        </div>
        <div class="modal-body">
            <ol class="step-list">
                <li>Haz clic en <strong>🔍 Buscar</strong> en el carrito para localizar un cliente por nombre, cédula o teléfono.</li>
                <li>Si es nuevo, pulsa <strong>+ Nuevo</strong>, llena sus datos básicos y guarda para asignarlo a la factura actual.</li>
            </ol>
        </div>
    </div>
</div>

<!-- MODAL 6: BÚSQUEDA Y PRESENTACIONES -->
<div id="modal-productos" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🏷️ Búsqueda y Presentaciones de Productos</h3>
            <button class="modal-close" onclick="closeModal('modal-productos')">&times;</button>
        </div>
        <div class="modal-body">
            <ul class="step-list">
                <li>Verifica siempre si la tarjeta del producto corresponde a <strong>unidad</strong>, <strong>paquete</strong> o <strong>embalaje/caja</strong> antes de agregarlo al carrito.</li>
                <li>Mantén presionado un producto medio segundo (o haz clic prolongado) para abrir el selector rápido de cantidad exacta.</li>
            </ul>
        </div>
    </div>
</div>

<!-- MODAL 7: INGRESO DE COMPRAS -->
<div id="modal-compras" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>📦 Ingreso de Compras a Proveedores</h3>
            <button class="modal-close" onclick="closeModal('modal-compras')">&times;</button>
        </div>
        <div class="modal-body">
            <ol class="step-list">
                <li>Registra el proveedor, número de factura y fecha.</li>
                <li>Agrega cada presentación recibida, su costo unitario y marca si corresponde a un obsequio del proveedor.</li>
                <li>Al guardar, el inventario de la sucursal se actualiza de inmediato.</li>
            </ol>
        </div>
    </div>
</div>

<!-- MODAL 8: IMPRESIÓN Y REIMPRESIONES -->
<div id="modal-impresion" class="modal-overlay">
    <div class="modal-content">
        <div class="modal-header">
            <h3>🖨️ Impresión y Reimpresiones</h3>
            <button class="modal-close" onclick="closeModal('modal-impresion')">&times;</button>
        </div>
        <div class="modal-body">
            <ul class="step-list">
                <li>La tirilla de venta detalla productos, cliente, transferencias aplicadas con remitente y vuelto entregado en efectivo.</li>
                <li>Las facturas anuladas se reimprimen con la marca visible <strong>*** FACTURA ANULADA ***</strong>.</li>
            </ul>
        </div>
    </div>
</div>

<script>
function openModal(modalId) {
    const modal = document.getElementById(modalId);
    if (modal) modal.style.display = 'flex';
}

function closeModal(modalId) {
    const modal = document.getElementById(modalId);
    if (modal) modal.style.display = 'none';
}

function playYoutubeVideo(youtubeId, title, desc) {
    const modal = document.getElementById('modal-video-player');
    const iframe = document.getElementById('youtube-iframe');
    const titleEl = document.getElementById('player-video-title');
    const descEl = document.getElementById('player-video-desc');

    if (!modal || !iframe) return;

    titleEl.textContent = '🎥 ' + (title || 'Video de Capacitación');
    descEl.textContent = desc || '';
    iframe.src = 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent(youtubeId) + '?autoplay=1&rel=0';
    modal.style.display = 'flex';
}

function closeVideoPlayer() {
    const modal = document.getElementById('modal-video-player');
    const iframe = document.getElementById('youtube-iframe');
    if (iframe) iframe.src = '';
    if (modal) modal.style.display = 'none';
}

document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') {
        closeVideoPlayer();
        document.querySelectorAll('.modal-overlay').forEach(modal => {
            if (modal.id !== 'modal-video-player') {
                modal.style.display = 'none';
            }
        });
    }
});

window.onclick = function(event) {
    const videoModal = document.getElementById('modal-video-player');
    if (event.target === videoModal) {
        closeVideoPlayer();
        return;
    }
    document.querySelectorAll('.modal-overlay').forEach(modal => {
        if (event.target === modal) {
            modal.style.display = 'none';
        }
    });
};

function filterModules() {
    const input = document.getElementById('manualSearch').value.toLowerCase().trim();
    const items = document.querySelectorAll('.searchable-item');
    const noResults = document.getElementById('noResultsBox');
    let visibleCount = 0;

    items.forEach(item => {
        const keywords = (item.getAttribute('data-keywords') || '').toLowerCase();
        const text = item.textContent.toLowerCase();

        if (keywords.includes(input) || text.includes(input)) {
            item.style.display = 'flex';
            visibleCount++;
        } else {
            item.style.display = 'none';
        }
    });

    if (noResults) {
        noResults.style.display = visibleCount === 0 ? 'block' : 'none';
    }
}
</script>

</body>
</html>