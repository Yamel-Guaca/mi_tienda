<?php
// C:\xampp\htdocs\mi_tienda\public\register.php
declare(strict_types=1);

// 1. HEADERS DE SEGURIDAD SIEMPRE ANTES DE CUALQUIER SALIDA HTML
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("Referrer-Policy: no-referrer-when-downgrade");

require_once __DIR__ . '/../includes/session.php';
require_once __DIR__ . '/../includes/db.php';

try {
    $pdo = DB::getConnection();
} catch (Throwable $e) {
    die("Error de conexión a la base de datos.");
}

$errors  = [];
$success = false;

// Generar CSRF token si no existe
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Rate limiting por sesión
if (!isset($_SESSION['register_attempts'])) {
    $_SESSION['register_attempts'] = ['count' => 0, 'time' => time()];
}
if (time() - $_SESSION['register_attempts']['time'] > 3600) {
    $_SESSION['register_attempts'] = ['count' => 0, 'time' => time()];
}

// Obtener o crear el rol exclusivo para Clientes Web (evita asignar rol de Cajero POS)
function get_web_customer_role_id(PDO $pdo): int {
    try {
        $stmt = $pdo->query("SELECT id FROM roles WHERE LOWER(name) IN ('cliente', 'cliente web', 'customer') LIMIT 1");
        $roleId = $stmt->fetchColumn();
        if ($roleId) {
            return (int)$roleId;
        }
        $pdo->exec("INSERT INTO roles (name) VALUES ('Cliente Web')");
        return (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        return 7; // Fallback seguro fuera de roles administrativos/cajero (1..6)
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $postedCsrf)) {
        $errors[] = 'Sesión de formulario expirada. Recarga la página e intenta de nuevo.';
    }

    if ($_SESSION['register_attempts']['count'] >= 10) {
        $errors[] = 'Demasiados intentos de registro. Intenta nuevamente en una hora.';
    }

    $name      = mb_substr(trim((string)($_POST['name'] ?? '')), 0, 150, 'UTF-8');
    $document  = preg_replace('/\s+/', '', (string)($_POST['document'] ?? ''));
    $email     = mb_strtolower(trim((string)($_POST['email'] ?? '')), 'UTF-8');
    $phone     = preg_replace('/[^\d\+]/', '', (string)($_POST['phone'] ?? ''));
    $address   = mb_substr(trim((string)($_POST['address'] ?? '')), 0, 255, 'UTF-8');
    $city      = mb_substr(trim((string)($_POST['city'] ?? 'Soacha')), 0, 100, 'UTF-8');
    $country   = 'Colombia';
    $password  = (string)($_POST['password'] ?? '');
    $password2 = (string)($_POST['password2'] ?? '');

    if ($name === '' || !preg_match('/^[\p{L}\p{N}\s\.\-&]{2,150}$/u', $name)) {
        $errors[] = 'Ingresa un nombre o razón social válido.';
    }
    if ($document === '' || !preg_match('/^[\dA-Za-z\-]{4,30}$/', $document)) {
        $errors[] = 'Ingresa un número de cédula o NIT válido.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Ingresa un correo electrónico válido.';
    }
    if ($phone !== '' && !preg_match('/^\+?\d{7,15}$/', $phone)) {
        $errors[] = 'El teléfono debe tener entre 7 y 15 dígitos.';
    }
    if (mb_strlen($password) < 8) {
        $errors[] = 'La contraseña debe tener al menos 8 caracteres.';
    }
    if (!preg_match('/[A-Z]/', $password) || !preg_match('/[a-z]/', $password) || !preg_match('/\d/', $password)) {
        $errors[] = 'La contraseña debe incluir al menos una mayúscula, una minúscula y un número.';
    }
    if ($password !== $password2) {
        $errors[] = 'Las contraseñas no coinciden.';
    }

    if (empty($errors)) {
        $stmtCheck = $pdo->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
        $stmtCheck->execute([$email]);
        if ($stmtCheck->fetch()) {
            $errors[] = 'Ya existe una cuenta registrada con este correo electrónico.';
        }
    }

    if (empty($errors)) {
        try {
            $_SESSION['register_attempts']['count']++;
            $customerRoleId = get_web_customer_role_id($pdo);

            $pdo->beginTransaction();

            $hash        = password_hash($password, PASSWORD_DEFAULT);
            $verifyToken = bin2hex(random_bytes(32));

            $sql = "INSERT INTO users
                (name, document, email, phone, address, city, country, password, role_id, verify_token, is_verified, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, NOW())";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                $name,
                $document,
                $email,
                $phone,
                $address,
                $city,
                $country,
                $hash,
                $customerRoleId,
                $verifyToken
            ]);

            $pdo->commit();

            $scheme    = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
            $host      = $_SERVER['HTTP_HOST'] ?? 'mitienda.art';
            $baseDir   = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/public')), '/');
            $verifyUrl = "{$scheme}{$host}{$baseDir}/verify.php?token=" . urlencode($verifyToken);

            $subject = 'Verifica tu cuenta - Plásticos y Desechables Fress-Bolsa';
            $message = "Hola {$name},\n\nGracias por registrarte en Plásticos y Desechables Fress-Bolsa.\nConfirma tu cuenta haciendo clic en el siguiente enlace:\n\n{$verifyUrl}\n\nSi no creaste esta cuenta, puedes ignorar este mensaje.";
            $headers = "From: no-reply@{$host}\r\n" .
                       "Reply-To: no-reply@{$host}\r\n" .
                       "Content-Type: text/plain; charset=UTF-8\r\n";

            @mail($email, $subject, $message, $headers);
            $success = true;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Registro web error: ' . $e->getMessage());
            $errors[] = 'Ocurrió un error interno al crear la cuenta. Intenta nuevamente.';
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <title>Crear Cuenta | Plásticos y Desechables Fress-Bolsa</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    :root {
      --azul: #0B2545;
      --azul-dark: #001529;
      --amarillo: #EEB902;
      --bg: #F4F6F9;
      --border: #e2e8f0;
    }
    * { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: 'Inter', system-ui, sans-serif; background: var(--bg); color: #1f2937; line-height: 1.45; }
    h1, h2 { font-family: 'Poppins', sans-serif; }

    header { background: var(--azul-dark); padding: 14px 20px; border-bottom: 3px solid var(--amarillo); }
    .header-inner { max-width: 1000px; margin: 0 auto; display: flex; justify-content: space-between; align-items: center; }
    .brand { display: flex; align-items: center; gap: 10px; text-decoration: none; color: #fff; }
    .brand-badge { width: 38px; height: 38px; border-radius: 8px; background: var(--amarillo); color: var(--azul-dark); font-weight: 800; display: flex; align-items: center; justify-content: center; font-family: 'Poppins', sans-serif; }
    .back-link { color: var(--amarillo); text-decoration: none; font-weight: 700; font-size: 14px; }

    .reg-container { max-width: 560px; margin: 36px auto; padding: 0 20px; }
    .reg-card { background: #fff; padding: 28px; border-radius: 14px; border: 1px solid var(--border); box-shadow: 0 6px 20px rgba(0,0,0,0.05); }
    .reg-card h1 { color: var(--azul); font-size: 1.4rem; margin-bottom: 6px; }
    .reg-subtitle { color: #64748b; font-size: 13.5px; margin-bottom: 20px; }

    .form-row { display: grid; grid-template-columns: 1fr; gap: 12px; }
    @media (min-width: 500px) { .form-row { grid-template-columns: 1fr 1fr; } }

    .form-group { margin-bottom: 14px; }
    .form-group label { display: block; font-size: 13px; font-weight: 600; color: #334155; margin-bottom: 5px; }
    .form-group input { width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; outline: none; }
    .form-group input:focus { border-color: var(--azul); }

    .btn-submit { width: 100%; background: var(--azul); color: #fff; border: none; padding: 13px; border-radius: 9px; font-size: 15px; font-weight: 700; cursor: pointer; margin-top: 6px; }
    .btn-submit:hover { background: var(--azul-dark); }

    .alert-error { background: #fee2e2; border: 1px solid #fecaca; color: #991b1b; padding: 12px 16px; border-radius: 8px; margin-bottom: 16px; font-size: 13.5px; }
    .alert-error ul { margin-left: 18px; }
    .alert-success { background: #dcfce7; border: 1px solid #86efac; color: #166534; padding: 20px; border-radius: 10px; text-align: center; }
  </style>
</head>
<body>

<header>
  <div class="header-inner">
    <a href="catalogo.php" class="brand">
      <div class="brand-badge">FB</div>
      <div>
        <strong style="display:block; font-size:14px;">FRESS-BOLSA</strong>
        <span style="font-size:11px; color:#EEB902;">Plásticos y Desechables</span>
      </div>
    </a>
    <a href="catalogo.php" class="back-link">&larr; Volver al Catálogo</a>
  </div>
</header>

<main class="reg-container">
  <div class="reg-card">
    <?php if ($success): ?>
      <div class="alert-success">
        <h2 style="font-size:1.25rem; margin-bottom:8px;">✅ ¡Cuenta creada con éxito!</h2>
        <p style="font-size:14px; margin-bottom:14px;">Hemos enviado un enlace de verificación a tu correo electrónico. Ya puedes explorar el catálogo y realizar tus pedidos.</p>
        <a href="catalogo.php" style="display:inline-block; background:var(--azul); color:#fff; padding:10px 18px; border-radius:8px; text-decoration:none; font-weight:700; font-size:14px;">Ir al Catálogo</a>
      </div>
    <?php else: ?>
      <h1>Crear Cuenta de Cliente</h1>
      <p class="reg-subtitle">Regístrate para agilizar tus compras al detal o para tu negocio.</p>

      <?php if (!empty($errors)): ?>
        <div class="alert-error">
          <ul>
            <?php foreach ($errors as $e): ?>
              <li><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <form method="post" novalidate>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">

        <div class="form-group">
          <label for="name">Nombre Completo o Razón Social *</label>
          <input type="text" id="name" name="name" required maxlength="150" placeholder="Ej: Carlos Pérez / Asadero El Dorado" value="<?= htmlspecialchars($_POST['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="form-row">
          <div class="form-group">
            <label for="document">Cédula o NIT *</label>
            <input type="text" id="document" name="document" required maxlength="30" placeholder="123456789" value="<?= htmlspecialchars($_POST['document'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
          </div>
          <div class="form-group">
            <label for="phone">Teléfono / WhatsApp *</label>
            <input type="tel" id="phone" name="phone" required maxlength="20" placeholder="3001234567" value="<?= htmlspecialchars($_POST['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
          </div>
        </div>

        <div class="form-group">
          <label for="email">Correo Electrónico *</label>
          <input type="email" id="email" name="email" required maxlength="255" placeholder="ejemplo@correo.com" value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        </div>

        <div class="form-row">
          <div class="form-group">
            <label for="city">Ciudad / Municipio</label>
            <input type="text" id="city" name="city" maxlength="100" value="<?= htmlspecialchars($_POST['city'] ?? 'Soacha', ENT_QUOTES, 'UTF-8') ?>">
          </div>
          <div class="form-group">
            <label for="address">Dirección Principal</label>
            <input type="text" id="address" name="address" maxlength="255" placeholder="Calle 12 # 34-56" value="<?= htmlspecialchars($_POST['address'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
          </div>
        </div>

        <div class="form-row">
          <div class="form-group">
            <label for="password">Contraseña * (mín. 8 caracteres)</label>
            <input type="password" id="password" name="password" required placeholder="Ej: Fress2026">
          </div>
          <div class="form-group">
            <label for="password2">Confirmar Contraseña *</label>
            <input type="password" id="password2" name="password2" required placeholder="Repite tu contraseña">
          </div>
        </div>

        <p style="font-size:12px; color:#64748b; margin-bottom:12px;">
          Al registrarte aceptas nuestra <a href="politicas.php#privacidad" style="color:var(--azul); font-weight:600;">Política de Tratamiento de Datos Personales</a>.
        </p>

        <button type="submit" class="btn-submit">Crear mi cuenta</button>
      </form>
    <?php endif; ?>
  </div>
</main>

<?php require_once __DIR__ . '/../includes/footer_web.php'; ?>
</body>
</html>