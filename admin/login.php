<?php
// admin/login.php
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/../includes/auth_functions.php';
require_once __DIR__ . '/../includes/db.php';

/* Cabeceras de seguridad compatibles con HTTP local y HTTPS producción */
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Permissions-Policy: geolocation=(), microphone=(), camera=()");
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header("Strict-Transport-Security: max-age=31536000; includeSubDomains");
}

/* ------------------ Manejo de cierre de sesión (LOGOUT) ------------------ */
if (($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['logout'])) || isset($_GET['logout'])) {
    unset($_SESSION['pending_login']);
    if (function_exists('logout_user')) {
        logout_user(true);
    } else {
        session_destroy();
    }
    header('Location: /mi_tienda/admin/login.php');
    exit;
}

/* ------------------ CSRF token ------------------ */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/* ------------------ Cargar sucursales activas para supernumerarios ------------------ */
$pdo = DB::getConnection();
$branchesList = [];
try {
    $hasActiveCol = (bool)$pdo->query("SHOW COLUMNS FROM branches LIKE 'active'")->fetch(PDO::FETCH_ASSOC);
    $sqlBranches  = $hasActiveCol
        ? "SELECT id, name FROM branches WHERE active = 1 ORDER BY name ASC"
        : "SELECT id, name FROM branches ORDER BY name ASC";
    $branchesList = $pdo->query($sqlBranches)->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    $branchesList = [];
}

/* ------------------ Rate limiting simple por IP ------------------ */
function auth_rate_limit_check($maxAttempts = 8, $decaySeconds = 900) {
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $dir = __DIR__ . '/../tmp_auth';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $file = $dir . '/auth_' . preg_replace('/[^a-z0-9_.-]/i', '_', $ip) . '.log';

    $now = time();
    $attempts = [];
    if (file_exists($file)) {
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $ln) {
            $t = (int)trim($ln);
            if ($t > $now - $decaySeconds) $attempts[] = $t;
        }
    }

    if (count($attempts) >= $maxAttempts) {
        return false;
    }

    $attempts[] = $now;
    @file_put_contents($file, implode("\n", $attempts) . "\n", LOCK_EX);
    return true;
}

function auth_log_attempt($email, $result) {
    $dir = __DIR__ . '/../logs';
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $file = $dir . '/auth.log';
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
    $line = sprintf("[%s] ip=%s email=%s result=%s ua=%s\n", date('c'), $ip, $email, $result, substr($ua, 0, 200));
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

/* ------------------ Manejo del POST (2 pasos: Validar -> Confirmar Sucursal) ------------------ */
$error = '';
$pendingConfirm = null;

if (isset($_GET['timeout'])) {
    $error = 'Tu sesión se cerró automáticamente por inactividad.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $posted_csrf = $_POST['csrf_token'] ?? '';
    $step        = $_POST['login_step'] ?? 'credentials';

    if (!hash_equals($_SESSION['csrf_token'] ?? '', $posted_csrf)) {
        http_response_code(400);
        unset($_SESSION['pending_login']);
        $error = "Solicitud inválida. Recarga la página e intenta de nuevo.";
        auth_log_attempt($_POST['email'] ?? 'unknown', 'csrf_failed');
    }
    // CANCELAR EN EL MODAL DE CONFIRMACIÓN
    elseif ($step === 'cancel_branch') {
        unset($_SESSION['pending_login']);
    }
    // PASO 2: USUARIO DIO CLIC EN EL SEGUNDO "ACEPTAR" DEL AVISO DE SUCURSAL
    elseif ($step === 'confirm_branch') {
        $pending = $_SESSION['pending_login'] ?? null;
        $confirmToken = (string)($_POST['confirm_token'] ?? '');

        if (
            !$pending ||
            empty($pending['token']) ||
            !hash_equals($pending['token'], $confirmToken) ||
            (time() - (int)($pending['created_at'] ?? 0)) > 120
        ) {
            unset($_SESSION['pending_login']);
            $error = "La confirmación expiró. Por favor ingresa tus datos nuevamente.";
        } else {
            unset($_SESSION['pending_login']);
            session_regenerate_id(true);

            $userRow   = $pending['user'];
            $branch_id = (int)$pending['branch_id'];
            $branchNom = (string)$pending['branch_name'];

            $_SESSION['user_id']       = (int)$userRow['id'];
            $_SESSION['name']          = $userRow['name'];
            $_SESSION['role_id']       = (int)$userRow['role_id'];
            $_SESSION['branch_id']     = $branch_id;
            $_SESSION['branch_name']   = $branchNom;
            $_SESSION['last_activity'] = time();

            $_SESSION['user'] = [
                'id'        => (int)$userRow['id'],
                'name'      => $userRow['name'],
                'email'     => $userRow['email'],
                'branch_id' => (int)$userRow['branch_id'],
                'role_id'   => (int)$userRow['role_id'],
                'role_name' => $userRow['role_name']
            ];

            if ((int)$userRow['role_id'] === 1) {
                auth_log_attempt($userRow['email'], 'success_admin_confirmed');
                header('Location: /mi_tienda/admin/dashboard.php');
                exit;
            } else {
                if (function_exists('trackAutomaticWorkDay')) {
                    trackAutomaticWorkDay($pdo, true);
                }
                auth_log_attempt($userRow['email'], 'success_pos_confirmed');
                header('Location: /mi_tienda/admin/pos.php?mode=tactil');
                exit;
            }
        }
    }
    // PASO 1: PRIMER CLIC EN "ENTRAR" -> VALIDAR CREDENCIALES Y MOSTRAR AVISO GRANDE DE SUCURSAL
    else {
        if (!auth_rate_limit_check()) {
            http_response_code(429);
            $error = "Demasiados intentos. Intente nuevamente más tarde.";
            auth_log_attempt($_POST['email'] ?? 'unknown', 'rate_limited');
        } else {
            $email          = trim((string)($_POST['email'] ?? ''));
            $pass           = (string)($_POST['password'] ?? '');
            $overrideBranch = (int)($_POST['cover_branch_id'] ?? 0);

            // Verificar usuario sin abrir sesión definitiva todavía
            $stmtUser = $pdo->prepare("
                SELECT u.id, u.name, u.email, u.password_hash, u.branch_id, r.id AS role_id, r.name AS role_name
                FROM users u
                LEFT JOIN roles r ON u.role_id = r.id
                WHERE u.email = ? AND u.active = 1
                LIMIT 1
            ");
            $stmtUser->execute([$email]);
            $userRow = $stmtUser->fetch(PDO::FETCH_ASSOC);

            if ($userRow && password_verify($pass, $userRow['password_hash'])) {
                unset($userRow['password_hash']); // Nunca guardar el hash en sesión

                $homeBranchId = (int)($userRow['branch_id'] ?? 0);
                $branch_id    = 0;
                $isCover      = false;

                if ($overrideBranch > 0) {
                    $stmtValidBr = $pdo->prepare("SELECT id, name FROM branches WHERE id = ? AND active = 1 LIMIT 1");
                    $stmtValidBr->execute([$overrideBranch]);
                    $brData = $stmtValidBr->fetch(PDO::FETCH_ASSOC);
                    if ($brData) {
                        $branch_id  = (int)$brData['id'];
                        $branchName = (string)$brData['name'];
                        $isCover    = ($homeBranchId > 0 && $branch_id !== $homeBranchId);
                    }
                }

                if ($branch_id <= 0 && $homeBranchId > 0) {
                    $stmtHomeBr = $pdo->prepare("SELECT id, name FROM branches WHERE id = ? LIMIT 1");
                    $stmtHomeBr->execute([$homeBranchId]);
                    $brData = $stmtHomeBr->fetch(PDO::FETCH_ASSOC);
                    if ($brData) {
                        $branch_id  = (int)$brData['id'];
                        $branchName = (string)$brData['name'];
                    }
                }

                if ($branch_id <= 0) {
                    $error = "No tiene sucursal asignada. Seleccione una sucursal o contacte al administrador.";
                    auth_log_attempt($email, 'no_branch');
                } else {
                    $confirmToken = bin2hex(random_bytes(24));
                    $_SESSION['pending_login'] = [
                        'token'       => $confirmToken,
                        'created_at'  => time(),
                        'user'        => $userRow,
                        'branch_id'   => $branch_id,
                        'branch_name' => $branchName,
                        'is_cover'    => $isCover
                    ];
                    $pendingConfirm = $_SESSION['pending_login'];
                }
            } else {
                $error = "Credenciales inválidas";
                auth_log_attempt($email, 'invalid_credentials');
            }
        }
    }
}
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <title>Login - Mi Tienda</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <style>
    :root{
      --accent:#0d6efd;
      --glass-bg: rgba(255,255,255,0.96);
      --muted:#6c757d;
      --card-radius:14px;
      --shadow: 0 12px 30px rgba(2,6,23,0.28);
    }
    html,body{
      height:100%;
      margin:0;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
      background-color:#0b1220;
      color:#111827;
    }
    body {
      background-image:
        linear-gradient(rgba(6,10,20,0.25), rgba(6,10,20,0.25)),
        url('/mi_tienda/uploads/products/login.png');
      background-position: center center;
      background-repeat: no-repeat;
      background-size: cover;
      display: flex;
      align-items: center;
      justify-content: center;
    }
    .page-wrap{
      width:100%;
      display:flex;
      align-items:center;
      justify-content:center;
      padding:24px;
    }
    .login-box{
      width:100%;
      max-width:440px;
      background: var(--glass-bg);
      border-radius: var(--card-radius);
      box-shadow: var(--shadow);
      padding:28px;
    }
    .brand {
      display:flex;
      gap:12px;
      align-items:center;
      justify-content:center;
      margin-bottom:16px;
    }
    .brand .logo {
      width:52px;
      height:52px;
      border-radius:12px;
      background: linear-gradient(135deg, var(--accent), #6f42c1);
      display:flex;
      align-items:center;
      justify-content:center;
      color:white;
      font-weight:700;
      font-size:1.05rem;
    }
    .brand h1{
      margin:0;
      font-size:1.3rem;
      color:var(--accent);
      font-weight:700;
    }
    .login-box h2{
      margin:0 0 14px 0;
      font-size:1.05rem;
      color:#0b1220;
      text-align:center;
    }
    .form-group{ margin-bottom:14px; }
    .form-label{
      display:block;
      font-size:0.88rem;
      font-weight:600;
      color:#334155;
      margin-bottom:5px;
    }
    .form-control{
      width:100%;
      box-sizing:border-box;
      border-radius:10px;
      border:1px solid #cbd5e1;
      padding:10px 12px;
      font-size:0.95rem;
      background:#fff;
    }
    .btn-primary{
      width:100%;
      background: linear-gradient(90deg, var(--accent), #6f42c1);
      color:#fff;
      border: none;
      padding:11px 14px;
      border-radius:10px;
      font-size:1rem;
      font-weight:600;
      cursor:pointer;
    }
    .small-muted{
      font-size:0.82rem;
      color:var(--muted);
      text-align:center;
      margin-top:12px;
    }
    .error-msg{
      color:#b91c1c;
      background: #fee2e2;
      border:1px solid #fecaca;
      padding:8px 10px;
      border-radius:8px;
      font-size:0.9rem;
      margin-bottom:14px;
      text-align:center;
      font-weight:600;
    }

    /* MODAL GRANDE DE VERIFICACIÓN DE SUCURSAL */
    .branch-modal-backdrop {
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.84);
      backdrop-filter: blur(5px);
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 20px;
      z-index: 9999;
    }
    .branch-modal-card {
      width: 100%;
      max-width: 520px;
      background: #ffffff;
      border-radius: 18px;
      padding: 32px 28px;
      text-align: center;
      box-shadow: 0 25px 60px rgba(0, 0, 0, 0.45);
      border: 3px solid #f59e0b;
      animation: popIn 0.18s ease-out;
    }
    @keyframes popIn {
      from { transform: scale(0.94); opacity: 0; }
      to   { transform: scale(1); opacity: 1; }
    }
    .modal-icon {
      font-size: 52px;
      line-height: 1;
      margin-bottom: 10px;
    }
    .modal-title {
      font-size: 1.35rem;
      font-weight: 800;
      color: #0f172a;
      margin: 0 0 8px 0;
    }
    .modal-user {
      font-size: 1rem;
      color: #475569;
      margin-bottom: 16px;
    }
    .branch-highlight-box {
      background: #fffbeb;
      border: 2px dashed #f59e0b;
      border-radius: 14px;
      padding: 18px 16px;
      margin-bottom: 18px;
    }
    .branch-highlight-label {
      font-size: 0.85rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.6px;
      color: #b45309;
      margin-bottom: 6px;
    }
    .branch-highlight-name {
      font-size: 1.85rem;
      font-weight: 900;
      color: #92400e;
      margin: 0;
      line-height: 1.2;
    }
    .branch-badge-type {
      display: inline-block;
      margin-top: 8px;
      padding: 4px 12px;
      border-radius: 999px;
      font-size: 0.82rem;
      font-weight: 700;
    }
    .badge-habitual { background: #dbeafe; color: #1e40af; }
    .badge-cover    { background: #f3e8ff; color: #6b21a8; }
    .modal-warning-text {
      font-size: 0.95rem;
      color: #334155;
      margin-bottom: 22px;
      line-height: 1.45;
    }
    .modal-actions {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .btn-confirm-big {
      width: 100%;
      background: #059669;
      color: #ffffff;
      border: none;
      padding: 15px 18px;
      border-radius: 12px;
      font-size: 1.1rem;
      font-weight: 800;
      cursor: pointer;
      box-shadow: 0 8px 20px rgba(5, 150, 105, 0.3);
    }
    .btn-confirm-big:hover {
      background: #047857;
    }
    .btn-cancel-big {
      width: 100%;
      background: #f1f5f9;
      color: #334155;
      border: 1px solid #cbd5e1;
      padding: 11px 14px;
      border-radius: 10px;
      font-size: 0.95rem;
      font-weight: 700;
      cursor: pointer;
    }
    .btn-cancel-big:hover {
      background: #e2e8f0;
    }
  </style>
</head>
<body>
  <div class="page-wrap">
    <div class="login-box" role="main">
      <div class="brand">
        <div class="logo">MT</div>
        <h1>Mi Tienda</h1>
      </div>

      <h2>Iniciar Sesión</h2>

      <?php if(!empty($error)): ?>
        <div class="error-msg" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
      <?php endif; ?>

      <form method="post" autocomplete="on">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="login_step" value="credentials">

        <div class="form-group">
          <label for="email" class="form-label">Correo electrónico</label>
          <input type="email" id="email" name="email" class="form-control" required autocomplete="username" />
        </div>

        <div class="form-group">
          <label for="password" class="form-label">Contraseña</label>
          <input type="password" id="password" name="password" class="form-control" required autocomplete="current-password" />
        </div>

        <?php if (!empty($branchesList)): ?>
        <div class="form-group">
          <label for="cover_branch_id" class="form-label">Sucursal de turno (opcional — solo si cubres otra sede)</label>
          <select id="cover_branch_id" name="cover_branch_id" class="form-control">
            <option value="0">-- Mi sucursal habitual --</option>
            <?php foreach ($branchesList as $br): ?>
              <option value="<?= (int)$br['id'] ?>">
                <?= htmlspecialchars($br['name'], ENT_QUOTES, 'UTF-8') ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <?php endif; ?>

        <button type="submit" class="btn-primary">Entrar</button>

        <div class="small-muted">
          Acceso seguro — protege tus credenciales.
        </div>
      </form>
    </div>
  </div>

  <?php if (!empty($pendingConfirm)): ?>
  <!-- AVISO GRANDE Y CLARO DE CONFIRMACIÓN DE SUCURSAL -->
  <div class="branch-modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="modalBranchTitle">
    <div class="branch-modal-card">
      <div class="modal-icon">🏪</div>
      <h3 class="modal-title" id="modalBranchTitle">¡Verifica tu sucursal antes de entrar!</h3>
      <div class="modal-user">
        Hola, <strong><?= htmlspecialchars($pendingConfirm['user']['name'], ENT_QUOTES, 'UTF-8') ?></strong>
      </div>

      <div class="branch-highlight-box">
        <div class="branch-highlight-label">Vas a ingresar a trabajar en:</div>
        <p class="branch-highlight-name">
          <?= htmlspecialchars(mb_strtoupper($pendingConfirm['branch_name'], 'UTF-8'), ENT_QUOTES, 'UTF-8') ?>
        </p>
        <?php if (!empty($pendingConfirm['is_cover'])): ?>
          <span class="branch-badge-type badge-cover">🔄 Turno cubriendo otra sede</span>
        <?php else: ?>
          <span class="branch-badge-type badge-habitual">📍 Tu sucursal habitual</span>
        <?php endif; ?>
      </div>

      <p class="modal-warning-text">
        ¿Estás seguro de que hoy te corresponde esta sucursal?<br>
        <strong>Tus ventas, caja y asistencia quedarán registradas aquí.</strong>
      </p>

      <div class="modal-actions">
        <form method="post" style="margin:0;">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="login_step" value="confirm_branch">
          <input type="hidden" name="confirm_token" value="<?= htmlspecialchars($pendingConfirm['token'], ENT_QUOTES, 'UTF-8') ?>">
          <button type="submit" class="btn-confirm-big" autofocus>
            ✅ Aceptar y entrar a <?= htmlspecialchars($pendingConfirm['branch_name'], ENT_QUOTES, 'UTF-8') ?>
          </button>
        </form>

        <form method="post" style="margin:0;">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="login_step" value="cancel_branch">
          <button type="submit" class="btn-cancel-big">
            ← No, cambiar sucursal / Cancelar
          </button>
        </form>
      </div>
    </div>
  </div>
  <?php endif; ?>
</body>
</html>