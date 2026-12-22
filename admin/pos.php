<?php
// admin/pos.php
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

// Permitir acceso a todos los roles internos (Admin, Supervisor, Cajero, Auxiliar, Repartidor, Contador)
require_role([1, 2, 3, 4, 5, 6]);

// Cabeceras de seguridad HTTP
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

// Generar token CSRF de sesión
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

function verifyPosCsrf(?string $token): bool {
    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

$pdo = DB::getConnection();

$currentBranchId   = (int)($_SESSION['branch_id'] ?? 0);
$currentBranchName = $_SESSION['branch_name'] ?? 'No seleccionada';
$userId            = (int)($_SESSION['user']['id'] ?? $_SESSION['user_id'] ?? 0);

if (!$currentBranchId) die('No hay sucursal seleccionada. Vuelva al dashboard.');
if (!$userId) die('No se pudo identificar el usuario actual.');

// Detectar si productos tiene columna deleted_at (Lista Negra)
$hasDeletedAt = false;
try {
    $hasDeletedAt = (bool)$pdo->query("SHOW COLUMNS FROM products LIKE 'deleted_at'")->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $hasDeletedAt = false;
}
$notDeletedSql = $hasDeletedAt ? " AND p.deleted_at IS NULL " : "";

// --- ENDPOINTS AJAX: CLIENTES, TRANSFERENCIAS VIRTUALES Y TURNO DE APOYO ---
if (isset($_GET['action'])) {
    if (ob_get_length()) ob_clean();

    // ENDPOINT: REGISTRO RÁPIDO DE ENTRADA / SALIDA DE CAJERO DE APOYO SIN CERRAR LA SESIÓN PRINCIPAL
    if ($_GET['action'] === 'support_attendance' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) $input = [];

            $bodyToken = $input['csrf_token'] ?? '';
            if (!verifyPosCsrf($headerToken ?: $bodyToken)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Token de seguridad inválido. Recargue la página.']);
                exit;
            }

            $supportUserId = (int)($input['support_user_id'] ?? 0);
            $password      = (string)($input['password'] ?? '');
            $eventType     = ($input['event_type'] ?? 'entrada') === 'salida' ? 'salida' : 'entrada';

            if ($supportUserId <= 0 || $password === '') {
                echo json_encode(['success' => false, 'error' => 'Selecciona tu usuario y digita tu contraseña.']);
                exit;
            }

            if ($supportUserId === $userId) {
                echo json_encode(['success' => false, 'error' => 'Ya tienes la sesión principal abierta en este equipo.']);
                exit;
            }

            $stmtSup = $pdo->prepare("
                SELECT id, name, email, password_hash, role_id, branch_id
                FROM users
                WHERE id = ? AND active = 1
                LIMIT 1
            ");
            $stmtSup->execute([$supportUserId]);
            $supUser = $stmtSup->fetch(PDO::FETCH_ASSOC);

            if (!$supUser || !password_verify($password, $supUser['password_hash'])) {
                echo json_encode(['success' => false, 'error' => 'Contraseña incorrecta. Verifica tus datos.']);
                exit;
            }

            $supRoleId = (int)$supUser['role_id'];
            if ($supRoleId < 2 || $supRoleId > 6) {
                echo json_encode(['success' => false, 'error' => 'Este perfil no requiere marcación operativa de turno.']);
                exit;
            }

            date_default_timezone_set('America/Bogota');
            $today = date('Y-m-d');
            $now   = date('Y-m-d H:i:s');
            $horaCorta = date('h:i A');

            // Registrar o actualizar marca en user_attendance_logs
            $stmtLog = $pdo->prepare("
                INSERT INTO user_attendance_logs (user_id, branch_id, work_date, first_login_at, last_seen_at, credited)
                VALUES (?, ?, ?, ?, ?, 0)
                ON DUPLICATE KEY UPDATE
                    last_seen_at = VALUES(last_seen_at),
                    branch_id = VALUES(branch_id)
            ");
            $stmtLog->execute([$supportUserId, $currentBranchId, $today, $now, $now]);

            // Consultar tiempo acumulado hoy para acreditar Medio Día (4h+) o Día Completo (7h+)
            $stmtCheck = $pdo->prepare("
                SELECT id, first_login_at, last_seen_at, credited,
                       TIMESTAMPDIFF(SECOND, first_login_at, last_seen_at) AS elapsed
                FROM user_attendance_logs
                WHERE user_id = ? AND work_date = ?
                LIMIT 1
            ");
            $stmtCheck->execute([$supportUserId, $today]);
            $logRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);

            $elapsed  = (int)($logRow['elapsed'] ?? 0);
            $credited = (int)($logRow['credited'] ?? 0);
            $halfDaySeconds = 4 * 3600;
            $fullDaySeconds = 7 * 3600;
            $creditText = 'Horas acumuladas: ' . round($elapsed / 3600, 1) . 'h';

            if ($elapsed >= $fullDaySeconds && $credited < 2) {
                $note = "Apoyo en turno (7h+ jornada completa · Sede: {$currentBranchName})";
                if ($credited === 0) {
                    $pdo->prepare("
                        INSERT IGNORE INTO work_days (user_id, branch_id, work_date, day_type, notes, is_paid, created_by)
                        VALUES (?, ?, ?, 'completo', ?, 0, ?)
                    ")->execute([$supportUserId, $currentBranchId, $today, $note, $userId]);
                } else {
                    $pdo->prepare("
                        UPDATE work_days
                        SET day_type = 'completo', branch_id = ?, notes = ?
                        WHERE user_id = ? AND work_date = ? AND is_paid = 0
                    ")->execute([$currentBranchId, $note, $supportUserId, $today]);
                }
                $pdo->prepare("UPDATE user_attendance_logs SET credited = 2 WHERE id = ?")
                    ->execute([(int)$logRow['id']]);
                $creditText = '✅ Se acreditó DÍA COMPLETO (1.0)';
            } elseif ($elapsed >= $halfDaySeconds && $credited === 0) {
                $note = "Apoyo en turno (4h+ medio turno · Sede: {$currentBranchName})";
                $pdo->prepare("
                    INSERT IGNORE INTO work_days (user_id, branch_id, work_date, day_type, notes, is_paid, created_by)
                    VALUES (?, ?, ?, 'medio', ?, 0, ?)
                ")->execute([$supportUserId, $currentBranchId, $today, $note, $userId]);
                $pdo->prepare("UPDATE user_attendance_logs SET credited = 1 WHERE id = ?")
                    ->execute([(int)$logRow['id']]);
                $creditText = '✅ Se acreditó MEDIO DÍA (0.5)';
            }

            $msg = ($eventType === 'entrada')
                ? "🟢 Entrada de apoyo registrada para {$supUser['name']} a las {$horaCorta} en {$currentBranchName}. Recuerda marcar tu salida al terminar."
                : "🔴 Salida de apoyo registrada para {$supUser['name']} a las {$horaCorta}. {$creditText}.";

            echo json_encode([
                'success' => true,
                'message' => $msg
            ], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            error_log('POS support_attendance error: ' . $e->getMessage());
            echo json_encode(['success' => false, 'error' => 'Error interno al registrar el turno de apoyo.']);
        }
        exit;
    }

    if ($_GET['action'] === 'search_customer') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $q = trim((string)($_GET['q'] ?? ''));
            $q = mb_substr($q, 0, 80, 'UTF-8');

            if (mb_strlen($q, 'UTF-8') < 2) {
                echo json_encode([]);
                exit;
            }

            $escapedQ = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
            $like = "%{$escapedQ}%";

            $stmt = $pdo->prepare("
                SELECT id, name, doc_type, doc_num, phone
                FROM customers
                WHERE name LIKE ? ESCAPE '\\\\'
                   OR doc_num LIKE ? ESCAPE '\\\\'
                   OR phone LIKE ? ESCAPE '\\\\'
                ORDER BY name ASC
                LIMIT 10
            ");
            $stmt->execute([$like, $like, $like]);
            echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            error_log('POS search_customer error: ' . $e->getMessage());
            echo json_encode([]);
        }
        exit;
    }

    if ($_GET['action'] === 'create_customer' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
            $input = json_decode(file_get_contents('php://input'), true);
            if (!is_array($input)) $input = [];

            $bodyToken = $input['csrf_token'] ?? '';
            if (!verifyPosCsrf($headerToken ?: $bodyToken)) {
                http_response_code(403);
                echo json_encode(['success' => false, 'error' => 'Token de seguridad inválido. Recargue la página.']);
                exit;
            }

            $name = mb_substr(trim((string)($input['name'] ?? '')), 0, 150, 'UTF-8');
            if ($name === '') {
                echo json_encode(['success' => false, 'error' => 'El nombre o razón social es obligatorio']);
                exit;
            }

            $allowedDocTypes = ['CC', 'NIT', 'CE', 'PP', 'TI'];
            $docType = strtoupper(trim((string)($input['doc_type'] ?? 'CC')));
            if (!in_array($docType, $allowedDocTypes, true)) $docType = 'CC';

            $docNum  = !empty($input['doc_num']) ? mb_substr(trim((string)$input['doc_num']), 0, 30, 'UTF-8') : null;
            $phone   = !empty($input['phone']) ? mb_substr(trim((string)$input['phone']), 0, 30, 'UTF-8') : null;
            $email   = !empty($input['email']) ? mb_substr(trim((string)$input['email']), 0, 120, 'UTF-8') : null;
            $address = !empty($input['address']) ? mb_substr(trim((string)$input['address']), 0, 200, 'UTF-8') : null;

            if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                echo json_encode(['success' => false, 'error' => 'El formato del correo electrónico no es válido.']);
                exit;
            }

            $stmt = $pdo->prepare("INSERT INTO customers (name, doc_type, doc_num, phone, email, address) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$name, $docType, $docNum, $phone, $email, $address]);

            $newId = (int)$pdo->lastInsertId();

            echo json_encode([
                'success' => true,
                'customer' => [
                    'id'       => $newId,
                    'name'     => $name,
                    'doc_type' => $docType,
                    'doc_num'  => $docNum ?? '',
                    'phone'    => $phone ?? '',
                    'email'    => $email ?? '',
                    'address'  => $address ?? ''
                ]
            ], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            error_log('POS create_customer error: ' . $e->getMessage());
            echo json_encode(['success' => false, 'error' => 'No se pudo registrar el cliente en la base de datos.']);
        }
        exit;
    }

    // ENDPOINT 1: CONSULTA AUTOMÁTICA DE TRANSFERENCIA BANCARIA POR SMS
    if ($_GET['action'] === 'check_virtual_payment') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $expectedAmount = (float)($_GET['amount'] ?? 0);
            if ($expectedAmount <= 0) {
                echo json_encode(['found' => false]);
                exit;
            }

            $ignoreRaw = trim((string)($_GET['ignore_ids'] ?? ''));
            $ignoreIds = [];
            if ($ignoreRaw !== '') {
                foreach (array_slice(explode(',', $ignoreRaw), 0, 50) as $rawId) {
                    $cleanId = (int)$rawId;
                    if ($cleanId > 0) $ignoreIds[] = $cleanId;
                }
            }

            $maxAllowed = $expectedAmount + 5000;

            $ignoreSql = '';
            $params = [$maxAllowed];
            if (!empty($ignoreIds)) {
                $placeholders = implode(',', array_fill(0, count($ignoreIds), '?'));
                $ignoreSql = " AND id NOT IN ($placeholders) ";
                $params = array_merge($params, $ignoreIds);
            }

            $stmt = $pdo->prepare("
                SELECT id, sender_name, amount, transfer_time
                FROM bank_transfers
                WHERE status = 'disponible'
                  AND amount > 0
                  AND amount <= ?
                  AND created_at >= (NOW() - INTERVAL 15 MINUTE)
                  {$ignoreSql}
                ORDER BY id ASC
                LIMIT 1
            ");
            $stmt->execute($params);
            $transfer = $stmt->fetch(PDO::FETCH_ASSOC);

            echo json_encode([
                'found' => (bool)$transfer,
                'transfer' => $transfer ?: null
            ], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            error_log('POS check_virtual_payment error: ' . $e->getMessage());
            echo json_encode(['found' => false]);
        }
        exit;
    }

    // ENDPOINT 2: LISTAR TRANSFERENCIAS PENDIENTES NO MAYORES A 1 HORA
    if ($_GET['action'] === 'list_pending_transfers') {
        header('Content-Type: application/json; charset=utf-8');
        try {
            $excludeRaw = trim((string)($_GET['exclude_ids'] ?? ''));
            $excludeIds = [];
            if ($excludeRaw !== '') {
                foreach (array_slice(explode(',', $excludeRaw), 0, 50) as $rawId) {
                    $cleanId = (int)$rawId;
                    if ($cleanId > 0) $excludeIds[] = $cleanId;
                }
            }

            $excludeSql = '';
            $params = [];
            if (!empty($excludeIds)) {
                $placeholders = implode(',', array_fill(0, count($excludeIds), '?'));
                $excludeSql = " AND id NOT IN ($placeholders) ";
                $params = $excludeIds;
            }

            $stmt = $pdo->prepare("
                SELECT 
                    id, 
                    sender_name, 
                    amount, 
                    transfer_time,
                    TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS elapsed_minutes,
                    GREATEST(0, 60 - TIMESTAMPDIFF(MINUTE, created_at, NOW())) AS remaining_minutes
                FROM bank_transfers
                WHERE status = 'disponible'
                  AND amount > 0
                  AND created_at >= (NOW() - INTERVAL 1 HOUR)
                  {$excludeSql}
                ORDER BY id DESC
                LIMIT 25
            ");
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            echo json_encode([
                'success' => true,
                'transfers' => $rows
            ], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            error_log('POS list_pending_transfers error: ' . $e->getMessage());
            echo json_encode(['success' => false, 'transfers' => []]);
        }
        exit;
    }
}

// Cargar lista de compañeros operativos activos para el botón "Apoyo en Turno"
$supportUsersList = [];
try {
    $stmtSupList = $pdo->prepare("
        SELECT id, name, email
        FROM users
        WHERE active = 1 AND role_id BETWEEN 2 AND 6 AND id != ?
        ORDER BY name ASC
    ");
    $stmtSupList->execute([$userId]);
    $supportUsersList = $stmtSupList->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $supportUsersList = [];
}

/* ============================================================
   FUNCIONES DE INVENTARIO / PRESENTACIONES
============================================================ */
function posProductFactors(array $p): array {
    $packs = max(1, (int)($p['packaging_qty'] ?? 1));
    $hasInner = !empty($p['has_inner_units']);
    $inner = $hasInner ? max(1, (int)($p['inner_unit_qty'] ?? 1)) : 1;
    return ['package' => $packs * $inner, 'inner' => $inner, 'individual' => 1];
}

function posPresentationFactor(array $p, string $level, int $tierQuantity = 1): int {
    $tierQuantity = max(1, $tierQuantity);
    $f = posProductFactors($p);

    if ($level === 'package') return $tierQuantity * $f['package'];
    if ($level === 'inner' && !empty($p['has_inner_units'])) return $tierQuantity * $f['inner'];

    return $tierQuantity;
}

function posPresentationName(string $level, string $fallback = 'unidad'): string {
    if ($level === 'package') return $fallback ?: 'embalaje';
    if ($level === 'inner') return $fallback ?: 'paquete';
    return $fallback ?: 'unidad';
}

$hasPriceUnitLevel = false;
try {
    $columnCheck = $pdo->query("SHOW COLUMNS FROM product_prices LIKE 'unit_level'");
    $hasPriceUnitLevel = (bool)$columnCheck->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $hasPriceUnitLevel = false;
}

function getSalePresentation(PDO $pdo, int $productId, ?int $tierId, bool $hasPriceUnitLevel, string $notDeletedSql): array {
    $stmt = $pdo->prepare("
        SELECT id, name, sku, price_unit, packaging_type, packaging_qty,
               has_inner_units, inner_unit_qty, active
        FROM products p
        WHERE p.id = ? AND p.active = 1 {$notDeletedSql}
        LIMIT 1
    ");
    $stmt->execute([$productId]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$product) {
        throw new RuntimeException("El producto ID #{$productId} no está disponible (inactivo o en lista negra).");
    }

    if ($tierId) {
        $sql = "
            SELECT pp.id, pp.product_id, pp.price, pp.quantity, pp.unit_label
            " . ($hasPriceUnitLevel ? ", pp.unit_level" : "") . "
            FROM product_prices pp
            WHERE pp.id = ? AND pp.product_id = ?
            LIMIT 1
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$tierId, $productId]);
        $tier = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$tier) {
            throw new RuntimeException("La presentación seleccionada para {$product['name']} ya no existe.");
        }

        $tierQty = max(1, (int)($tier['quantity'] ?? 1));
        $label = trim((string)($tier['unit_label'] ?? 'unidad'));

        if ($hasPriceUnitLevel) {
            $level = (string)($tier['unit_level'] ?? 'individual');
            if (!in_array($level, ['individual', 'inner', 'package'], true)) {
                $level = 'individual';
            }
            $factor = posPresentationFactor($product, $level, $tierQty);
        } else {
            $level = 'legacy';
            $factor = $tierQty;
        }

        return [
            'product'      => $product,
            'tier_id'      => (int)$tier['id'],
            'price'        => (float)$tier['price'],
            'unit_label'   => $label ?: 'unidad',
            'unit_level'   => $level,
            'unit_qty'     => $tierQty,
            'factor'       => max(1, $factor),
            'display_name' => $product['name'] . ' - ' . ($label ?: 'unidad')
        ];
    }

    return [
        'product'      => $product,
        'tier_id'      => null,
        'price'        => (float)$product['price_unit'],
        'unit_label'   => 'unidad',
        'unit_level'   => 'individual',
        'unit_qty'     => 1,
        'factor'       => 1,
        'display_name' => $product['name']
    ];
}

/* ============================================================
   PROCESAR VENTA POST
============================================================ */
$action = $_GET['action'] ?? null;
$saleError = '';

if ($action === 'sell' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyPosCsrf($_POST['csrf_token'] ?? '')) {
        $saleError = 'Sesión de formulario expirada o inválida (CSRF). Por favor, intente cobrar nuevamente.';
    } else {
        $items = json_decode($_POST['items'] ?? '[]', true);
        if (!is_array($items)) $items = [];

        $paymentsDataJson = $_POST['payments_json'] ?? '[]';
        $paymentsList = json_decode($paymentsDataJson, true);
        if (!is_array($paymentsList)) $paymentsList = [];

        if (empty($paymentsList)) {
            $cashRec = max(0, (float)($_POST['cash_received'] ?? 0));
            $virtRec = max(0, (float)($_POST['virtual_received'] ?? 0));
            if ($cashRec > 0) $paymentsList[] = ['method' => 'efectivo', 'amount' => $cashRec, 'cash_received' => $cashRec];
            if ($virtRec > 0) $paymentsList[] = ['method' => 'virtual', 'amount' => $virtRec];
        }

        $customerId  = !empty($_POST['customer_id']) ? max(1, (int)$_POST['customer_id']) : null;
        $custName    = mb_substr(trim((string)($_POST['customer_name'] ?? 'Consumidor Final')), 0, 150, 'UTF-8') ?: 'Consumidor Final';
        $custDocType = mb_substr(trim((string)($_POST['customer_doc_type'] ?? 'CC')), 0, 10, 'UTF-8') ?: 'CC';
        $custDocNum  = mb_substr(trim((string)($_POST['customer_doc_num'] ?? '222222222222')), 0, 30, 'UTF-8');
        $custPhone   = mb_substr(trim((string)($_POST['customer_phone'] ?? '')), 0, 30, 'UTF-8');
        $custEmail   = mb_substr(trim((string)($_POST['customer_email'] ?? '')), 0, 120, 'UTF-8');
        $custAddress = mb_substr(trim((string)($_POST['customer_address'] ?? '')), 0, 200, 'UTF-8');

        if (!$items) {
            $saleError = 'El carrito está vacío.';
        } else {
            try {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare("
                    INSERT INTO orders(user_id, branch_id, customer_id, customer_name, customer_doc_type, customer_doc_num, customer_phone, customer_email, customer_address, total, status)
                    VALUES(?,?,?,?,?,?,?,?,?,0,'completado')
                ");
                $stmt->execute([$userId, $currentBranchId, $customerId, $custName, $custDocType, $custDocNum, $custPhone, $custEmail, $custAddress]);
                $orderId = (int)$pdo->lastInsertId();

                $total = 0;
                $validItems = 0;

                foreach ($items as $item) {
                    $pid = (int)($item['product_id'] ?? 0);
                    $qty = (int)($item['quantity'] ?? 0);
                    $tierId = !empty($item['tier_id']) ? (int)$item['tier_id'] : null;

                    if ($pid <= 0 || $qty <= 0) continue;

                    $sale = getSalePresentation($pdo, $pid, $tierId, $hasPriceUnitLevel, $notDeletedSql);

                    $product = $sale['product'];
                    $price = (float)$sale['price'];
                    $factor = max(1, (int)$sale['factor']);
                    $stockUnitsRequired = $qty * $factor;

                    if ($stockUnitsRequired <= 0) {
                        throw new RuntimeException('Cantidad de inventario inválida para ' . $product['name'] . '.');
                    }

                    $stmt = $pdo->prepare("
                        SELECT quantity
                        FROM inventory
                        WHERE product_id=? AND branch_id=?
                        FOR UPDATE
                    ");
                    $stmt->execute([$pid, $currentBranchId]);
                    $stock = $stmt->fetchColumn();
                    $available = $stock === false ? 0 : (int)$stock;

                    if ($available < $stockUnitsRequired) {
                        $availablePresentations = intdiv(max(0, $available), $factor);
                        throw new RuntimeException(
                            'Stock insuficiente para ' . $sale['display_name'] .
                            '. Disponible: ' . $availablePresentations . ' ' . $sale['unit_label'] .
                            ' (' . $available . ' unidades mínimas). Necesario: ' . $stockUnitsRequired . ' unidades mínimas.'
                        );
                    }

                    $subtotal = $price * $qty;
                    $total += $subtotal;

                    $stmt = $pdo->prepare("
                        INSERT INTO order_items
                        (order_id,product_id,product_name,tier_id,unit_label,quantity,price,subtotal)
                        VALUES(?,?,?,?,?,?,?,?)
                    ");
                    $stmt->execute([
                        $orderId, $pid, $sale['display_name'], $sale['tier_id'],
                        $sale['unit_label'], $qty, $price, $subtotal
                    ]);

                    $stmt = $pdo->prepare("
                        UPDATE inventory
                        SET quantity=quantity-?
                        WHERE product_id=? AND branch_id=?
                    ");
                    $stmt->execute([$stockUnitsRequired, $pid, $currentBranchId]);

                    if ($stmt->rowCount() !== 1) {
                        throw new RuntimeException('No se pudo actualizar el inventario de ' . $product['name'] . '.');
                    }

                    $note = 'Venta POS: ' . $qty . ' ' . $sale['unit_label'] . ' = ' . $stockUnitsRequired . ' unidad(es) mínima(s).';

                    $stmt = $pdo->prepare("
                        INSERT INTO inventory_movements
                        (product_id,branch_id,user_id,type,quantity,note)
                        VALUES(?,?,?,'salida',?,?)
                    ");
                    $stmt->execute([$pid, $currentBranchId, $userId, $stockUnitsRequired, $note]);

                    $validItems++;
                }

                if ($validItems === 0) throw new RuntimeException('No existen productos válidos en el carrito.');
                if ($total <= 0) throw new RuntimeException('El total de la venta no es válido.');

                $totalCovered = 0.0;
                $claimedTransferIds = [];

                foreach ($paymentsList as $p) {
                    $rawMethod = trim((string)($p['method'] ?? 'efectivo'));
                    $methodClean = mb_substr(preg_replace('/[^\p{L}\p{N}\s\-_.]/u', '', $rawMethod), 0, 50, 'UTF-8') ?: 'efectivo';
                    $methodLower = mb_strtolower($methodClean, 'UTF-8');

                    $amt  = max(0, (float)($p['amount'] ?? 0));
                    $cRec = max(0, (float)($p['cash_received'] ?? $amt));
                    $cChg = max(0, (float)($p['change_given'] ?? 0));
                    $btId = !empty($p['bank_transfer_id']) ? (int)$p['bank_transfer_id'] : 0;
                    $isManualSelect = !empty($p['manual_select']);

                    if ($amt <= 0 && $cRec <= 0) continue;

                    if ($methodLower === 'pago virtual' || $methodLower === 'virtual') {
                        if ($btId <= 0 || in_array($btId, $claimedTransferIds, true)) {
                            throw new RuntimeException('Falta el identificador de transferencia bancaria o está duplicado.');
                        }

                        $stmtCheck = $pdo->prepare("
                            SELECT amount, sender_name, transfer_time
                            FROM bank_transfers
                            WHERE id = ?
                              AND status = 'disponible'
                              AND created_at >= (NOW() - INTERVAL 1 HOUR)
                            FOR UPDATE
                        ");
                        $stmtCheck->execute([$btId]);
                        $btRow = $stmtCheck->fetch(PDO::FETCH_ASSOC);

                        if (!$btRow) {
                            throw new RuntimeException("La transferencia #{$btId} ya no está disponible, fue usada en otra caja o superó el límite de 1 hora.");
                        }

                        $realBankAmount = (float)$btRow['amount'];

                        if (abs(($amt + $cChg) - $realBankAmount) > 1) {
                            throw new RuntimeException("El monto de la transferencia #{$btId} no coincide con el registro bancario.");
                        }

                        $claimedTransferIds[] = $btId;

                        $refText = "BT#{$btId}" . ($isManualSelect ? " [Manual]" : "") . " - {$btRow['sender_name']} ({$btRow['transfer_time']})";
                        if ($cChg > 0) {
                            $refText .= " | Vuelto efectivo: $" . number_format($cChg, 0, ',', '.');
                        }
                        $refText = mb_substr($refText, 0, 255, 'UTF-8');

                        $stmt = $pdo->prepare("
                            INSERT INTO payments
                            (order_id, amount, method, reference, status, created_at, cash_received, change_given, user_id)
                            VALUES (?, ?, ?, ?, 'completado', NOW(), ?, ?, ?)
                        ");
                        $stmt->execute([
                            $orderId,
                            $amt,
                            $methodClean,
                            $refText,
                            $realBankAmount,
                            $cChg,
                            $userId
                        ]);
                    } elseif ($methodLower === 'efectivo') {
                        $stmt = $pdo->prepare("
                            INSERT INTO payments
                            (order_id, amount, method, reference, status, created_at, cash_received, change_given, user_id)
                            VALUES (?, ?, 'efectivo', NULL, 'completado', NOW(), ?, ?, ?)
                        ");
                        $stmt->execute([$orderId, $amt, $cRec, $cChg, $userId]);
                    } else {
                        $stmt = $pdo->prepare("
                            INSERT INTO payments
                            (order_id, amount, method, reference, status, created_at, cash_received, change_given, user_id)
                            VALUES (?, ?, ?, NULL, 'completado', NOW(), ?, 0, ?)
                        ");
                        $stmt->execute([$orderId, $amt, $methodClean, $amt, $userId]);
                    }

                    $totalCovered += $amt;
                }

                if ($totalCovered + 0.01 < $total) {
                    throw new RuntimeException('Pago insuficiente. Total: $' . number_format($total, 2, ',', '.') . ' / Pagado: $' . number_format($totalCovered, 2, ',', '.'));
                }

                if (!empty($claimedTransferIds)) {
                    $stmtMark = $pdo->prepare("
                        UPDATE bank_transfers
                        SET status = 'usado', order_id = ?, branch_id = ?
                        WHERE id = ? AND status = 'disponible'
                    ");
                    foreach ($claimedTransferIds as $usedBtId) {
                        $stmtMark->execute([$orderId, $currentBranchId, $usedBtId]);
                        if ($stmtMark->rowCount() !== 1) {
                            throw new RuntimeException("La transferencia #{$usedBtId} ya fue tomada por otra caja o sucursal.");
                        }
                    }
                }

                $stmt = $pdo->prepare("UPDATE orders SET total=? WHERE id=?");
                $stmt->execute([$total, $orderId]);

                $pdo->commit();

                echo '<script>
                try{
                    let t = JSON.parse(localStorage.getItem("pos_tickets") || "null");
                    let idx = parseInt(localStorage.getItem("pos_active_ticket") || "0", 10);
                    if(Array.isArray(t) && t.length > 0){
                        if(t.length > 1){
                            t.splice(idx, 1);
                            if(idx >= t.length) idx = t.length - 1;
                        } else {
                            t[0].items = [];
                            t[0].name = "Ticket 1";
                            t[0].customer = null;
                            idx = 0;
                        }
                        localStorage.setItem("pos_tickets", JSON.stringify(t));
                        localStorage.setItem("pos_active_ticket", String(idx));
                    }
                    localStorage.removeItem("pos_cart");
                }catch(e){}
                window.open("/mi_tienda/admin/invoice_print.php?order_id=' . (int)$orderId . '","_blank");
                window.location.href="pos.php?mode=tactil&cleancart=1";
                </script>';
                exit;

            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('POS sell error: ' . $e->getMessage());
                $saleError = $e->getMessage();
            }
        }
    }
}

/* ============================================================
   CATEGORÍAS / SUBCATEGORÍAS CON FILTRO DE VISIBILIDAD DE SUCURSAL
============================================================ */
$currentCategoryId = (int)($_GET['cat'] ?? 0);
$currentSubcategoryId = (int)($_GET['sub'] ?? 0);

$stmt = $pdo->prepare("
    SELECT c.id, c.name, c.icon
    FROM categories c
    LEFT JOIN branch_category_visibility v
      ON v.category_id=c.id AND v.branch_id=?
    WHERE COALESCE(v.visible,1)=1
    ORDER BY c.name
");
$stmt->execute([$currentBranchId]);
$categories = $stmt->fetchAll(PDO::FETCH_ASSOC);

$subcategories = [];
if ($currentCategoryId > 0) {
    $stmt = $pdo->prepare("
        SELECT s.id, s.name, s.icon
        FROM subcategories s
        LEFT JOIN branch_subcategory_visibility v
          ON v.subcategory_id=s.id AND v.branch_id=?
        WHERE s.category_id=? AND COALESCE(v.visible,1)=1
        ORDER BY s.name
    ");
    $stmt->execute([$currentBranchId, $currentCategoryId]);
    $subcategories = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$currentCategoryName = '';
$currentSubcategoryName = '';

if ($currentCategoryId > 0) {
    $stmt = $pdo->prepare("
        SELECT c.name 
        FROM categories c
        LEFT JOIN branch_category_visibility v ON v.category_id=c.id AND v.branch_id=?
        WHERE c.id=? AND COALESCE(v.visible,1)=1
    ");
    $stmt->execute([$currentBranchId, $currentCategoryId]);
    $currentCategoryName = (string)($stmt->fetchColumn() ?: '');
    if (!$currentCategoryName) {
        $currentCategoryId = 0;
        $currentSubcategoryId = 0;
    }
}

if ($currentSubcategoryId > 0) {
    $stmt = $pdo->prepare("
        SELECT s.name 
        FROM subcategories s
        LEFT JOIN branch_subcategory_visibility v ON v.subcategory_id=s.id AND v.branch_id=?
        WHERE s.id=? AND COALESCE(v.visible,1)=1
    ");
    $stmt->execute([$currentBranchId, $currentSubcategoryId]);
    $currentSubcategoryName = (string)($stmt->fetchColumn() ?: '');
    if (!$currentSubcategoryName) {
        $currentSubcategoryId = 0;
    }
}

/* ============================================================
   CONSULTAR PRODUCTOS Y PRESENTACIONES (EXCLUYENDO LISTA NEGRA)
============================================================ */
$whereBase = ["p.active=1", "COALESCE(cv.visible,1)=1", "COALESCE(sv.visible,1)=1"];
if ($hasDeletedAt) {
    $whereBase[] = "p.deleted_at IS NULL";
}
$paramsBase = [$currentBranchId, $currentBranchId, $currentBranchId];

if ($currentCategoryId > 0) {
    $whereBase[] = "p.category_id = ?";
    $paramsBase[] = $currentCategoryId;
}
if ($currentSubcategoryId > 0) {
    $whereBase[] = "p.subcategory_id = ?";
    $paramsBase[] = $currentSubcategoryId;
}

$whereBaseSql = implode(" AND ", $whereBase);

$stmt = $pdo->prepare("
    SELECT p.id AS product_id, NULL AS tier_id, p.name AS display_name, p.sku,
           p.price_unit AS price,
           COALESCE(
               (SELECT filename FROM product_images WHERE product_id=p.id AND is_main=1 LIMIT 1),
               (SELECT filename FROM product_images WHERE product_id=p.id LIMIT 1)
           ) AS image,
           COALESCE(i.quantity,0) AS stock_units,
           'unidad' AS unit_label, 1 AS unit_qty,
           'individual' AS unit_level, 1 AS conversion_factor,
           FLOOR(COALESCE(i.quantity,0)) AS stock_available,
           p.packaging_qty, p.has_inner_units, p.inner_unit_qty,
           p.category_id, p.subcategory_id
    FROM products p
    LEFT JOIN inventory i ON i.product_id=p.id AND i.branch_id=?
    LEFT JOIN branch_category_visibility cv ON cv.category_id=p.category_id AND cv.branch_id=?
    LEFT JOIN branch_subcategory_visibility sv ON sv.subcategory_id=p.subcategory_id AND sv.branch_id=?
    WHERE {$whereBaseSql}
    ORDER BY p.name
");
$stmt->execute($paramsBase);
$productsBase = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($productsBase as &$p) {
    $p['stock_available'] = (int)$p['stock_units'];
    $p['conversion_factor'] = 1;
}
unset($p);

$whereTiers = ["p.active=1", "COALESCE(cv.visible,1)=1", "COALESCE(sv.visible,1)=1"];
if ($hasDeletedAt) {
    $whereTiers[] = "p.deleted_at IS NULL";
}
$paramsTiers = [$currentBranchId, $currentBranchId, $currentBranchId];

if ($currentCategoryId > 0) {
    $whereTiers[] = "COALESCE(pp.category_id, p.category_id) = ?";
    $paramsTiers[] = $currentCategoryId;
}
if ($currentSubcategoryId > 0) {
    $whereTiers[] = "COALESCE(pp.subcategory_id, p.subcategory_id) = ?";
    $paramsTiers[] = $currentSubcategoryId;
}

$whereTiersSql = implode(" AND ", $whereTiers);

$stmt = $pdo->prepare("
    SELECT p.id AS product_id, pp.id AS tier_id,
           CONCAT(p.name,' - ',pp.unit_label) AS display_name,
           CONCAT(p.sku,'-',pp.unit_label) AS sku,
           pp.price,
           COALESCE(
               (SELECT filename FROM product_images WHERE id = pp.image_id LIMIT 1),
               (SELECT filename FROM product_images WHERE product_id = p.id AND is_main = 1 LIMIT 1),
               (SELECT filename FROM product_images WHERE product_id = p.id LIMIT 1)
           ) AS image,
           COALESCE(i.quantity,0) AS stock_units,
           pp.unit_label, pp.quantity AS unit_qty
           " . ($hasPriceUnitLevel ? ", pp.unit_level" : "") . ",
           p.packaging_qty, p.has_inner_units, p.inner_unit_qty,
           COALESCE(pp.category_id, p.category_id) AS category_id,
           COALESCE(pp.subcategory_id, p.subcategory_id) AS subcategory_id
    FROM product_prices pp
    INNER JOIN products p ON p.id=pp.product_id
    LEFT JOIN inventory i ON i.product_id=p.id AND i.branch_id=?
    LEFT JOIN branch_category_visibility cv ON cv.category_id=COALESCE(pp.category_id, p.category_id) AND cv.branch_id=?
    LEFT JOIN branch_subcategory_visibility sv ON sv.subcategory_id=COALESCE(pp.subcategory_id, p.subcategory_id) AND sv.branch_id=?
    WHERE {$whereTiersSql}
    ORDER BY p.name
");
$stmt->execute($paramsTiers);
$productsTiers = $stmt->fetchAll(PDO::FETCH_ASSOC);

foreach ($productsTiers as &$p) {
    $tierQty = max(1, (int)($p['unit_qty'] ?? 1));

    if ($hasPriceUnitLevel) {
        $level = $p['unit_level'] ?? 'individual';
        if (!in_array($level, ['individual', 'inner', 'package'], true)) $level = 'individual';
        $factor = posPresentationFactor($p, $level, $tierQty);
    } else {
        $level = 'legacy';
        $factor = $tierQty;
    }

    $p['unit_level'] = $level;
    $p['conversion_factor'] = max(1, $factor);
    $p['stock_available'] = intdiv(max(0, (int)$p['stock_units']), $p['conversion_factor']);
}
unset($p);

$products = array_merge($productsBase, $productsTiers);
?>
<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>Punto de Venta</title>
<link rel="stylesheet" href="../public/css/pos.css">
<link rel="stylesheet" href="../public/css/theme_dark.css">
<style>
.pos-search{display:inline-flex;align-items:center;gap:6px}.pos-search input#global-search{width:260px;max-width:50vw;min-width:180px;padding:9px 12px;font-size:15px;border-radius:8px;border:2px solid #0078d4;background:#fff;outline:none}.pos-search button{background:transparent;border:0;font-size:16px;padding:6px;cursor:pointer;color:#666}.pos-search input:focus{border-color:#005a9e;box-shadow:0 0 0 3px rgba(0,120,212,.2)}.sr-only{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
header{display:flex;justify-content:space-between;align-items:center;background:#2c3e50;padding:10px 20px;color:#fff;font-family:Arial,sans-serif}header h2{margin:0;font-size:20px}.header-left>div{margin-top:5px;display:flex;flex-wrap:wrap;gap:12px;font-size:14px}.header-left a{color:#ecf0f1;text-decoration:none;padding:6px 10px;border-radius:4px}.header-left a:hover{background:#1abc9c;color:#fff}.header-right{display:flex;gap:10px}.btn{padding:9px 13px;border-radius:5px;border:0;cursor:pointer}.header-right .btn{background:#3498db;color:#fff;text-decoration:none}.header-right .btn-danger,.btn-danger{background:#e74c3c;color:#fff}.btn-compras{display:inline-block;padding:8px 16px!important;background:#0a6!important;color:#fff!important;text-decoration:none;border-radius:4px;font-weight:bold}
.sale-error{background:#ffe7e7;border:1px solid #e79999;color:#9f1717;padding:12px;border-radius:7px;margin:10px 0;font-weight:bold}.stock-equivalence{font-size:11px;color:#777;margin-top:3px}.cart-equivalence{font-size:11px;color:#777;display:block}

/* BARRA DE TICKETS / CUENTAS EN ESPERA */
.cart-header-wrapper{display:flex;justify-content:space-between;align-items:center;margin-bottom:6px}
.cart-header-wrapper h3{margin:0}
.ticket-rename-btn{font-size:12px;color:#0078d4;cursor:pointer;font-weight:bold;background:rgba(0,120,212,0.12);padding:3px 8px;border-radius:4px;user-select:none;transition:all .15s ease}
.ticket-rename-btn:hover{background:rgba(0,120,212,0.22)}
.tickets-bar{display:flex;gap:6px;align-items:center;overflow-x:auto;padding:4px 2px 8px 2px;margin-bottom:8px;scrollbar-width:thin}
.ticket-tab{display:inline-flex;align-items:center;gap:6px;padding:6px 10px;background:#e2e8f0;color:#334155;border-radius:6px;font-size:12px;font-weight:600;cursor:pointer;white-space:nowrap;border:1px solid #cbd5e1;user-select:none;transition:all .15s ease}
.ticket-tab.active{background:#0078d4;color:#ffffff;border-color:#005a9e;box-shadow:0 2px 5px rgba(0,120,212,0.3)}
.ticket-tab .badge-count{background:#cbd5e1;color:#1e293b;padding:1px 5px;border-radius:10px;font-size:11px;font-weight:700}
.ticket-tab.active .badge-count{background:#ffffff;color:#0078d4}
.ticket-tab .close-tab{font-weight:bold;margin-left:2px;border-radius:50%;width:16px;height:16px;display:inline-flex;align-items:center;justify-content:center;font-size:11px;line-height:1;color:#64748b}
.ticket-tab.active .close-tab{color:#ffffff}
.ticket-tab .close-tab:hover{background:rgba(0,0,0,0.15);color:#e11d48}
.btn-add-ticket{background:#107c41;color:#ffffff;border:none;padding:6px 10px;border-radius:6px;font-size:12px;font-weight:700;cursor:pointer;white-space:nowrap;display:inline-flex;align-items:center;gap:4px}
.btn-add-ticket:hover{background:#0b5a2f}

/* CLIENTE EN CARRITO */
.customer-box{background:#f8fafc;border:1px solid #cbd5e1;border-radius:8px;padding:8px 10px;margin-bottom:10px;display:flex;align-items:center;justify-content:space-between;gap:8px}
.customer-info{font-size:13px;color:#1e293b;line-height:1.3}
.customer-info strong{display:block;color:#0f172a;font-size:14px}
.customer-actions{display:flex;gap:4px}
.btn-cust{padding:5px 8px;font-size:12px;border-radius:4px;border:1px solid #cbd5e1;background:#fff;cursor:pointer;font-weight:600;color:#0078d4}
.btn-cust:hover{background:#e2e8f0}

/* PANEL DE COBRO MULTI-PAGO */
.cash-panel{position:fixed;right:20px;bottom:20px;width:440px;max-width:94vw;max-height:92vh;overflow-y:auto;background:#fff;border:1px solid #ccc;box-shadow:0 8px 25px rgba(0,0,0,.2);border-radius:10px;z-index:1000;font-family:Arial,sans-serif}
.cash-panel-inner{padding:16px}
.cash-panel h2{margin:0 0 10px;font-size:18px;color:#1e293b}
.summary-box{background:#f8fafc;border:1px solid #e2e8f0;padding:10px 12px;border-radius:8px;margin-bottom:12px}
.summary-box .row{display:flex;justify-content:space-between;align-items:center;margin:4px 0;font-size:14px}
.summary-box .row.total-row{font-size:18px;font-weight:bold;color:#0f172a;border-bottom:1px solid #cbd5e1;padding-bottom:4px;margin-bottom:6px}
.summary-box .row.pending-row{color:#d97706;font-weight:bold}

.summary-box .row.change-row{
    color:#15803d;
    font-weight:bold;
    font-size:18px;
    background:#eefdf4;
    padding:10px 12px;
    border-radius:8px;
    border:2px solid #bbf7d0;
    margin-top:10px;
}
.summary-box .row.change-row #cp-change{
    font-size:26px !important;
    font-weight:900 !important;
    color:#16a34a !important;
}

.pay-inputs-list{display:flex;flex-direction:column;gap:8px;margin-bottom:12px}
.pay-input-item{display:flex;align-items:center;gap:8px;background:#f1f5f9;padding:6px 10px;border-radius:6px;border:1px solid #cbd5e1}
.pay-input-item label{font-size:13px;font-weight:bold;width:130px;color:#334155}
.pay-input-item input{flex:1;padding:8px;font-size:16px;border:1px solid #cbd5e1;border-radius:4px;outline:none;text-align:right;font-weight:bold}
.pay-input-item input:focus{border-color:#0078d4;box-shadow:0 0 0 2px rgba(0,120,212,0.2)}
.pay-input-item input[readonly]{background:#e2e8f0;color:#475569;cursor:not-allowed;border-style:dashed}
.pay-input-item input[readonly].virtual-verified{background:#dcfce7;color:#15803d;border:1px solid #86efac}
.pay-input-item .remove-pay-btn{background:transparent;border:none;color:#ef4444;font-weight:bold;cursor:pointer;font-size:16px;padding:2px 6px}

.btn-add-custom-pay{background:#e2e8f0;color:#0f172a;border:1px dashed #94a3b8;padding:6px 10px;border-radius:6px;font-size:12px;font-weight:bold;cursor:pointer;width:100%;margin-bottom:12px;text-align:center}
.btn-add-custom-pay:hover{background:#cbd5e1}

/* CRONÓMETRO 180s Y SELECCIÓN MANUAL DE TRANSFERENCIAS (< 1 HORA) */
.virtual-timer-bar{display:flex;align-items:center;justify-content:space-between;gap:8px;background:#f8fafc;border:1px solid #cbd5e1;border-radius:6px;padding:8px 10px;margin-bottom:10px}
.timer-badge{font-family:monospace;font-size:14px;font-weight:bold;background:#1e293b;color:#38bdf8;padding:4px 8px;border-radius:5px;white-space:nowrap}
.timer-badge.ready{background:#16a34a;color:#fff}
.btn-manual-bt{flex:1;padding:7px 10px;font-size:12px;font-weight:bold;border-radius:6px;border:1px solid #94a3b8;background:#e2e8f0;color:#64748b;cursor:not-allowed;transition:all .15s ease}
.btn-manual-bt.unlocked{background:#0284c7;border-color:#0369a1;color:#fff;cursor:pointer}
.btn-manual-bt.unlocked:hover{background:#0369a1}

.manual-bt-drawer{display:none;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;padding:10px;margin-bottom:10px}
.manual-bt-drawer-header{display:flex;justify-content:space-between;align-items:center;font-size:12px;font-weight:bold;color:#0369a1;margin-bottom:6px}
.manual-bt-item{background:#fff;border:1px solid #cbd5e1;border-radius:6px;padding:7px 9px;margin-bottom:6px;display:flex;justify-content:space-between;align-items:center;gap:8px;font-size:12px}
.manual-bt-item:last-child{margin-bottom:0}
.btn-pick-bt{background:#16a34a;color:#fff;border:none;border-radius:5px;padding:5px 9px;font-size:11px;font-weight:bold;cursor:pointer;white-space:nowrap}
.btn-pick-bt:hover{background:#15803d}

.numpad{display:grid;grid-template-columns:repeat(3,1fr);gap:6px;margin:10px 0}
.numpad button{padding:10px;font-size:15px;border-radius:6px;border:1px solid #ccc;background:#f8fafc;cursor:pointer;font-weight:bold}
.numpad button:hover{background:#e2e8f0}
.actions{display:flex;gap:8px;justify-content:flex-end;margin-top:10px}
.btn.primary{background:#0078d4;color:#fff;font-weight:bold}
.btn.secondary{background:#eee;color:#333}
.error{color:#b00020;margin-top:6px;min-height:18px;font-weight:bold;font-size:13px}
.virtual-waiting-hint{font-size:12px;color:#0284c7;background:#e0f2fe;border:1px solid #bae6fd;padding:6px 10px;border-radius:6px;margin-bottom:8px;font-weight:600}
.transfers-detected-list{display:flex;flex-direction:column;gap:6px;margin-top:8px}
.transfer-card{background:#dcfce7;border:1px solid #86efac;color:#166534;padding:8px 10px;border-radius:6px;font-size:12px;display:flex;justify-content:space-between;align-items:center;gap:8px}
.transfer-card .btn-remove-bt{background:#dc2626;color:#fff;border:none;border-radius:4px;padding:5px 8px;font-size:11px;font-weight:bold;cursor:pointer;white-space:nowrap}
.transfer-card .btn-remove-bt:hover{background:#b91c1c}
.overpay-cash-note{background:#fefce8;border:1px solid #fde047;color:#854d0e;padding:7px 10px;border-radius:6px;font-size:12px;font-weight:bold;margin-top:8px;display:none}

/* MODALES CLIENTE Y APOYO */
.modal-overlay{position:fixed;top:0;left:0;width:100vw;height:100vh;background:rgba(0,0,0,0.55);z-index:2000;display:flex;align-items:center;justify-content:center}
.modal-box{background:#fff;padding:20px;border-radius:10px;width:420px;max-width:92vw;box-shadow:0 10px 25px rgba(0,0,0,0.25);font-family:Arial,sans-serif;color:#1e293b}
.modal-box h3{margin-top:0;margin-bottom:10px;font-size:18px;color:#0f172a}
.form-group{margin-bottom:10px}
.form-group label{display:block;font-size:12px;font-weight:bold;margin-bottom:4px;color:#475569}
.form-group input, .form-group select{width:100%;padding:9px;box-sizing:border-box;border:1px solid #cbd5e1;border-radius:6px;font-size:14px}
.cust-search-item{padding:8px;border-bottom:1px solid #e2e8f0;cursor:pointer;font-size:13px}
.cust-search-item:hover{background:#f1f5f9}

@media(max-width:800px){.pos-search input#global-search{width:200px;font-size:15px;padding:10px}header{flex-direction:column;align-items:flex-start}.header-left>div{flex-direction:column;gap:8px}.header-right{margin-top:10px}}
</style>
</head>
<body>

<header>
<div class="header-left">
<h2>Punto de Venta</h2>
<div>
Sucursal: <strong><?=htmlspecialchars($currentBranchName,ENT_QUOTES,'UTF-8')?></strong>
<a href="/mi_tienda/admin/caja.php">Caja</a>
<a href="/mi_tienda/admin/invoices_list.php">Facturas</a>
<a href="#">Traslado de Mercancía</a>
<a href="/mi_tienda/admin/cierre_corresponsal.php">Cierre Corresponsal</a>
<?php if ((int)($_SESSION['user']['role_id'] ?? 0) === 1): ?>
    <a href="/mi_tienda/admin/dashboard.php">Administrador</a>
<?php endif; ?>
<a href="/mi_tienda/admin/inventario_bajo.php">Inventario Bajo</a>
<a href="/mi_tienda/admin/gastos.php">Gastos Local</a>
<a href="/mi_tienda/admin/compras.php">🛒 Ir a Compras</a>
<a href="/mi_tienda/admin/reporte_transferencias.php" class="quick-btn quick-btn-success"> Auditoría de Pagos Virtuales</a>
<a href="manual.php" style="text-decoration: none;">
    <div style="display: inline-flex; align-items: center; gap: 8px; background-color: #0284c7; color: #ffffff; padding: 10px 18px; border-radius: 6px; font-weight: 600; cursor: pointer;">
        📖 Manual de Usuario
    </div>
</a>
<a href="/mi_tienda/admin/dias_laborados.php" style="text-decoration: none;">
    <div style="display: inline-flex; align-items: center; gap: 8px; background-color: #059669; color: #ffffff; padding: 10px 18px; border-radius: 6px; font-weight: 600; cursor: pointer;">
        🗓️ Días Laborados
    </div>
</a>
<button type="button" onclick="openSupportModal()" style="display: inline-flex; align-items: center; gap: 8px; background-color: #7c3aed; color: #ffffff; padding: 10px 18px; border-radius: 6px; font-weight: 700; border: none; cursor: pointer; font-size: 14px;">
    🤝 Apoyo en Turno
</button>

</div>

</div>
<div class="header-right">
    <a href="/mi_tienda/admin/login.php?logout=1" style="background-color: #dc2626 !important; color: #ffffff !important; padding: 10px 16px !important; border-radius: 6px !important; font-weight: bold !important; text-decoration: none !important; display: inline-flex !important; align-items: center !important; gap: 6px !important; border: 1px solid #b91c1c !important; font-size: 14px !important;">
        🚪 Cerrar sesión
    </a>
</div>
</header>

<div class="container">

<?php if($saleError!==''):?>
<div class="sale-error"><?=htmlspecialchars($saleError,ENT_QUOTES,'UTF-8')?></div>
<?php endif;?>

<div class="pos-layout">

<div class="breadcrumb">
<span onclick="goToCategories()" style="cursor:pointer;font-weight:bold;color:#0078d4;">Todos los Productos</span>
<?php if($currentCategoryId>0):?> › <span onclick="goToCategory(<?=$currentCategoryId?>)" style="cursor:pointer;font-weight:bold;color:#0078d4;"><?=htmlspecialchars($currentCategoryName,ENT_QUOTES,'UTF-8')?></span><?php endif;?>
<?php if($currentSubcategoryId>0):?> › <span><?=htmlspecialchars($currentSubcategoryName,ENT_QUOTES,'UTF-8')?></span><?php endif;?>
</div>

<!-- NAVEGACIÓN RÁPIDA DE CATEGORÍAS Y SUBCATEGORÍAS VISIBLES -->
<div class="cat-nav-bar" style="display:flex;gap:8px;flex-wrap:wrap;margin:10px 0;">
    <?php if($currentCategoryId === 0): ?>
        <?php foreach($categories as $catItem): ?>
            <button type="button" class="btn" onclick="goToCategory(<?= (int)$catItem['id'] ?>)" style="padding:6px 12px;font-size:13px;border-radius:20px;background:#e2e8f0;color:#1e293b;border:1px solid #cbd5e1;cursor:pointer;font-weight:bold;">
                📁 <?= htmlspecialchars($catItem['name'], ENT_QUOTES, 'UTF-8') ?>
            </button>
        <?php endforeach; ?>
    <?php elseif($currentSubcategoryId === 0 && !empty($subcategories)): ?>
        <button type="button" class="btn" onclick="goToCategories()" style="padding:6px 12px;font-size:13px;border-radius:20px;background:#0078d4;color:#fff;border:none;cursor:pointer;font-weight:bold;">
            « Ver Todas las Categorías
        </button>
        <?php foreach($subcategories as $subItem): ?>
            <button type="button" class="btn" onclick="goToSubcategory(<?= (int)$currentCategoryId ?>, <?= (int)$subItem['id'] ?>)" style="padding:6px 12px;font-size:13px;border-radius:20px;background:#f1f5f9;color:#334155;border:1px solid #cbd5e1;cursor:pointer;font-weight:bold;">
                📂 <?= htmlspecialchars($subItem['name'], ENT_QUOTES, 'UTF-8') ?>
            </button>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<!-- BUSCADOR CON AUTOFOCUS POR DEFECTO -->
<div class="pos-search-wrapper" style="margin:8px 0 12px">
<label for="global-search" class="sr-only">Buscar productos</label>
<div class="pos-search">
<input id="global-search" type="search" inputmode="search" placeholder="Buscar producto (nombre o SKU)" autocomplete="off" autofocus>
<button id="global-search-clear" type="button" aria-label="Limpiar">✕</button>
</div>
</div>

<h3>Productos</h3>
<?php if($currentSubcategoryId>0):?>
<button class="btn" onclick="goToCategory(<?=$currentCategoryId?>)" style="margin-bottom:10px;">⬅ Volver a subcategorías</button>
<?php endif;?>

<div class="grid-tactil" id="products-grid">
<?php if(empty($products)): ?>
    <div style="grid-column: 1 / -1; padding: 20px; background: #fff3cd; color: #856404; border-radius: 8px; border: 1px solid #ffeeba;">
        No hay productos disponibles para esta categoría o visibilidad en la sucursal actual.
    </div>
<?php endif; ?>

<?php foreach($products as $p):
$available=(int)$p['stock_available'];
$factor=max(1,(int)$p['conversion_factor']);
$disabled=$available<=0;
$name=(string)$p['display_name'];
$jsData=[
    'id'=>(int)$p['product_id'],
    'tier' => $p['tier_id'] !== null ? (int)$p['tier_id'] : null,
    'name'=>$name,
    'price'=>(float)$p['price'],
    'image'=>(string)($p['image']??''),
    'label'=>(string)($p['unit_label']??'unidad'),
    'factor'=>$factor,
    'stock'=>$available,
    'stockUnits'=>(int)$p['stock_units']
];
?>
<div class="product-card <?=$disabled?'disabled':''?>"
 data-product='<?=htmlspecialchars(json_encode($jsData,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),ENT_QUOTES,'UTF-8')?>'
 data-product-name="<?=htmlspecialchars($name,ENT_QUOTES,'UTF-8')?>"
 data-product-sku="<?=htmlspecialchars($p['sku']??'',ENT_QUOTES,'UTF-8')?>"
 onclick="<?=$disabled?'':'addCardToCart(this)'?>">

<?php if(!empty($p['image'])):?>
<img src="/mi_tienda/uploads/products/<?=htmlspecialchars($p['image'],ENT_QUOTES,'UTF-8')?>" alt="">
<?php else:?>
<img src="/mi_tienda/uploads/products/no-image.png" alt="">
<?php endif;?>

<div class="product-name"><?=htmlspecialchars($name,ENT_QUOTES,'UTF-8')?></div>
<div class="product-price">$<?=number_format((float)$p['price'],0,',','.')?></div>
<div class="product-stock" style="color:<?=$disabled?'#d9534f':'#0a6'?>">
Stock: <?=$available?> <?=htmlspecialchars($p['unit_label']??'unidad',ENT_QUOTES,'UTF-8')?>
</div>
<?php if($factor>1):?>
<div class="stock-equivalence">1 presentación = <?=$factor?> unidades mínimas · Stock físico: <?=(int)$p['stock_units']?></div>
<?php endif;?>
</div>
<?php endforeach;?>
</div>

<div class="pos-right">
<div class="cart-header-wrapper">
    <h3>Carrito</h3>
    <span class="ticket-rename-btn" onclick="renameCurrentTicket()" title="Cambiar nombre a esta cuenta en espera">✏️ Renombrar</span>
</div>

<!-- BARRA DE TICKETS / CUENTAS EN ESPERA -->
<div class="tickets-bar" id="tickets-bar"></div>

<!-- BARRA DE CLIENTE SELECCIONADO EN TICKET -->
<div class="customer-box">
    <div class="customer-info" id="cust-info-display">
        <strong>Consumidor Final</strong>
        <small>CC: 222222222222</small>
    </div>
    <div class="customer-actions">
        <button class="btn-cust" type="button" onclick="openSearchCustModal()">🔍 Buscar</button>
        <button class="btn-cust" type="button" onclick="openNewCustModal()">+ Nuevo</button>
    </div>
</div>

<div class="cart-panel">
<table class="cart">
<thead><tr><th>Prod.</th><th>Present.</th><th>Cant.</th><th>Subt.</th><th></th></tr></thead>
<tbody id="cart-body"></tbody>
</table>
</div>

<div class="cart-total">Total: $<span id="total">0</span></div>
<div class="cart-actions">
<button class="btn btn-danger" type="button" onclick="clearCart()">Limpiar</button>
<button class="btn btn-secondary" type="button" id="open-cash-panel-2">Cobrar</button>
</div>

<form action="?action=sell&cat=<?=$currentCategoryId?>&sub=<?=$currentSubcategoryId?>" method="POST" id="sell-form">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="items" id="items-input">
    <input type="hidden" name="payments_json" id="payments-json-input">
    <!-- CAMPOS OCULTOS DE CLIENTE -->
    <input type="hidden" name="customer_id" id="cust-id-input">
    <input type="hidden" name="customer_name" id="cust-name-input">
    <input type="hidden" name="customer_doc_type" id="cust-doctype-input">
    <input type="hidden" name="customer_doc_num" id="cust-docnum-input">
    <input type="hidden" name="customer_phone" id="cust-phone-input">
    <input type="hidden" name="customer_email" id="cust-email-input">
    <input type="hidden" name="customer_address" id="cust-address-input">
</form>

<!-- MODAL COBRO MULTI-PAGO -->
<div id="cash-panel" class="cash-panel" aria-hidden="true" style="display:none">
<div class="cash-panel-inner">
<h2>Cobrar Venta</h2>

<div class="summary-box">
    <div class="row total-row">
        <span>Total a Pagar:</span>
        <span id="cp-total">$ 0</span>
    </div>
    <div class="row pending-row">
        <span>Falta por Pagar:</span>
        <span id="cp-pending">$ 0</span>
    </div>
    <div class="row change-row">
        <span>Vuelto / Cambio:</span>
        <span id="cp-change">$ 0</span>
    </div>
</div>

<div class="virtual-waiting-hint" id="virtual-status-hint">
    📡 Esperando transferencia(s) bancaria(s) en automático...
</div>

<!-- CRONÓMETRO OBLIGATORIO DE 180s ANTES DE HABILITAR SELECCIÓN MANUAL (< 1 HORA) -->
<div class="virtual-timer-bar" id="virtual-timer-bar">
    <span class="timer-badge" id="virtual-countdown-badge">⏳ 03:00</span>
    <button type="button" id="btn-manual-bt-select" class="btn-manual-bt" disabled onclick="toggleManualBtDrawer()">
        🔒 Selección manual en 180s
    </button>
</div>

<!-- LISTA DESPLEGABLE DE TRANSFERENCIAS PENDIENTES (< 1 HORA) -->
<div id="manual-bt-drawer" class="manual-bt-drawer">
    <div class="manual-bt-drawer-header">
        <span>📲 Transferencias disponibles (última 1 hora)</span>
        <button type="button" onclick="loadPendingTransfersManual()" style="background:none;border:none;color:#0284c7;font-weight:bold;cursor:pointer;font-size:11px;">🔄 Actualizar</button>
    </div>
    <div id="manual-bt-list"></div>
</div>

<div style="font-size:12px; font-weight:bold; color:#475569; margin-bottom:6px;">MÉTODOS DE PAGO:</div>
<div class="pay-inputs-list" id="pay-inputs-list"></div>

<button type="button" class="btn-add-custom-pay" onclick="addCustomPayRow()">+ Agregar otro canal / pago extra</button>

<div class="numpad">
<button data-key="7" type="button">7</button><button data-key="8" type="button">8</button><button data-key="9" type="button">9</button>
<button data-key="4" type="button">4</button><button data-key="5" type="button">5</button><button data-key="6" type="button">6</button>
<button data-key="1" type="button">1</button><button data-key="2" type="button">2</button><button data-key="3" type="button">3</button>
<button data-key="0" type="button">0</button><button data-key="." type="button">.</button><button data-key="back" type="button">⌫</button>
</div>

<div class="actions">
<button id="cp-cancel" class="btn secondary" type="button">Cancelar</button>
<button id="cp-confirm" class="btn primary" disabled type="button">Confirmar Venta (Enter ↵)</button>
</div>

<div id="cp-overpay-note" class="overpay-cash-note"></div>
<div id="cp-transfers-list" class="transfers-detected-list"></div>
<div id="cp-error" class="error"></div>
</div>
</div>

</div>
</div>
</div>

<!-- MODAL REGISTRO DE TURNO DE APOYO (2DO CAJERO EN EL MISMO LOCAL) -->
<div class="modal-overlay" id="support-turn-modal" style="display:none">
<div class="modal-box">
    <h3>🤝 Registrar Turno de Apoyo</h3>
    <p style="font-size:13px;color:#475569;margin-top:0;line-height:1.4;">
        Sucursal: <strong><?= htmlspecialchars($currentBranchName, ENT_QUOTES, 'UTF-8') ?></strong><br>
        Marca tu entrada al llegar a apoyar y tu salida al terminar sin cerrar la caja principal.
    </p>
    <form id="support-turn-form" onsubmit="submitSupportAttendance(event)">
        <div class="form-group">
            <label for="sup-event-type">Tipo de Marcación:</label>
            <select id="sup-event-type" required>
                <option value="entrada">🟢 Marcar ENTRADA de Apoyo</option>
                <option value="salida">🔴 Marcar SALIDA de Apoyo (Calcula horas/día)</option>
            </select>
        </div>

        <div class="form-group">
            <label for="sup-user-id">Cajero / Auxiliar de Apoyo:</label>
            <select id="sup-user-id" required>
                <option value="">-- Selecciona tu nombre --</option>
                <?php foreach ($supportUsersList as $su): ?>
                    <option value="<?= (int)$su['id'] ?>">
                        <?= htmlspecialchars($su['name'] . ' (' . $su['email'] . ')', ENT_QUOTES, 'UTF-8') ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="form-group">
            <label for="sup-password">Tu Contraseña:</label>
            <input type="password" id="sup-password" required placeholder="Digita tu contraseña personal" autocomplete="current-password">
        </div>

        <div id="sup-feedback" style="display:none;padding:10px;border-radius:6px;font-size:13px;font-weight:bold;margin-bottom:10px;"></div>

        <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:12px">
            <button type="button" class="btn btn-danger" onclick="closeSupportModal()">Cerrar</button>
            <button type="submit" id="btn-sup-submit" class="btn" style="background:#7c3aed;color:#fff;font-weight:bold;">Registrar Marcación</button>
        </div>
    </form>
</div>
</div>

<!-- MODAL BÚSQUEDA DE CLIENTE -->
<div class="modal-overlay" id="search-cust-modal" style="display:none">
<div class="modal-box">
<h3>Buscar Cliente</h3>
<div class="form-group">
    <input type="text" id="cust-search-query" placeholder="Escriba mínimo 2 letras (Nombre, Cédula/NIT o Teléfono)..." autocomplete="off">
</div>
<div id="cust-search-results" style="max-height:200px;overflow-y:auto;margin-bottom:10px;"></div>
<div style="display:flex;gap:8px;justify-content:space-between">
    <button type="button" class="btn-cust" onclick="selectCustomer(defaultCustomer)">Consumidor Final</button>
    <button type="button" class="btn btn-danger" onclick="closeSearchCustModal()">Cerrar</button>
</div>
</div>
</div>

<!-- MODAL NUEVO CLIENTE -->
<div class="modal-overlay" id="new-cust-modal" style="display:none">
<div class="modal-box">
<h3>Registrar Nuevo Cliente</h3>
<form id="new-cust-form" onsubmit="saveNewCustomer(event)">
    <div class="form-group">
        <label>Nombre / Razón Social *</label>
        <input type="text" id="nc-name" required placeholder="Ej: Juan Pérez o Distribuidora S.A.S">
    </div>
    <div style="display:flex;gap:8px">
        <div class="form-group" style="flex:1">
            <label>Tipo Doc.</label>
            <select id="nc-doctype">
                <option value="CC">CC (Cédula)</option>
                <option value="NIT">NIT (Empresa)</option>
                <option value="CE">CE (Extranjería)</option>
                <option value="PP">Pasaporte</option>
            </select>
        </div>
        <div class="form-group" style="flex:2">
            <label>N° Documento / NIT</label>
            <input type="text" id="nc-docnum" placeholder="Ej: 1015234890">
        </div>
    </div>
    <div class="form-group">
        <label>Teléfono / WhatsApp</label>
        <input type="text" id="nc-phone" placeholder="Ej: 3001234567">
    </div>
    <div class="form-group">
        <label>Correo Electrónico (Fact. Electrónica)</label>
        <input type="email" id="nc-email" placeholder="cliente@correo.com">
    </div>
    <div class="form-group">
        <label>Dirección de Facturación</label>
        <input type="text" id="nc-address" placeholder="Ej: Calle 15 # 4-20">
    </div>
    <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:12px">
        <button type="button" class="btn btn-danger" onclick="closeNewCustModal()">Cancelar</button>
        <button type="submit" class="btn" style="background:#0078d4;color:#fff">Guardar y Seleccionar</button>
    </div>
</form>
</div>
</div>

<!-- MODAL CANTIDAD -->
<div class="modal-overlay" id="modal-overlay" style="display:none">
<div class="modal">
<h3 id="modal-product-name">Cantidad</h3>
<div id="modal-stock-info" style="font-size:13px;color:#666;margin-bottom:8px"></div>
<input type="number" id="modal-qty" min="1" step="1" value="1">
<div class="modal-buttons">
<button type="button" class="btn btn-danger" onclick="closeQtyModal()">Cancelar</button>
<button type="button" class="btn" onclick="confirmQty()">Agregar</button>
</div>
</div>
</div>

<audio id="beep-sound" src="data:audio/wav;base64,UklGRiQAAABXQVZFZm10IBAAAAABAAEAESsAACJWAAACABAAZGF0YQAAAAA="></audio>

<script>
const POS_CSRF_TOKEN = <?= json_encode($csrfToken, JSON_UNESCAPED_UNICODE) ?>;

function goToCategories(){location.href="pos.php?mode=tactil";}
function goToCategory(id){location.href="pos.php?mode=tactil&cat="+id;}
function goToSubcategory(cat,sub){location.href="pos.php?mode=tactil&cat="+cat+"&sub="+sub;}
function escapeHtml(s){const d=document.createElement('div');d.textContent=String(s??'');return d.innerHTML;}

/* ============================================================
   MODAL TURNO DE APOYO (2DO CAJERO EN EL MISMO LOCAL)
============================================================ */
function openSupportModal() {
    const modal = document.getElementById('support-turn-modal');
    const fb = document.getElementById('sup-feedback');
    const form = document.getElementById('support-turn-form');
    if (form) form.reset();
    if (fb) {
        fb.style.display = 'none';
        fb.textContent = '';
    }
    if (modal) modal.style.display = 'flex';
    document.getElementById('sup-user-id')?.focus();
}

function closeSupportModal() {
    const modal = document.getElementById('support-turn-modal');
    if (modal) modal.style.display = 'none';
    document.getElementById('global-search')?.focus();
}

function submitSupportAttendance(e) {
    e.preventDefault();
    const eventType = document.getElementById('sup-event-type').value;
    const supportUserId = document.getElementById('sup-user-id').value;
    const password = document.getElementById('sup-password').value;
    const fb = document.getElementById('sup-feedback');
    const btn = document.getElementById('btn-sup-submit');

    if (!supportUserId || !password) return;

    btn.disabled = true;
    btn.textContent = 'Verificando...';

    fetch('pos.php?action=support_attendance', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': POS_CSRF_TOKEN
        },
        body: JSON.stringify({
            csrf_token: POS_CSRF_TOKEN,
            event_type: eventType,
            support_user_id: Number(supportUserId),
            password: password
        })
    })
    .then(r => r.json())
    .then(data => {
        btn.disabled = false;
        btn.textContent = 'Registrar Marcación';
        fb.style.display = 'block';

        if (data.success) {
            fb.style.background = '#dcfce7';
            fb.style.color = '#166534';
            fb.style.border = '1px solid #86efac';
            fb.textContent = data.message;
            document.getElementById('sup-password').value = '';
        } else {
            fb.style.background = '#fee2e2';
            fb.style.color = '#991b1b';
            fb.style.border = '1px solid #fca5a5';
            fb.textContent = data.error || 'No se pudo registrar.';
        }
    })
    .catch(() => {
        btn.disabled = false;
        btn.textContent = 'Registrar Marcación';
        fb.style.display = 'block';
        fb.style.background = '#fee2e2';
        fb.style.color = '#991b1b';
        fb.textContent = 'Error de conexión con el servidor.';
    });
}

const defaultCustomer = { id: 1, name: 'Consumidor Final', doc_type: 'CC', doc_num: '222222222222', phone: '', email: '', address: '' };

/* ============================================================
   SONIDO + LECTURA POR VOZ DEL PAGO VIRTUAL (WEB SPEECH API)
============================================================ */
let audioCtx = null;

function unlockAudioContext() {
    try {
        if (!audioCtx) {
            const AudioContext = window.AudioContext || window.webkitAudioContext;
            if (AudioContext) audioCtx = new AudioContext();
        }
        if (audioCtx && audioCtx.state === 'suspended') {
            audioCtx.resume();
        }
        if ('speechSynthesis' in window) {
            window.speechSynthesis.getVoices();
        }
    } catch (e) {}
}

function speakVirtualPayment(senderName, amount, isPartial) {
    try {
        if (!('speechSynthesis' in window)) return;

        window.speechSynthesis.cancel();

        const cleanName = String(senderName || 'un cliente').toLowerCase();
        const roundedAmount = Math.round(Number(amount) || 0);
        const prefix = isPartial ? 'Abono recibido de ' : 'Recibiste una transferencia de ';
        const textToSpeak = `${prefix}${cleanName} por ${roundedAmount} pesos.`;

        const utterance = new SpeechSynthesisUtterance(textToSpeak);
        utterance.lang = 'es-CO';
        utterance.rate = 1.05;
        utterance.pitch = 1.0;
        utterance.volume = 1.0;

        const voices = window.speechSynthesis.getVoices();
        const spanishVoice = voices.find(v => v.lang.includes('es-CO') || v.lang.includes('es-MX') || v.lang.includes('es-ES') || v.lang.startsWith('es'));
        if (spanishVoice) {
            utterance.voice = spanishVoice;
        }

        setTimeout(() => {
            window.speechSynthesis.speak(utterance);
        }, 250);
    } catch (e) {}
}

function playPaymentApprovedSound() {
    try {
        unlockAudioContext();
        if (!audioCtx) return;

        const now = audioCtx.currentTime;

        const osc1 = audioCtx.createOscillator();
        const gain1 = audioCtx.createGain();
        osc1.type = 'sine';
        osc1.frequency.setValueAtTime(659.25, now);
        gain1.gain.setValueAtTime(0.3, now);
        gain1.gain.exponentialRampToValueAtTime(0.01, now + 0.15);
        osc1.connect(gain1);
        gain1.connect(audioCtx.destination);
        osc1.start(now);
        osc1.stop(now + 0.15);

        const osc2 = audioCtx.createOscillator();
        const gain2 = audioCtx.createGain();
        osc2.type = 'sine';
        osc2.frequency.setValueAtTime(1046.50, now + 0.12);
        gain2.gain.setValueAtTime(0.4, now + 0.12);
        gain2.gain.exponentialRampToValueAtTime(0.001, now + 0.65);
        osc2.connect(gain2);
        gain2.connect(audioCtx.destination);
        osc2.start(now + 0.12);
        osc2.stop(now + 0.65);
    } catch (e) {}
}

/* ============================================================
   ESCUCHA AUTOMÁTICA + CRONÓMETRO OBLIGATORIO DE 180s (3 MIN)
============================================================ */
const MANUAL_WAIT_SECONDS = 180;
let virtualCheckInterval = null;
let manualUnlockTimerInterval = null;
let manualSecondsRemaining = MANUAL_WAIT_SECONDS;
let isManualUnlocked = false;
let autoConfirmTimeout = null;
let detectedTransfers = [];
let ignoredTransferIds = [];

function getTotalVirtualDetected() {
    return detectedTransfers.reduce((sum, t) => sum + (Number(t.amount) || 0), 0);
}

function formatSecondsMMSS(sec) {
    const s = Math.max(0, Math.floor(sec));
    const mins = String(Math.floor(s / 60)).padStart(2, '0');
    const rem = String(s % 60).padStart(2, '0');
    return `${mins}:${rem}`;
}

function updateManualTimerUI() {
    const badge = document.getElementById('virtual-countdown-badge');
    const btn = document.getElementById('btn-manual-bt-select');
    if (!badge || !btn) return;

    if (isManualUnlocked || manualSecondsRemaining <= 0) {
        isManualUnlocked = true;
        badge.textContent = '✅ 00:00';
        badge.classList.add('ready');
        btn.disabled = false;
        btn.classList.add('unlocked');
        btn.textContent = '📋 Seleccionar transferencia manual';
    } else {
        badge.textContent = `⏳ ${formatSecondsMMSS(manualSecondsRemaining)}`;
        badge.classList.remove('ready');
        btn.disabled = true;
        btn.classList.remove('unlocked');
        btn.textContent = `🔒 Manual disponible en ${manualSecondsRemaining}s`;
    }
}

function startManualUnlockCountdown() {
    if (manualUnlockTimerInterval) {
        clearInterval(manualUnlockTimerInterval);
        manualUnlockTimerInterval = null;
    }
    manualSecondsRemaining = MANUAL_WAIT_SECONDS;
    isManualUnlocked = false;

    const drawer = document.getElementById('manual-bt-drawer');
    if (drawer) drawer.style.display = 'none';

    updateManualTimerUI();

    manualUnlockTimerInterval = setInterval(() => {
        manualSecondsRemaining--;
        if (manualSecondsRemaining <= 0) {
            manualSecondsRemaining = 0;
            isManualUnlocked = true;
            clearInterval(manualUnlockTimerInterval);
            manualUnlockTimerInterval = null;
        }
        updateManualTimerUI();
    }, 1000);
}

function stopManualUnlockCountdown() {
    if (manualUnlockTimerInterval) {
        clearInterval(manualUnlockTimerInterval);
        manualUnlockTimerInterval = null;
    }
}

function toggleManualBtDrawer() {
    if (!isManualUnlocked) return;
    const drawer = document.getElementById('manual-bt-drawer');
    if (!drawer) return;

    if (drawer.style.display === 'block') {
        drawer.style.display = 'none';
    } else {
        drawer.style.display = 'block';
        loadPendingTransfersManual();
    }
}

function loadPendingTransfersManual() {
    if (!isManualUnlocked) return;
    const listEl = document.getElementById('manual-bt-list');
    if (!listEl) return;

    listEl.innerHTML = '<div style="font-size:12px;color:#475569;padding:6px;">Buscando transferencias disponibles (< 1 hora)...</div>';

    const alreadyPicked = detectedTransfers.map(t => Number(t.id));
    const excludeParam = alreadyPicked.length > 0 ? `&exclude_ids=${alreadyPicked.join(',')}` : '';

    fetch(`pos.php?action=list_pending_transfers${excludeParam}`)
        .then(r => {
            if (r.redirected) { window.location.href = r.url; return null; }
            return r.json();
        })
        .then(data => {
            if (!data) return;
            const rows = (data && Array.isArray(data.transfers)) ? data.transfers : [];
            if (rows.length === 0) {
                listEl.innerHTML = '<div style="font-size:12px;color:#64748b;padding:6px;">No hay transferencias disponibles en la última hora.</div>';
                return;
            }

            listEl.innerHTML = rows.map(row => {
                const payload = encodeURIComponent(JSON.stringify({
                    id: Number(row.id),
                    sender_name: row.sender_name,
                    amount: Number(row.amount),
                    transfer_time: row.transfer_time
                }));
                return `
                    <div class="manual-bt-item">
                        <div>
                            <strong>#${Number(row.id)} · $${Number(row.amount).toLocaleString('es-CO')}</strong><br>
                            <span>${escapeHtml(row.sender_name)} (${escapeHtml(row.transfer_time)})</span><br>
                            <small style="color:#d97706;">Vigencia restante: ${Number(row.remaining_minutes)} min</small>
                        </div>
                        <button type="button" class="btn-pick-bt" onclick="applyManualTransfer('${payload}')">
                            + Aplicar
                        </button>
                    </div>
                `;
            }).join('');
        })
        .catch(() => {
            listEl.innerHTML = '<div style="font-size:12px;color:#dc2626;padding:6px;">Error al consultar transferencias pendientes.</div>';
        });
}

function applyManualTransfer(encodedJson) {
    if (!isManualUnlocked) return;
    let bt = null;
    try { bt = JSON.parse(decodeURIComponent(encodedJson)); } catch (e) { return; }
    if (!bt || !bt.id) return;

    const newId = Number(bt.id);
    if (detectedTransfers.some(t => Number(t.id) === newId)) return;

    detectedTransfers.push({
        id: newId,
        sender_name: bt.sender_name,
        amount: Number(bt.amount) || 0,
        transfer_time: bt.transfer_time,
        manual_select: true
    });

    ignoredTransferIds = ignoredTransferIds.filter(id => id !== newId);

    renderDetectedTransfers();
    updatePayTotals();
    loadPendingTransfersManual();

    const totalOrder = parseVal(document.getElementById('total').textContent);
    const cashVal = parseVal(document.getElementById('pay-input-efectivo')?.value || 0);
    const pendingAfter = Math.max(0, totalOrder - getTotalVirtualDetected() - cashVal);
    const hintBox = document.getElementById('virtual-status-hint');

    if (hintBox) {
        if (pendingAfter > 0.01) {
            hintBox.style.display = 'block';
            hintBox.textContent = `⏳ Transferencia #${newId} aplicada manualmente. Faltan $${pendingAfter.toLocaleString('es-CO')}.`;
        } else {
            hintBox.style.display = 'none';
        }
    }
}

function renderDetectedTransfers() {
    const listContainer = document.getElementById('cp-transfers-list');
    const virtInput = document.getElementById('pay-input-Pago Virtual');
    const totalVirtual = getTotalVirtualDetected();

    if (virtInput) {
        virtInput.value = totalVirtual > 0 ? totalVirtual.toLocaleString('es-CO') : '';
        if (totalVirtual > 0) {
            virtInput.classList.add('virtual-verified');
        } else {
            virtInput.classList.remove('virtual-verified');
        }
    }

    if (!listContainer) return;

    if (detectedTransfers.length === 0) {
        listContainer.innerHTML = '';
        return;
    }

    listContainer.innerHTML = detectedTransfers.map((t, index) => `
        <div class="transfer-card">
            <div>
                <strong>✅ Pago Virtual #${index + 1}${t.manual_select ? ' (Manual)' : ''}: $${Number(t.amount).toLocaleString('es-CO')}</strong><br>
                <span>De: ${escapeHtml(t.sender_name)} (${escapeHtml(t.transfer_time)})</span>
            </div>
            <button type="button" class="btn-remove-bt" onclick="ignoreSingleTransfer(${Number(t.id)})" title="Quitar si no es de este cliente">
                ✕ No es mío
            </button>
        </div>
    `).join('');
}

function ignoreSingleTransfer(transferId) {
    if (autoConfirmTimeout) {
        clearTimeout(autoConfirmTimeout);
        autoConfirmTimeout = null;
    }
    if ('speechSynthesis' in window) {
        window.speechSynthesis.cancel();
    }

    const cleanId = Number(transferId);
    detectedTransfers = detectedTransfers.filter(t => Number(t.id) !== cleanId);
    if (!ignoredTransferIds.includes(cleanId)) {
        ignoredTransferIds.push(cleanId);
    }

    renderDetectedTransfers();
    updatePayTotals();
    if (isManualUnlocked) {
        loadPendingTransfersManual();
    }
    startVirtualPaymentListener(true);
}

function startVirtualPaymentListener(keepState = false) {
    stopVirtualPaymentListener();

    if (!keepState) {
        detectedTransfers = [];
        ignoredTransferIds = [];
        renderDetectedTransfers();
        startManualUnlockCountdown();
    }

    const hintBox = document.getElementById('virtual-status-hint');
    if (hintBox) {
        hintBox.style.display = 'block';
        hintBox.textContent = detectedTransfers.length > 0
            ? `📡 ${detectedTransfers.length} transferencia(s) recibida(s). Esperando siguiente abono o efectivo...`
            : '📡 Esperando transferencia(s) bancaria(s) en automático...';
    }

    unlockAudioContext();

    virtualCheckInterval = setInterval(() => {
        const totalOrder = parseVal(document.getElementById('total').textContent);
        const cashVal = parseVal(document.getElementById('pay-input-efectivo')?.value || 0);
        const virtualSum = getTotalVirtualDetected();
        const amountToVerify = Math.max(0, totalOrder - cashVal - virtualSum);

        if (amountToVerify <= 0.01) return;

        const allExcluded = [
            ...ignoredTransferIds,
            ...detectedTransfers.map(t => Number(t.id))
        ];
        const ignoreParam = allExcluded.length > 0 ? `&ignore_ids=${allExcluded.join(',')}` : '';

        fetch(`pos.php?action=check_virtual_payment&amount=${amountToVerify}${ignoreParam}`)
            .then(r => {
                if (r.redirected) {
                    stopVirtualPaymentListener();
                    stopManualUnlockCountdown();
                    window.location.href = r.url;
                    return null;
                }
                return r.json();
            })
            .then(data => {
                if (!data) return;
                if (data.found && data.transfer) {
                    const newId = Number(data.transfer.id);
                    if (detectedTransfers.some(t => Number(t.id) === newId)) return;

                    const transferAmt = Number(data.transfer.amount) || 0;
                    detectedTransfers.push({
                        id: newId,
                        sender_name: data.transfer.sender_name,
                        amount: transferAmt,
                        transfer_time: data.transfer.transfer_time,
                        manual_select: false
                    });

                    renderDetectedTransfers();
                    updatePayTotals();

                    const newVirtualSum = getTotalVirtualDetected();
                    const pendingAfter = Math.max(0, totalOrder - newVirtualSum - cashVal);
                    const isPartial = pendingAfter > 0.01;

                    playPaymentApprovedSound();
                    speakVirtualPayment(data.transfer.sender_name, transferAmt, isPartial);

                    if (hintBox) {
                        if (isPartial) {
                            hintBox.style.display = 'block';
                            hintBox.textContent = `⏳ Abono recibido. Aún faltan $${pendingAfter.toLocaleString('es-CO')} (esperando otro pago virtual o efectivo)...`;
                        } else {
                            hintBox.style.display = 'none';
                        }
                    }

                    const confirmBtn = document.getElementById('cp-confirm');
                    if (!isPartial && confirmBtn && !confirmBtn.disabled) {
                        stopVirtualPaymentListener();
                        stopManualUnlockCountdown();
                        autoConfirmTimeout = setTimeout(() => {
                            if (detectedTransfers.length > 0 && !confirmBtn.disabled) {
                                confirmBtn.click();
                            }
                        }, 4500);
                    }
                }
            })
            .catch(() => {});
    }, 3000);
}

function stopVirtualPaymentListener() {
    if (virtualCheckInterval) {
        clearInterval(virtualCheckInterval);
        virtualCheckInterval = null;
    }
    if (autoConfirmTimeout) {
        clearTimeout(autoConfirmTimeout);
        autoConfirmTimeout = null;
    }
}

/* ============================================================
   FUNCIONES DE FORMATO MONETARIO (COLOMBIA / SEPARACIÓN DE MILES)
============================================================ */
function moneyFormat(v) {
    const num = Number(v) || 0;
    return '$ ' + num.toLocaleString('es-CO', { minimumFractionDigits: 0, maximumFractionDigits: 2 });
}

function parseVal(v) {
    if (typeof v === 'number') return v;
    let str = String(v || '').trim();
    if (!str) return 0;

    str = str.replace(/\$/g, '').trim();

    if (str.includes('.') && str.includes(',')) {
        str = str.replace(/\./g, '').replace(',', '.');
    } else if (str.includes('.')) {
        const parts = str.split('.');
        if (parts.length > 2 || (parts.length === 2 && parts[1].length === 3)) {
            str = str.replace(/\./g, '');
        }
    } else if (str.includes(',')) {
        str = str.replace(',', '.');
    }

    str = str.replace(/[^\d.]/g, '');
    return parseFloat(str) || 0;
}

function formatLiveInput(inp) {
    if (inp.readOnly) return;
    let raw = inp.value.replace(/[^\d]/g, '');
    if (!raw) {
        inp.value = '';
        return;
    }
    let val = parseInt(raw, 10);
    inp.value = val.toLocaleString('es-CO');
}

/* ============================================================
   ESTADO MULTI-TICKETS (CUENTAS EN ESPERA) Y CLIENTE
============================================================ */
let tickets = [];
let activeTicketIndex = 0;

function loadTickets() {
    try {
        tickets = JSON.parse(localStorage.getItem('pos_tickets') || 'null');
    } catch(e) { tickets = null; }

    if (!Array.isArray(tickets) || tickets.length === 0) {
        let oldCart = [];
        try { oldCart = JSON.parse(localStorage.getItem('pos_cart') || '[]'); } catch(e){}
        tickets = [{
            id: Date.now(),
            name: 'Ticket 1',
            items: Array.isArray(oldCart) ? oldCart : [],
            customer: {...defaultCustomer}
        }];
        try { localStorage.removeItem('pos_cart'); } catch(e){}
    }

    try {
        let savedIndex = parseInt(localStorage.getItem('pos_active_ticket') || '0', 10);
        activeTicketIndex = (savedIndex >= 0 && savedIndex < tickets.length) ? savedIndex : 0;
    } catch(e) { activeTicketIndex = 0; }
}

loadTickets();

(function(){
    try{
        const p=new URLSearchParams(location.search);
        if(p.get('cleancart')==='1'){
            const u=new URL(location.href);
            u.searchParams.delete('cleancart');
            history.replaceState({},document.title,u.toString());
        }
    }catch(e){}
})();

function getCurrentTicket() {
    if (!tickets[activeTicketIndex]) activeTicketIndex = 0;
    if (!tickets[activeTicketIndex]) {
        tickets = [{ id: Date.now(), name: 'Ticket 1', items: [], customer: {...defaultCustomer} }];
        activeTicketIndex = 0;
    }
    if (!tickets[activeTicketIndex].customer) {
        tickets[activeTicketIndex].customer = {...defaultCustomer};
    }
    return tickets[activeTicketIndex];
}

function getCurrentCart() {
    return getCurrentTicket().items;
}

function saveTickets() {
    try {
        localStorage.setItem('pos_tickets', JSON.stringify(tickets));
        localStorage.setItem('pos_active_ticket', String(activeTicketIndex));
    } catch(e) {}
}

function renderTicketsBar() {
    const bar = document.getElementById('tickets-bar');
    if (!bar) return;

    let html = '';
    tickets.forEach((t, idx) => {
        const isActive = idx === activeTicketIndex;
        const itemCount = (t.items || []).reduce((sum, item) => sum + (Number(item.quantity) || 0), 0);
        
        html += `<div class="ticket-tab ${isActive ? 'active' : ''}" onclick="switchTicket(${idx})">
            <span>${escapeHtml(t.name || ('Ticket ' + (idx + 1)))}</span>
            ${itemCount > 0 ? `<span class="badge-count">${itemCount}</span>` : ''}
            <span class="close-tab" onclick="closeTicket(${idx}, event)" title="Cerrar esta cuenta">✕</span>
        </div>`;
    });

    html += `<button type="button" class="btn-add-ticket" onclick="addNewTicket()" title="Abrir una nueva cuenta en espera (+ F4)">+ Nuevo</button>`;

    bar.innerHTML = html;
}

function addNewTicket() {
    const nextNum = tickets.length + 1;
    tickets.push({
        id: Date.now(),
        name: 'Ticket ' + nextNum,
        items: [],
        customer: {...defaultCustomer}
    });
    activeTicketIndex = tickets.length - 1;
    saveTickets();
    renderCart();
    document.getElementById('global-search')?.focus();
}

function switchTicket(index) {
    if (index < 0 || index >= tickets.length) return;
    activeTicketIndex = index;
    saveTickets();
    renderCart();
    document.getElementById('global-search')?.focus();
}

function closeTicket(index, event) {
    if (event) event.stopPropagation();

    const t = tickets[index];
    if (!t) return;

    if (t.items && t.items.length > 0) {
        if (!confirm(`¿Desea cerrar y descartar la cuenta "${t.name}" con ${t.items.length} producto(s)?`)) {
            return;
        }
    }

    tickets.splice(index, 1);

    if (tickets.length === 0) {
        tickets = [{ id: Date.now(), name: 'Ticket 1', items: [], customer: {...defaultCustomer} }];
        activeTicketIndex = 0;
    } else if (activeTicketIndex >= tickets.length) {
        activeTicketIndex = tickets.length - 1;
    }

    saveTickets();
    renderCart();
    document.getElementById('global-search')?.focus();
}

function renameCurrentTicket() {
    const current = tickets[activeTicketIndex];
    if (!current) return;

    const newName = prompt('Nombre para esta cuenta / ticket (Ej: Cliente camisa azul, Mesa 2):', current.name);
    if (newName !== null) {
        const trimmed = newName.trim();
        current.name = trimmed !== '' ? trimmed : ('Ticket ' + (activeTicketIndex + 1));
        saveTickets();
        renderCart();
    }
}

/* GESTIÓN DE CLIENTES EN POS */
function renderCustomerDisplay() {
    const ticket = getCurrentTicket();
    const cust = ticket.customer || defaultCustomer;
    const disp = document.getElementById('cust-info-display');
    if (disp) {
        disp.innerHTML = `<strong>${escapeHtml(cust.name)}</strong>
        <small>${escapeHtml(cust.doc_type || 'CC')}: ${escapeHtml(cust.doc_num || 'S/N')} ${cust.phone ? '· Tel: '+escapeHtml(cust.phone) : ''}</small>`;
    }
    document.getElementById('cust-id-input').value = cust.id || '';
    document.getElementById('cust-name-input').value = cust.name || 'Consumidor Final';
    document.getElementById('cust-doctype-input').value = cust.doc_type || 'CC';
    document.getElementById('cust-docnum-input').value = cust.doc_num || '';
    document.getElementById('cust-phone-input').value = cust.phone || '';
    document.getElementById('cust-email-input').value = cust.email || '';
    document.getElementById('cust-address-input').value = cust.address || '';
}

function selectCustomer(cust) {
    const ticket = getCurrentTicket();
    ticket.customer = cust;
    saveTickets();
    renderCustomerDisplay();
    closeSearchCustModal();
}

function openSearchCustModal() {
    document.getElementById('search-cust-modal').style.display = 'flex';
    const q = document.getElementById('cust-search-query');
    const res = document.getElementById('cust-search-results');
    q.value = '';
    if (res) {
        res.innerHTML = '<div style="padding:10px;color:#64748b;font-size:13px;">Escriba al menos 2 caracteres para buscar...</div>';
    }
    q.focus();
}

function closeSearchCustModal() {
    document.getElementById('search-cust-modal').style.display = 'none';
}

function searchCustomers(query) {
    const res = document.getElementById('cust-search-results');
    const trimmed = String(query || '').trim();
    if (trimmed.length < 2) {
        if (res) res.innerHTML = '<div style="padding:10px;color:#64748b;font-size:13px;">Escriba al menos 2 caracteres para buscar...</div>';
        return;
    }

    fetch('pos.php?action=search_customer&q=' + encodeURIComponent(trimmed))
        .then(r => {
            if (r.redirected) { window.location.href = r.url; return null; }
            return r.json();
        })
        .then(data => {
            if (!data) return;
            if (!data.length) { res.innerHTML = '<div style="padding:10px;color:#777">No se encontraron clientes.</div>'; return; }
            res.innerHTML = '';
            data.forEach(c => {
                const item = document.createElement('div');
                item.className = 'cust-search-item';
                item.innerHTML = `<strong>${escapeHtml(c.name)}</strong> (${escapeHtml(c.doc_type)}: ${escapeHtml(c.doc_num)})` +
                    (c.phone ? `<br><small>Tel: ${escapeHtml(c.phone)}</small>` : '');
                item.addEventListener('click', () => selectCustomer(c));
                res.appendChild(item);
            });
        });
}

let searchCustTimer = null;
document.getElementById('cust-search-query')?.addEventListener('input', function() {
    clearTimeout(searchCustTimer);
    searchCustTimer = setTimeout(() => searchCustomers(this.value), 180);
});

function openNewCustModal() {
    document.getElementById('new-cust-modal').style.display = 'flex';
    document.getElementById('nc-name').focus();
}

function closeNewCustModal() {
    document.getElementById('new-cust-modal').style.display = 'none';
}

function saveNewCustomer(e) {
    e.preventDefault();

    const nameInput    = document.getElementById('nc-name');
    const docTypeInput = document.getElementById('nc-doctype');
    const docNumInput  = document.getElementById('nc-docnum');
    const phoneInput   = document.getElementById('nc-phone');
    const emailInput   = document.getElementById('nc-email');
    const addressInput = document.getElementById('nc-address');

    const data = {
        csrf_token: POS_CSRF_TOKEN,
        name: nameInput ? nameInput.value.trim() : '',
        doc_type: docTypeInput ? docTypeInput.value : 'CC',
        doc_num: docNumInput ? docNumInput.value.trim() : '',
        phone: phoneInput ? phoneInput.value.trim() : '',
        email: emailInput ? emailInput.value.trim() : '',
        address: addressInput ? addressInput.value.trim() : ''
    };

    if (!data.name) {
        alert('El nombre o razón social es obligatorio.');
        return;
    }

    fetch('pos.php?action=create_customer', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': POS_CSRF_TOKEN
        },
        body: JSON.stringify(data)
    })
    .then(async response => {
        if (response.redirected) {
            window.location.href = response.url;
            return null;
        }
        const rawText = await response.text();
        try {
            return JSON.parse(rawText);
        } catch (err) {
            throw new Error("Respuesta no válida del servidor: " + rawText);
        }
    })
    .then(res => {
        if (!res) return;
        if (res.success) {
            selectCustomer(res.customer);
            closeNewCustModal();
            document.getElementById('new-cust-form').reset();
        } else {
            alert(res.error || 'No se pudo guardar el cliente.');
        }
    })
    .catch(error => {
        alert('Error al guardar cliente: ' + error.message);
    });
}

function cardData(card){
    try{return JSON.parse(card.getAttribute('data-product')||'{}');}catch(e){return {};}
}

function addCardToCart(card){
    const p=cardData(card);
    if(!p.id||p.stock<=0)return;
    addToCart(p,1);
}

function cartUsedStock(productId){
    let totalUnits = 0;
    tickets.forEach(ticket => {
        (ticket.items || []).forEach(x => {
            if (Number(x.product_id) === Number(productId)) {
                totalUnits += (Number(x.quantity) || 0) * (Number(x.conversion_factor) || 1);
            }
        });
    });
    return totalUnits;
}

function addToCart(p,quantity=1){
    quantity=parseInt(quantity,10)||1;
    if(quantity<=0)return;

    const required=quantity*(parseInt(p.factor,10)||1);
    const already=cartUsedStock(p.id);
    const stockUnits=parseInt(p.stockUnits,10)||0;

    if(already+required>stockUnits){
        alert('Stock insuficiente. Disponible en inventario considerando cuentas abiertas: '+(stockUnits - already)+' unidades mínimas.');
        return;
    }

    const cart = getCurrentCart();
    const index=cart.findIndex(x=>
        Number(x.product_id)===Number(p.id)&&
        String(x.tier_id??'')===String(p.tier??'')
    );

    if(index>=0) cart[index].quantity+=quantity;
    else cart.push({
        product_id:Number(p.id),
        tier_id:p.tier===null?null:Number(p.tier),
        name:p.name,
        price:Number(p.price)||0,
        quantity:quantity,
        image:p.image||'',
        unit_label:p.label||'unidad',
        conversion_factor:parseInt(p.factor,10)||1,
        stock_units:stockUnits,
        stock_available:parseInt(p.stock,10)||0
    });

    renderCart();
    playBeep();
}

function renderCart(){
    const cart = getCurrentCart();
    const tbody=document.getElementById('cart-body');
    const totalEl=document.getElementById('total');
    const itemsInput=document.getElementById('items-input');

    renderTicketsBar();
    renderCustomerDisplay();

    if(!tbody||!totalEl||!itemsInput)return;

    let html='',total=0;

    cart.forEach((item,i)=>{
        const subtotal=(Number(item.price)||0)*(Number(item.quantity)||0);
        const units=(Number(item.quantity)||0)*(Number(item.conversion_factor)||1);
        total+=subtotal;

        html+=`<tr>
        <td>${escapeHtml(item.name)}</td>
        <td>${escapeHtml(item.unit_label||'unidad')}
        ${Number(item.conversion_factor)>1?`<span class="cart-equivalence">${units} unidades mín.</span>`:''}</td>
        <td>${item.quantity}</td>
        <td>$${subtotal.toLocaleString('es-CO', {minimumFractionDigits:0, maximumFractionDigits:2})}</td>
        <td><button class="btn btn-danger" type="button" onclick="removeItem(${i})">X</button></td>
        </tr>`;
    });

    tbody.innerHTML=html;
    totalEl.textContent=total.toLocaleString('es-CO', {minimumFractionDigits:0, maximumFractionDigits:2});
    itemsInput.value=JSON.stringify(cart);
    saveTickets();
}

function removeItem(i){
    const cart = getCurrentCart();
    cart.splice(i,1);
    renderCart();
}

function clearCart(){
    const cart = getCurrentCart();
    if(!cart.length)return;
    if(!confirm('¿Vaciar carrito de la cuenta activa?'))return;
    tickets[activeTicketIndex].items = [];
    renderCart();
}

/* CANTIDAD MODAL */
let currentProduct=null;

function openQtyModalFromCard(card){
    const p=cardData(card);
    if(!p.id||p.stock<=0)return;
    currentProduct=p;

    const overlay=document.getElementById('modal-overlay');
    const qty=document.getElementById('modal-qty');
    const title=document.getElementById('modal-product-name');
    const info=document.getElementById('modal-stock-info');

    title.textContent=p.name;
    qty.value=1;
    qty.max=p.stock;
    info.textContent='Disponible: '+p.stock+' '+p.label+
        (p.factor>1?' · '+p.factor+' unidades mínimas por presentación':'');
    overlay.style.display='flex';
    qty.focus();
}

function closeQtyModal(){
    document.getElementById('modal-overlay').style.display='none';
    currentProduct=null;
    document.getElementById('global-search')?.focus();
}

function confirmQty(){
    if(!currentProduct)return;
    const qty=parseInt(document.getElementById('modal-qty').value,10);
    if(!qty||qty<=0)return;
    addToCart(currentProduct,qty);
    closeQtyModal();
}

/* LONG PRESS */
document.querySelectorAll('.product-card:not(.disabled)').forEach(card=>{
    let timer=null,longPressed=false;

    const start=()=>{
        longPressed=false;
        timer=setTimeout(()=>{
            longPressed=true;
            openQtyModalFromCard(card);
        },500);
    };

    const cancel=()=>{
        if(timer){clearTimeout(timer);timer=null;}
        if(longPressed)setTimeout(()=>longPressed=false,100);
    };

    card.addEventListener('mousedown',start);
    card.addEventListener('touchstart',start,{passive:true});
    card.addEventListener('mouseup',cancel);
    card.addEventListener('mouseleave',cancel);
    card.addEventListener('touchend',cancel);
    card.addEventListener('touchcancel',cancel);

    card.addEventListener('click',e=>{
        if(longPressed){
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    },true);
});

/* ============================================================
   SISTEMA DE COBRO MULTI-MÉTODOS / PAGOS MIXTOS + OPCIÓN A PICOS
============================================================ */
let activePayInput = null;
let customPayCounter = 0;

const defaultPayMethods = [
    { key: 'Pago Virtual', label: '📱 Total Virtual 🔒', readonly: true },
    { key: 'efectivo', label: '💵 Efectivo Recibido', readonly: false },
];

function initPayInputs() {
    const list = document.getElementById('pay-inputs-list');
    if (!list) return;

    let html = '';
    defaultPayMethods.forEach(m => {
        const roAttr = m.readonly ? 'readonly tabindex="-1" title="Se suma automáticamente con cada transferencia SMS recibida o seleccionada tras 180s"' : '';
        html += `<div class="pay-input-item">
            <label for="pay-input-${m.key}">${m.label}</label>
            <input type="text" id="pay-input-${m.key}" class="pay-amount-input" data-method="${m.key}" inputmode="numeric" placeholder="0" autocomplete="off" ${roAttr}>
        </div>`;
    });

    list.innerHTML = html;
    customPayCounter = 0;

    attachPayInputEvents();
    activePayInput = document.getElementById('pay-input-efectivo');
}

function attachPayInputEvents() {
    document.querySelectorAll('.pay-amount-input').forEach(inp => {
        if (inp.readOnly) return;

        inp.removeEventListener('focus', onPayFocus);
        inp.removeEventListener('input', onPayInput);
        inp.removeEventListener('keydown', onPayKeydown);

        inp.addEventListener('focus', onPayFocus);
        inp.addEventListener('input', onPayInput);
        inp.addEventListener('keydown', onPayKeydown);
    });
}

function onPayFocus() {
    if (this.readOnly) return;
    activePayInput = this;
}

function onPayInput() {
    if (this.readOnly) return;
    formatLiveInput(this);
    updatePayTotals();
}

function onPayKeydown(e) {
    if (e.key === 'Enter' || e.key === 'Intro') {
        e.preventDefault();
        const confirmBtn = document.getElementById('cp-confirm');
        if (confirmBtn && !confirmBtn.disabled) {
            confirmBtn.click();
        }
    }
}

function addCustomPayRow() {
    customPayCounter++;
    const key = 'custom_' + customPayCounter;
    const name = prompt('Nombre del canal o pago adicional (Ej: Bono, Datafono, etc.):', 'Otro ' + customPayCounter);
    if (!name) return;

    const cleanName = name.trim();
    if (cleanName.toLowerCase() === 'pago virtual' || cleanName.toLowerCase() === 'virtual') {
        alert('El método Pago Virtual solo puede validarse mediante transferencia bancaria.');
        return;
    }

    const list = document.getElementById('pay-inputs-list');
    const div = document.createElement('div');
    div.className = 'pay-input-item';
    div.innerHTML = `
        <label for="pay-input-${key}">🏷️ ${escapeHtml(cleanName)}</label>
        <input type="text" id="pay-input-${key}" class="pay-amount-input" data-method="${escapeHtml(cleanName)}" inputmode="numeric" placeholder="0" autocomplete="off">
        <button type="button" class="remove-pay-btn" onclick="removePayRow(this)" title="Eliminar este canal">✕</button>
    `;
    list.appendChild(div);

    attachPayInputEvents();
    const newInp = div.querySelector('input');
    newInp.focus();
    updatePayTotals();
}

function removePayRow(btn) {
    const item = btn.closest('.pay-input-item');
    if (item) item.remove();
    updatePayTotals();
}

function updatePayTotals() {
    const totalOrder = parseVal(document.getElementById('total').textContent);
    const virtualSum = getTotalVirtualDetected();

    let cashReceived = 0;
    let customPaymentsSum = 0;

    document.querySelectorAll('.pay-amount-input').forEach(inp => {
        const val = parseVal(inp.value);
        const m = inp.getAttribute('data-method') || '';
        if (m === 'efectivo') {
            cashReceived = val;
        } else if (m !== 'Pago Virtual') {
            customPaymentsSum += val;
        }
    });

    const totalNonCash = virtualSum + customPaymentsSum;
    const pendingForCash = Math.max(0, totalOrder - totalNonCash);
    const totalCovered = totalNonCash + cashReceived;
    const pendingAmount = Math.max(0, totalOrder - totalCovered);

    const virtualOverpay = Math.max(0, virtualSum - Math.max(0, totalOrder - customPaymentsSum));
    const cashChange = (cashReceived > pendingForCash) ? (cashReceived - pendingForCash) : 0;
    const totalChangeToGive = cashChange + virtualOverpay;

    const overpayNoteEl = document.getElementById('cp-overpay-note');
    if (overpayNoteEl) {
        if (virtualOverpay > 0.01) {
            overpayNoteEl.style.display = 'block';
            overpayNoteEl.textContent = `💵 Excedente en transferencia: devolver ${moneyFormat(virtualOverpay)} en efectivo de la caja al cliente.`;
        } else {
            overpayNoteEl.style.display = 'none';
            overpayNoteEl.textContent = '';
        }
    }

    document.getElementById('cp-total').textContent = moneyFormat(totalOrder);
    document.getElementById('cp-pending').textContent = moneyFormat(pendingAmount);
    document.getElementById('cp-change').textContent = moneyFormat(totalChangeToGive);

    const confirmBtn = document.getElementById('cp-confirm');
    const errorEl = document.getElementById('cp-error');

    if (totalOrder <= 0) {
        confirmBtn.disabled = true;
        errorEl.textContent = 'El carrito está vacío.';
    } else if (totalCovered < totalOrder - 0.01) {
        confirmBtn.disabled = true;
        errorEl.textContent = 'Falta cubrir ' + moneyFormat(pendingAmount);
    } else {
        confirmBtn.disabled = false;
        errorEl.textContent = '';
    }
}

(function(){
    const panel = document.getElementById('cash-panel');
    const openBtn = document.getElementById('open-cash-panel-2');
    const confirmBtn = document.getElementById('cp-confirm');
    const cancelBtn = document.getElementById('cp-cancel');
    const form = document.getElementById('sell-form');

    openBtn.addEventListener('click', () => {
        const cart = getCurrentCart();
        if (!cart.length) { alert('El carrito está vacío.'); return; }

        initPayInputs();
        panel.style.display = 'block';
        panel.setAttribute('aria-hidden', 'false');
        updatePayTotals();
        
        startVirtualPaymentListener(false);
        
        const firstCash = document.getElementById('pay-input-efectivo');
        if (firstCash) firstCash.focus();
    });

    document.querySelectorAll('.numpad button').forEach(btn => {
        btn.addEventListener('click', () => {
            if (!activePayInput || activePayInput.readOnly) return;
            const k = btn.dataset.key;
            if (k === 'back') {
                let raw = activePayInput.value.replace(/[^\d]/g, '');
                raw = raw.slice(0, -1);
                activePayInput.value = raw ? parseInt(raw, 10).toLocaleString('es-CO') : '';
            } else if (k !== '.') {
                let raw = activePayInput.value.replace(/[^\d]/g, '') + (k || '');
                activePayInput.value = parseInt(raw, 10).toLocaleString('es-CO');
            }
            updatePayTotals();
            activePayInput.focus();
        });
    });

    cancelBtn.addEventListener('click', () => {
        stopVirtualPaymentListener();
        stopManualUnlockCountdown();
        if ('speechSynthesis' in window) window.speechSynthesis.cancel();
        panel.style.display = 'none';
        panel.setAttribute('aria-hidden', 'true');
        document.getElementById('cp-error').textContent = '';
        document.getElementById('global-search')?.focus();
    });

    confirmBtn.addEventListener('click', () => {
        const cart = getCurrentCart();
        if (!cart.length) return;

        const totalOrder = parseVal(document.getElementById('total').textContent);
        const paymentsList = [];
        let remainingToCover = totalOrder;

        document.querySelectorAll('.pay-amount-input').forEach(inp => {
            const m = inp.getAttribute('data-method') || '';
            if (m !== 'efectivo' && m !== 'Pago Virtual') {
                const val = parseVal(inp.value);
                if (val > 0) {
                    const applied = Math.min(val, remainingToCover);
                    paymentsList.push({ method: m, amount: applied });
                    remainingToCover = Math.max(0, remainingToCover - applied);
                }
            }
        });

        detectedTransfers.forEach((t) => {
            const rawAmt = Number(t.amount) || 0;
            if (rawAmt <= 0) return;

            if (rawAmt <= remainingToCover) {
                paymentsList.push({
                    method: 'Pago Virtual',
                    bank_transfer_id: Number(t.id),
                    manual_select: Boolean(t.manual_select),
                    amount: rawAmt,
                    cash_received: rawAmt,
                    change_given: 0
                });
                remainingToCover = Math.max(0, remainingToCover - rawAmt);
            } else {
                const appliedToOrder = remainingToCover;
                const cashChangeFromPico = rawAmt - appliedToOrder;
                paymentsList.push({
                    method: 'Pago Virtual',
                    bank_transfer_id: Number(t.id),
                    manual_select: Boolean(t.manual_select),
                    amount: appliedToOrder,
                    cash_received: rawAmt,
                    change_given: cashChangeFromPico
                });
                remainingToCover = 0;
            }
        });

        const cashVal = parseVal(document.getElementById('pay-input-efectivo')?.value || 0);
        if (cashVal > 0 || remainingToCover > 0) {
            if (cashVal + 0.01 < remainingToCover) {
                document.getElementById('cp-error').textContent = 'Pago insuficiente.';
                return;
            }
            const cashApplied = Math.min(cashVal, remainingToCover);
            const cashChange = Math.max(0, cashVal - remainingToCover);
            if (cashVal > 0) {
                paymentsList.push({
                    method: 'efectivo',
                    amount: cashApplied,
                    cash_received: cashVal,
                    change_given: cashChange
                });
            }
            remainingToCover = 0;
        }

        if (remainingToCover > 0.01) {
            document.getElementById('cp-error').textContent = 'Pago insuficiente.';
            return;
        }

        stopVirtualPaymentListener();
        stopManualUnlockCountdown();
        confirmBtn.disabled = true;
        confirmBtn.textContent = 'Procesando...';

        document.getElementById('items-input').value = JSON.stringify(cart);
        document.getElementById('payments-json-input').value = JSON.stringify(paymentsList);

        form.submit();
    });
})();

/* BÚSQUEDA Y AUTO-FOCUS CON OCULTAMIENTO DE CATEGORÍAS */
(function(){
    const input = document.getElementById('global-search');
    const clear = document.getElementById('global-search-clear');
    const grid  = document.getElementById('products-grid');
    const catNav = document.querySelector('.cat-nav-bar');

    if(!input || !grid) return;

    function filter(term){
        term = String(term || '').trim().toLowerCase();

        if (catNav) {
            catNav.style.display = term !== '' ? 'none' : 'flex';
        }

        grid.querySelectorAll('.product-card').forEach(card => {
            const name = (card.dataset.productName || '').toLowerCase();
            const sku  = (card.dataset.productSku || '').toLowerCase();
            card.style.display = !term || name.includes(term) || sku.includes(term) ? '' : 'none';
        });
    }

    let timer;
    input.addEventListener('input', function(){
        clearTimeout(timer);
        timer = setTimeout(() => filter(this.value), 120);
    });

    clear.addEventListener('click', () => {
        input.value = '';
        filter('');
        input.focus();
    });

    try {
        const q = new URLSearchParams(location.search).get('q') || '';
        if(q) { input.value = q; filter(q); }
    } catch(e){}
})();

function playBeep(){
    const beep = document.getElementById('beep-sound');
    if(beep){
        beep.currentTime = 0;
        beep.play().catch(() => {});
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const searchInput = document.getElementById('global-search');
    if (searchInput) {
        searchInput.focus();
    }
});

/* TECLAS DE ACCESO RÁPIDO */
document.addEventListener('keydown', e => {
    const overlay = document.getElementById('modal-overlay');
    const modalQty = overlay && overlay.style.display === 'flex';

    const supportModal = document.getElementById('support-turn-modal');
    const isSupportOpen = supportModal && supportModal.style.display === 'flex';

    const cashPanel = document.getElementById('cash-panel');
    const isCashPanelOpen = cashPanel && cashPanel.style.display !== 'none';

    if (isSupportOpen && e.key === 'Escape') {
        closeSupportModal();
        return;
    }

    if (isCashPanelOpen && (e.key === 'Enter' || e.key === 'Intro')) {
        const confirmBtn = document.getElementById('cp-confirm');
        if (confirmBtn && !confirmBtn.disabled) {
            e.preventDefault();
            confirmBtn.click();
            return;
        }
    }

    if(e.key === 'Escape' && modalQty) { closeQtyModal(); return; }
    if(e.key === 'Enter' && modalQty) { e.preventDefault(); confirmQty(); return; }

    if(!modalQty && !isCashPanelOpen && !isSupportOpen){
        if(e.key === 'F1'){
            e.preventDefault();
            document.getElementById('global-search')?.focus();
        }
        if(e.key === 'F2'){
            e.preventDefault();
            document.getElementById('open-cash-panel-2')?.click();
        }
        if(e.key === 'F3'){
            e.preventDefault();
            clearCart();
        }
        if(e.key === 'F4'){
            e.preventDefault();
            addNewTicket();
        }
    }
});

renderCart();
</script>
</body>
</html>