<?php
/**
 * Módulo de Control de Días Laborados y Pagos
 * - Roles 1 (Administrador) y 2 (Supervisor): registran días laborados y marcan días como pagados.
 * - Roles 3, 4, 5, 6 (Cajero, Auxiliar, Repartidor, Contador): visualizan sus días pendientes y su historial de pagados.
 */

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

date_default_timezone_set('America/Bogota');

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

// Permitir acceso a roles internos (1 al 6), excluir clientes (7)
// Además actualiza automáticamente la asistencia del usuario actual si cumple 4h
require_role([1, 2, 3, 4, 5, 6]);

// Cabeceras de seguridad
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function verifyWorkDaysCsrf(?string $token): bool {
    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

$pdo = DB::getConnection();

// Datos del usuario autenticado
$currentUserId     = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);
$currentUserName   = (string)($_SESSION['user']['name'] ?? $_SESSION['name'] ?? 'Usuario');
$currentRoleId     = (int)($_SESSION['user']['role_id'] ?? $_SESSION['role_id'] ?? 0);
$currentBranchId   = (int)($_SESSION['branch_id'] ?? $_SESSION['user']['branch_id'] ?? 1);
$currentBranchName = (string)($_SESSION['branch_name'] ?? 'Principal');

if ($currentUserId <= 0) {
    die('Sesión de usuario inválida. Vuelva a iniciar sesión.');
}

// Roles con permiso de gestión (1 = Administrador, 2 = Supervisor)
$canManage = in_array($currentRoleId, [1, 2], true);

// Ruta de retorno según el rol (Admin -> Dashboard, demás roles -> POS)
$backUrl   = ($currentRoleId === 1) ? '/mi_tienda/admin/dashboard.php' : '/mi_tienda/admin/pos.php?mode=tactil';
$backLabel = ($currentRoleId === 1) ? '← Volver al Dashboard' : '← Volver al POS';

$msg = '';
$msgType = 'success';

// ==========================================
// 1. PROCESAR ACCIONES (POST + CSRF)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManage) {
    if (!verifyWorkDaysCsrf($_POST['csrf_token'] ?? '')) {
        $msg = 'Token de seguridad inválido (CSRF). Recargue la página e intente nuevamente.';
        $msgType = 'error';
    } else {
        $postAction = $_POST['form_action'] ?? '';

        // A) Registrar nuevo día laborado manualmente
        if ($postAction === 'add_day') {
            $targetUserId = (int)($_POST['user_id'] ?? 0);
            $workDate     = trim((string)($_POST['work_date'] ?? ''));
            $dayType      = ($_POST['day_type'] ?? 'completo') === 'medio' ? 'medio' : 'completo';
            $notes        = mb_substr(trim((string)($_POST['notes'] ?? '')), 0, 180, 'UTF-8');

            if ($targetUserId > 0 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $workDate)) {
                try {
                    $stmtU = $pdo->prepare("SELECT branch_id FROM users WHERE id = ? AND active = 1");
                    $stmtU->execute([$targetUserId]);
                    $empBranch = $stmtU->fetchColumn();

                    if ($empBranch === false) {
                        $msg = 'El empleado seleccionado no existe o está inactivo.';
                        $msgType = 'error';
                    } elseif ($currentRoleId === 2 && (int)$empBranch !== $currentBranchId) {
                        $msg = 'No tienes permiso para registrar días a empleados de otra sucursal.';
                        $msgType = 'error';
                    } else {
                        $stmtIns = $pdo->prepare("
                            INSERT INTO work_days (user_id, branch_id, work_date, day_type, notes, is_paid, created_by)
                            VALUES (?, ?, ?, ?, ?, 0, ?)
                        ");
                        $stmtIns->execute([
                            $targetUserId,
                            (int)$empBranch,
                            $workDate,
                            $dayType,
                            $notes !== '' ? $notes : null,
                            $currentUserId
                        ]);
                        $msg = 'Día laborado registrado correctamente.';
                    }
                } catch (PDOException $e) {
                    if ($e->getCode() === '23000') {
                        $msg = 'Ese empleado ya tiene registrado ese día laborado.';
                    } else {
                        error_log('Error registrando día laborado: ' . $e->getMessage());
                        $msg = 'Ocurrió un error al registrar el día laborado.';
                    }
                    $msgType = 'error';
                }
            } else {
                $msg = 'Seleccione un empleado y una fecha válida.';
                $msgType = 'error';
            }
        }

        // B) Marcar uno o varios días como PAGADOS (Liquidar)
        if ($postAction === 'mark_paid') {
            $dayIds = $_POST['day_ids'] ?? [];
            if (!is_array($dayIds)) {
                $dayIds = [$dayIds];
            }
            $cleanIds = array_values(array_filter(array_map('intval', $dayIds), fn($v) => $v > 0));

            if (!empty($cleanIds)) {
                try {
                    $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
                    $branchFilterSql = ($currentRoleId === 2) ? " AND branch_id = ?" : "";
                    $sql = "UPDATE work_days 
                            SET is_paid = 1, paid_at = NOW(), paid_by = ? 
                            WHERE is_paid = 0 AND id IN ($placeholders){$branchFilterSql}";

                    $params = array_merge([$currentUserId], $cleanIds);
                    if ($currentRoleId === 2) {
                        $params[] = $currentBranchId;
                    }

                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $affected = $stmt->rowCount();
                    $msg = "Se marcaron {$affected} día(s) como pagados.";
                } catch (Throwable $e) {
                    error_log('Error marcando días como pagados: ' . $e->getMessage());
                    $msg = 'No se pudieron actualizar los días seleccionados.';
                    $msgType = 'error';
                }
            } else {
                $msg = 'No seleccionaste ningún día pendiente para marcar como pagado.';
                $msgType = 'error';
            }
        }

        // C) Revertir pago (por si el supervisor hizo clic por error)
        if ($postAction === 'unmark_paid') {
            $dayId = (int)($_POST['day_id'] ?? 0);
            if ($dayId > 0) {
                try {
                    $branchFilterSql = ($currentRoleId === 2) ? " AND branch_id = ?" : "";
                    $sql = "UPDATE work_days SET is_paid = 0, paid_at = NULL, paid_by = NULL WHERE id = ?{$branchFilterSql}";
                    $params = ($currentRoleId === 2) ? [$dayId, $currentBranchId] : [$dayId];

                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $msg = 'El día volvió al estado Pendiente de Pago.';
                } catch (Throwable $e) {
                    error_log('Error revirtiendo pago: ' . $e->getMessage());
                    $msg = 'Error al revertir el estado del día.';
                    $msgType = 'error';
                }
            }
        }

        // D) Eliminar registro erróneo (solo si aún no está pagado)
        if ($postAction === 'delete_day') {
            $dayId = (int)($_POST['day_id'] ?? 0);
            if ($dayId > 0) {
                try {
                    $branchFilterSql = ($currentRoleId === 2) ? " AND branch_id = ?" : "";
                    $sql = "DELETE FROM work_days WHERE id = ? AND is_paid = 0{$branchFilterSql}";
                    $params = ($currentRoleId === 2) ? [$dayId, $currentBranchId] : [$dayId];

                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $msg = 'Registro de día eliminado.';
                } catch (Throwable $e) {
                    error_log('Error eliminando día: ' . $e->getMessage());
                    $msg = 'No se pudo eliminar el registro.';
                    $msgType = 'error';
                }
            }
        }
    }
}

// ==========================================
// 2. CARGAR EMPLEADOS Y DÍAS LABORADOS
// ==========================================
$employees = [];

if ($canManage) {
    if ($currentRoleId === 1) {
        $stmtEmp = $pdo->query("
            SELECT u.id, u.name, r.name AS role_name, b.name AS branch_name
            FROM users u
            INNER JOIN roles r ON u.role_id = r.id
            LEFT JOIN branches b ON u.branch_id = b.id
            WHERE u.active = 1 AND u.role_id BETWEEN 2 AND 6
            ORDER BY u.name ASC
        ");
        $employees = $stmtEmp->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmtEmp = $pdo->prepare("
            SELECT u.id, u.name, r.name AS role_name, b.name AS branch_name
            FROM users u
            INNER JOIN roles r ON u.role_id = r.id
            LEFT JOIN branches b ON u.branch_id = b.id
            WHERE u.active = 1 AND u.role_id BETWEEN 2 AND 6 AND u.branch_id = ?
            ORDER BY u.name ASC
        ");
        $stmtEmp->execute([$currentBranchId]);
        $employees = $stmtEmp->fetchAll(PDO::FETCH_ASSOC);
    }

    $filterUserId = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
} else {
    $filterUserId = $currentUserId;
}

// Consulta de días PENDIENTES (is_paid = 0) + hora de ingreso / última actividad
$wherePending = ["w.is_paid = 0"];
$paramsPending = [];

if (!$canManage) {
    $wherePending[] = "w.user_id = ?";
    $paramsPending[] = $currentUserId;
} elseif ($filterUserId > 0) {
    $wherePending[] = "w.user_id = ?";
    $paramsPending[] = $filterUserId;
    if ($currentRoleId === 2) {
        $wherePending[] = "w.branch_id = ?";
        $paramsPending[] = $currentBranchId;
    }
} elseif ($currentRoleId === 2) {
    $wherePending[] = "w.branch_id = ?";
    $paramsPending[] = $currentBranchId;
}

$sqlPending = "
    SELECT w.*, u.name AS user_name, r.name AS role_name,
           a.first_login_at, a.last_seen_at
    FROM work_days w
    INNER JOIN users u ON w.user_id = u.id
    INNER JOIN roles r ON u.role_id = r.id
    LEFT JOIN user_attendance_logs a
           ON a.user_id = w.user_id AND a.work_date = w.work_date
    WHERE " . implode(' AND ', $wherePending) . "
    ORDER BY w.work_date ASC, u.name ASC
";
$stmtP = $pdo->prepare($sqlPending);
$stmtP->execute($paramsPending);
$pendingDays = $stmtP->fetchAll(PDO::FETCH_ASSOC);

$totalPendingUnits = 0.0;
foreach ($pendingDays as $pd) {
    $totalPendingUnits += ($pd['day_type'] === 'medio') ? 0.5 : 1.0;
}

// Consulta de historial de días YA PAGADOS (is_paid = 1, últimos 60 registros) + hora de ingreso / última actividad
$wherePaid = ["w.is_paid = 1"];
$paramsPaid = [];

if (!$canManage) {
    $wherePaid[] = "w.user_id = ?";
    $paramsPaid[] = $currentUserId;
} elseif ($filterUserId > 0) {
    $wherePaid[] = "w.user_id = ?";
    $paramsPaid[] = $filterUserId;
    if ($currentRoleId === 2) {
        $wherePaid[] = "w.branch_id = ?";
        $paramsPaid[] = $currentBranchId;
    }
} elseif ($currentRoleId === 2) {
    $wherePaid[] = "w.branch_id = ?";
    $paramsPaid[] = $currentBranchId;
}

$sqlPaid = "
    SELECT w.*, u.name AS user_name, r.name AS role_name, payer.name AS paid_by_name,
           a.first_login_at, a.last_seen_at
    FROM work_days w
    INNER JOIN users u ON w.user_id = u.id
    INNER JOIN roles r ON u.role_id = r.id
    LEFT JOIN users payer ON w.paid_by = payer.id
    LEFT JOIN user_attendance_logs a
           ON a.user_id = w.user_id AND a.work_date = w.work_date
    WHERE " . implode(' AND ', $wherePaid) . "
    ORDER BY w.paid_at DESC, w.work_date DESC
    LIMIT 60
";
$stmtPaid = $pdo->prepare($sqlPaid);
$stmtPaid->execute($paramsPaid);
$paidDays = $stmtPaid->fetchAll(PDO::FETCH_ASSOC);

$diasSemana = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'];

// Consulta de asistencia en tiempo real de HOY (desde user_attendance_logs)
$todayDate = date('Y-m-d');
$whereToday = ["a.work_date = ?"];
$paramsToday = [$todayDate];

if (!$canManage) {
    $whereToday[] = "a.user_id = ?";
    $paramsToday[] = $currentUserId;
} elseif ($filterUserId > 0) {
    $whereToday[] = "a.user_id = ?";
    $paramsToday[] = $filterUserId;
    if ($currentRoleId === 2) {
        $whereToday[] = "a.branch_id = ?";
        $paramsToday[] = $currentBranchId;
    }
} elseif ($currentRoleId === 2) {
    $whereToday[] = "a.branch_id = ?";
    $paramsToday[] = $currentBranchId;
}

$sqlTodayLogs = "
    SELECT a.work_date, a.first_login_at, a.last_seen_at, a.credited,
           TIMESTAMPDIFF(MINUTE, a.first_login_at, a.last_seen_at) AS minutes_elapsed,
           u.name AS user_name, r.name AS role_name, b.name AS branch_name
    FROM user_attendance_logs a
    INNER JOIN users u ON a.user_id = u.id
    INNER JOIN roles r ON u.role_id = r.id
    LEFT JOIN branches b ON a.branch_id = b.id
    WHERE " . implode(' AND ', $whereToday) . "
    ORDER BY a.first_login_at ASC
";
$stmtToday = $pdo->prepare($sqlTodayLogs);
$stmtToday->execute($paramsToday);
$todayLogs = $stmtToday->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Control de Días Laborados</title>
<meta name="viewport" content="width=device-width,initial-scale=1">
<style>
body{font-family:Arial,Helvetica,sans-serif;background:#f7f7f7;color:#222;margin:0;padding:0}
header{background:#0b5;padding:18px 24px;color:#fff;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px}
header h2{margin:0;font-size:20px}
header a{color:#fff;font-weight:bold;text-decoration:none}
header a:hover{text-decoration:underline}
.branch{margin-top:4px;font-size:13px;opacity:.95}
.container{max-width:1100px;margin:18px auto;background:#fff;padding:20px;border-radius:8px;box-shadow:0 6px 18px rgba(0,0,0,.06)}
.msg{background:#e6ffed;border:1px solid #b7f0c6;padding:10px 14px;margin-bottom:14px;border-radius:6px;color:#0a6;font-weight:600}
.msg.error{background:#ffe6e6;border-color:#f5b7b7;color:#a00}
.summary-cards{display:flex;gap:14px;flex-wrap:wrap;margin-bottom:18px}
.card{flex:1;min-width:200px;padding:14px 16px;border-radius:8px;border:1px solid #e5e7eb;background:#fafafa}
.card.pending{background:#fffbeb;border-color:#fde68a}
.card.paid{background:#ecfdf5;border-color:#a7f3d0}
.card .num{font-size:26px;font-weight:700;margin-top:4px}
.card.pending .num{color:#b45309}
.card.paid .num{color:#047857}
.panel-box{background:#f8fafc;border:1px solid #e2e8f0;padding:14px;border-radius:8px;margin-bottom:18px}
.form-row{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end}
.form-group{display:flex;flex-direction:column;gap:4px}
.form-group label{font-size:13px;font-weight:600;color:#334155}
input[type="date"],input[type="text"],select{padding:8px 10px;border:1px solid #cbd5e1;border-radius:6px;font-size:14px}
.btn{display:inline-block;padding:9px 14px;border-radius:6px;border:0;cursor:pointer;font-size:13px;font-weight:600;text-decoration:none}
.btn-primary{background:#0078d4;color:#fff}
.btn-success{background:#059669;color:#fff}
.btn-success:hover{background:#047857}
.btn-warning{background:#f59e0b;color:#fff;padding:5px 9px;font-size:12px}
.btn-danger{background:#dc2626;color:#fff;padding:5px 9px;font-size:12px}
.btn-light{background:#e2e8f0;color:#1e293b}
table{width:100%;border-collapse:collapse;margin-top:10px}
th,td{padding:10px 12px;border:1px solid #e5e7eb;text-align:left;font-size:14px}
thead th{background:#f8fafc;font-weight:700;color:#334155}
tr.row-selected{background:#ecfdf5}
.badge{display:inline-block;padding:3px 8px;border-radius:12px;font-size:12px;font-weight:600}
.badge-full{background:#dbeafe;color:#1e40af}
.badge-half{background:#fef3c7;color:#92400e}
.badge-paid{background:#d1fae5;color:#065f46}
.time-meta{font-size:12px;color:#334155;line-height:1.4;white-space:nowrap}
.time-meta small{color:#64748b}
.history-section{margin-top:32px;padding-top:18px;border-top:2px dashed #e2e8f0}
.chk-big{width:18px;height:18px;cursor:pointer}
</style>
</head>
<body>
<header>
    <div>
        <h2>Control de Días Laborados</h2>
        <div class="branch">
            Usuario: <strong><?= htmlspecialchars($currentUserName, ENT_QUOTES, 'UTF-8') ?></strong> |
            Sucursal: <strong><?= htmlspecialchars($currentBranchName, ENT_QUOTES, 'UTF-8') ?></strong>
        </div>
    </div>
    <div style="display:flex;gap:14px;align-items:center;">
        <a href="<?= htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($backLabel, ENT_QUOTES, 'UTF-8') ?></a>
        <a href="/mi_tienda/admin/login.php?logout=1">Cerrar sesión</a>
    </div>
</header>

<div class="container">
    <?php if ($msg): ?>
        <div class="msg <?= $msgType === 'error' ? 'error' : '' ?>"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <!-- TARJETAS RESUMEN -->
    <div class="summary-cards">
        <div class="card pending">
            <div style="font-size:13px;font-weight:600;color:#92400e;">DÍAS PENDIENTES DE PAGO</div>
            <div class="num"><?= rtrim(rtrim(number_format($totalPendingUnits, 1), '0'), '.') ?> día(s)</div>
            <div style="font-size:12px;color:#78350f;margin-top:4px;"><?= count($pendingDays) ?> registro(s) sin liquidar</div>
        </div>
        <div class="card paid">
            <div style="font-size:13px;font-weight:600;color:#065f46;">DÍAS PAGADOS (HISTORIAL RECIENTE)</div>
            <div class="num"><?= count($paidDays) ?> registro(s)</div>
            <div style="font-size:12px;color:#064e3b;margin-top:4px;">Ya liquidados y cerrados</div>
        </div>
    </div>

    <?php if ($canManage): ?>
    <!-- PANEL EXCLUSIVO PARA ADMINISTRADOR (1) Y SUPERVISOR (2) -->
    <div class="panel-box">
        <h3 style="margin:0 0 12px 0;font-size:16px;color:#0f172a;">➕ Registrar Día Laborado (Manual)</h3>
        <form method="POST" action="">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="form_action" value="add_day">
            <div class="form-row">
                <div class="form-group" style="min-width:220px;flex:1;">
                    <label>Empleado</label>
                    <select name="user_id" required>
                        <option value="">Seleccione empleado...</option>
                        <?php foreach ($employees as $emp): ?>
                            <option value="<?= (int)$emp['id'] ?>" <?= $filterUserId === (int)$emp['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($emp['name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($emp['role_name'], ENT_QUOTES, 'UTF-8') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Fecha laborada</label>
                    <input type="date" name="work_date" value="<?= date('Y-m-d') ?>" required>
                </div>
                <div class="form-group">
                    <label>Jornada</label>
                    <select name="day_type">
                        <option value="completo">Día completo (1.0)</option>
                        <option value="medio">Medio día (0.5)</option>
                    </select>
                </div>
                <div class="form-group" style="min-width:200px;flex:1;">
                    <label>Observación (opcional)</label>
                    <input type="text" name="notes" maxlength="180" placeholder="Ej: Turno normal, apoyo inventario...">
                </div>
                <div class="form-group">
                    <button type="submit" class="btn btn-primary">Guardar Día</button>
                </div>
            </div>
        </form>
    </div>

    <!-- FILTRO POR EMPLEADO PARA EL SUPERVISOR / ADMIN -->
    <form method="GET" action="" style="margin-bottom:14px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <label style="font-weight:600;font-size:14px;">Filtrar vista por empleado:</label>
        <select name="user_id" onchange="this.form.submit()" style="min-width:240px;">
            <option value="0">-- Todos los empleados --</option>
            <?php foreach ($employees as $emp): ?>
                <option value="<?= (int)$emp['id'] ?>" <?= $filterUserId === (int)$emp['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($emp['name'], ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($emp['role_name'], ENT_QUOTES, 'UTF-8') ?>)
                </option>
            <?php endforeach; ?>
        </select>
        <?php if ($filterUserId > 0): ?>
            <a href="dias_laborados.php" class="btn btn-light">Ver todos</a>
        <?php endif; ?>
    </form>
    <?php endif; ?>

    <!-- ASISTENCIA DE HOY EN TIEMPO REAL -->
    <div class="panel-box" style="background:#eff6ff;border-color:#bfdbfe;">
        <h3 style="margin:0 0 8px 0;font-size:16px;color:#1e3a8a;">🕒 Conexiones de Hoy (<?= date('d/m/Y') ?>)</h3>
        <table>
            <thead>
                <tr>
                    <?php if ($canManage): ?><th>Empleado</th><?php endif; ?>
                    <th>Sucursal</th>
                    <th>Hora de ingreso</th>
                    <th>Última actividad</th>
                    <th>Tiempo conectado</th>
                    <th>Estado</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($todayLogs)): ?>
                    <tr>
                        <td colspan="<?= $canManage ? 6 : 5 ?>" style="text-align:center;color:#64748b;padding:12px;">
                            Nadie se ha conectado hoy todavía (roles 2 al 6).
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($todayLogs as $tl):
                        $mins = max(0, (int)$tl['minutes_elapsed']);
                        $hrs  = intdiv($mins, 60);
                        $rem  = $mins % 60;
                        $credited = (int)$tl['credited'];
                        if ($credited === 2) {
                            $estado = '<span class="badge badge-paid">Día completo</span>';
                        } elseif ($credited === 1) {
                            $estado = '<span class="badge badge-half">Medio día</span>';
                        } else {
                            $estado = '<span class="badge badge-full">En turno</span>';
                        }
                    ?>
                    <tr>
                        <?php if ($canManage): ?>
                            <td>
                                <strong><?= htmlspecialchars($tl['user_name'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                                <small style="color:#64748b;"><?= htmlspecialchars($tl['role_name'], ENT_QUOTES, 'UTF-8') ?></small>
                            </td>
                        <?php endif; ?>
                        <td><?= htmlspecialchars($tl['branch_name'] ?? 'Principal', ENT_QUOTES, 'UTF-8') ?></td>
                        <td><strong><?= date('g:i A', strtotime($tl['first_login_at'])) ?></strong></td>
                        <td><?= date('g:i A', strtotime($tl['last_seen_at'])) ?></td>
                        <td><?= $hrs ?>h <?= $rem ?>m</td>
                        <td><?= $estado ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <!-- LISTADO DE DÍAS PENDIENTES DE PAGO -->
    <h3 style="margin-bottom:8px;">📋 Días Laborados Pendientes de Pago</h3>

    <?php if ($canManage && !empty($pendingDays)): ?>
    <form method="POST" action="" id="payForm" onsubmit="return confirm('¿Confirmas marcar los días seleccionados como PAGADOS? Desaparecerán de la lista de pendientes del empleado.')">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="form_action" value="mark_paid">

        <div style="margin-bottom:10px;display:flex;gap:10px;align-items:center;">
            <button type="submit" class="btn btn-success" id="btnPaySelected" disabled>
                ✅ Marcar seleccionados como Pagados (<span id="selectedCount">0</span>)
            </button>
            <span style="font-size:13px;color:#64748b;">Selecciona los días con un clic en la casilla para liquidarlos.</span>
        </div>
    <?php endif; ?>

    <table>
        <thead>
            <tr>
                <?php if ($canManage): ?>
                    <th style="width:40px;text-align:center;">
                        <input type="checkbox" id="checkAll" class="chk-big" title="Seleccionar todos">
                    </th>
                <?php endif; ?>
                <?php if ($canManage): ?>
                    <th>Empleado</th>
                <?php endif; ?>
                <th>Fecha</th>
                <th>Día</th>
                <th>Ingreso / Últ. actividad</th>
                <th>Jornada</th>
                <th>Observación</th>
                <?php if ($canManage): ?>
                    <th>Acción rápida</th>
                <?php endif; ?>
            </tr>
        </thead>
        <tbody>
            <?php if (empty($pendingDays)): ?>
                <tr>
                    <td colspan="<?= $canManage ? 8 : 5 ?>" style="text-align:center;padding:20px;color:#64748b;">
                        🎉 No hay días pendientes de pago en este momento.
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($pendingDays as $d):
                    $ts = strtotime($d['work_date']);
                    $nombreDia = $diasSemana[(int)date('w', $ts)];
                ?>
                <tr>
                    <?php if ($canManage): ?>
                        <td style="text-align:center;">
                            <input type="checkbox" name="day_ids[]" value="<?= (int)$d['id'] ?>" class="chk-big day-checkbox">
                        </td>
                        <td>
                            <strong><?= htmlspecialchars($d['user_name'], ENT_QUOTES, 'UTF-8') ?></strong><br>
                            <small style="color:#64748b;"><?= htmlspecialchars($d['role_name'], ENT_QUOTES, 'UTF-8') ?></small>
                        </td>
                    <?php endif; ?>
                    <td><strong><?= date('d/m/Y', $ts) ?></strong></td>
                    <td><?= $nombreDia ?></td>
                    <td class="time-meta">
                        <?php if (!empty($d['first_login_at'])): ?>
                            <div><strong><?= date('g:i A', strtotime($d['first_login_at'])) ?></strong></div>
                            <?php if (!empty($d['last_seen_at'])): ?>
                                <small>Últ: <?= date('g:i A', strtotime($d['last_seen_at'])) ?></small>
                            <?php endif; ?>
                        <?php else: ?>
                            —
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($d['day_type'] === 'medio'): ?>
                            <span class="badge badge-half">Medio día (0.5)</span>
                        <?php else: ?>
                            <span class="badge badge-full">Día completo (1.0)</span>
                        <?php endif; ?>
                    </td>
                    <td><?= htmlspecialchars($d['notes'] ?? '—', ENT_QUOTES, 'UTF-8') ?></td>
                    <?php if ($canManage): ?>
                        <td>
                            <button type="button" class="btn btn-success" style="padding:5px 10px;font-size:12px;" onclick="paySingleDay(<?= (int)$d['id'] ?>)">
                                Pagar este día
                            </button>
                            <button type="button" class="btn btn-danger" onclick="deleteSingleDay(<?= (int)$d['id'] ?>)">
                                Eliminar
                            </button>
                        </td>
                    <?php endif; ?>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>

    <?php if ($canManage && !empty($pendingDays)): ?>
    </form>

    <form method="POST" action="" id="singlePayForm" style="display:none;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="form_action" value="mark_paid">
        <input type="hidden" name="day_ids[]" id="singlePayId" value="">
    </form>
    <form method="POST" action="" id="singleDeleteForm" style="display:none;">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="form_action" value="delete_day">
        <input type="hidden" name="day_id" id="singleDeleteId" value="">
    </form>
    <?php endif; ?>

    <!-- HISTORIAL DE DÍAS YA PAGADOS (TRANSPARENCIA PARA EL EMPLEADO) -->
    <div class="history-section">
        <h3 style="margin-bottom:6px;color:#065f46;">✅ Historial de Días Ya Pagados</h3>
        <p style="margin:0 0 12px 0;font-size:13px;color:#475569;">
            Estos días ya fueron liquidados y no están pendientes de cobro.
        </p>

        <table>
            <thead>
                <tr>
                    <?php if ($canManage): ?>
                        <th>Empleado</th>
                    <?php endif; ?>
                    <th>Fecha laborada</th>
                    <th>Ingreso / Últ. actividad</th>
                    <th>Jornada</th>
                    <th>Estado</th>
                    <th>Fecha de pago</th>
                    <?php if ($canManage): ?>
                        <th>Pagado por</th>
                        <th>Acción</th>
                    <?php endif; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($paidDays)): ?>
                    <tr>
                        <td colspan="<?= $canManage ? 8 : 5 ?>" style="text-align:center;padding:16px;color:#64748b;">
                            Aún no hay días marcados como pagados.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($paidDays as $pd): ?>
                    <tr>
                        <?php if ($canManage): ?>
                            <td><?= htmlspecialchars($pd['user_name'], ENT_QUOTES, 'UTF-8') ?></td>
                        <?php endif; ?>
                        <td><?= date('d/m/Y', strtotime($pd['work_date'])) ?></td>
                        <td class="time-meta">
                            <?php if (!empty($pd['first_login_at'])): ?>
                                <div><strong><?= date('g:i A', strtotime($pd['first_login_at'])) ?></strong></div>
                                <?php if (!empty($pd['last_seen_at'])): ?>
                                    <small>Últ: <?= date('g:i A', strtotime($pd['last_seen_at'])) ?></small>
                                <?php endif; ?>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                        </td>
                        <td><?= $pd['day_type'] === 'medio' ? 'Medio día (0.5)' : 'Día completo (1.0)' ?></td>
                        <td><span class="badge badge-paid">Pagado</span></td>
                        <td><?= !empty($pd['paid_at']) ? date('d/m/Y H:i', strtotime($pd['paid_at'])) : '—' ?></td>
                        <?php if ($canManage): ?>
                            <td><?= htmlspecialchars($pd['paid_by_name'] ?? 'Sistema', ENT_QUOTES, 'UTF-8') ?></td>
                            <td>
                                <form method="POST" action="" style="display:inline;" onsubmit="return confirm('¿Devolver este día a la lista de Pendientes de Pago?')">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="form_action" value="unmark_paid">
                                    <input type="hidden" name="day_id" value="<?= (int)$pd['id'] ?>">
                                    <button type="submit" class="btn btn-warning">Deshacer pago</button>
                                </form>
                            </td>
                        <?php endif; ?>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($canManage): ?>
<script>
(function() {
    const checkAll = document.getElementById('checkAll');
    const checkboxes = Array.from(document.querySelectorAll('.day-checkbox'));
    const btnPay = document.getElementById('btnPaySelected');
    const countSpan = document.getElementById('selectedCount');

    function updateSelectionUI() {
        let count = 0;
        checkboxes.forEach(cb => {
            const row = cb.closest('tr');
            if (cb.checked) {
                count++;
                if (row) row.classList.add('row-selected');
            } else {
                if (row) row.classList.remove('row-selected');
            }
        });
        if (countSpan) countSpan.textContent = count;
        if (btnPay) btnPay.disabled = count === 0;
        if (checkAll && checkboxes.length > 0) {
            checkAll.checked = count === checkboxes.length;
        }
    }

    if (checkAll) {
        checkAll.addEventListener('change', () => {
            checkboxes.forEach(cb => cb.checked = checkAll.checked);
            updateSelectionUI();
        });
    }

    checkboxes.forEach(cb => cb.addEventListener('change', updateSelectionUI));
})();

function paySingleDay(id) {
    if (!confirm('¿Marcar este día como PAGADO?')) return;
    document.getElementById('singlePayId').value = id;
    document.getElementById('singlePayForm').submit();
}

function deleteSingleDay(id) {
    if (!confirm('¿Eliminar este registro de día laborado?')) return;
    document.getElementById('singleDeleteId').value = id;
    document.getElementById('singleDeleteForm').submit();
}
</script>
<?php endif; ?>
</body>
</html>