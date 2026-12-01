<?php
// C:\xampp\htdocs\mi_tienda\admin\banners.php
require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

require_role([1]);
$pdo = DB::getConnection();

$msg = '';
$uploadDir = __DIR__ . '/../uploads/banners/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0775, true);
}

// --- SUBIR NUEVO BANNER ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'upload') {
    $title = trim($_POST['title'] ?? '');
    $linkUrl = trim($_POST['link_url'] ?? '');
    $sortOrder = (int)($_POST['sort_order'] ?? 0);

    if (!empty($_FILES['banner_image']['name']) && $_FILES['banner_image']['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['banner_image']['name'], PATHINFO_EXTENSION));
        $allowed = ['jpg', 'jpeg', 'png', 'webp'];

        if (in_array($ext, $allowed, true)) {
            $newFilename = 'banner_' . time() . '_' . rand(1000, 9999) . '.' . $ext;
            $destPath = $uploadDir . $newFilename;

            if (move_uploaded_file($_FILES['banner_image']['tmp_name'], $destPath)) {
                $stmt = $pdo->prepare("INSERT INTO web_banners (title, filename, link_url, sort_order, active) VALUES (?, ?, ?, ?, 1)");
                $stmt->execute([$title, $newFilename, $linkUrl, $sortOrder]);
                $msg = 'Banner subido y publicado correctamente.';
            } else {
                $msg = 'Error al mover el archivo al servidor.';
            }
        } else {
            $msg = 'Formato no permitido. Usa JPG, PNG o WEBP.';
        }
    } else {
        $msg = 'Debes seleccionar una imagen panorámica.';
    }
}

// --- ACTIVAR / DESACTIVAR ---
if (isset($_GET['toggle'])) {
    $bId = (int)$_GET['toggle'];
    $pdo->prepare("UPDATE web_banners SET active = IF(active = 1, 0, 1) WHERE id = ?")->execute([$bId]);
    header("Location: banners.php?msg=Estado+actualizado");
    exit;
}

// --- ELIMINAR BANNER ---
if (isset($_GET['delete'])) {
    $bId = (int)$_GET['delete'];
    $stmt = $pdo->prepare("SELECT filename FROM web_banners WHERE id = ?");
    $stmt->execute([$bId]);
    $file = $stmt->fetchColumn();

    if ($file && file_exists($uploadDir . $file)) {
        unlink($uploadDir . $file);
    }
    $pdo->prepare("DELETE FROM web_banners WHERE id = ?")->execute([$bId]);
    header("Location: banners.php?msg=Banner+eliminado");
    exit;
}

if (isset($_GET['msg'])) {
    $msg = $_GET['msg'];
}

$banners = $pdo->query("SELECT * FROM web_banners ORDER BY sort_order ASC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Admin - Banners del Carrusel</title>
<style>
  body { font-family: Arial, Helvetica, sans-serif; background: #f7f7f7; color: #222; margin: 0; }
  header { background: #0b5; padding: 18px 24px; color: #fff; }
  header h2 { margin: 0; font-size: 20px; }
  .container { max-width: 1000px; margin: 20px auto; background: #fff; padding: 20px; border-radius: 8px; box-shadow: 0 4px 12px rgba(0,0,0,.06); }
  .msg { background: #e6ffed; border: 1px solid #b7f0c6; padding: 10px; margin-bottom: 15px; border-radius: 6px; color: #0a6; font-weight: bold; }
  .tip { background: #eef6ff; border-left: 4px solid #0078d4; padding: 10px 14px; margin-bottom: 18px; font-size: 13px; color: #1e3a8a; }
  label { display: block; margin-top: 10px; font-weight: bold; font-size: 14px; }
  input[type="text"], input[type="number"], input[type="file"] { width: 100%; padding: 8px; margin-top: 4px; border: 1px solid #ddd; border-radius: 6px; box-sizing: border-box; }
  .btn { display: inline-block; padding: 8px 14px; border-radius: 6px; border: 0; cursor: pointer; text-decoration: none; font-size: 13px; font-weight: bold; }
  .btn-save { background: #0b5; color: #fff; margin-top: 14px; padding: 10px 18px; }
  .btn-toggle { background: #f39c12; color: #fff; }
  .btn-del { background: #e53935; color: #fff; }
  table { width: 100%; border-collapse: collapse; margin-top: 20px; }
  th, td { padding: 10px; border: 1px solid #eee; text-align: left; font-size: 14px; }
  th { background: #fafafa; }
  .banner-preview { width: 220px; height: 65px; object-fit: cover; border-radius: 6px; border: 1px solid #ddd; }
</style>
</head>
<body>
<header>
  <h2>Gestión de Banners (Carrusel Principal)</h2>
  <p style="margin:6px 0 0; font-size:13px;">
    <a href="/mi_tienda/admin/dashboard.php" style="color:#fff;">Volver al Dashboard</a> | 
    <a href="/mi_tienda/admin/productos.php" style="color:#fff;">Ir a Productos</a>
  </p>
</header>

<div class="container">
  <?php if ($msg): ?><div class="msg"><?= htmlspecialchars($msg) ?></div><?php endif; ?>

  <div class="tip">
    <strong>Recomendación de diseño:</strong> Sube imágenes horizontales/panorámicas (por ejemplo <strong>1400 x 360 píxeles</strong> o proporción similar) para que no se recorten ni se pixelen en el catálogo.
  </div>

  <h3>Subir Nuevo Banner</h3>
  <form method="POST" enctype="multipart/form-data">
    <input type="hidden" name="action" value="upload">
    
    <label>Imagen Panorámica (JPG, PNG, WEBP):</label>
    <input type="file" name="banner_image" accept="image/*" required>

    <label>Título o descripción interna (opcional):</label>
    <input type="text" name="title" placeholder="Ej: Promoción bolsas por paca">

    <label>Enlace al hacer clic (opcional):</label>
    <input type="text" name="link_url" placeholder="Ej: catalogo.php?cat=2 o dejar vacío">

    <label>Orden de aparición (0 = primero):</label>
    <input type="number" name="sort_order" value="0">

    <button type="submit" class="btn btn-save">+ Publicar Banner</button>
  </form>

  <h3 style="margin-top:30px;">Banners Cargados</h3>
  <table>
    <thead>
      <tr>
        <th>Vista previa</th>
        <th>Título</th>
        <th>Enlace</th>
        <th>Orden</th>
        <th>Estado</th>
        <th>Acciones</th>
      </tr>
    </thead>
    <tbody>
      <?php if (empty($banners)): ?>
        <tr><td colspan="6" style="text-align:center; color:#777;">No hay banners subidos aún.</td></tr>
      <?php else: ?>
        <?php foreach ($banners as $b): ?>
          <tr>
            <td><img class="banner-preview" src="/mi_tienda/uploads/banners/<?= htmlspecialchars($b['filename']) ?>" alt=""></td>
            <td><?= htmlspecialchars($b['title'] ?: '-') ?></td>
            <td><?= htmlspecialchars($b['link_url'] ?: 'Sin enlace') ?></td>
            <td><?= (int)$b['sort_order'] ?></td>
            <td><?= $b['active'] ? '✅ Visible' : '❌ Oculto' ?></td>
            <td>
              <a class="btn btn-toggle" href="?toggle=<?= (int)$b['id'] ?>">Activar/Ocultar</a>
              <a class="btn btn-del" href="?delete=<?= (int)$b['id'] ?>" onclick="return confirm('¿Eliminar este banner?')">Eliminar</a>
            </td>
          </tr>
        <?php endforeach; ?>
      <?php endif; ?>
    </tbody>
  </table>
</div>
</body>
</html>