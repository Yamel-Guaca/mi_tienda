<?php
// admin/reporte_transferencias.php - Reporte, Validación, Vinculación Tardía y Devoluciones de Transferencias Bancarias (SMS)
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

// Administradores (1) y Cajeros (3) pueden revisar y validar las operaciones y supervisores
require_role([1, 2, 3]);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Cabeceras de seguridad HTTP
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

// Generar token CSRF
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function verifyReportCsrf(?string $token): bool {
    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

$pdo = DB::getConnection();

$userRole          = (int)($_SESSION['user']['role_id'] ?? $_SESSION['role_id'] ?? 3);
$userId            = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);
$userName          = trim((string)($_SESSION['user']['name'] ?? $_SESSION['user_name'] ?? 'Admin'));
$currentBranchId   = (int)($_SESSION['branch_id'] ?? 0);
$currentBranchName = $_SESSION['branch_name'] ?? 'Principal';
$isAdmin           = ($userRole === 1);

if (!$isAdmin && $currentBranchId <= 0) {
    die('No hay sucursal asignada en la sesión.');
}

// Detectar si existen tablas auxiliares (branches, users)
$hasBranchesTable = false;
$hasUsersTable = false;
$hasBranchIdColumn = false;

try {
    $hasBranchesTable  = (bool)$pdo->query("SHOW TABLES LIKE 'branches'")->fetch();
    $hasUsersTable     = (bool)$pdo->query("SHOW TABLES LIKE 'users'")->fetch();
    $hasBranchIdColumn = (bool)$pdo->query("SHOW COLUMNS FROM bank_transfers LIKE 'branch_id'")->fetch();
} catch (Throwable $e) {}

// =========================================================================
// ENDPOINT AJAX: BUSCAR FACTURAS RECIENTES COBRADAS EN EFECTIVO (SUCURSAL)
// =========================================================================
if (isset($_GET['action']) && $_GET['action'] === 'search_cash_orders') {
    if (ob_get_length()) ob_clean();
    header('Content-Type: application/json; charset=utf-8');

    try {
        if ($currentBranchId <= 0) {
            echo json_encode(['success' => false, 'orders' => []]);
            exit;
        }

        $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80, 'UTF-8');
        $params = [$currentBranchId];
        $searchSql = '';

        if ($q !== '') {
            $cleanId = preg_replace('/[^0-9]/', '', $q);
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            if ($cleanId !== '') {
                $searchSql = " AND (o.id = ? OR o.customer_name LIKE ? ESCAPE '\\\\' OR o.customer_doc_num LIKE ? ESCAPE '\\\\') ";
                $params[] = (int)$cleanId;
                $params[] = $like;
                $params[] = $like;
            } else {
                $searchSql = " AND (o.customer_name LIKE ? ESCAPE '\\\\' OR o.customer_doc_num LIKE ? ESCAPE '\\\\') ";
                $params[] = $like;
                $params[] = $like;
            }
        }

        // Buscar órdenes completadas de las últimas 24h en esta sucursal que tengan saldo pagado en efectivo
        $stmt = $pdo->prepare("
            SELECT 
                o.id,
                o.total,
                o.customer_name,
                o.created_at,
                COALESCE(SUM(CASE WHEN LOWER(p.method) = 'efectivo' THEN p.amount ELSE 0 END), 0) AS cash_paid_net
            FROM orders o
            INNER JOIN payments p ON p.order_id = o.id AND p.status = 'completado'
            WHERE o.branch_id = ?
              AND o.status = 'completado'
              AND o.created_at >= (NOW() - INTERVAL 24 HOUR)
              {$searchSql}
            GROUP BY o.id, o.total, o.customer_name, o.created_at
            HAVING cash_paid_net > 0
            ORDER BY o.id DESC
            LIMIT 15
        ");
        $stmt->execute($params);
        $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

        echo json_encode(['success' => true, 'orders' => $orders], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('search_cash_orders error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'orders' => []]);
    }
    exit;
}

$flashSuccess = '';
$flashError   = '';

// =========================================================================
// PROCESAR DEVOLUCIÓN DE TRANSFERENCIA AL CLIENTE (SOLO ADMINISTRADOR)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'refund_bank_transfer') {
    if (!verifyReportCsrf($_POST['csrf_token'] ?? '')) {
        $flashError = 'Token de seguridad inválido (CSRF). Recargue la página e intente de nuevo.';
    } elseif (!$isAdmin) {
        $flashError = 'Acceso denegado: solo un Administrador puede marcar transferencias como devueltas al cliente.';
    } else {
        $transferId = (int)($_POST['transfer_id'] ?? 0);
        $refundNote = mb_substr(trim((string)($_POST['refund_note'] ?? '')), 0, 140, 'UTF-8');

        if ($transferId <= 0) {
            $flashError = 'Transferencia no válida.';
        } else {
            try {
                // Asegurar que la columna status admita 'devuelto' si estuviera definida como ENUM
                $colInfo = $pdo->query("SHOW COLUMNS FROM bank_transfers LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
                if ($colInfo && stripos((string)$colInfo['Type'], 'enum(') === 0 && stripos((string)$colInfo['Type'], "'devuelto'") === false) {
                    $pdo->exec("ALTER TABLE bank_transfers MODIFY COLUMN status ENUM('disponible','usado','devuelto') NOT NULL DEFAULT 'disponible'");
                }

                $pdo->beginTransaction();

                $stmtBt = $pdo->prepare("
                    SELECT id, sender_name, amount, status, raw_message
                    FROM bank_transfers
                    WHERE id = ?
                    FOR UPDATE
                ");
                $stmtBt->execute([$transferId]);
                $bt = $stmtBt->fetch(PDO::FETCH_ASSOC);

                if (!$bt) {
                    throw new RuntimeException("La transferencia #{$transferId} no existe.");
                }
                if (strtolower(trim((string)$bt['status'])) !== 'disponible') {
                    throw new RuntimeException("La transferencia #{$transferId} no está disponible (estado actual: {$bt['status']}). Si está asociada a una factura, anule primero la factura.");
                }

                $auditTag = "[DEVUELTA AL CLIENTE " . date('d/m/Y H:i') . " por {$userName}"
                    . ($refundNote !== '' ? " - {$refundNote}" : "") . "]";
                $newRawMessage = trim((string)($bt['raw_message'] ?? ''));
                $newRawMessage = ($newRawMessage !== '' ? $newRawMessage . ' ' : '') . $auditTag;

                $stmtUpd = $pdo->prepare("
                    UPDATE bank_transfers
                    SET status = 'devuelto', raw_message = ?
                    WHERE id = ? AND status = 'disponible'
                ");
                $stmtUpd->execute([$newRawMessage, $transferId]);

                if ($stmtUpd->rowCount() !== 1) {
                    throw new RuntimeException("No se pudo marcar la transferencia #{$transferId} como devuelta.");
                }

                $pdo->commit();

                $flashSuccess = "↩️ Transferencia #{$transferId} por $" . number_format((float)$bt['amount'], 0, ',', '.') . " ({$bt['sender_name']}) marcada como DEVUELTA AL CLIENTE y retirada del POS.";
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('refund_bank_transfer error: ' . $e->getMessage());
                $flashError = $e->getMessage();
            }
        }
    }
}

// =========================================================================
// PROCESAR VINCULACIÓN TARDÍA DE TRANSFERENCIA (< 1 HORA) A FACTURA EN EFECTIVO
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form_action'] ?? '') === 'link_late_transfer') {
    if (!verifyReportCsrf($_POST['csrf_token'] ?? '')) {
        $flashError = 'Token de seguridad inválido (CSRF). Recargue la página e intente de nuevo.';
    } else {
        $transferId = (int)($_POST['transfer_id'] ?? 0);
        $orderId    = (int)($_POST['order_id'] ?? 0);

        if ($transferId <= 0 || $orderId <= 0) {
            $flashError = 'Debe seleccionar una transferencia y una factura válidas.';
        } else {
            try {
                $pdo->beginTransaction();

                // 1. Bloquear transferencia y validar estrictamente estado 'disponible' y antigüedad <= 1 hora
                $stmtBt = $pdo->prepare("
                    SELECT id, sender_name, amount, transfer_time, created_at
                    FROM bank_transfers
                    WHERE id = ?
                      AND status = 'disponible'
                      AND created_at >= (NOW() - INTERVAL 1 HOUR)
                    FOR UPDATE
                ");
                $stmtBt->execute([$transferId]);
                $bt = $stmtBt->fetch(PDO::FETCH_ASSOC);

                if (!$bt) {
                    throw new RuntimeException("La transferencia #{$transferId} ya fue usada, devuelta, no existe o superó el límite máximo de 1 hora desde su llegada.");
                }

                $btAmount = (float)$bt['amount'];
                if ($btAmount <= 0) {
                    throw new RuntimeException("El monto de la transferencia #{$transferId} no es válido.");
                }

                // 2. Validar factura destino en la sucursal activa
                $stmtOrd = $pdo->prepare("
                    SELECT id, branch_id, total, customer_name, status
                    FROM orders
                    WHERE id = ?
                    FOR UPDATE
                ");
                $stmtOrd->execute([$orderId]);
                $order = $stmtOrd->fetch(PDO::FETCH_ASSOC);

                if (!$order) {
                    throw new RuntimeException("La factura #{$orderId} no existe.");
                }
                if ($currentBranchId > 0 && (int)$order['branch_id'] !== $currentBranchId) {
                    throw new RuntimeException("La factura #{$orderId} pertenece a otra sucursal.");
                }
                if (strtolower((string)$order['status']) !== 'completado') {
                    throw new RuntimeException("La factura #{$orderId} no está en estado completado.");
                }

                $orderTotal = (float)$order['total'];

                // 3. Buscar pagos en efectivo activos en esa factura
                $stmtPay = $pdo->prepare("
                    SELECT id, amount, cash_received, change_given
                    FROM payments
                    WHERE order_id = ?
                      AND LOWER(method) = 'efectivo'
                      AND status = 'completado'
                    ORDER BY amount DESC, id ASC
                    FOR UPDATE
                ");
                $stmtPay->execute([$orderId]);
                $cashPayments = $stmtPay->fetchAll(PDO::FETCH_ASSOC);

                $totalCashNet = 0.0;
                foreach ($cashPayments as $cp) {
                    $totalCashNet += (float)$cp['amount'];
                }

                if ($totalCashNet <= 0) {
                    throw new RuntimeException("La factura #{$orderId} no tiene pagos en efectivo disponibles para reemplazar por transferencia.");
                }

                // Permitir margen de pico hasta +$5.000 igual que en el POS (Opción A)
                if ($btAmount > ($totalCashNet + 5000)) {
                    throw new RuntimeException(
                        "La transferencia ($" . number_format($btAmount, 0, ',', '.') . ") supera por más de $5.000 el efectivo cobrado en la factura #" . $orderId . " ($" . number_format($totalCashNet, 0, ',', '.') . ")."
                    );
                }

                // 4. Descontar / convertir el efectivo en Pago Virtual
                $toReplaceFromCash = min($btAmount, $totalCashNet);
                $picoChangeGiven   = max(0.0, $btAmount - $totalCashNet);
                $remainingToDeduct = $toReplaceFromCash;

                foreach ($cashPayments as $cp) {
                    if ($remainingToDeduct <= 0.001) break;

                    $payId     = (int)$cp['id'];
                    $payAmount = (float)$cp['amount'];

                    if ($payAmount <= ($remainingToDeduct + 0.001)) {
                        $stmtDel = $pdo->prepare("DELETE FROM payments WHERE id = ?");
                        $stmtDel->execute([$payId]);
                        $remainingToDeduct -= $payAmount;
                    } else {
                        $newCashAmount = $payAmount - $remainingToDeduct;
                        $stmtUpd = $pdo->prepare("
                            UPDATE payments
                            SET amount = ?, cash_received = ?, change_given = 0
                            WHERE id = ?
                        ");
                        $stmtUpd->execute([$newCashAmount, $newCashAmount, $payId]);
                        $remainingToDeduct = 0;
                    }
                }

                // 5. Insertar el pago virtual con trazabilidad auditada
                $refText = "BT#{$transferId} [Tardía] - {$bt['sender_name']} ({$bt['transfer_time']})";
                if ($picoChangeGiven > 0) {
                    $refText .= " | Vuelto efectivo: $" . number_format($picoChangeGiven, 0, ',', '.');
                }
                $refText = mb_substr($refText, 0, 255, 'UTF-8');

                $stmtInsPay = $pdo->prepare("
                    INSERT INTO payments
                    (order_id, amount, method, reference, status, created_at, cash_received, change_given, user_id)
                    VALUES (?, ?, 'Pago Virtual', ?, 'completado', NOW(), ?, ?, ?)
                ");
                $stmtInsPay->execute([
                    $orderId,
                    $toReplaceFromCash,
                    $refText,
                    $btAmount,
                    $picoChangeGiven,
                    $userId ?: null
                ]);

                // 6. Verificación de integridad contable: el total pagado debe seguir cuadrando con el total de la factura
                $stmtSumVerify = $pdo->prepare("
                    SELECT COALESCE(SUM(amount), 0)
                    FROM payments
                    WHERE order_id = ? AND status = 'completado'
                ");
                $stmtSumVerify->execute([$orderId]);
                $verifiedPaidTotal = (float)$stmtSumVerify->fetchColumn();

                if (abs($verifiedPaidTotal - $orderTotal) > 0.05) {
                    throw new RuntimeException("Error de integridad contable: el total de pagos tras el ajuste no coincide con el total de la factura #{$orderId}.");
                }

                // 7. Marcar transferencia como 'usado' y reclamarla para esta sucursal
                if ($hasBranchIdColumn) {
                    $stmtMark = $pdo->prepare("
                        UPDATE bank_transfers
                        SET status = 'usado', order_id = ?, branch_id = ?
                        WHERE id = ? AND status = 'disponible'
                    ");
                    $stmtMark->execute([$orderId, (int)$order['branch_id'], $transferId]);
                } else {
                    $stmtMark = $pdo->prepare("
                        UPDATE bank_transfers
                        SET status = 'usado', order_id = ?
                        WHERE id = ? AND status = 'disponible'
                    ");
                    $stmtMark->execute([$orderId, $transferId]);
                }

                if ($stmtMark->rowCount() !== 1) {
                    throw new RuntimeException("No se pudo actualizar el estado de la transferencia #{$transferId}.");
                }

                $pdo->commit();

                $msgExtra = $picoChangeGiven > 0
                    ? " (Se registró vuelto de $" . number_format($picoChangeGiven, 0, ',', '.') . " en efectivo)."
                    : " (Se ajustó el efectivo de la caja automáticamente).";
                $flashSuccess = "✅ Transferencia #{$transferId} por $" . number_format($btAmount, 0, ',', '.') . " vinculada exitosamente a la Factura #{$orderId}{$msgExtra}";
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('link_late_transfer error: ' . $e->getMessage());
                $flashError = $e->getMessage();
            }
        }
    }
}

// Obtener lista de sucursales si existe la tabla
$branchesList = [];
if ($hasBranchesTable) {
    try {
        if ($isAdmin) {
            $branchesList = $pdo->query("SELECT id, name FROM branches ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);
        } elseif ($currentBranchId > 0) {
            $stmtBr = $pdo->prepare("SELECT id, name FROM branches WHERE id = ? LIMIT 1");
            $stmtBr->execute([$currentBranchId]);
            $branchesList = $stmtBr->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Throwable $e) {}
}

// Filtros por defecto: HOY
$today = date('Y-m-d');
$dateFrom     = trim($_GET['date_from'] ?? $today);
$dateTo       = trim($_GET['date_to'] ?? $today);
$statusFilter = trim($_GET['status'] ?? 'all'); // all, usado, disponible, devuelto
$branchFilter = trim($_GET['branch_id'] ?? ($isAdmin ? 'all' : (string)$currentBranchId));
$searchQuery  = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80, 'UTF-8');

if (!DateTime::createFromFormat('Y-m-d', $dateFrom)) $dateFrom = $today;
if (!DateTime::createFromFormat('Y-m-d', $dateTo))   $dateTo = $today;

// Construir consulta dinámica con filtros y aislamiento por sucursal para cajeros
$where = ["DATE(bt.created_at) BETWEEN ? AND ?"];
$params = [$dateFrom, $dateTo];

if ($statusFilter === 'usado') {
    $where[] = "bt.status = 'usado'";
} elseif ($statusFilter === 'disponible') {
    $where[] = "bt.status = 'disponible'";
} elseif ($statusFilter === 'devuelto') {
    $where[] = "bt.status = 'devuelto'";
}

if ($hasBranchIdColumn) {
    if ($isAdmin) {
        if ($branchFilter !== 'all') {
            if ($branchFilter === 'unassigned') {
                $where[] = "bt.branch_id IS NULL";
            } elseif (ctype_digit($branchFilter)) {
                $where[] = "bt.branch_id = ?";
                $params[] = (int)$branchFilter;
            }
        }
    } else {
        // Cajero: solo puede ver su sucursal activa o transferencias disponibles sin reclamar aún
        if ($branchFilter === 'unassigned') {
            $where[] = "bt.branch_id IS NULL";
        } elseif ($branchFilter === (string)$currentBranchId) {
            $where[] = "bt.branch_id = ?";
            $params[] = $currentBranchId;
        } else {
            $branchFilter = 'my_branch_and_unassigned';
            $where[] = "(bt.branch_id = ? OR bt.branch_id IS NULL)";
            $params[] = $currentBranchId;
        }
    }
}

if ($searchQuery !== '') {
    $escapedQ = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $searchQuery);
    $where[] = "(bt.sender_name LIKE ? ESCAPE '\\\\' OR bt.account_last4 LIKE ? ESCAPE '\\\\' OR bt.raw_message LIKE ? ESCAPE '\\\\' OR CAST(bt.order_id AS CHAR) LIKE ? ESCAPE '\\\\' OR o.customer_name LIKE ? ESCAPE '\\\\')";
    $like = "%{$escapedQ}%";
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$sqlWhere = implode(' AND ', $where);

// Armar JOINs con orders, payments, branches y users + cálculo exacto de minutos transcurridos
$selectCols = "
    bt.*,
    TIMESTAMPDIFF(MINUTE, bt.created_at, NOW()) AS minutes_elapsed,
    o.total AS order_total,
    o.customer_name AS order_customer,
    o.created_at AS order_created_at,
    p_exact.amount AS payment_applied_amount,
    p_exact.change_given AS payment_cash_change,
    (SELECT COUNT(*) FROM bank_transfers bt_cnt WHERE bt_cnt.order_id = bt.order_id AND bt.order_id IS NOT NULL) AS order_transfers_count,
    (SELECT COALESCE(SUM(bt_sum.amount), 0) FROM bank_transfers bt_sum WHERE bt_sum.order_id = bt.order_id AND bt.order_id IS NOT NULL) AS order_transfers_total
";
$joins = "
    LEFT JOIN orders o ON o.id = bt.order_id
    LEFT JOIN payments p_exact ON p_exact.order_id = bt.order_id
        AND LOWER(p_exact.method) IN ('pago virtual', 'virtual')
        AND p_exact.reference LIKE CONCAT('BT#', bt.id, ' %')
";

if ($hasBranchesTable && $hasBranchIdColumn) {
    $selectCols .= ", COALESCE(b.name, b_ord.name) AS branch_name";
    $joins .= " LEFT JOIN branches b ON b.id = bt.branch_id LEFT JOIN branches b_ord ON b_ord.id = o.branch_id";
} elseif ($hasBranchesTable) {
    $selectCols .= ", b_ord.name AS branch_name";
    $joins .= " LEFT JOIN branches b_ord ON b_ord.id = o.branch_id";
} else {
    $selectCols .= ", NULL AS branch_name";
}

if ($hasUsersTable) {
    $selectCols .= ", u.name AS cashier_name";
    $joins .= " LEFT JOIN users u ON u.id = o.user_id";
} else {
    $selectCols .= ", NULL AS cashier_name";
}

$sql = "
    SELECT {$selectCols}
    FROM bank_transfers bt
    {$joins}
    WHERE {$sqlWhere}
    ORDER BY bt.created_at DESC, bt.id DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$transfers = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Calcular KPIs y agrupación diaria
$totalRecibidoMonto    = 0.0;
$totalUsadoMonto       = 0.0;
$totalAplicadoVenta    = 0.0;
$totalVueltoEfectivo   = 0.0;
$totalDispMonto        = 0.0;
$totalDevueltoMonto    = 0.0;
$countTotal            = count($transfers);
$countUsado            = 0;
$countDisp             = 0;
$countDevuelto         = 0;
$countConVuelto        = 0;
$dailySummary          = [];

foreach ($transfers as &$tr) {
    $amt = (float)$tr['amount'];
    $st  = strtolower(trim($tr['status'] ?? 'disponible'));
    $dayKey = date('Y-m-d', strtotime($tr['created_at']));

    $cashChangePico = 0.0;
    $appliedToSale  = $amt;

    if ($st === 'usado') {
        if ($tr['payment_cash_change'] !== null) {
            $cashChangePico = max(0, (float)$tr['payment_cash_change']);
            $appliedToSale  = max(0, (float)$tr['payment_applied_amount']);
        } else {
            $ordTotal = (float)($tr['order_total'] ?? 0);
            $ordTrCount = (int)($tr['order_transfers_count'] ?? 1);
            if ($ordTrCount === 1 && $ordTotal > 0 && $amt > ($ordTotal + 0.01)) {
                $cashChangePico = $amt - $ordTotal;
                $appliedToSale  = $ordTotal;
            }
        }
    }

    $tr['_applied_to_sale']  = $appliedToSale;
    $tr['_cash_change_pico'] = $cashChangePico;

    if (!isset($dailySummary[$dayKey])) {
        $dailySummary[$dayKey] = [
            'date' => $dayKey,
            'usado_amt' => 0,
            'disp_amt' => 0,
            'dev_amt' => 0,
            'total_amt' => 0,
            'count' => 0
        ];
    }

    $totalRecibidoMonto += $amt;
    $dailySummary[$dayKey]['total_amt'] += $amt;
    $dailySummary[$dayKey]['count']++;

    if ($st === 'usado') {
        $totalUsadoMonto += $amt;
        $totalAplicadoVenta += $appliedToSale;
        $totalVueltoEfectivo += $cashChangePico;
        $countUsado++;
        if ($cashChangePico > 0.01) {
            $countConVuelto++;
        }
        $dailySummary[$dayKey]['usado_amt'] += $amt;
    } elseif ($st === 'devuelto') {
        $totalDevueltoMonto += $amt;
        $countDevuelto++;
        $dailySummary[$dayKey]['dev_amt'] += $amt;
    } else {
        $totalDispMonto += $amt;
        $countDisp++;
        $dailySummary[$dayKey]['disp_amt'] += $amt;
    }
}
unset($tr);

ksort($dailySummary);
$maxDailyAmount = 1;
foreach ($dailySummary as $d) {
    if ($d['total_amt'] > $maxDailyAmount) {
        $maxDailyAmount = $d['total_amt'];
    }
}

// ==========================================
// EXPORTAR A EXCEL (CSV) PARA CUADRE / CONTABILIDAD
// ==========================================
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $filename = "reporte_transferencias_{$dateFrom}_a_{$dateTo}.csv";
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));

    $headers = [
        'ID SMS',
        'FECHA REGISTRO',
        'HORA BANCO',
        'REMITENTE',
        'CUENTA (4 DIG)',
        'MONTO BANCO (SMS)',
        'APLICADO A FACTURA',
        'VUELTO EFECTIVO (PICO)',
        'ESTADO',
        'SUCURSAL',
        'FACTURA / ORDEN',
        'TRANSF. EN FACTURA',
        'TOTAL FACTURA',
        'CLIENTE FACTURA',
        'CAJERO',
        'MENSAJE SMS ORIGINAL'
    ];
    fputcsv($out, $headers, ';');

    foreach ($transfers as $tr) {
        $st = strtolower(trim($tr['status'] ?? 'disponible'));
        $branchLabel = !empty($tr['branch_name'])
            ? $tr['branch_name']
            : (!empty($tr['branch_id']) ? 'Sucursal #' . $tr['branch_id'] : 'Sin asignar');

        if ($st === 'usado') {
            $estadoLabel = 'APLICADA A VENTA';
        } elseif ($st === 'devuelto') {
            $estadoLabel = 'DEVUELTA AL CLIENTE';
        } else {
            $estadoLabel = 'DISPONIBLE / PENDIENTE';
        }

        $row = [
            $tr['id'],
            date('d/m/Y H:i:s', strtotime($tr['created_at'])),
            $tr['transfer_time'] ?? '',
            $tr['sender_name'] ?? '',
            $tr['account_last4'] ?? '',
            number_format((float)$tr['amount'], 2, ',', ''),
            $st === 'usado' ? number_format((float)$tr['_applied_to_sale'], 2, ',', '') : '0,00',
            $st === 'usado' ? number_format((float)$tr['_cash_change_pico'], 2, ',', '') : '0,00',
            $estadoLabel,
            $branchLabel,
            !empty($tr['order_id']) ? '#' . $tr['order_id'] : '—',
            !empty($tr['order_id']) ? (int)($tr['order_transfers_count'] ?? 1) : 0,
            !empty($tr['order_total']) ? number_format((float)$tr['order_total'], 2, ',', '') : '0,00',
            $tr['order_customer'] ?? '—',
            $tr['cashier_name'] ?? '—',
            preg_replace('/\s+/', ' ', trim($tr['raw_message'] ?? ''))
        ];
        fputcsv($out, $row, ';');
    }

    fputcsv($out, [], ';');
    fputcsv($out, ['RESUMEN DE TRANSFERENCIAS', "$dateFrom al $dateTo"], ';');
    fputcsv($out, ['TOTAL INGRESADO EN BANCO (SMS)', number_format($totalRecibidoMonto, 2, ',', '')], ';');
    fputcsv($out, ['TOTAL APLICADO EN VENTAS POS', number_format($totalAplicadoVenta, 2, ',', '')], ';');
    fputcsv($out, ['TOTAL VUELTOS ENTREGADOS EN EFECTIVO (PICOS)', number_format($totalVueltoEfectivo, 2, ',', '')], ';');
    fputcsv($out, ['TOTAL DEVUELTAS AL CLIENTE', number_format($totalDevueltoMonto, 2, ',', '')], ';');
    fputcsv($out, ['TOTAL PENDIENTES / SIN USAR', number_format($totalDispMonto, 2, ',', '')], ';');
    fputcsv($out, ['CANTIDAD DE OPERACIONES', $countTotal], ';');

    fclose($out);
    exit;
}
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Reporte y Validación de Transferencias Bancarias</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
  body { font-family: Arial, Helvetica, sans-serif; background: #f4f6f9; color: #222; margin: 0; padding: 0; }
  header { background: #0B2545; padding: 16px 24px; color: #fff; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; }
  header h2 { margin: 0; font-size: 20px; }
  header a { color: #EEB902; text-decoration: none; font-weight: 600; font-size: 13px; margin-left: 14px; }
  .container { max-width: 1520px; margin: 18px auto; padding: 0 16px; }
  .card { background: #fff; padding: 18px; border-radius: 8px; box-shadow: 0 4px 14px rgba(0,0,0,.06); margin-bottom: 20px; }
  h3 { margin-top: 0; color: #0B2545; border-bottom: 2px solid #f1f5f9; padding-bottom: 8px; }

  .alert-success { background: #dcfce7; border: 1px solid #86efac; color: #166534; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-weight: bold; }
  .alert-error { background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-weight: bold; }

  /* Filtros */
  .filter-bar { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; }
  .filter-group { min-width: 155px; flex: 1; max-width: 220px; }
  .filter-group.search-group { max-width: 280px; flex: 1.5; }
  label { display: block; font-size: 11px; font-weight: 700; color: #475569; margin-bottom: 4px; text-transform: uppercase; }
  input[type="date"], input[type="text"], select { width: 100%; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 14px; box-sizing: border-box; }

  .btn { display: inline-block; padding: 9px 15px; border-radius: 6px; border: 0; cursor: pointer; font-weight: 700; text-decoration: none; font-size: 13px; }
  .btn-primary { background: #0B2545; color: #fff; }
  .btn-success { background: #059669; color: #fff; }
  .btn-danger { background: #dc2626; color: #fff; }
  .btn-danger:hover { background: #b91c1c; }
  .btn-outline { background: #e2e8f0; color: #1e293b; font-size: 12px; padding: 6px 10px; }
  .btn-outline:hover { background: #cbd5e1; }
  .btn-print { background: #475569; color: #fff; }

  /* Botones de acción en fila */
  .btn-link-late { background: #0284c7; color: #fff; border: none; border-radius: 5px; padding: 5px 9px; font-size: 11px; font-weight: 700; cursor: pointer; display: inline-block; margin-top: 4px; }
  .btn-link-late:hover { background: #0369a1; }
  .btn-refund-bt { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; border-radius: 5px; padding: 4px 8px; font-size: 11px; font-weight: 700; cursor: pointer; display: inline-block; margin-top: 4px; }
  .btn-refund-bt:hover { background: #fecaca; }
  .badge-expired { background: #f1f5f9; color: #64748b; border: 1px solid #cbd5e1; padding: 2px 7px; border-radius: 5px; font-size: 10px; font-weight: 700; display: inline-block; margin-top: 4px; }

  /* Tarjetas KPI */
  .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 14px; margin-bottom: 20px; }
  .kpi-card { background: #fff; padding: 16px; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,.05); border-left: 5px solid #0B2545; }
  .kpi-card.total-rec { border-left-color: #0284c7; background: #f0f9ff; }
  .kpi-card.usadas { border-left-color: #059669; background: #f0fdf4; }
  .kpi-card.vueltos { border-left-color: #dc2626; background: #fef2f2; }
  .kpi-card.disponibles { border-left-color: #d97706; background: #fffbeb; }
  .kpi-card.devueltas { border-left-color: #7c3aed; background: #f5f3ff; }
  .kpi-title { font-size: 11px; font-weight: 800; color: #64748b; text-transform: uppercase; }
  .kpi-value { font-size: 22px; font-weight: 800; color: #0B2545; margin: 6px 0 4px 0; }
  .kpi-card.total-rec .kpi-value { color: #0369a1; }
  .kpi-card.usadas .kpi-value { color: #059669; }
  .kpi-card.vueltos .kpi-value { color: #dc2626; }
  .kpi-card.disponibles .kpi-value { color: #b45309; }
  .kpi-card.devueltas .kpi-value { color: #6d28d9; }
  .kpi-sub { font-size: 12px; color: #64748b; }

  /* Gráfico visual de barras por día */
  .chart-wrap { display: flex; align-items: flex-end; gap: 8px; height: 150px; padding: 14px 8px 6px 8px; border-bottom: 2px solid #cbd5e1; overflow-x: auto; }
  .bar-col { flex: 1; min-width: 34px; max-width: 65px; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; height: 100%; }
  .bar-stack { width: 100%; max-width: 34px; display: flex; flex-direction: column-reverse; border-radius: 4px 4px 0 0; overflow: hidden; min-height: 4px; }
  .bar-usado { background: #10b981; width: 100%; transition: height .3s; }
  .bar-disp { background: #f59e0b; width: 100%; transition: height .3s; }
  .bar-dev { background: #8b5cf6; width: 100%; transition: height .3s; }
  .bar-lbl { font-size: 11px; font-weight: 700; color: #475569; margin-top: 6px; }
  .chart-legend { display: flex; gap: 16px; font-size: 12px; color: #475569; margin-top: 10px; flex-wrap: wrap; }
  .legend-dot { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-right: 5px; }

  /* Tabla Contable y Operativa */
  .table-responsive { overflow-x: auto; }
  .report-table { width: 100%; border-collapse: collapse; font-size: 13px; white-space: nowrap; }
  .report-table th, .report-table td { border: 1px solid #cbd5e1; padding: 8px 10px; text-align: left; }
  .report-table th { background: #0B2545; color: #fff; font-weight: 700; text-align: center; }
  .report-table td.num { text-align: right; font-weight: 700; }
  .report-table td.center { text-align: center; }
  .report-table tr:hover td { background: #f1f5f9; }
  .report-table tr.row-pending td { background: #fffbeb; }
  .report-table tr.row-pending:hover td { background: #fef3c7; }
  .report-table tr.row-refunded td { background: #f5f3ff; color: #4c1d95; }
  .report-table tr.row-refunded:hover td { background: #ede9fe; }
  .report-table tfoot td { background: #e2e8f0; font-weight: 800; color: #0B2545; border-top: 2px solid #0B2545; }

  .badge-usado { background: #dcfce7; color: #166534; padding: 3px 8px; border-radius: 12px; font-weight: 700; font-size: 11px; display: inline-block; }
  .badge-disp { background: #fef3c7; color: #92400e; border: 1px solid #fcd34d; padding: 3px 8px; border-radius: 12px; font-weight: 700; font-size: 11px; display: inline-block; }
  .badge-devuelto { background: #ede9fe; color: #5b21b6; border: 1px solid #c4b5fd; padding: 3px 8px; border-radius: 12px; font-weight: 700; font-size: 11px; display: inline-block; }
  .badge-branch { background: #e0f2fe; color: #075985; padding: 3px 8px; border-radius: 6px; font-weight: 700; font-size: 11px; }
  .badge-multi { background: #ede9fe; color: #5b21b6; border: 1px solid #c4b5fd; padding: 2px 6px; border-radius: 4px; font-weight: 700; font-size: 10px; display: inline-block; margin-top: 3px; }
  .order-link { background: #0B2545; color: #fff; padding: 3px 8px; border-radius: 4px; text-decoration: none; font-weight: 700; font-size: 12px; display: inline-block; }
  .order-link:hover { background: #1e3a8a; }
  .sms-preview { max-width: 280px; white-space: normal; font-size: 11px; color: #475569; line-height: 1.3; }
  .amount-diff { font-size: 11px; color: #0284c7; display: block; font-weight: 600; margin-top: 2px; }
  .amount-pico { font-size: 11px; color: #dc2626; display: block; font-weight: 700; margin-top: 2px; }

  /* MODALES */
  .modal-overlay { position: fixed; top: 0; left: 0; width: 100vw; height: 100vh; background: rgba(0,0,0,0.55); z-index: 3000; display: none; align-items: center; justify-content: center; }
  .modal-box { background: #fff; padding: 22px; border-radius: 10px; width: 480px; max-width: 94vw; box-shadow: 0 12px 30px rgba(0,0,0,0.25); }
  .modal-box h3 { margin-top: 0; margin-bottom: 10px; color: #0B2545; font-size: 18px; }
  .bt-summary-box { background: #f0f9ff; border: 1px solid #bae6fd; padding: 10px 12px; border-radius: 6px; font-size: 13px; color: #0369a1; margin-bottom: 12px; }
  .bt-refund-box { background: #fef2f2; border: 1px solid #fecaca; padding: 10px 12px; border-radius: 6px; font-size: 13px; color: #991b1b; margin-bottom: 12px; }
  .order-search-list { max-height: 240px; overflow-y: auto; border: 1px solid #cbd5e1; border-radius: 6px; margin-top: 8px; }
  .order-option-item { padding: 10px 12px; border-bottom: 1px solid #e2e8f0; display: flex; justify-content: space-between; align-items: center; gap: 10px; font-size: 13px; }
  .order-option-item:last-child { border-bottom: none; }
  .order-option-item:hover { background: #f8fafc; }
  .btn-confirm-link { background: #059669; color: #fff; border: none; border-radius: 5px; padding: 6px 12px; font-size: 12px; font-weight: 700; cursor: pointer; white-space: nowrap; }
  .btn-confirm-link:hover { background: #047857; }

  @media print {
    .no-print { display: none !important; }
    body { background: #fff; }
    .card, .kpi-card { box-shadow: none; border: 1px solid #ccc; }
  }
</style>
</head>
<body>

<header class="no-print">
  <div>
    <h2>Reporte y Validación de Transferencias Bancarias</h2>
    <small style="opacity:.85;">Sucursal Activa: <?= htmlspecialchars($currentBranchName) ?> | Auditoría de Pagos Virtuales (SMS)</small>
  </div>
  <div>
    <a href="pos.php?mode=tactil">🛒 Volver al POS</a>
    <a href="invoices_list.php">🧾 Facturas</a>
    <a href="caja.php">💰 Caja</a>
    <?php if ($isAdmin): ?>
      <a href="/mi_tienda/admin/dashboard.php">← Dashboard</a>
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

  <!-- BARRA DE FILTROS Y ATAJOS DE FECHA -->
  <div class="card no-print">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px; margin-bottom:12px;">
      <strong style="color:#0B2545;">Filtrar Movimientos Bancarios:</strong>
      <div style="display:flex; gap:6px; flex-wrap:wrap;">
        <a href="?date_from=<?= date('Y-m-d') ?>&date_to=<?= date('Y-m-d') ?>" class="btn btn-outline">Hoy</a>
        <a href="?date_from=<?= date('Y-m-d', strtotime('-1 day')) ?>&date_to=<?= date('Y-m-d', strtotime('-1 day')) ?>" class="btn btn-outline">Ayer</a>
        <a href="?date_from=<?= date('Y-m-d', strtotime('monday this week')) ?>&date_to=<?= date('Y-m-d') ?>" class="btn btn-outline">Esta Semana</a>
        <a href="?date_from=<?= date('Y-m-01') ?>&date_to=<?= date('Y-m-t') ?>" class="btn btn-outline">Este Mes</a>
      </div>
    </div>

    <form method="GET" class="filter-bar">
      <div class="filter-group">
        <label>Desde:</label>
        <input type="date" name="date_from" value="<?= htmlspecialchars($dateFrom) ?>" required>
      </div>
      <div class="filter-group">
        <label>Hasta:</label>
        <input type="date" name="date_to" value="<?= htmlspecialchars($dateTo) ?>" required>
      </div>
      <div class="filter-group">
        <label>Estado en POS:</label>
        <select name="status">
          <option value="all" <?= $statusFilter === 'all' ? 'selected' : '' ?>>Todos los estados</option>
          <option value="usado" <?= $statusFilter === 'usado' ? 'selected' : '' ?>>✅ Aplicadas a Venta (Usadas)</option>
          <option value="disponible" <?= $statusFilter === 'disponible' ? 'selected' : '' ?>>⏳ Sin Usar / Pendientes</option>
          <option value="devuelto" <?= $statusFilter === 'devuelto' ? 'selected' : '' ?>>↩️ Devueltas al Cliente</option>
        </select>
      </div>
      <?php if ($hasBranchIdColumn && !empty($branchesList)): ?>
      <div class="filter-group">
        <label>Sucursal:</label>
        <select name="branch_id">
          <?php if ($isAdmin): ?>
            <option value="all" <?= $branchFilter === 'all' ? 'selected' : '' ?>>Todas las sucursales</option>
          <?php else: ?>
            <option value="my_branch_and_unassigned" <?= $branchFilter === 'my_branch_and_unassigned' ? 'selected' : '' ?>>Mi sucursal + Sin reclamar</option>
          <?php endif; ?>
          <?php foreach ($branchesList as $br): ?>
            <option value="<?= (int)$br['id'] ?>" <?= $branchFilter === (string)$br['id'] ? 'selected' : '' ?>>
              <?= htmlspecialchars($br['name']) ?>
            </option>
          <?php endforeach; ?>
          <option value="unassigned" <?= $branchFilter === 'unassigned' ? 'selected' : '' ?>>Sin reclamar</option>
        </select>
      </div>
      <?php endif; ?>
      <div class="filter-group search-group">
        <label>Buscar (Remitente / Factura / Cliente):</label>
        <input type="text" name="q" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Ej: Yamel, 145, 7573...">
      </div>
      <div style="display:flex; gap:6px; flex-wrap:wrap;">
        <button type="submit" class="btn btn-primary">🔍 Consultar</button>
        <a href="?date_from=<?= urlencode($dateFrom) ?>&date_to=<?= urlencode($dateTo) ?>&status=<?= urlencode($statusFilter) ?>&branch_id=<?= urlencode($branchFilter) ?>&q=<?= urlencode($searchQuery) ?>&export=csv" class="btn btn-success">📥 Excel (CSV)</a>
        <button type="button" onclick="window.print()" class="btn btn-print">🖨️ Imprimir</button>
      </div>
    </form>
  </div>

  <!-- TARJETAS RESUMEN PARA VALIDACIÓN DEL CAJERO Y ADMINISTRADOR -->
  <div class="kpi-grid">
    <div class="kpi-card total-rec">
      <div class="kpi-title">Total Recibido en Banco (SMS)</div>
      <div class="kpi-value">$<?= number_format($totalRecibidoMonto, 0, ',', '.') ?></div>
      <div class="kpi-sub"><?= $countTotal ?> transferencia(s) ingresada(s)</div>
    </div>

    <div class="kpi-card usadas">
      <div class="kpi-title">Aplicado a Ventas POS</div>
      <div class="kpi-value">$<?= number_format($totalAplicadoVenta, 0, ',', '.') ?></div>
      <div class="kpi-sub">De $<?= number_format($totalUsadoMonto, 0, ',', '.') ?> en <?= $countUsado ?> transf. usadas</div>
    </div>

    <div class="kpi-card vueltos">
      <div class="kpi-title">Vuelto en Efectivo (Picos)</div>
      <div class="kpi-value">$<?= number_format($totalVueltoEfectivo, 0, ',', '.') ?></div>
      <div class="kpi-sub">Entregado de gaveta en <?= $countConVuelto ?> venta(s)</div>
    </div>

    <div class="kpi-card disponibles">
      <div class="kpi-title">Disponibles / Sin Cobrar en POS</div>
      <div class="kpi-value">$<?= number_format($totalDispMonto, 0, ',', '.') ?></div>
      <div class="kpi-sub"><?= $countDisp ?> movimiento(s) aún sin cruzar</div>
    </div>

    <div class="kpi-card devueltas">
      <div class="kpi-title">Devueltas al Cliente</div>
      <div class="kpi-value">$<?= number_format($totalDevueltoMonto, 0, ',', '.') ?></div>
      <div class="kpi-sub"><?= $countDevuelto ?> reintegro(s) fuera del POS</div>
    </div>
  </div>

  <!-- GRÁFICO RÁPIDO POR DÍAS -->
  <?php if (!empty($dailySummary)): ?>
    <div class="card no-print">
      <h3>📊 Transferencias por Día (<?= date('d/m/Y', strtotime($dateFrom)) ?> al <?= date('d/m/Y', strtotime($dateTo)) ?>)</h3>
      <div class="chart-wrap">
        <?php foreach ($dailySummary as $day):
          $pctTotal = min(100, max(8, round(($day['total_amt'] / $maxDailyAmount) * 100)));
          $usadoShare = $day['total_amt'] > 0 ? round(($day['usado_amt'] / $day['total_amt']) * 100) : 0;
          $devShare   = $day['total_amt'] > 0 ? round(($day['dev_amt'] / $day['total_amt']) * 100) : 0;
          $dispShare  = max(0, 100 - $usadoShare - $devShare);
          $tooltip = date('d/m/Y', strtotime($day['date'])) . ': Total $' . number_format($day['total_amt'], 0, ',', '.') . ' (' . $day['count'] . ' mov.)';
        ?>
          <div class="bar-col" title="<?= htmlspecialchars($tooltip) ?>">
            <div class="bar-stack" style="height: <?= $pctTotal ?>%;">
              <?php if ($usadoShare > 0): ?>
                <div class="bar-usado" style="height: <?= $usadoShare ?>%;"></div>
              <?php endif; ?>
              <?php if ($devShare > 0): ?>
                <div class="bar-dev" style="height: <?= $devShare ?>%;"></div>
              <?php endif; ?>
              <?php if ($dispShare > 0): ?>
                <div class="bar-disp" style="height: <?= $dispShare ?>%;"></div>
              <?php endif; ?>
            </div>
            <div class="bar-lbl"><?= date('d/m', strtotime($day['date'])) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="chart-legend">
        <span><i class="legend-dot" style="background:#10b981;"></i>Aplicadas en venta (POS)</span>
        <span><i class="legend-dot" style="background:#8b5cf6;"></i>Devueltas al cliente</span>
        <span><i class="legend-dot" style="background:#f59e0b;"></i>Disponibles / Sin cruzar</span>
      </div>
    </div>
  <?php endif; ?>

  <!-- TABLA DETALLADA DE AUDITORÍA Y VALIDACIÓN -->
  <div class="card">
    <h3>🧾 Detalle de Transferencias Bancarias (<?= date('d/m/Y', strtotime($dateFrom)) ?> al <?= date('d/m/Y', strtotime($dateTo)) ?>)</h3>
    <div class="table-responsive">
      <table class="report-table">
        <thead>
          <tr>
            <th>ID</th>
            <th>FECHA / HORA</th>
            <th>REMITENTE (QUIEN ENVÍA)</th>
            <th>CUENTA</th>
            <th>MONTO BANCO</th>
            <th>APLICADO / VUELTO</th>
            <th>ESTADO / ACCIÓN</th>
            <th>SUCURSAL</th>
            <th>FACTURA / ORDEN</th>
            <th>CLIENTE VENTA</th>
            <th>CAJERO</th>
            <th>DETALLE SMS BANCO</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($transfers)): ?>
            <tr>
              <td colspan="12" style="text-align:center; padding:24px; color:#64748b;">
                No se encontraron transferencias bancarias con los filtros seleccionados.
              </td>
            </tr>
          <?php else: ?>
            <?php foreach ($transfers as $tr):
              $st = strtolower(trim($tr['status'] ?? 'disponible'));
              $isUsed     = ($st === 'usado');
              $isRefunded = ($st === 'devuelto');
              $isAvail    = (!$isUsed && !$isRefunded);

              $amt = (float)$tr['amount'];
              $appliedAmt = (float)$tr['_applied_to_sale'];
              $picoChange = (float)$tr['_cash_change_pico'];
              $orderTotal = isset($tr['order_total']) ? (float)$tr['order_total'] : 0;
              $orderTrCount = (int)($tr['order_transfers_count'] ?? 1);
              $orderTrTotal = (float)($tr['order_transfers_total'] ?? $amt);

              // Regla estricta: solo vincular transferencias disponibles con menos de 60 minutos (1 hora)
              $minutesElapsed = (int)($tr['minutes_elapsed'] ?? 999);
              $canLateLink = ($isAvail && $minutesElapsed >= 0 && $minutesElapsed < 60 && $amt > 0);
              $remainingMins = max(0, 60 - $minutesElapsed);

              $isPartialWithCash = ($isUsed && $orderTotal > ($orderTrTotal + 1));

              $branchText = !empty($tr['branch_name'])
                  ? $tr['branch_name']
                  : (!empty($tr['branch_id']) ? 'Sucursal #' . (int)$tr['branch_id'] : '—');

              $rowClass = $isRefunded ? 'row-refunded' : ($isAvail ? 'row-pending' : '');
              $amountColor = $isUsed ? '#0369a1' : ($isRefunded ? '#6d28d9' : '#b45309');
            ?>
              <tr class="<?= $rowClass ?>">
                <td class="center" style="font-weight:700; color:#475569;">#<?= (int)$tr['id'] ?></td>
                <td class="center">
                  <strong><?= date('d/m/Y', strtotime($tr['created_at'])) ?></strong><br>
                  <small style="color:#64748b;"><?= htmlspecialchars($tr['transfer_time'] ?: date('H:i:s', strtotime($tr['created_at']))) ?></small>
                </td>
                <td style="font-weight:700; color:#0f172a;">
                  <?= htmlspecialchars($tr['sender_name'] ?: 'Desconocido') ?>
                </td>
                <td class="center" style="font-family:monospace; font-size:13px;">
                  <?= !empty($tr['account_last4']) ? '*' . htmlspecialchars($tr['account_last4']) : '—' ?>
                </td>
                <td class="num" style="font-size:14px; color:<?= $amountColor ?>;">
                  $<?= number_format($amt, 0, ',', '.') ?>
                </td>
                <td class="num" style="font-size:13px;">
                  <?php if ($isUsed): ?>
                    <span style="color:#059669;">Venta: $<?= number_format($appliedAmt, 0, ',', '.') ?></span>
                    <?php if ($picoChange > 0.01): ?>
                      <span class="amount-pico" title="Excedente devuelto en efectivo desde la caja">💵 Vuelto caja: $<?= number_format($picoChange, 0, ',', '.') ?></span>
                    <?php endif; ?>
                    <?php if ($isPartialWithCash): ?>
                      <span class="amount-diff" title="El cliente completó la factura con otro método">+ Efectivo (Fact: $<?= number_format($orderTotal, 0, ',', '.') ?>)</span>
                    <?php endif; ?>
                  <?php elseif ($isRefunded): ?>
                    <span style="color:#6d28d9; font-size:11px;">Reintegrada</span>
                  <?php else: ?>
                    <span style="color:#94a3b8;">—</span>
                  <?php endif; ?>
                </td>
                <td class="center">
                  <?php if ($isUsed): ?>
                    <span class="badge-usado">✅ APLICADA</span>
                  <?php elseif ($isRefunded): ?>
                    <span class="badge-devuelto">↩️ DEVUELTA</span>
                  <?php else: ?>
                    <span class="badge-disp">⏳ DISPONIBLE</span>
                    <?php if ($canLateLink): ?>
                      <br>
                      <button type="button"
                              class="btn-link-late no-print"
                              onclick="openLateLinkModal(<?= (int)$tr['id'] ?>, '<?= htmlspecialchars(addslashes($tr['sender_name'] ?: 'Desconocido'), ENT_QUOTES) ?>', <?= $amt ?>, '<?= htmlspecialchars($tr['transfer_time'] ?: '', ENT_QUOTES) ?>', <?= $remainingMins ?>)">
                        🔗 Vincular (<?= $remainingMins ?>m)
                      </button>
                    <?php else: ?>
                      <br><span class="badge-expired" title="Superó el tiempo máximo de 1 hora para vinculación">⌛ Expirada (&gt;1h)</span>
                    <?php endif; ?>

                    <?php if ($isAdmin): ?>
                      <br>
                      <button type="button"
                              class="btn-refund-bt no-print"
                              onclick="openRefundModal(<?= (int)$tr['id'] ?>, '<?= htmlspecialchars(addslashes($tr['sender_name'] ?: 'Desconocido'), ENT_QUOTES) ?>', <?= $amt ?>, '<?= htmlspecialchars($tr['transfer_time'] ?: '', ENT_QUOTES) ?>')">
                        ↩️ Devolver
                      </button>
                    <?php endif; ?>
                  <?php endif; ?>
                </td>
                <td class="center">
                  <?php if ($branchText !== '—'): ?>
                    <span class="badge-branch"><?= htmlspecialchars($branchText) ?></span>
                  <?php else: ?>
                    <span style="color:#94a3b8; font-size:12px;">Sin reclamar</span>
                  <?php endif; ?>
                </td>
                <td class="center">
                  <?php if (!empty($tr['order_id'])): ?>
                    <a href="/mi_tienda/admin/invoice_print.php?order_id=<?= (int)$tr['order_id'] ?>" target="_blank" class="order-link" title="Ver o reimprimir factura">
                      🧾 #<?= (int)$tr['order_id'] ?>
                    </a>
                    <?php if ($orderTrCount > 1): ?>
                      <br><span class="badge-multi" title="Esta factura se pagó con <?= $orderTrCount ?> transferencias virtuales">🔗 <?= $orderTrCount ?> transf.</span>
                    <?php endif; ?>
                  <?php else: ?>
                    <span style="color:#94a3b8;">—</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?= !empty($tr['order_customer']) ? htmlspecialchars($tr['order_customer']) : '<span style="color:#94a3b8;">—</span>' ?>
                </td>
                <td>
                  <?= !empty($tr['cashier_name']) ? htmlspecialchars($tr['cashier_name']) : '<span style="color:#94a3b8;">—</span>' ?>
                </td>
                <td>
                  <div class="sms-preview"><?= htmlspecialchars($tr['raw_message'] ?? '') ?></div>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
        <?php if (!empty($transfers)): ?>
          <tfoot>
            <tr>
              <td colspan="4" style="text-align:right;">TOTALES DEL PERÍODO (<?= $countTotal ?> mov.):</td>
              <td class="num" style="font-size:14px;">$<?= number_format($totalRecibidoMonto, 0, ',', '.') ?></td>
              <td class="num" style="font-size:13px;">
                <span style="color:#059669;">Venta: $<?= number_format($totalAplicadoVenta, 0, ',', '.') ?></span>
                <?php if ($totalVueltoEfectivo > 0): ?>
                  <br><span style="color:#dc2626;">Vuelto caja: $<?= number_format($totalVueltoEfectivo, 0, ',', '.') ?></span>
                <?php endif; ?>
              </td>
              <td colspan="6" style="font-size:12px;">
                Usado (Banco): <span style="color:#059669;">$<?= number_format($totalUsadoMonto, 0, ',', '.') ?></span> &nbsp;|&nbsp;
                Devueltas: <span style="color:#6d28d9;">$<?= number_format($totalDevueltoMonto, 0, ',', '.') ?></span> &nbsp;|&nbsp;
                Sin cruzar: <span style="color:#b45309;">$<?= number_format($totalDispMonto, 0, ',', '.') ?></span>
              </td>
            </tr>
          </tfoot>
        <?php endif; ?>
      </table>
    </div>
  </div>

</div>

<!-- MODAL DE VINCULACIÓN TARDÍA A FACTURA COBRADA EN EFECTIVO (< 1 HORA) -->
<div id="late-link-modal" class="modal-overlay no-print">
  <div class="modal-box">
    <h3>🔗 Vincular Transferencia Tardía a Factura</h3>
    <div id="late-bt-info" class="bt-summary-box"></div>

    <div style="margin-bottom:8px;">
      <label for="late-order-search">Buscar Factura Reciente (N° Factura o Nombre Cliente):</label>
      <input type="text" id="late-order-search" placeholder="Ej: 152 o Juan Pérez..." autocomplete="off">
    </div>

    <div id="late-orders-list" class="order-search-list"></div>

    <form id="late-link-form" method="POST" style="display:none;">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="form_action" value="link_late_transfer">
      <input type="hidden" name="transfer_id" id="late-form-transfer-id">
      <input type="hidden" name="order_id" id="late-form-order-id">
    </form>

    <div style="display:flex; justify-content:flex-end; margin-top:14px;">
      <button type="button" class="btn btn-outline" onclick="closeLateLinkModal()">Cerrar</button>
    </div>
  </div>
</div>

<?php if ($isAdmin): ?>
<!-- MODAL DE DEVOLUCIÓN DE TRANSFERENCIA AL CLIENTE (SOLO ADMINISTRADOR) -->
<div id="refund-bt-modal" class="modal-overlay no-print">
  <div class="modal-box">
    <h3>↩️ Marcar Transferencia como Devuelta al Cliente</h3>
    <div id="refund-bt-info" class="bt-refund-box"></div>

    <form id="refund-bt-form" method="POST">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="form_action" value="refund_bank_transfer">
      <input type="hidden" name="transfer_id" id="refund-form-transfer-id">

      <div style="margin-bottom:12px;">
        <label for="refund-note-input">Motivo / Comprobante de Reintegro (Obligatorio):</label>
        <input type="text" id="refund-note-input" name="refund_note" maxlength="140" required placeholder="Ej: Cliente desistió de compra - Devuelto por Nequi">
      </div>

      <p style="font-size:12px; color:#475569; margin:0 0 14px 0;">
        Al confirmar, esta transferencia pasará a estado <strong>Devuelta</strong> y dejará de aparecer disponible en la caja POS para evitar cobros duplicados.
      </p>

      <div style="display:flex; justify-content:flex-end; gap:8px;">
        <button type="button" class="btn btn-outline" onclick="closeRefundModal()">Cancelar</button>
        <button type="submit" class="btn btn-danger">Confirmar Devolución</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<script>
let selectedLateTransferId = 0;
let selectedLateTransferAmount = 0;

function escapeHtml(s) {
    const d = document.createElement('div');
    d.textContent = String(s ?? '');
    return d.innerHTML;
}

function openLateLinkModal(btId, sender, amount, timeStr, remainingMins) {
    selectedLateTransferId = Number(btId);
    selectedLateTransferAmount = Number(amount);

    const infoBox = document.getElementById('late-bt-info');
    infoBox.innerHTML = `
        <strong>Transferencia #${selectedLateTransferId}</strong> · <strong>$${selectedLateTransferAmount.toLocaleString('es-CO')}</strong><br>
        Remitente: <strong>${escapeHtml(sender)}</strong> (${escapeHtml(timeStr)})<br>
        <small style="color:#b45309;font-weight:bold;">⏳ Tiempo restante para vincular: ${remainingMins} minuto(s)</small>
    `;

    document.getElementById('late-form-transfer-id').value = selectedLateTransferId;
    const searchInput = document.getElementById('late-order-search');
    searchInput.value = '';

    document.getElementById('late-link-modal').style.display = 'flex';
    searchInput.focus();
    searchCashOrders('');
}

function closeLateLinkModal() {
    document.getElementById('late-link-modal').style.display = 'none';
    selectedLateTransferId = 0;
}

function openRefundModal(btId, sender, amount, timeStr) {
    const modal = document.getElementById('refund-bt-modal');
    if (!modal) return;

    document.getElementById('refund-form-transfer-id').value = Number(btId);
    document.getElementById('refund-bt-info').innerHTML = `
        <strong>Transferencia #${Number(btId)}</strong> · <strong>$${Number(amount).toLocaleString('es-CO')}</strong><br>
        Remitente: <strong>${escapeHtml(sender)}</strong> (${escapeHtml(timeStr)})
    `;
    const noteInput = document.getElementById('refund-note-input');
    noteInput.value = '';
    modal.style.display = 'flex';
    noteInput.focus();
}

function closeRefundModal() {
    const modal = document.getElementById('refund-bt-modal');
    if (modal) modal.style.display = 'none';
}

function searchCashOrders(query) {
    const listEl = document.getElementById('late-orders-list');
    listEl.innerHTML = '<div style="padding:12px;color:#64748b;font-size:13px;">Buscando facturas pagadas en efectivo...</div>';

    fetch('reporte_transferencias.php?action=search_cash_orders&q=' + encodeURIComponent(query))
        .then(r => r.json())
        .then(data => {
            const orders = (data && Array.isArray(data.orders)) ? data.orders : [];
            if (orders.length === 0) {
                listEl.innerHTML = '<div style="padding:12px;color:#64748b;font-size:13px;">No se encontraron facturas recientes pagadas en efectivo en esta sucursal.</div>';
                return;
            }

            listEl.innerHTML = orders.map(ord => {
                const cashNet = Number(ord.cash_paid_net) || 0;
                const canCover = selectedLateTransferAmount <= (cashNet + 5000);
                const diffPico = selectedLateTransferAmount - cashNet;

                let noteHtml = '';
                if (!canCover) {
                    noteHtml = `<small style="color:#dc2626;font-weight:bold;">Excede el efectivo cobrado (+$5.000 máx)</small>`;
                } else if (diffPico > 0) {
                    noteHtml = `<small style="color:#d97706;font-weight:bold;">Genera vuelto físico de $${diffPico.toLocaleString('es-CO')}</small>`;
                } else if (selectedLateTransferAmount < cashNet) {
                    noteHtml = `<small style="color:#0284c7;">Abono parcial (quedan $${(cashNet - selectedLateTransferAmount).toLocaleString('es-CO')} en efectivo)</small>`;
                } else {
                    noteHtml = `<small style="color:#059669;font-weight:bold;">Cruce exacto 100%</small>`;
                }

                return `
                    <div class="order-option-item">
                        <div>
                            <strong>Factura #${Number(ord.id)}</strong> · Total: $${Number(ord.total).toLocaleString('es-CO')}<br>
                            <span>Cliente: ${escapeHtml(ord.customer_name || 'Consumidor Final')}</span><br>
                            <span>Efectivo cobrado: <strong>$${cashNet.toLocaleString('es-CO')}</strong> · ${noteHtml}</span>
                        </div>
                        ${canCover ? `
                            <button type="button" class="btn-confirm-link" onclick="submitLateLink(${Number(ord.id)})">
                                Vincular aquí
                            </button>
                        ` : ''}
                    </div>
                `;
            }).join('');
        })
        .catch(() => {
            listEl.innerHTML = '<div style="padding:12px;color:#dc2626;font-size:13px;">Error al consultar facturas.</div>';
        });
}

function submitLateLink(orderId) {
    if (!selectedLateTransferId || !orderId) return;
    if (!confirm(`¿Confirma vincular la transferencia #${selectedLateTransferId} ($${selectedLateTransferAmount.toLocaleString('es-CO')}) a la Factura #${orderId}?\n\nEsto descontará el monto del efectivo de caja y lo pasará a Pago Virtual.`)) {
        return;
    }
    document.getElementById('late-form-order-id').value = Number(orderId);
    document.getElementById('late-link-form').submit();
}

let searchOrderTimer = null;
document.getElementById('late-order-search')?.addEventListener('input', function() {
    clearTimeout(searchOrderTimer);
    searchOrderTimer = setTimeout(() => searchCashOrders(this.value), 200);
});

document.addEventListener('keydown', function(e) {
    if (e.key === 'Escape') {
        closeLateLinkModal();
        closeRefundModal();
    }
});
</script>
</body>
</html>