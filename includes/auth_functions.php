<?php
// includes/auth_functions.php

require_once __DIR__ . '/db.php';

// Evitar que PHP elimine sesiones activas en el servidor antes de 60 minutos
if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.gc_maxlifetime', '3600');
    session_start();
}

/**
 * Obtiene el nombre legítimo de una sucursal por su ID (con caché en sesión).
 */
function getBranchDisplayName(PDO $pdo, int $branchId): string {
    if ($branchId <= 0) {
        return 'Sucursal Principal';
    }
    if (!isset($_SESSION['branch_names_cache'])) {
        $_SESSION['branch_names_cache'] = [];
    }
    if (isset($_SESSION['branch_names_cache'][$branchId])) {
        return $_SESSION['branch_names_cache'][$branchId];
    }

    try {
        $stmt = $pdo->prepare("SELECT name FROM branches WHERE id = ? LIMIT 1");
        $stmt->execute([$branchId]);
        $name = $stmt->fetchColumn();
        if ($name) {
            $_SESSION['branch_names_cache'][$branchId] = (string)$name;
            return (string)$name;
        }
    } catch (Throwable $e) {
        // Fallback silencioso si cambia el esquema
    }

    return "Sucursal #{$branchId}";
}

/**
 * Construye la nota automática indicando si cubrió turno fuera de su sede base
 * o si rotó por varias sucursales durante el mismo día.
 */
function buildAttendanceNote(string $shiftLabel, array $visitedBranches, int $homeBranchId): string {
    $uniqueNames = array_values(array_unique(array_filter($visitedBranches)));
    $routeStr    = implode(' -> ', $uniqueNames);

    $isFloatingCover = (count($uniqueNames) > 1) || ($homeBranchId > 0 && isset($_SESSION['branch_id']) && (int)$_SESSION['branch_id'] !== $homeBranchId);

    if ($isFloatingCover && $routeStr !== '') {
        return "Registro automático ({$shiftLabel} · Cubriendo en: {$routeStr})";
    }

    if ($routeStr !== '') {
        return "Registro automático ({$shiftLabel} · Sede: {$routeStr})";
    }

    return "Registro automático ({$shiftLabel})";
}

/**
 * Registra y actualiza automáticamente la asistencia diaria (incluyendo volantes multisucursal):
 * - 4 horas (14,400s) a < 7 horas -> Medio día ('medio' = 0.5)
 * - 7 horas o más (25,200s)       -> Día completo ('completo' = 1.0)
 */
function trackAutomaticWorkDay(?PDO $pdo = null, bool $updateLastSeen = true): void {
    $userId       = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);
    $roleId       = (int)($_SESSION['user']['role_id'] ?? $_SESSION['role_id'] ?? 0);
    $branchId     = (int)($_SESSION['branch_id'] ?? $_SESSION['user']['branch_id'] ?? 1);
    $homeBranchId = (int)($_SESSION['user']['branch_id'] ?? 0);

    // Solo aplica para personal operativo/supervisión (roles 2 al 6)
    if ($userId <= 0 || $roleId < 2 || $roleId > 6) {
        return;
    }

    date_default_timezone_set('America/Bogota');
    $today = date('Y-m-d');
    $now   = date('Y-m-d H:i:s');

    $halfDaySeconds = 4 * 3600; // 4 horas  = 14,400 seg -> Medio turno
    $fullDaySeconds = 7 * 3600; // 7 horas  = 25,200 seg -> Turno completo

    try {
        if ($pdo === null) {
            $pdo = DB::getConnection();
        }

        $branchName = getBranchDisplayName($pdo, $branchId);
        if (!isset($_SESSION['visited_branches'][$today]) || !is_array($_SESSION['visited_branches'][$today])) {
            $_SESSION['visited_branches'] = [$today => []];
        }
        $branchAddedToday = false;
        if (!in_array($branchName, $_SESSION['visited_branches'][$today], true)) {
            $_SESSION['visited_branches'][$today][] = $branchName;
            $branchAddedToday = true;
        }
        $visitedToday = $_SESSION['visited_branches'][$today];

        if ($updateLastSeen) {
            $stmt = $pdo->prepare("
                INSERT INTO user_attendance_logs (user_id, branch_id, work_date, first_login_at, last_seen_at, credited)
                VALUES (?, ?, ?, ?, ?, 0)
                ON DUPLICATE KEY UPDATE
                    last_seen_at = VALUES(last_seen_at),
                    branch_id = VALUES(branch_id)
            ");
            $stmt->execute([$userId, $branchId, $today, $now, $now]);
        }

        $stmtCheck = $pdo->prepare("
            SELECT id, credited, TIMESTAMPDIFF(SECOND, first_login_at, last_seen_at) AS elapsed
            FROM user_attendance_logs
            WHERE user_id = ? AND work_date = ?
            LIMIT 1
        ");
        $stmtCheck->execute([$userId, $today]);
        $row = $stmtCheck->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return;
        }

        $elapsed  = (int)$row['elapsed'];
        $credited = (int)$row['credited'];

        // 1) Promover o registrar como DÍA COMPLETO (7 horas o más)
        if ($elapsed >= $fullDaySeconds && $credited < 2) {
            $note = buildAttendanceNote('7h+ jornada completa', $visitedToday, $homeBranchId);

            if ($credited === 0) {
                $pdo->prepare("
                    INSERT IGNORE INTO work_days (user_id, branch_id, work_date, day_type, notes, is_paid, created_by)
                    VALUES (?, ?, ?, 'completo', ?, 0, ?)
                ")->execute([$userId, $branchId, $today, $note, $userId]);
            } else {
                $pdo->prepare("
                    UPDATE work_days
                    SET day_type = 'completo',
                        branch_id = ?,
                        notes = ?
                    WHERE user_id = ? AND work_date = ? AND is_paid = 0
                ")->execute([$branchId, $note, $userId, $today]);
            }

            $pdo->prepare("UPDATE user_attendance_logs SET credited = 2 WHERE id = ?")
                ->execute([(int)$row['id']]);
        }
        // 2) Registrar como MEDIO DÍA (entre 4 y menos de 7 horas)
        elseif ($elapsed >= $halfDaySeconds && $credited === 0) {
            $note = buildAttendanceNote('4h+ medio turno', $visitedToday, $homeBranchId);

            $pdo->prepare("
                INSERT IGNORE INTO work_days (user_id, branch_id, work_date, day_type, notes, is_paid, created_by)
                VALUES (?, ?, ?, 'medio', ?, 0, ?)
            ")->execute([$userId, $branchId, $today, $note, $userId]);

            $pdo->prepare("UPDATE user_attendance_logs SET credited = 1 WHERE id = ?")
                ->execute([(int)$row['id']]);
        }
        // 3) Si ya estaba acreditado (1 o 2) y el volante cambió de sede en el día, actualizar nota de sedes
        elseif ($credited > 0 && $branchAddedToday) {
            $shiftLabel = ($credited === 2) ? '7h+ jornada completa' : '4h+ medio turno';
            $note = buildAttendanceNote($shiftLabel, $visitedToday, $homeBranchId);

            $pdo->prepare("
                UPDATE work_days
                SET branch_id = ?,
                    notes = ?
                WHERE user_id = ? AND work_date = ? AND is_paid = 0
            ")->execute([$branchId, $note, $userId, $today]);
        }
    } catch (Throwable $e) {
        error_log('Error en asistencia automática: ' . $e->getMessage());
    }
}

/* ============================================================================
 * SISTEMA DE CONTROL DE ACCESO GRANULAR POR USUARIO (user_module_permissions)
 * ============================================================================ */

/**
 * Catálogo maestro de todos los módulos de /admin/ controlables por el Administrador Principal (ID 1).
 * 'default_roles' define qué roles tienen acceso por defecto si no hay una regla individual configurada.
 */
function get_system_modules_catalog(): array {
    return [
        // --- ÁREA 1: POS, CAJA Y VENTAS ---
        'pos' => [
            'label' => 'Punto de Venta (POS)',
            'area' => 'POS y Caja',
            'icon' => '🖥️',
            'url' => '/mi_tienda/admin/pos.php',
            'btn_class' => 'quick-btn-primary',
            'default_roles' => [1, 2, 3]
        ],
        'caja' => [
            'label' => 'Caja / Arqueo',
            'area' => 'POS y Caja',
            'icon' => '💵',
            'url' => '/mi_tienda/admin/caja.php',
            'btn_class' => '',
            'default_roles' => [1, 2, 3]
        ],
        'cierres_diarios' => [
            'label' => 'Cierres Diarios',
            'area' => 'POS y Caja',
            'icon' => '🔒',
            'url' => '/mi_tienda/admin/cierres_diarios.php',
            'btn_class' => '',
            'default_roles' => [1, 2]
        ],
        'invoices_list' => [
            'label' => 'Listado / Anular Facturas',
            'area' => 'POS y Caja',
            'icon' => '📋',
            'url' => '/mi_tienda/admin/invoices_list.php',
            'btn_class' => 'quick-btn-danger',
            'default_roles' => [1, 2, 3]
        ],
        'reporte_transferencias' => [
            'label' => 'Auditoría Pagos Virtuales',
            'area' => 'POS y Caja',
            'icon' => '📲',
            'url' => '/mi_tienda/admin/reporte_transferencias.php',
            'btn_class' => 'quick-btn-success',
            'default_roles' => [1, 2, 3]
        ],
        'cierre_corresponsal' => [
            'label' => 'Cierre Corresponsal',
            'area' => 'POS y Caja',
            'icon' => '🏦',
            'url' => '/mi_tienda/admin/cierre_corresponsal.php',
            'btn_class' => 'quick-btn-success',
            'default_roles' => [1, 2, 3]
        ],
        'reporte_corresponsal' => [
            'label' => 'Reporte Corresponsal',
            'area' => 'POS y Caja',
            'icon' => '📑',
            'url' => '/mi_tienda/admin/reporte_corresponsal.php',
            'btn_class' => 'quick-btn-success',
            'default_roles' => [1, 2]
        ],

        // --- ÁREA 2: INVENTARIO, COMPRAS Y BODEGA ---
        'productos' => [
            'label' => 'Gestión de Productos',
            'area' => 'Inventario y Bodega',
            'icon' => '📦',
            'url' => '/mi_tienda/admin/productos.php',
            'btn_class' => '',
            'default_roles' => [1, 2, 4]
        ],
        'inventario' => [
            'label' => 'Inventario General',
            'area' => 'Inventario y Bodega',
            'icon' => '📋',
            'url' => '/mi_tienda/admin/inventario.php',
            'btn_class' => '',
            'default_roles' => [1, 2, 4]
        ],
        'inventario_bajo' => [
            'label' => 'Inventario Bajo',
            'area' => 'Inventario y Bodega',
            'icon' => '⚠️',
            'url' => '/mi_tienda/admin/inventario_bajo.php',
            'btn_class' => '',
            'default_roles' => [1, 2, 4]
        ],
        'kardex' => [
            'label' => 'Kardex de Movimientos',
            'area' => 'Inventario y Bodega',
            'icon' => '🔄',
            'url' => '/mi_tienda/admin/kardex.php',
            'btn_class' => '',
            'default_roles' => [1, 2, 4]
        ],
        'compras' => [
            'label' => 'Ingreso de Compras',
            'area' => 'Inventario y Bodega',
            'icon' => '🛒',
            'url' => '/mi_tienda/admin/compras.php',
            'btn_class' => 'quick-btn-success',
            'default_roles' => [1, 2, 4]
        ],
        'reporte_compras' => [
            'label' => 'Reporte de Compras',
            'area' => 'Inventario y Bodega',
            'icon' => '📑',
            'url' => '/mi_tienda/admin/reporte_compras.php',
            'btn_class' => '',
            'default_roles' => [1, 2, 4, 6]
        ],
        'categorias' => [
            'label' => 'Categorías',
            'area' => 'Inventario y Bodega',
            'icon' => '🏷️',
            'url' => '/mi_tienda/admin/categorias.php',
            'btn_class' => '',
            'default_roles' => [1, 4]
        ],
        'subcategorias' => [
            'label' => 'Subcategorías',
            'area' => 'Inventario y Bodega',
            'icon' => '🔖',
            'url' => '/mi_tienda/admin/subcategorias.php',
            'btn_class' => '',
            'default_roles' => [1, 4]
        ],
        'pedidos' => [
            'label' => 'Pedidos Web / Domicilios',
            'area' => 'Inventario y Bodega',
            'icon' => '🚚',
            'url' => '/mi_tienda/admin/pedidos.php',
            'btn_class' => '',
            'default_roles' => [1, 2, 4, 5]
        ],

        // --- ÁREA 3: GASTOS, REPORTES Y CONTABILIDAD ---
        'gastos' => [
            'label' => 'Registrar Gastos Caja',
            'area' => 'Contabilidad y Reportes',
            'icon' => '💸',
            'url' => '/mi_tienda/admin/gastos.php',
            'btn_class' => '',
            'default_roles' => [1, 2, 3, 6]
        ],
        'gastos_list' => [
            'label' => 'Lista de Gastos',
            'area' => 'Contabilidad y Reportes',
            'icon' => '📜',
            'url' => '/mi_tienda/admin/gastos_list.php',
            'btn_class' => '',
            'default_roles' => [1, 2, 6]
        ],
        'gastos_administrativos' => [
            'label' => 'Gastos Administrativos',
            'area' => 'Contabilidad y Reportes',
            'icon' => '🏢',
            'url' => '/mi_tienda/admin/gastos_administrativos.php',
            'btn_class' => 'quick-btn-success',
            'default_roles' => [1, 6]
        ],
        'reportes' => [
            'label' => 'Reportes de Ventas',
            'area' => 'Contabilidad y Reportes',
            'icon' => '📊',
            'url' => '/mi_tienda/admin/reportes.php',
            'btn_class' => '',
            'default_roles' => [1, 2, 6]
        ],
        'reportes_ganancias' => [
            'label' => 'Reporte de Ganancias',
            'area' => 'Contabilidad y Reportes',
            'icon' => '📈',
            'url' => '/mi_tienda/admin/reportes_ganancias.php',
            'btn_class' => '',
            'default_roles' => [1, 6]
        ],
        'reporte_mensual_integral' => [
            'label' => 'Reporte Mensual Integral',
            'area' => 'Contabilidad y Reportes',
            'icon' => '📑',
            'url' => '/mi_tienda/admin/reporte_mensual_integral.php',
            'btn_class' => 'quick-btn-primary',
            'default_roles' => [1, 2, 6]
        ],

        // --- ÁREA 4: ADMINISTRACIÓN, PERSONAL Y TIENDA WEB ---
        'usuarios' => [
            'label' => 'Gestión de Usuarios',
            'area' => 'Administración y Web',
            'icon' => '👥',
            'url' => '/mi_tienda/admin/usuarios.php',
            'btn_class' => '',
            'default_roles' => [1]
        ],
        'dias_laborados' => [
            'label' => 'Días Laborados y Pagos',
            'area' => 'Administración y Web',
            'icon' => '🗓️',
            'url' => '/mi_tienda/admin/dias_laborados.php',
            'btn_class' => 'quick-btn-primary',
            'default_roles' => [1, 2, 3, 4, 5, 6]
        ],
        'sucursales' => [
            'label' => 'Sucursales',
            'area' => 'Administración y Web',
            'icon' => '🏪',
            'url' => '/mi_tienda/admin/sucursales.php',
            'btn_class' => '',
            'default_roles' => [1]
        ],
        'branch_visibility' => [
            'label' => 'Visibilidad por Sucursal',
            'area' => 'Administración y Web',
            'icon' => '👁️',
            'url' => '/mi_tienda/admin/branch_visibility.php',
            'btn_class' => '',
            'default_roles' => [1]
        ],
        'invoice_template' => [
            'label' => 'Plantilla de Factura',
            'area' => 'Administración y Web',
            'icon' => '📄',
            'url' => '/mi_tienda/admin/invoice_template.php',
            'btn_class' => '',
            'default_roles' => [1]
        ],
        'categorias_web' => [
            'label' => 'Categorías Web',
            'area' => 'Administración y Web',
            'icon' => '🌐',
            'url' => '/mi_tienda/admin/categorias_web.php',
            'btn_class' => 'quick-btn-success',
            'default_roles' => [1]
        ],
        'banners' => [
            'label' => 'Fotos del Banner Carrusel',
            'area' => 'Administración y Web',
            'icon' => '🖼️',
            'url' => '/mi_tienda/admin/banners.php',
            'btn_class' => 'quick-btn-success',
            'default_roles' => [1]
        ],
        'manual' => [
            'label' => 'Manual y Videos',
            'area' => 'Administración y Web',
            'icon' => '📖',
            'url' => '/mi_tienda/admin/manual.php',
            'btn_class' => '',
            'default_roles' => [1, 2, 3, 4, 5, 6]
        ],
    ];
}

/**
 * Evalúa si un usuario específico tiene acceso a un módulo:
 * 1. El Usuario ID 1 (Administrador Principal) SIEMPRE tiene acceso total.
 * 2. Si existe regla individual en `user_module_permissions`, prevalece sobre su rol.
 * 3. Si no existe regla individual, aplica el permiso por defecto de su `role_id`.
 */
function can_user_access_module(int $userId, int $roleId, string $moduleKey, ?PDO $pdo = null): bool {
    if ($userId === 1) {
        return true; // Autoridad máxima intocable
    }

    static $overridesCache = [];

    if (!isset($overridesCache[$userId])) {
        $overridesCache[$userId] = [];
        try {
            if ($pdo === null) {
                $pdo = DB::getConnection();
            }
            $stmt = $pdo->prepare("SELECT module_key, allowed FROM user_module_permissions WHERE user_id = ?");
            $stmt->execute([$userId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $overridesCache[$userId][$row['module_key']] = ((int)$row['allowed'] === 1);
            }
        } catch (Throwable $e) {
            error_log('Error leyendo user_module_permissions: ' . $e->getMessage());
        }
    }

    if (array_key_exists($moduleKey, $overridesCache[$userId])) {
        return $overridesCache[$userId][$moduleKey];
    }

    $catalog = get_system_modules_catalog();
    if (!isset($catalog[$moduleKey])) {
        return ($roleId === 1);
    }

    return in_array($roleId, $catalog[$moduleKey]['default_roles'], true);
}

/**
 * Atajo para verificar el permiso del usuario actualmente logueado.
 */
function can_access_module(string $moduleKey): bool {
    $userId = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);
    $roleId = (int)($_SESSION['user']['role_id'] ?? $_SESSION['role_id'] ?? 0);
    if ($userId <= 0) {
        return false;
    }
    return can_user_access_module($userId, $roleId, $moduleKey);
}

/**
 * Guardia para colocar al inicio de los archivos PHP de /admin/:
 * Bloquea el acceso directo por URL si el Administrador ID 1 deshabilitó este módulo para el usuario.
 */
function require_module(string $moduleKey): void {
    if (!isset($_SESSION['user'])) {
        header('Location: /mi_tienda/admin/login.php');
        exit;
    }

    if (!can_access_module($moduleKey)) {
        http_response_code(403);
        $roleId = (int)($_SESSION['user']['role_id'] ?? 0);
        $backUrl = ($roleId === 1) ? '/mi_tienda/admin/dashboard.php' : '/mi_tienda/admin/pos.php?mode=tactil';
        echo "<!DOCTYPE html><html lang='es'><head><meta charset='UTF-8'><title>Acceso Restringido</title></head>"
           . "<body style='font-family:sans-serif;background:#f8fafc;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;'>"
           . "<div style='background:#fff;padding:32px;border-radius:12px;box-shadow:0 4px 16px rgba(0,0,0,0.08);max-width:440px;text-align:center;border-top:4px solid #dc2626;'>"
           . "<h2 style='margin-top:0;color:#991b1b;'>🔒 Módulo No Habilitado</h2>"
           . "<p style='color:#475569;line-height:1.5;'>Tu usuario no tiene permiso activo para ingresar a esta pantalla (<strong>" . htmlspecialchars($moduleKey, ENT_QUOTES, 'UTF-8') . "</strong>). Solicita habilitación al Administrador Principal.</p>"
           . "<a href='{$backUrl}' style='display:inline-block;margin-top:12px;background:#2563eb;color:#fff;padding:10px 18px;border-radius:6px;text-decoration:none;font-weight:bold;'>← Regresar</a>"
           . "</div></body></html>";
        exit;
    }
}

function login($email, $password) {
    $pdo = DB::getConnection();

    $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? AND active = 1 LIMIT 1");
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user && password_verify($password, $user['password_hash'])) {

        $_SESSION['user_id']       = $user['id'];
        $_SESSION['name']          = $user['name'];
        $_SESSION['role_id']       = $user['role_id'];
        $_SESSION['branch_id']     = $user['branch_id'] ?? 1;
        $_SESSION['last_activity'] = time();

        $_SESSION['user'] = [
            'id'        => $user['id'],
            'name'      => $user['name'],
            'email'     => $user['email'],
            'role_id'   => $user['role_id'],
            'branch_id' => $user['branch_id'] ?? 1
        ];

        trackAutomaticWorkDay($pdo, true);

        return true;
    }

    return false;
}

function require_role($roles = []) {
    if (!isset($_SESSION['user'])) {
        header('Location: /mi_tienda/admin/login.php');
        exit;
    }

    $userId   = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);
    $userRole = (int)($_SESSION['user']['role_id'] ?? 0);
    $inactivityLimit = in_array($userRole, [1, 2], true) ? 1800 : 3600;

    if (isset($_SESSION['last_activity']) && (time() - (int)$_SESSION['last_activity']) > $inactivityLimit) {
        logout_user(false);
        header('Location: /mi_tienda/admin/login.php?timeout=1');
        exit;
    }

    $isBackgroundPoll = (($_GET['action'] ?? '') === 'check_virtual_payment');

    if (!$isBackgroundPoll) {
        $_SESSION['last_activity'] = time();
    }

    // El Usuario ID 1 (Administrador Principal) siempre tiene paso autorizado
    if ($userId !== 1 && !in_array($userRole, $roles)) {
        http_response_code(403);
        echo "Acceso denegado";
        exit;
    }

    if (!$isBackgroundPoll) {
        trackAutomaticWorkDay(null, true);
    }
}

function logout_user(bool $countCurrentMoment = true): void {
    trackAutomaticWorkDay(null, $countCurrentMoment);

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }
    session_destroy();
}

function current_user() {
    return $_SESSION['user'] ?? null;
}