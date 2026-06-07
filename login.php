<?php
session_start();
require_once __DIR__ . '/../config.php'; // doit fournir $pdo (PDO) et $ADMIN_CODE

// CSRF init
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$errors = [];
$ok = false;
$user = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email      = trim($_POST['email'] ?? '');
    $admin_code = trim((string)($_POST['admin_code'] ?? ''));
    $csrf       = $_POST['csrf_token'] ?? '';

    // CSRF
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) {
        $errors[] = "Session expirée. Veuillez réessayer.";
    }

    // Validation
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Email invalide.";
    }
    if ($admin_code === '') {
        $errors[] = "Le code admin est requis.";
    }

    if (!$errors) {
        try {
            // On ne cherche QUE un admin
            $stmt = $pdo->prepare('
                SELECT id_user, email, nom, prenom, role
                FROM utilisateurs
                WHERE email = :email AND role = "admin"
                LIMIT 1
            ');
            $stmt->execute([':email' => $email]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$user) {
                // Soit l'email n'existe pas, soit ce n'est pas un admin
                $errors[] = "Accès réservé aux administrateurs.";
            } else {
                // Vérif du code admin
                if (isset($ADMIN_CODE) && hash_equals((string)$ADMIN_CODE, (string)$admin_code)) {
                    $ok = true;
                } else {
                    $errors[] = "Code admin invalide.";
                }
            }

            if ($ok) {
                session_regenerate_id(true);

                $_SESSION['user'] = [
                    'id'         => (int)$user['id_user'],
                    'username'   => $user['email'],
                    'nom'        => $user['nom'],
                    'prenom'     => $user['prenom'],
                    'role'       => $user['role'],
                    'login_time' => time(),
                ];

                // Compat ancien code
                $_SESSION['role']  = $user['role'];
                $_SESSION['email'] = $user['email'];
                $_SESSION['id']    = (int)$user['id_user'];

                // Uniquement admin ici
                header('Location: dadmin.php');
                exit;
            }
        } catch (Throwable $e) {
            $errors[] = "Erreur BD : " . $e->getMessage();
        }
    }

    // Nouveau token après traitement
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
?>
<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1" />
  <title>Connexion Admin</title>
  <style>
  :root { --bg:#0d0d0d; --card:#161616; --primary:#8b5cf6; --primary-2:#a78bfa; --text:#f2f2f2; --muted:#bfbfbf; }
  * { box-sizing:border-box; margin:0; padding:0 }
  html,body { height:100%; font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif; color:var(--text);
    background:radial-gradient(1200px 600px at 50% -10%, rgba(139,92,246,.08), transparent 50%), var(--bg); }
  .wrap { height:100vh; display:flex; align-items:center; justify-content:center; padding:24px; }
  .card { width:min(460px,92vw); background:linear-gradient(180deg, rgba(139,92,246,.06), transparent);
    border:1px solid rgba(139,92,246,.25); border-radius:16px; padding:28px;
    box-shadow:0 10px 30px rgba(0,0,0,.4), inset 0 1px 0 rgba(255,255,255,.03); }
  h1 { text-align:center; color:var(--primary); margin:0 0 12px; }
  label { display:block; margin-bottom:6px; font-size:14px; color:var(--muted); }
  input { width:100%; padding:12px; border-radius:10px; border:1px solid #2a2a2a; background:#0d0d0d; color:var(--text); margin-bottom:14px; }
  input:focus { outline:none; border-color:var(--primary); box-shadow:0 0 0 3px rgba(139,92,246,.2); }
  button { width:100%; padding:12px; border:none; border-radius:10px; background:linear-gradient(90deg,var(--primary),var(--primary-2)); color:#000; font-weight:800; letter-spacing:.6px; cursor:pointer; }
  button:hover { filter:brightness(1.05) }
  .alert { padding:10px; border-radius:10px; border:1px solid rgba(255,77,79,.4); background:rgba(255,77,79,.12); color:#ff4d4f; font-size:14px; margin-bottom:12px; }
  .lead { text-align:center; margin-bottom:18px }
  a { color:var(--primary-2); text-decoration:none } a:hover { text-decoration:underline }
  </style>
</head>
<body>
  <div class="wrap">
    <div class="card">
      <h1> Administrateur</h1>

      <?php if (!empty($errors)): ?>
        <?php foreach ($errors as $err): ?>
          <div class="alert"><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endforeach; ?>
      <?php endif; ?>

      <p class="lead">Réservée aux administrateurs.</p>

      <form method="post" action="">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES, 'UTF-8') ?>" />

        <label for="email">Email (admin) :</label>
        <input id="email" name="email" type="email" autocomplete="username" required />

        <label for="admin_code">Code admin :</label>
        <input id="admin_code" name="admin_code" type="text" placeholder="******" required />

        <button type="submit">Se connecter</button>

        <p style="text-align:center;margin-top:14px">
        <a href="/tpachat/register.php">← Retour au site</a>        
        </p>
      </form>
    </div>
  </div>
</body>
</html>
