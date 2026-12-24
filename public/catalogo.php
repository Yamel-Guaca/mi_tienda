<?php
// C:\xampp\htdocs\mi_tienda\public\catalogo.php
declare(strict_types=1);

require_once __DIR__ . '/../includes/db.php';

try {
    $pdo = DB::getConnection();
} catch (Throwable $e) {
    die("Error de conexión a la base de datos.");
}

// Buscar automáticamente la "Sucursal Virtual" para aislar el inventario de la tienda web
$webBranchId = 0;
try {
    $stmtWebBranch = $pdo->prepare("SELECT id FROM branches WHERE LOWER(TRIM(name)) = 'sucursal virtual' LIMIT 1");
    $stmtWebBranch->execute();
    $webBranchId = (int)$stmtWebBranch->fetchColumn();
} catch (Throwable $e) {}

// Detectar automáticamente prefijo (/mi_tienda o raíz '') para que las imágenes nunca fallen
$scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/public'));
$basePath  = preg_replace('#/public$#', '', $scriptDir);
if ($basePath === '/' || $basePath === '\\') {
    $basePath = '';
}

// --- Verificar si el cliente regresa de pagar en Wompi (?order_id=123) ---
$returnedOrder = null;
if (!empty($_GET['order_id'])) {
    $retId = (int)$_GET['order_id'];
    if ($retId > 0) {
        try {
            $stmtRet = $pdo->prepare("SELECT id, customer_name, total, status, payment_method FROM orders WHERE id = ? LIMIT 1");
            $stmtRet->execute([$retId]);
            $returnedOrder = $stmtRet->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {}
    }
}

// --- Parámetros de paginación, búsqueda y orden ---
$perPage   = 24;
$page      = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$offset    = ($page - 1) * $perPage;
$q         = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
$catId     = isset($_GET['cat']) ? (int)$_GET['cat'] : 0;
$onlyStock = isset($_GET['stock']) && $_GET['stock'] === '1';
$sort      = $_GET['sort'] ?? 'newest';

// --- Consultar lista de Categorías Web ---
$categories = [];
try {
    $stmtCat = $pdo->query("SELECT id, name FROM web_categories WHERE active = 1 ORDER BY sort_order ASC, name ASC");
    $categories = $stmtCat->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}

// --- Filtros SQL ---
$where  = ["p.visible_web = 1", "p.active = 1", "p.deleted_at IS NULL"];
$params = [':webBranchId' => $webBranchId];

if ($q !== '') {
    $where[] = "(
        p.name LIKE :q1 
        OR p.sku LIKE :q2 
        OR c.name LIKE :q3 
        OR s.name LIKE :q4
        OR p.id IN (
            SELECT wcp.product_id 
            FROM web_category_products wcp 
            JOIN web_categories wc ON wc.id = wcp.web_category_id 
            WHERE wc.name LIKE :q5
        )
    )";
    $qParam = '%' . $q . '%';
    $params[':q1'] = $qParam;
    $params[':q2'] = $qParam;
    $params[':q3'] = $qParam;
    $params[':q4'] = $qParam;
    $params[':q5'] = $qParam;
}

if ($catId > 0) {
    $where[] = "p.id IN (SELECT product_id FROM web_category_products WHERE web_category_id = :catId)";
    $params[':catId'] = $catId;
}

if ($onlyStock) {
    $where[] = "COALESCE(inv.stock, 0) > 0";
}

$whereSql = 'WHERE ' . implode(' AND ', $where);

// Ordenamiento
$orderBySql = match ($sort) {
    'price_asc'  => 'final_price ASC, p.id DESC',
    'price_desc' => 'final_price DESC, p.id DESC',
    'name_asc'   => 'p.name ASC',
    default      => 'p.id DESC',
};

// --- Conteo total ---
$countSql = "
    SELECT COUNT(DISTINCT p.id) AS total
    FROM products p
    LEFT JOIN categories c ON p.category_id = c.id
    LEFT JOIN subcategories s ON p.subcategory_id = s.id
    LEFT JOIN (
        SELECT product_id, SUM(quantity) AS stock
        FROM inventory
        WHERE branch_id = :webBranchId
        GROUP BY product_id
    ) inv ON inv.product_id = p.id
    $whereSql
";
$stmtCount = $pdo->prepare($countSql);
$stmtCount->execute($params);
$total      = (int)$stmtCount->fetchColumn();
$totalPages = max(1, (int)ceil($total / $perPage));

// --- Consulta principal de productos ---
$sql = "
    SELECT 
        p.id,
        p.name,
        p.sku,
        COALESCE(p.description, '') AS description,
        COALESCE(NULLIF(p.price_unit, 0), p.price, 0) AS final_price,
        COALESCE(inv.stock, 0) AS stock,
        (
            SELECT GROUP_CONCAT(wc.name SEPARATOR ', ')
            FROM web_category_products wcp
            JOIN web_categories wc ON wc.id = wcp.web_category_id
            WHERE wcp.product_id = p.id AND wc.active = 1
        ) AS web_categories_names,
        (
            SELECT filename 
            FROM product_images 
            WHERE product_id = p.id AND is_main = 1 
            LIMIT 1
        ) AS main_image,
        (
            SELECT GROUP_CONCAT(filename SEPARATOR '||') 
            FROM product_images 
            WHERE product_id = p.id
        ) AS images_list
    FROM products p
    LEFT JOIN categories c ON p.category_id = c.id
    LEFT JOIN subcategories s ON p.subcategory_id = s.id
    LEFT JOIN (
        SELECT product_id, SUM(quantity) AS stock
        FROM inventory
        WHERE branch_id = :webBranchId
        GROUP BY product_id
    ) inv ON inv.product_id = p.id
    $whereSql
    GROUP BY p.id
    ORDER BY {$orderBySql}
    LIMIT :limit OFFSET :offset
";
$stmt = $pdo->prepare($sql);
foreach ($params as $k => $v) {
    $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
}
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);

// --- Consultar presentaciones/escalas de precio (product_prices) para los productos cargados ---
$tiersByProduct = [];
if (!empty($products)) {
    $prodIds = array_column($products, 'id');
    $inPlaceholders = implode(',', array_fill(0, count($prodIds), '?'));
    try {
        $stmtTiers = $pdo->prepare("
            SELECT id, product_id, unit_label, price 
            FROM product_prices 
            WHERE product_id IN ({$inPlaceholders}) AND price > 0 
            ORDER BY price ASC
        ");
        $stmtTiers->execute($prodIds);
        while ($t = $stmtTiers->fetch(PDO::FETCH_ASSOC)) {
            $tiersByProduct[(int)$t['product_id']][] = [
                'id'    => (int)$t['id'],
                'label' => (string)$t['unit_label'],
                'price' => (float)$t['price']
            ];
        }
    } catch (Throwable $e) {}
}

// --- Banners promocionales ---
$bannerImages = [];
try {
    $stmtBanner = $pdo->query("
        SELECT filename, title, link_url 
        FROM web_banners 
        WHERE active = 1 
        ORDER BY sort_order ASC, id DESC
    ");
    while ($row = $stmtBanner->fetch(PDO::FETCH_ASSOC)) {
        $bannerImages[] = [
            'src'  => $basePath . '/uploads/banners/' . $row['filename'],
            'alt'  => $row['title'] ?: 'Promoción Fress-Bolsa',
            'link' => $row['link_url'] ?? ''
        ];
    }
} catch (Throwable $e) {}

function safe_json_attr($data): string {
    return htmlspecialchars(json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
}
function format_cop(float $amount): string {
    return '$' . number_format($amount, 0, ',', '.');
}
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <title>Plásticos y Desechables Fress-Bolsa | Catálogo Virtual</title>
  <meta name="description" content="Compra bolsas plásticas, empaques, desechables, icopor y artículos para negocio y hogar al por mayor y al detal en Soacha.">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    :root {
      --max-width: 1200px;
      --gap: 20px;
      --carousel-height: 200px;
      --thumb-size: 52px;
      --azul: #0B2545;
      --azul-dark: #001529;
      --amarillo: #EEB902;
      --amarillo-hover: #d9a700;
      --bg: #F4F6F9;
      --dim: #4B5563;
      --border: #e2e8f0;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: 'Inter', system-ui, Arial, sans-serif; background: var(--bg); color: #1F2937; line-height: 1.45; }
    h1, h2, h3, h4 { font-family: 'Poppins', sans-serif; }
    .wrap { max-width: var(--max-width); margin: 0 auto; padding: 0 20px; }

    /* Top Announcement Bar */
    .top-strip { background: var(--amarillo); color: var(--azul-dark); text-align: center; font-size: 12.5px; font-weight: 700; padding: 6px 12px; }

    /* Header */
    header { position: sticky; top: 0; background: rgba(0, 21, 41, 0.97); backdrop-filter: blur(8px); padding: 12px 0; z-index: 120; box-shadow: 0 4px 12px rgba(0,0,0,0.12); }
    .nav-inner { display: flex; align-items: center; gap: 14px; max-width: var(--max-width); margin: 0 auto; padding: 0 20px; flex-wrap: wrap; }
    .brand { display: flex; align-items: center; gap: 10px; text-decoration: none; }
    .brand-badge { width: 42px; height: 42px; border-radius: 10px; background: var(--amarillo); color: var(--azul-dark); font-family: 'Poppins', sans-serif; font-weight: 800; font-size: 18px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .brand-text { display: flex; flex-direction: column; }
    .brand-text b { color: #fff; font-weight: 800; font-size: 14px; letter-spacing: 0.3px; line-height: 1.1; }
    .brand-text span { color: var(--amarillo); font-size: 11px; font-weight: 600; }

    /* Search Bar */
    .search-bar { display: flex; align-items: center; flex: 1; min-width: 220px; }
    .search-bar form { display: flex; gap: 6px; width: 100%; }
    .search-bar input[type="search"] { width: 100%; padding: 10px 14px; border-radius: 8px; border: none; font-size: 14px; background: #fff; outline: none; }
    .search-bar button { padding: 10px 16px; border-radius: 8px; border: none; background: var(--amarillo); color: var(--azul-dark); font-weight: 700; cursor: pointer; transition: background 0.2s; }
    .search-bar button:hover { background: var(--amarillo-hover); }
    .btn-clear-search { padding: 10px 12px; border-radius: 8px; background: #334155; color: #fff; text-decoration: none; font-size: 13px; font-weight: 700; display: flex; align-items: center; }

    nav { display: flex; gap: 8px; align-items: center; }
    .nav-link { color: #e2e8f0; text-decoration: none; font-size: 13px; font-weight: 600; padding: 8px 12px; border-radius: 6px; }
    .nav-link:hover { background: rgba(255,255,255,0.08); color: #fff; }
    .btn-cart { background: var(--amarillo); color: var(--azul-dark); font-weight: 800; padding: 10px 16px; border-radius: 8px; text-decoration: none; font-size: 13.5px; display: inline-flex; align-items: center; gap: 6px; transition: transform 0.15s; }
    .btn-cart:hover { transform: translateY(-1px); background: var(--amarillo-hover); }

    /* Menú de Categorías */
    .cat-nav-bar { background: #fff; border-bottom: 1px solid var(--border); padding: 10px 0; box-shadow: 0 2px 4px rgba(0,0,0,0.02); }
    .cat-list { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 2px; scrollbar-width: thin; }
    .cat-item { padding: 7px 15px; border-radius: 20px; background: #f1f5f9; color: #334155; text-decoration: none; font-size: 13px; font-weight: 600; white-space: nowrap; transition: all 0.2s; }
    .cat-item:hover, .cat-item.active { background: var(--azul); color: #fff; }

    /* Alerta regreso Wompi */
    .order-return-banner { margin-top: 20px; padding: 18px 22px; border-radius: 12px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px; }
    .order-return-banner.paid { background: #dcfce7; border: 1px solid #86efac; color: #166534; }
    .order-return-banner.pending { background: #fef9c3; border: 1px solid #fde047; color: #854d0e; }

    /* Carrusel de Banners */
    .hero-banner-carousel { position: relative; width: 100%; margin-top: 20px; overflow: hidden; border-radius: 14px; box-shadow: 0 6px 20px rgba(0,0,0,0.08); background: #0f172a; }
    .hero-banner-slides { display: flex; transition: transform 0.5s ease-in-out; width: 100%; }
    .hero-slide { min-width: 100%; position: relative; }
    .hero-slide img { width: 100%; height: 240px; object-fit: cover; display: block; }
    .hero-prev-btn, .hero-next-btn { position: absolute; top: 50%; transform: translateY(-50%); background: rgba(0, 0, 0, 0.5); color: #fff; border: none; font-size: 18px; padding: 10px 12px; cursor: pointer; border-radius: 8px; z-index: 10; }
    .hero-prev-btn { left: 12px; }
    .hero-next-btn { right: 12px; }
    .hero-carousel-dots { position: absolute; bottom: 12px; left: 50%; transform: translateX(-50%); display: flex; gap: 8px; z-index: 10; }
    .hero-dot { width: 10px; height: 10px; background: rgba(255, 255, 255, 0.55); border-radius: 50%; cursor: pointer; }
    .hero-dot.active { background: var(--amarillo); width: 24px; border-radius: 6px; }

    /* Barra de confianza */
    .trust-bar { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 14px; margin: 20px 0; }
    .trust-item { background: #fff; border: 1px solid var(--border); border-radius: 10px; padding: 12px 16px; display: flex; align-items: center; gap: 12px; }
    .trust-icon { font-size: 24px; background: #eff6ff; width: 42px; height: 42px; border-radius: 8px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .trust-item strong { display: block; font-size: 13.5px; color: var(--azul); }
    .trust-item span { font-size: 12px; color: #64748b; }

    /* Toolbar filtros */
    .catalog-toolbar { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; background: #fff; padding: 12px 16px; border-radius: 10px; border: 1px solid var(--border); }
    .toolbar-count { font-size: 13.5px; color: #475569; font-weight: 600; }
    .toolbar-controls { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
    .toolbar-controls label { font-size: 13px; font-weight: 600; color: #334155; display: flex; align-items: center; gap: 6px; cursor: pointer; }
    .toolbar-controls select { padding: 7px 10px; border-radius: 6px; border: 1px solid #cbd5e1; font-size: 13px; background: #fff; }

    /* Grid & Cards */
    .oferta-grid { display: grid; grid-template-columns: 1fr; gap: var(--gap); }
    .oferta-card { background: #fff; border: 1px solid var(--border); border-radius: 14px; padding: 14px; display: flex; flex-direction: column; position: relative; transition: transform .18s ease, box-shadow .18s ease; }
    .oferta-card:hover { transform: translateY(-3px); box-shadow: 0 12px 24px rgba(15, 23, 42, 0.08); }
    .oferta-card h4 { color: var(--azul); font-size: 14.5px; margin: 10px 0 4px 0; text-transform: uppercase; cursor: pointer; line-height: 1.35; }
    .oferta-card h4:hover { color: #1d4ed8; text-decoration: underline; }
    .cat-tag { color: #64748b; font-size: 11.5px; font-weight: 600; margin-bottom: 8px; }
    .badge-order { position: absolute; right: 20px; top: 20px; background: #d97706; color: #fff; padding: 4px 9px; border-radius: 6px; font-weight: 700; font-size: 11px; z-index: 10; }
    .badge-wholesale { position: absolute; left: 20px; top: 20px; background: var(--amarillo); color: var(--azul-dark); padding: 3px 8px; border-radius: 6px; font-weight: 800; font-size: 10.5px; z-index: 10; }

    /* Selector de presentación en tarjeta */
    .tier-select { width: 100%; padding: 7px 9px; border-radius: 7px; border: 1px solid #cbd5e1; background: #f8fafc; font-size: 12.5px; font-weight: 600; color: var(--azul); margin-bottom: 10px; cursor: pointer; }

    .price-row { margin-top: auto; display: flex; justify-content: space-between; align-items: center; gap: 8px; padding-top: 10px; border-top: 1px solid #f1f5f9; }
    .price { font-weight: 800; color: var(--azul-dark); font-size: 1.2rem; font-family: 'Poppins', sans-serif; }
    .stock-txt { font-size: 11.5px; color: #16a34a; font-weight: 600; }
    .stock-txt.under-order { color: #d97706; }

    .card-btns { display: flex; gap: 6px; }
    .btn-detail { background: #f1f5f9; color: #334155; border: none; padding: 8px 10px; border-radius: 7px; cursor: pointer; font-weight: 700; font-size: 12.5px; }
    .btn-detail:hover { background: #e2e8f0; }
    .btn-add { background: var(--azul); color: #fff; border: none; padding: 8px 14px; border-radius: 7px; cursor: pointer; font-weight: 700; font-size: 13px; transition: background 0.2s; }
    .btn-add:hover { background: var(--azul-dark); }

    /* Carousel */
    .prod-carousel { position: relative; width: 100%; height: var(--carousel-height); border-radius: 10px; overflow: hidden; background: #f8fafc; }
    .prod-carousel img { width: 100%; height: 100%; object-fit: cover; display: block; cursor: pointer; }
    .carousel-controls { position: absolute; left: 8px; right: 8px; bottom: 8px; display: flex; justify-content: space-between; align-items: center; pointer-events: none; }
    .carousel-controls button { pointer-events: auto; background: rgba(0, 0, 0, 0.5); color: #fff; border: none; padding: 5px 8px; border-radius: 6px; cursor: pointer; font-size: 11px; }
    .carousel-thumbs { display: flex; gap: 6px; margin-top: 8px; overflow: auto; }
    .carousel-thumb { width: var(--thumb-size); height: calc(var(--thumb-size) * 0.72); border-radius: 6px; overflow: hidden; flex: 0 0 auto; border: 2px solid transparent; cursor: pointer; }
    .carousel-thumb img { width: 100%; height: 100%; object-fit: cover; }
    .carousel-thumb.active { border-color: var(--amarillo); }

    /* Toast */
    .toast-notification { position: fixed; bottom: 26px; right: 20px; background: var(--azul-dark); color: #fff; padding: 13px 20px; border-radius: 10px; border-left: 4px solid var(--amarillo); box-shadow: 0 10px 25px rgba(0, 0, 0, 0.25); z-index: 300; transform: translateY(100px); opacity: 0; transition: all 0.3s ease; font-size: 13.5px; font-weight: 600; }
    .toast-notification.show { transform: translateY(0); opacity: 1; }

    /* Modal Detalle Producto */
    .modal { position: fixed; inset: 0; background: rgba(15, 23, 42, 0.72); display: none; align-items: center; justify-content: center; z-index: 260; padding: 16px; backdrop-filter: blur(2px); }
    .modal.open { display: flex; }
    .modal-box { max-width: 780px; width: 100%; background: #fff; border-radius: 14px; overflow: hidden; position: relative; max-height: 90vh; overflow-y: auto; box-shadow: 0 20px 30px rgba(0,0,0,0.25); }
    .modal-close { position: absolute; right: 14px; top: 14px; background: #f1f5f9; border-radius: 50%; border: none; width: 34px; height: 34px; cursor: pointer; z-index: 10; font-weight: bold; font-size: 16px; }
    .modal-grid { display: grid; grid-template-columns: 1fr; }
    .modal-img-pane { background: #f8fafc; padding: 20px; display: flex; align-items: center; justify-content: center; }
    .modal-img-pane img { max-width: 100%; max-height: 320px; object-fit: contain; border-radius: 8px; }
    .modal-info-pane { padding: 24px; display: flex; flex-direction: column; gap: 12px; }
    .qty-box { display: inline-flex; align-items: center; border: 1px solid #cbd5e1; border-radius: 8px; overflow: hidden; width: fit-content; }
    .qty-box button { background: #f1f5f9; border: none; padding: 8px 14px; font-weight: 800; cursor: pointer; font-size: 16px; }
    .qty-box input { width: 48px; text-align: center; border: none; font-weight: 700; font-size: 15px; }

    /* Paginación */
    .pagination { display: flex; gap: 8px; justify-content: center; align-items: center; margin: 32px 0 10px; flex-wrap: wrap; }
    .pagination a, .pagination span { padding: 9px 14px; border-radius: 8px; background: #fff; border: 1px solid var(--border); text-decoration: none; color: var(--azul); font-weight: 700; font-size: 13.5px; }
    .pagination a:hover { background: var(--azul); color: #fff; }

    @media (min-width: 640px) {
      .oferta-grid { grid-template-columns: repeat(2, 1fr); }
      .hero-slide img { height: 300px; }
      .modal-grid { grid-template-columns: 1fr 1fr; }
    }
    @media (min-width: 960px) {
      .oferta-grid { grid-template-columns: repeat(3, 1fr); }
      .hero-slide img { height: 340px; }
    }
    @media (min-width: 1200px) {
      .oferta-grid { grid-template-columns: repeat(4, 1fr); }
    }
  </style>
</head>
<body>

<div class="top-strip">
  🚚 Entregas en Soacha (24 h) • 📦 Pedidos al por mayor: despacho sujeto a confirmación (1 a 2 días hábiles)
</div>

<header>
  <div class="nav-inner">
    <a href="catalogo.php" class="brand">
      <div class="brand-badge">FB</div>
      <div class="brand-text">
        <b>FRESS-BOLSA</b>
        <span>Plásticos y Desechables</span>
      </div>
    </a>

    <div class="search-bar">
      <form id="searchForm" method="GET" action="catalogo.php">
        <?php if ($catId > 0): ?>
          <input type="hidden" name="cat" value="<?= $catId ?>">
        <?php endif; ?>
        <input id="searchInput" name="q" type="search" placeholder="Buscar bolsas, vasos, bandejas, pitillos, SKU..." value="<?= htmlspecialchars($q, ENT_QUOTES, 'UTF-8') ?>">
        <button type="submit">Buscar</button>
        <?php if ($q !== '' || $catId > 0 || $onlyStock): ?>
          <a href="catalogo.php" class="btn-clear-search" title="Limpiar filtros">✕</a>
        <?php endif; ?>
      </form>
    </div>

    <nav>
      <a href="register.php" class="nav-link">Crear cuenta</a>
      <a id="nav-carrito" class="btn-cart" href="carrito.php">🛒 Carrito (0)</a>
    </nav>
  </div>
</header>

<div class="cat-nav-bar">
  <div class="wrap">
    <div class="cat-list">
      <a href="catalogo.php<?= $q !== '' ? '?q=' . urlencode($q) : '' ?>" class="cat-item <?= $catId === 0 ? 'active' : '' ?>">Todos los productos</a>
      <?php foreach ($categories as $c): ?>
        <a href="catalogo.php?cat=<?= (int)$c['id'] ?><?= $q !== '' ? '&q=' . urlencode($q) : '' ?>" class="cat-item <?= $catId === (int)$c['id'] ? 'active' : '' ?>">
          <?= htmlspecialchars($c['name'], ENT_QUOTES, 'UTF-8') ?>
        </a>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<main class="wrap">

  <?php if ($returnedOrder): 
    $isPaid = ($returnedOrder['status'] === 'pagado');
  ?>
    <div class="order-return-banner <?= $isPaid ? 'paid' : 'pending' ?>">
      <div>
        <h3 style="margin-bottom:4px;">
          <?= $isPaid ? '✅ ¡Pago confirmado! Pedido #' . (int)$returnedOrder['id'] : '⏳ Pedido #' . (int)$returnedOrder['id'] . ' recibido (Verificando pago)' ?>
        </h3>
        <p style="font-size:13.5px;">
          Hola <strong><?= htmlspecialchars($returnedOrder['customer_name'], ENT_QUOTES, 'UTF-8') ?></strong>, registramos tu orden por <strong><?= format_cop((float)$returnedOrder['total']) ?></strong>. En breve nuestro equipo preparará tu despacho.
        </p>
      </div>
      <a href="https://wa.me/573163766890?text=<?= urlencode('Hola, acabo de realizar el Pedido #' . $returnedOrder['id'] . ' en la tienda virtual.') ?>" target="_blank" rel="noopener" style="background:#16a34a; color:#fff; padding:10px 16px; border-radius:8px; text-decoration:none; font-weight:700; font-size:13px;">
        📱 Confirmar por WhatsApp
      </a>
    </div>
  <?php endif; ?>

  <?php if (!$returnedOrder): ?>
    <?php
      $bannersToShow = !empty($bannerImages) ? $bannerImages : [
          [
              'src'  => 'https://placehold.co/1200x340/0B2545/EEB902?text=FRESS-BOLSA+%E2%80%A2+Precios+Especiales+por+Paquete+y+Caja',
              'alt'  => 'Ventas al por mayor y al detal',
              'link' => ''
          ],
          [
              'src'  => 'https://placehold.co/1200x340/001529/FFFFFF?text=Domicilios+en+Soacha+%E2%80%A2+Gratis+por+compras+mayores+a+$80.000',
              'alt'  => 'Domicilios en Soacha',
              'link' => 'carrito.php'
          ]
      ];
    ?>
    <div class="hero-banner-carousel">
      <?php if (count($bannersToShow) > 1): ?>
        <button class="hero-prev-btn" type="button" onclick="moveHeroSlide(-1)">&#10094;</button>
      <?php endif; ?>

      <div class="hero-banner-slides" id="heroBannerSlides">
        <?php foreach ($bannersToShow as $img): ?>
          <div class="hero-slide">
            <?php if (!empty($img['link'])): ?>
              <a href="<?= htmlspecialchars($img['link'], ENT_QUOTES, 'UTF-8') ?>">
                <img src="<?= htmlspecialchars($img['src'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($img['alt'], ENT_QUOTES, 'UTF-8') ?>">
              </a>
            <?php else: ?>
              <img src="<?= htmlspecialchars($img['src'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($img['alt'], ENT_QUOTES, 'UTF-8') ?>">
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>

      <?php if (count($bannersToShow) > 1): ?>
        <button class="hero-next-btn" type="button" onclick="moveHeroSlide(1)">&#10095;</button>
        <div class="hero-carousel-dots" id="heroCarouselDots">
          <?php foreach ($bannersToShow as $idx => $img): ?>
            <span class="hero-dot <?= $idx === 0 ? 'active' : '' ?>" onclick="goToHeroSlide(<?= $idx ?>)"></span>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <!-- Barra de Confianza -->
  <div class="trust-bar">
    <div class="trust-item">
      <div class="trust-icon">📦</div>
      <div>
        <strong>Mayoristas y Detal</strong>
        <span>Elige entre unidad, paquete o caja</span>
      </div>
    </div>
    <div class="trust-item">
      <div class="trust-icon">🚚</div>
      <div>
        <strong>Despacho en Soacha</strong>
        <span>Entrega a domicilio o recogida en sede</span>
      </div>
    </div>
    <div class="trust-item">
      <div class="trust-icon">🔒</div>
      <div>
        <strong>Pago 100% Seguro</strong>
        <span>Nequi, PSE, tarjetas o pedido WhatsApp</span>
      </div>
    </div>
  </div>

  <!-- Barra de Orden y Disponibilidad -->
  <div class="catalog-toolbar">
    <span class="toolbar-count">Mostrando <?= count($products) ?> de <?= $total ?> productos</span>
    <form method="GET" action="catalogo.php" class="toolbar-controls">
      <?php if ($q !== ''): ?><input type="hidden" name="q" value="<?= htmlspecialchars($q, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
      <?php if ($catId > 0): ?><input type="hidden" name="cat" value="<?= $catId ?>"><?php endif; ?>

      <label>
        <input type="checkbox" name="stock" value="1" <?= $onlyStock ? 'checked' : '' ?> onchange="this.form.submit()">
        Solo entrega inmediata
      </label>

      <select name="sort" onchange="this.form.submit()">
        <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Ordenar: Más recientes</option>
        <option value="price_asc" <?= $sort === 'price_asc' ? 'selected' : '' ?>>Precio: Menor a Mayor</option>
        <option value="price_desc" <?= $sort === 'price_desc' ? 'selected' : '' ?>>Precio: Mayor a Menor</option>
        <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Nombre: A - Z</option>
      </select>
    </form>
  </div>

  <!-- Grilla de Productos -->
  <div id="catalogGrid" class="oferta-grid">
    <?php if (empty($products)): ?>
      <div style="grid-column: 1/-1; text-align: center; padding: 50px 20px; background: #fff; border-radius: 12px; border: 1px solid var(--border);">
        <h3 style="color: var(--azul); margin-bottom: 8px;">No se encontraron productos</h3>
        <p style="color: #64748b; font-size: 14px;">Intenta buscar con otra palabra o limpia los filtros activos.</p>
        <a href="catalogo.php" style="display: inline-block; margin-top: 14px; padding: 10px 18px; background: var(--amarillo); color: var(--azul-dark); font-weight: 700; border-radius: 8px; text-decoration: none;">Ver todo el catálogo</a>
      </div>
    <?php else: ?>
      <?php foreach ($products as $p):
        $pId = (int)$p['id'];
        $images = [];

        if (!empty($p['images_list'])) {
          foreach (explode('||', $p['images_list']) as $f) {
            $f = trim($f);
            if ($f !== '') {
              $images[] = $basePath . '/uploads/products/' . $f;
            }
          }
        }

        if (empty($images)) {
          $images[] = 'https://placehold.co/600x400/f1f5f9/475569?text=Sin+Imagen';
        }

        if (!empty($p['main_image'])) {
          $mainPath = $basePath . '/uploads/products/' . $p['main_image'];
          if (($k = array_search($mainPath, $images, true)) !== false) {
            array_splice($images, $k, 1);
          }
          array_unshift($images, $mainPath);
        }

        $images    = array_values(array_unique($images));
        $unitPrice = (float)$p['final_price'];
        $stockQty  = (int)$p['stock'];
        $tiers     = $tiersByProduct[$pId] ?? [];

        $productPayload = safe_json_attr([
          'id'          => $pId,
          'name'        => $p['name'],
          'sku'         => $p['sku'] ?? '',
          'description' => $p['description'] ?: 'Producto de alta calidad disponible para entrega inmediata o bajo pedido en Plásticos y Desechables Fress-Bolsa.',
          'price'       => $unitPrice,
          'stock'       => $stockQty,
          'images'      => $images,
          'tiers'       => $tiers
        ]);
      ?>
        <article class="oferta-card" data-product='<?= $productPayload ?>'>
          <?php if ($stockQty <= 0): ?>
            <div class="badge-order">Bajo pedido</div>
          <?php elseif (!empty($tiers)): ?>
            <div class="badge-wholesale">Precio x Mayor</div>
          <?php endif; ?>

          <div class="prod-carousel" data-images='<?= safe_json_attr($images) ?>'>
            <img class="carousel-main" src="<?= htmlspecialchars($images[0], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
            <?php if (count($images) > 1): ?>
              <div class="carousel-controls">
                <button type="button" class="left">◀</button>
                <div class="counter" style="color:#fff;font-weight:700;padding:2px 6px;background:rgba(0,0,0,0.45);border-radius:4px;font-size:11px">1 / <?= count($images) ?></div>
                <button type="button" class="right">▶</button>
              </div>
            <?php endif; ?>
          </div>

          <?php if (count($images) > 1): ?>
            <div class="carousel-thumbs">
              <?php foreach ($images as $idx => $img): ?>
                <div class="carousel-thumb <?= $idx === 0 ? 'active' : '' ?>" data-index="<?= $idx ?>">
                  <img src="<?= htmlspecialchars($img, ENT_QUOTES, 'UTF-8') ?>" alt="miniatura" loading="lazy">
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <h4 onclick="openProductDetail(this)"><?= htmlspecialchars($p['name'], ENT_QUOTES, 'UTF-8') ?></h4>

          <?php if (!empty($p['web_categories_names'])): ?>
            <div class="cat-tag"><?= htmlspecialchars($p['web_categories_names'], ENT_QUOTES, 'UTF-8') ?></div>
          <?php endif; ?>

          <?php if (!empty($tiers)): ?>
            <select class="tier-select" onchange="onCardTierChange(this)">
              <option value="" data-price="<?= $unitPrice ?>" data-label="">Unidad — <?= format_cop($unitPrice) ?></option>
              <?php foreach ($tiers as $t): ?>
                <option value="<?= $t['id'] ?>" data-price="<?= $t['price'] ?>" data-label="<?= htmlspecialchars($t['label'], ENT_QUOTES, 'UTF-8') ?>">
                  <?= htmlspecialchars($t['label'], ENT_QUOTES, 'UTF-8') ?> — <?= format_cop($t['price']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          <?php endif; ?>

          <div class="price-row">
            <div>
              <div class="price js-card-price"><?= format_cop($unitPrice) ?></div>
              <div class="stock-txt <?= $stockQty <= 0 ? 'under-order' : '' ?>">
                <?= $stockQty > 0 ? 'Disponible' : 'Bajo pedido (24-48 h)' ?>
              </div>
            </div>

            <div class="card-btns">
              <button type="button" class="btn-detail" onclick="openProductDetail(this)" title="Ver descripción y detalle">Detalle</button>
              <button type="button" class="btn-add js-card-add">
                + Agregar
              </button>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <?php if ($totalPages > 1): ?>
    <div class="pagination">
      <?php if ($page > 1): ?>
        <a href="?<?= http_build_query(array_merge($_GET, ['page' => $page - 1])) ?>">&laquo; Anterior</a>
      <?php endif; ?>
      <span>Página <?= $page ?> de <?= $totalPages ?></span>
      <?php if ($page < $totalPages): ?>
        <a href="?<?= http_build_query(array_merge($_GET, ['page' => $page + 1])) ?>">Siguiente &raquo;</a>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</main>

<!-- Modal Detalle del Producto -->
<div id="productModal" class="modal" onclick="if(event.target===this) closeProductModal()">
  <div class="modal-box">
    <button type="button" class="modal-close" onclick="closeProductModal()">✕</button>
    <div class="modal-grid">
      <div class="modal-img-pane">
        <img id="md-image" src="" alt="">
      </div>
      <div class="modal-info-pane">
        <span id="md-sku" style="font-size:12px; color:#64748b; font-weight:600;"></span>
        <h3 id="md-name" style="color:var(--azul); font-size:20px; line-height:1.3;"></h3>
        <p id="md-desc" style="font-size:13.5px; color:#475569; line-height:1.55;"></p>

        <div id="md-tier-wrap" style="display:none;">
          <label style="display:block; font-size:12px; font-weight:700; color:#334155; margin-bottom:4px;">Presentación:</label>
          <select id="md-tier" class="tier-select" onchange="updateModalPrice()"></select>
        </div>

        <div style="display:flex; align-items:center; justify-content:space-between; margin-top:6px;">
          <div id="md-price" class="price" style="font-size:1.5rem;"></div>
          <div class="qty-box">
            <button type="button" onclick="changeModalQty(-1)">−</button>
            <input type="number" id="md-qty" value="1" min="1" readonly>
            <button type="button" onclick="changeModalQty(1)">+</button>
          </div>
        </div>

        <button type="button" id="md-add-btn" class="btn-add" style="width:100%; padding:13px; font-size:15px; margin-top:8px;">
          🛒 Agregar al Carrito
        </button>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/../includes/footer_web.php'; ?>

<script>
const formatCOP = (val) => '$' + Math.round(Number(val || 0)).toLocaleString('es-CO');

let currentHeroSlide = 0;
const heroSlides = document.querySelectorAll('.hero-slide');
const heroSlidesContainer = document.getElementById('heroBannerSlides');
const heroDots = document.querySelectorAll('.hero-dot');

function updateHeroCarousel() {
  if (!heroSlidesContainer || heroSlides.length === 0) return;
  heroSlidesContainer.style.transform = `translateX(-${currentHeroSlide * 100}%)`;
  heroDots.forEach((dot, i) => dot.classList.toggle('active', i === currentHeroSlide));
}
function moveHeroSlide(dir) {
  if (heroSlides.length === 0) return;
  currentHeroSlide = (currentHeroSlide + dir + heroSlides.length) % heroSlides.length;
  updateHeroCarousel();
}
function goToHeroSlide(idx) {
  currentHeroSlide = idx;
  updateHeroCarousel();
}
if (heroSlides.length > 1) {
  setInterval(() => moveHeroSlide(1), 5000);
}

function updateCartCount() {
  const cart = JSON.parse(localStorage.getItem('cart_v1') || '[]');
  const totalQty = cart.reduce((s, i) => s + (Number(i.qty) || 0), 0);
  const el = document.getElementById('nav-carrito');
  if (el) el.textContent = `🛒 Carrito (${totalQty})`;
}

function showToast(msg) {
  let toast = document.getElementById('toast-msg');
  if (!toast) {
    toast = document.createElement('div');
    toast.id = 'toast-msg';
    toast.className = 'toast-notification';
    document.body.appendChild(toast);
  }
  toast.textContent = msg;
  toast.classList.add('show');
  setTimeout(() => toast.classList.remove('show'), 2600);
}

function addToCartItem(itemObj) {
  const cart = JSON.parse(localStorage.getItem('cart_v1') || '[]');
  const existing = cart.find(i => String(i.id) === String(itemObj.id) && String(i.tier_id || '') === String(itemObj.tier_id || ''));
  if (existing) {
    existing.qty += itemObj.qty;
  } else {
    cart.push(itemObj);
  }
  localStorage.setItem('cart_v1', JSON.stringify(cart));
  updateCartCount();
  showToast(`✔ "${itemObj.name}" agregado al carrito`);
}

function onCardTierChange(selectEl) {
  const card = selectEl.closest('.oferta-card');
  const opt  = selectEl.options[selectEl.selectedIndex];
  const price = parseFloat(opt.getAttribute('data-price') || '0');
  const priceEl = card.querySelector('.js-card-price');
  if (priceEl) priceEl.textContent = formatCOP(price);
}

// --- Modal de Detalle ---
let activeModalProduct = null;

function openProductDetail(triggerEl) {
  const card = triggerEl.closest('.oferta-card');
  if (!card) return;
  try {
    activeModalProduct = JSON.parse(card.getAttribute('data-product'));
  } catch (e) { return; }

  document.getElementById('md-image').src = activeModalProduct.images[0] || '';
  document.getElementById('md-sku').textContent = activeModalProduct.sku ? 'Ref: ' + activeModalProduct.sku : '';
  document.getElementById('md-name').textContent = activeModalProduct.name;
  document.getElementById('md-desc').textContent = activeModalProduct.description;
  document.getElementById('md-qty').value = 1;

  const tierWrap = document.getElementById('md-tier-wrap');
  const tierSel  = document.getElementById('md-tier');
  tierSel.innerHTML = '';

  if (activeModalProduct.tiers && activeModalProduct.tiers.length > 0) {
    tierWrap.style.display = 'block';
    tierSel.innerHTML += `<option value="" data-price="${activeModalProduct.price}" data-label="">Unidad — ${formatCOP(activeModalProduct.price)}</option>`;
    activeModalProduct.tiers.forEach(t => {
      tierSel.innerHTML += `<option value="${t.id}" data-price="${t.price}" data-label="${t.label}">${t.label} — ${formatCOP(t.price)}</option>`;
    });
  } else {
    tierWrap.style.display = 'none';
  }

  const addBtn = document.getElementById('md-add-btn');
  addBtn.disabled = false;
  addBtn.textContent = activeModalProduct.stock <= 0 ? '🛒 Solicitar bajo pedido' : '🛒 Agregar al Carrito';

  updateModalPrice();
  document.getElementById('productModal').classList.add('open');
}

function updateModalPrice() {
  if (!activeModalProduct) return;
  const tierSel = document.getElementById('md-tier');
  let unitPrice = activeModalProduct.price;
  if (tierSel && tierSel.options.length > 0) {
    const opt = tierSel.options[tierSel.selectedIndex];
    unitPrice = parseFloat(opt.getAttribute('data-price') || activeModalProduct.price);
  }
  const qty = Math.max(1, parseInt(document.getElementById('md-qty').value || '1', 10));
  document.getElementById('md-price').textContent = formatCOP(unitPrice * qty);
}

function changeModalQty(delta) {
  const inp = document.getElementById('md-qty');
  const next = Math.max(1, parseInt(inp.value || '1', 10) + delta);
  inp.value = next;
  updateModalPrice();
}

function closeProductModal() {
  document.getElementById('productModal').classList.remove('open');
}

document.getElementById('md-add-btn').addEventListener('click', function () {
  if (!activeModalProduct) return;
  const tierSel = document.getElementById('md-tier');
  let tierId = '';
  let tierLabel = '';
  let price = activeModalProduct.price;

  if (tierSel && tierSel.options.length > 0) {
    const opt = tierSel.options[tierSel.selectedIndex];
    tierId = opt.value;
    tierLabel = opt.getAttribute('data-label') || '';
    price = parseFloat(opt.getAttribute('data-price') || activeModalProduct.price);
  }

  const qty = Math.max(1, parseInt(document.getElementById('md-qty').value || '1', 10));
  const fullName = tierLabel ? `${activeModalProduct.name} (${tierLabel})` : activeModalProduct.name;

  addToCartItem({
    id: activeModalProduct.id,
    tier_id: tierId,
    name: fullName,
    price: price,
    qty: qty
  });
  closeProductModal();
});

document.addEventListener('DOMContentLoaded', function () {
  updateCartCount();

  // Carrusel de imágenes por tarjeta
  document.querySelectorAll('.prod-carousel').forEach(el => {
    let images = [];
    try { images = JSON.parse(el.getAttribute('data-images') || '[]'); } catch (e) {}
    const mainImg = el.querySelector('.carousel-main');
    const card = el.closest('.oferta-card');
    const thumbs = card ? card.querySelectorAll('.carousel-thumb') : [];
    const counter = el.querySelector('.counter');
    let idx = 0;

    function show(i) {
      if (!images.length) return;
      idx = (i + images.length) % images.length;
      if (mainImg) mainImg.src = images[idx];
      if (counter) counter.textContent = (idx + 1) + ' / ' + images.length;
      thumbs.forEach(t => t.classList.remove('active'));
      if (thumbs[idx]) thumbs[idx].classList.add('active');
    }

    thumbs.forEach((t, i) => t.addEventListener('click', (e) => { e.stopPropagation(); show(i); }));
    el.querySelector('.left')?.addEventListener('click', (e) => { e.stopPropagation(); show(idx - 1); });
    el.querySelector('.right')?.addEventListener('click', (e) => { e.stopPropagation(); show(idx + 1); });
    mainImg?.addEventListener('click', () => openProductDetail(el));
  });

  // Botón agregar directo desde la tarjeta
  document.querySelectorAll('.js-card-add').forEach(btn => {
    btn.addEventListener('click', function () {
      const card = this.closest('.oferta-card');
      const prod = JSON.parse(card.getAttribute('data-product'));
      const tierSel = card.querySelector('.tier-select');

      let tierId = '';
      let tierLabel = '';
      let price = prod.price;

      if (tierSel) {
        const opt = tierSel.options[tierSel.selectedIndex];
        tierId = opt.value;
        tierLabel = opt.getAttribute('data-label') || '';
        price = parseFloat(opt.getAttribute('data-price') || prod.price);
      }

      const fullName = tierLabel ? `${prod.name} (${tierLabel})` : prod.name;
      addToCartItem({
        id: prod.id,
        tier_id: tierId,
        name: fullName,
        price: price,
        qty: 1
      });
    });
  });
});
</script>
</body>
</html>