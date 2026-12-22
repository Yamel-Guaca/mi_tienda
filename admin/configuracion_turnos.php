<?php
// admin/configuracion_turnos.php
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

require_role([1]);

$currentUserId = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);
if ($currentUserId !== 1) {
    http_response_code(403);
    die("Acceso restringido: únicamente el Administrador Principal (ID 1) puede configurar las horas de turno.");
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$pdo = DB::getConnection();
date_default_timezone_set('America/Bogota');
$today = date('Y-m-d');

$successMsg = '';
$errorMsg   = '';

// Procesar guardado
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        $errorMsg = 'Token de seguridad inválido. Recarga la página.';
    } else {
        $actionType = $_POST['action_type'] ?? 'save_general';

        try {
            if ($actionType === 'save_general') {
                $halfHours = max(0.5, min(12.0, (float)($_POST['half_day_hours'] ?? 4.0)));
                $fullHours = max($halfHours + 0.5, min(24.0, (float)($_POST['full_day_hours'] ?? 7.0)));

                $stmt = $pdo->prepare("
                    UPDATE attendance_settings
                    SET half_day_hours = ?, full_day_hours = ?, updated_by = ?
                    WHERE id = 1
                ");
                $stmt->execute([$halfHours, $fullHours, $currentUserId]);
                $successMsg = "✅ Configuración general actualizada: Medio día = {$halfHours}h · Día completo = {$fullHours}h.";
            } elseif ($actionType === 'save_today_override') {
                $ovHalf   = max(0.5, min(12.0, (float)($_POST['override_half_hours'] ?? 6.0)));
                $ovFull   = max($ovHalf + 0.5, min(24.0, (float)($_POST['override_full_hours'] ?? 9.0)));
                $ovReason = mb_substr(trim((string)($_POST['override_reason'] ?? 'Jornada especial con almuerzo')), 0, 150, 'UTF-8');

                $stmt = $pdo->prepare("
                    UPDATE attendance_settings
                    SET override_date = ?, override_half_hours = ?, override_full_hours = ?, override_reason = ?, updated_by = ?
                    WHERE id = 1
                ");
                $stmt->execute([$today, $ovHalf, $ovFull, $ovReason, $currentUserId]);
                $successMsg = "📅 Excepción aplicada solo para HOY ({$today}): Medio día = {$ovHalf}h · Día completo = {$ovFull}h.";
            } elseif ($actionType === 'clear_override') {
                $pdo->prepare("
                    UPDATE attendance_settings
                    SET override_date = NULL, override_half_hours = NULL, override_full_hours = NULL, override_reason = NULL, updated_by = ?
                    WHERE id = 1
                ")->execute([$currentUserId]);
                $successMsg = "🔄 Excepción del día eliminada. Vuelve a aplicar la regla general.";
            }
        } catch (Throwable $e) {
            $errorMsg = 'Error guardando configuración: ' . $e->getMessage();
        }
    }
}

// Leer configuración actual
$settings = $pdo->query("SELECT * FROM attendance_settings WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
if (!$settings) {
    $settings = ['half_day_hours' => 4.00, 'full_day_hours' => 7.00, 'override_date' => null];
}

$hasActiveOverrideToday = (!empty($settings['override_date']) && $settings['override_date'] === $today);
$effectiveHalf = $hasActiveOverrideToday ? (float)$settings['override_half_hours'] : (float)$settings['half_day_hours'];
$effectiveFull = $hasActiveOverrideToday ? (float)$settings['override_full_hours'] : (float)$settings['full_day_hours'];
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Configuración de Horas y Turnos - Mi Tienda</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; margin: 0; background: #f1f5f9; color: #1e293b; }
        header { background: #0f172a; color: #fff; padding: 14px 24px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
        header h2 { margin: 0; font-size: 19px; }
        .btn-back { background: #2563eb; color: #fff; text-decoration: none; padding: 8px 14px; border-radius: 6px; font-weight: 600; font-size: 13px; }
        .container { max-width: 960px; margin: 24px auto; padding: 0 18px 40px 18px; }
        .status-banner { background: #eff6ff; border: 2px solid #93c5fd; border-radius: 10px; padding: 16px 20px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; }
        .status-banner.override { background: #fef3c7; border-color: #fcd34d; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; }
        @media (max-width: 760px) { .grid { grid-template-columns: 1fr; } }
        .card { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 22px; box-shadow: 0 2px 6px rgba(0,0,0,0.04); }
        .card h3 { margin-top: 0; font-size: 17px; color: #0f172a; border-bottom: 1px solid #e2e8f0; padding-bottom: 10px; }
        .form-group { margin-bottom: 14px; }
        .form-group label { display: block; font-size: 13px; font-weight: 700; margin-bottom: 5px; color: #334155; }
        .form-group input { width: 100%; padding: 10px; box-sizing: border-box; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 15px; font-weight: bold; }
        .presets { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 14px; }
        .btn-preset { background: #f1f5f9; border: 1px solid #cbd5e1; color: #1e293b; padding: 7px 11px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; }
        .btn-preset:hover { background: #e2e8f0; }
        .btn-save { background: #16a34a; color: #fff; border: none; padding: 11px 16px; border-radius: 6px; font-size: 14px; font-weight: 700; cursor: pointer; width: 100%; }
        .btn-save:hover { background: #15803d; }
        .btn-amber { background: #d97706; }
        .btn-amber:hover { background: #b45309; }
        .btn-danger { background: #dc2626; color: #fff; border: none; padding: 8px 12px; border-radius: 6px; font-size: 12px; font-weight: 700; cursor: pointer; }
        .alert-ok { background: #dcfce7; border: 1px solid #86efac; color: #166534; padding: 12px 16px; border-radius: 8px; font-weight: 700; margin-bottom: 16px; }
        .alert-err { background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b; padding: 12px 16px; border-radius: 8px; font-weight: 700; margin-bottom: 16px; }
    </style>
</head>
<body>

<header>
    <h2>⏱️ Configuración de Tiempos para Acreditación de Turnos</h2>
    <a href="/mi_tienda/admin/dashboard.php" class="btn-back">← Volver al Dashboard</a>
</header>

<div class="container">
    <?php if ($successMsg): ?>
        <div class="alert-ok"><?= htmlspecialchars($successMsg, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($errorMsg): ?>
        <div class="alert-err"><?= htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <!-- RESUMEN DE REGLA ACTIVA EN ESTE MOMENTO -->
    <div class="status-banner <?= $hasActiveOverrideToday ? 'override' : '' ?>">
        <div>
            <div style="font-size:12px;font-weight:800;text-transform:uppercase;color:#475569;">
                <?= $hasActiveOverrideToday ? '⚠️ REGLA ESPECIAL ACTIVA SOLO PARA HOY (' . $today . ')' : '✅ REGLA GENERAL ACTIVA EN ESTE MOMENTO' ?>
            </div>
            <div style="font-size:18px;font-weight:800;margin-top:4px;">
                Medio Día (0.5): <span style="color:#2563eb;"><?= number_format($effectiveHalf, 1) ?> horas</span> &nbsp;|&nbsp;
                Día Completo (1.0): <span style="color:#16a34a;"><?= number_format($effectiveFull, 1) ?> horas</span>
            </div>
            <?php if ($hasActiveOverrideToday && !empty($settings['override_reason'])): ?>
                <small style="color:#92400e;">Motivo: <?= htmlspecialchars($settings['override_reason'], ENT_QUOTES, 'UTF-8') ?></small>
            <?php endif; ?>
        </div>

        <?php if ($hasActiveOverrideToday): ?>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action_type" value="clear_override">
                <button type="submit" class="btn-danger">✕ Quitar excepción de hoy</button>
            </form>
        <?php endif; ?>
    </div>

    <div class="grid">
        <!-- TARJETA 1: REGLA GENERAL PERMANENTE -->
        <div class="card">
            <h3>1. Regla General Permanente</h3>
            <p style="font-size:13px;color:#64748b;margin-top:0;">
                Aplica todos los días mientras no exista una excepción activa para la fecha actual.
            </p>

            <div class="presets">
                <button type="button" class="btn-preset" onclick="setGeneral(4, 7)">⚡ De corrido (4h / 7h)</button>
                <button type="button" class="btn-preset" onclick="setGeneral(5, 8)">🍽️ Con 1h almuerzo (5h / 8h)</button>
                <button type="button" class="btn-preset" onclick="setGeneral(6, 9)">🍽️ Con 2h almuerzo (6h / 9h)</button>
            </div>

            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action_type" value="save_general">

                <div class="form-group">
                    <label for="gen-half">Horas mínimas para MEDIO DÍA (0.5):</label>
                    <input type="number" step="0.5" min="0.5" max="12" id="gen-half" name="half_day_hours"
                           value="<?= htmlspecialchars((string)(float)$settings['half_day_hours'], ENT_QUOTES, 'UTF-8') ?>" required>
                </div>

                <div class="form-group">
                    <label for="gen-full">Horas mínimas para DÍA COMPLETO (1.0):</label>
                    <input type="number" step="0.5" min="1" max="24" id="gen-full" name="full_day_hours"
                           value="<?= htmlspecialchars((string)(float)$settings['full_day_hours'], ENT_QUOTES, 'UTF-8') ?>" required>
                </div>

                <button type="submit" class="btn-save">💾 Guardar Regla General</button>
            </form>
        </div>

        <!-- TARJETA 2: EXCEPCIÓN RÁPIDA SOLO PARA HOY -->
        <div class="card">
            <h3>2. Excepción Solo Para Hoy (<?= $today ?>)</h3>
            <p style="font-size:13px;color:#64748b;margin-top:0;">
                Úsalo cuando hoy se otorguen <strong>2 horas de almuerzo</strong> (o jornada continua) sin alterar los demás días. Mañana vuelve automáticamente a la regla general.
            </p>

            <div class="presets">
                <button type="button" class="btn-preset" onclick="setOverride(6, 9, 'Hoy con 2 horas de almuerzo')">🍽️ Hoy 2h almuerzo (6h / 9h)</button>
                <button type="button" class="btn-preset" onclick="setOverride(4, 7, 'Hoy turno de corrido')">⚡ Hoy de corrido (4h / 7h)</button>
            </div>

            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action_type" value="save_today_override">

                <div class="form-group">
                    <label for="ov-half">Horas Medio Día HOY:</label>
                    <input type="number" step="0.5" min="0.5" max="12" id="ov-half" name="override_half_hours"
                           value="<?= $hasActiveOverrideToday ? (float)$settings['override_half_hours'] : 6 ?>" required>
                </div>

                <div class="form-group">
                    <label for="ov-full">Horas Día Completo HOY:</label>
                    <input type="number" step="0.5" min="1" max="24" id="ov-full" name="override_full_hours"
                           value="<?= $hasActiveOverrideToday ? (float)$settings['override_full_hours'] : 9 ?>" required>
                </div>

                <div class="form-group">
                    <label for="ov-reason">Nota / Motivo (aparece en el historial):</label>
                    <input type="text" id="ov-reason" name="override_reason" style="font-weight:normal;"
                           value="<?= htmlspecialchars($hasActiveOverrideToday ? ($settings['override_reason'] ?? '') : 'Jornada con 2h de almuerzo', ENT_QUOTES, 'UTF-8') ?>">
                </div>

                <button type="submit" class="btn-save btn-amber">📅 Aplicar Solo Para Hoy</button>
            </form>
        </div>
    </div>
</div>

<script>
function setGeneral(half, full) {
    document.getElementById('gen-half').value = half;
    document.getElementById('gen-full').value = full;
}
function setOverride(half, full, reason) {
    document.getElementById('ov-half').value = half;
    document.getElementById('ov-full').value = full;
    document.getElementById('ov-reason').value = reason;
}
</script>

</body>
</html>