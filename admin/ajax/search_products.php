<?php
// admin/ajax/search_products.php
// Endpoint AJAX protegido para el buscador de productos en administración

ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../../includes/auth_functions.php';
require_once __DIR__ . '/../../includes/db.php';

// 1. Verificar sesión y rol antes de responder cualquier dato
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$roleId = (int)($_SESSION['user']['role_id'] ?? $_SESSION['role_id'] ?? 0);
if ($roleId !== 1) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Acceso no autorizado']);
    exit;
}

// 2. Cabeceras de seguridad y tipo de contenido
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// 3. Validar método y parámetro de búsqueda
if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !isset($_GET['q'])) {
    echo json_encode([]);
    exit;
}

$q = trim((string)$_GET['q']);
if ($q === '') {
    echo json_encode([]);
    exit;
}

// Limitar longitud para evitar abuso de memoria o CPU
$q = mb_substr($q, 0, 100, 'UTF-8');

// Escapar caracteres comodín de SQL LIKE (\, %, _) para evitar extracción masiva con "%"
$escapedQ = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
$like = '%' . $escapedQ . '%';

try {
    $pdo = DB::getConnection();

    // Consulta segura excluyendo productos en Lista Negra (deleted_at IS NULL)
    $sql = "
        SELECT p.id, p.name, p.sku, p.price, p.min_quantity, p.cost_initial, p.active,
               c.name AS category_name, s.name AS subcategory_name,
               (SELECT filename FROM product_images WHERE product_id = p.id AND is_main = 1 LIMIT 1) AS main_image
        FROM products p
        LEFT JOIN categories c ON p.category_id = c.id
        LEFT JOIN subcategories s ON p.subcategory_id = s.id
        WHERE p.deleted_at IS NULL
          AND (
              p.name LIKE :like ESCAPE '\\\\'
              OR p.sku LIKE :like ESCAPE '\\\\'
              OR c.name LIKE :like ESCAPE '\\\\'
              OR s.name LIKE :like ESCAPE '\\\\'
          )
        ORDER BY p.id DESC
        LIMIT 100
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->bindValue(':like', $like, PDO::PARAM_STR);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Normalizar tipos de salida
    $out = array_map(function($r) {
        return [
            'id'               => (int)$r['id'],
            'name'             => (string)($r['name'] ?? ''),
            'sku'              => (string)($r['sku'] ?? ''),
            'price'            => isset($r['price']) ? (float)$r['price'] : 0.0,
            'min_quantity'     => isset($r['min_quantity']) ? (int)$r['min_quantity'] : 0,
            'cost_initial'     => isset($r['cost_initial']) ? (float)$r['cost_initial'] : 0.0,
            'active'           => !empty($r['active']) ? 1 : 0,
            'category_name'    => (string)($r['category_name'] ?? ''),
            'subcategory_name' => (string)($r['subcategory_name'] ?? ''),
            'main_image'       => $r['main_image'] ?? null
        ];
    }, $rows);

    echo json_encode($out, JSON_UNESCAPED_UNICODE);
    exit;

} catch (Throwable $e) {
    error_log('Error en search_products.php: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Error interno del servidor']);
    exit;
}