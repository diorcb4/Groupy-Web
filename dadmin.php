<?php
declare(strict_types=1);

session_start();

require_once __DIR__ . '/../config.php';

if (empty($_SESSION['user']) || (($_SESSION['user']['role'] ?? '') !== 'admin')) {
  http_response_code(403);
  echo "<h1>403</h1><p>Accès réservé à l’administrateur.</p>";
  exit;
}

$me = $_SESSION['user'];
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$CSRF = $_SESSION['csrf'];

/* ====================== Auto-migration table gestionnaire ====================== */
try {
  // Crée si absente
  $pdo->exec("
    CREATE TABLE IF NOT EXISTS gestionnaire (
      id_user INT NOT NULL PRIMARY KEY,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      previous_role VARCHAR(20) NULL,
      CONSTRAINT fk_gestionnaire_user
        FOREIGN KEY (id_user) REFERENCES utilisateurs(id_user)
        ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
  ");

  // Ajoute colonnes si anciennes versions
  $col = $pdo->query("SHOW COLUMNS FROM gestionnaire LIKE 'created_at'")->fetch();
  if (!$col) {
    $pdo->exec("ALTER TABLE gestionnaire ADD COLUMN created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER id_user");
  }
  $col = $pdo->query("SHOW COLUMNS FROM gestionnaire LIKE 'previous_role'")->fetch();
  if (!$col) {
    $pdo->exec("ALTER TABLE gestionnaire ADD COLUMN previous_role VARCHAR(20) NULL AFTER created_at");
  }
} catch (Throwable $e) {
  $migrationError = $e->getMessage();
}

/* ================================ Actions POST ================================= */
$flashOk = null;
$flashErr = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  try {
    if (!hash_equals($CSRF, $_POST['csrf'] ?? '')) {
      throw new RuntimeException("Session expirée, réessayez.");
    }

    $form = $_POST['form'] ?? '';

    // ---- Ajouter/Promouvoir en gestionnaire ----
    if ($form === 'gest_add') {
      $email = trim((string)($_POST['email'] ?? ''));
      if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException("Email invalide.");
      }

      // Trouver l'utilisateur
      $st = $pdo->prepare("SELECT id_user, email, nom, prenom, role FROM utilisateurs WHERE email = ? LIMIT 1");
      $st->execute([$email]);
      $u = $st->fetch();
      if (!$u) throw new RuntimeException("Utilisateur introuvable pour cet email.");
      if ($u['role'] === 'admin') throw new RuntimeException("Impossible de modifier le rôle d’un admin.");

      $uid = (int)$u['id_user'];
      $prevRole = (string)$u['role'];

      // Si déjà gestionnaire en BDD ou déjà role=gestionnaire, on rend idempotent
      $pdo->beginTransaction();
      try {
        // Insérer la ligne si absente, et ne pas écraser previous_role si déjà présent
        $pdo->prepare("
          INSERT INTO gestionnaire (id_user, previous_role)
          VALUES (?, ?)
          ON DUPLICATE KEY UPDATE previous_role = COALESCE(previous_role, VALUES(previous_role))
        ")->execute([$uid, $prevRole]);

        // Passe le rôle à 'gestionnaire'
        $pdo->prepare("UPDATE utilisateurs SET role = 'gestionnaire' WHERE id_user = ?")->execute([$uid]);

        $pdo->commit();
        $flashOk = "« ".htmlspecialchars($u['email'])." » promu en gestionnaire (rôle : {$prevRole} → gestionnaire).";
      } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
      }
    }

    // ---- Retirer/Rétrograder ----
    if ($form === 'gest_remove') {
      $uid = (int)($_POST['id_user'] ?? 0);
      if ($uid <= 0) throw new RuntimeException("Utilisateur invalide.");

      // Récup previous_role
      $st = $pdo->prepare("
        SELECT g.previous_role, u.email
        FROM gestionnaire g
        JOIN utilisateurs u ON u.id_user = g.id_user
        WHERE g.id_user = ?
        LIMIT 1
      ");
      $st->execute([$uid]);
      $row = $st->fetch();
      if (!$row) throw new RuntimeException("Cet utilisateur n'est pas gestionnaire.");

      $previousRole = $row['previous_role'] ?: 'client';
      $emailUser    = (string)$row['email'];

      // RETIRER (admin) — restaurer le rôle d’origine
$pdo->beginTransaction();
try {
  $st = $pdo->prepare("SELECT previous_role FROM gestionnaire WHERE id_user=? FOR UPDATE");
  $st->execute([$idUser]);
  $prev = $st->fetchColumn();
  $previousRole = $prev ?: 'client';

  $pdo->prepare("UPDATE utilisateurs SET role=? WHERE id_user=?")->execute([$previousRole, $idUser]);
  $pdo->prepare("DELETE FROM gestionnaire WHERE id_user=?")->execute([$idUser]);

  $pdo->commit();
} catch(Throwable $e) {
  $pdo->rollBack(); throw $e;
}


      // PROMOUVOIR (admin)
$pdo->beginTransaction();
try {
  // récup rôle actuel
  $st = $pdo->prepare("SELECT role FROM utilisateurs WHERE id_user=? FOR UPDATE");
  $st->execute([$idUser]);
  $prevRole = (string)($st->fetchColumn() ?: 'client');
  if ($prevRole === 'admin') { throw new RuntimeException("Impossible de modifier un admin."); }

  // enregistre gestionnaire + rôle d’origine (n’écrase pas si déjà rempli)
  $pdo->prepare("
    INSERT INTO gestionnaire (id_user, previous_role)
    VALUES (?, ?)
    ON DUPLICATE KEY UPDATE previous_role = COALESCE(previous_role, VALUES(previous_role))
  ")->execute([$idUser, $prevRole]);

  // passe au rôle gestionnaire
  $pdo->prepare("UPDATE utilisateurs SET role='gestionnaire' WHERE id_user=?")->execute([$idUser]);

  $pdo->commit();
} catch(Throwable $e) {
  $pdo->rollBack(); throw $e;
}


      $pdo->beginTransaction();
      try {
        // Restaure rôle d'origine
        $pdo->prepare("UPDATE utilisateurs SET role = ? WHERE id_user = ?")->execute([$previousRole, $uid]);
        // Supprime l'entrée gestionnaire
        $pdo->prepare("DELETE FROM gestionnaire WHERE id_user = ?")->execute([$uid]);

        $pdo->commit();
        $flashOk = "« ".htmlspecialchars($emailUser)." » n'est plus gestionnaire (rôle restauré : {$previousRole}).";
      } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
      }
    }

  } catch (Throwable $e) {
    $flashErr = $e->getMessage();
  }
}

/* ============================== Chargements UI =============================== */
// Liste des gestionnaires actuels
$gestionnaires = [];
try {
  $gestionnaires = $pdo->query("
    SELECT g.id_user, g.created_at, g.previous_role, u.email, u.nom, u.prenom
    FROM gestionnaire g
    JOIN utilisateurs u ON u.id_user = g.id_user
    ORDER BY g.created_at DESC
  ")->fetchAll();
} catch (Throwable $e) {
  $flashErr = $flashErr ?: ("Erreur chargement gestionnaires : ".$e->getMessage());
}

// Recherche d'utilisateurs
$q = trim((string)($_GET['q'] ?? ''));
$users = [];
if ($q !== '') {
  try {
    $st = $pdo->prepare("
      SELECT id_user, email, nom, prenom, role
      FROM utilisateurs
      WHERE email LIKE :q OR nom LIKE :q OR prenom LIKE :q
      ORDER BY email ASC
      LIMIT 20
    ");
    $st->execute([':q' => '%'.$q.'%']);
    $users = $st->fetchAll();
  } catch (Throwable $e) {
    $flashErr = $flashErr ?: ("Erreur recherche utilisateurs : ".$e->getMessage());
  }
}

?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <title>Admin</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
</head>
<body>
<header class="header">
  <div class="container" style="display:flex;justify-content:space-between;align-items:center">
    <strong>Admin — Gestion des gestionnaires</strong>
    <nav class="toolbar">
      <span class="small">Connecté : <b><?= htmlspecialchars($me['username'] ?? $me['email'] ?? 'admin', ENT_QUOTES) ?></b> (admin)</span>
      <a class="btn danger" href="logout.php">Déconnexion</a>
    </nav>
  </div>
</header>

<main class="container" style="margin:16px auto;display:grid;gap:16px">
  <?php if (!empty($migrationError)): ?>
    <div class="banner err">⚠️ Migration table <code>gestionnaire</code> : <?= htmlspecialchars($migrationError) ?></div>
  <?php endif; ?>
  <?php if ($flashOk): ?>
    <div class="banner ok">✅ <?= htmlspecialchars($flashOk) ?></div>
  <?php endif; ?>
  <?php if ($flashErr): ?>
    <div class="banner err">❌ <?= htmlspecialchars($flashErr) ?></div>
  <?php endif; ?>

  <!-- Ajouter un gestionnaire -->
  <section class="card">
    <h3 style="margin-bottom:10px;color:#c4b5fd">Promouvoir un utilisateur en gestionnaire</h3>
    <form method="post" class="grid2" style="align-items:end">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
      <input type="hidden" name="form" value="gest_add">
      <div style="grid-column:1 / span 2">
        <label class="small" for="email_add">Email de l'utilisateur</label>
        <input id="email_add" class="input" type="email" name="email" placeholder="ex: gestionnaire@exemple.com" required>
      </div>
      <div style="grid-column:2 / span 1; text-align:right">
        <button class="btn" type="submit">Promouvoir</button>
      </div>
    </form>
    <p class="small" style="margin-top:8px">L’utilisateur doit exister dans <code>utilisateurs</code>. S’il n’existe pas, crée-le d’abord via l’inscription.</p>
  </section>

  <!-- Liste des gestionnaires -->
  <section class="card">
    <h3 style="margin-bottom:10px;color:#c4b5fd">Gestionnaires actuels</h3>
    <?php if (!$gestionnaires): ?>
      <p class="small">Aucun gestionnaire pour le moment.</p>
    <?php else: ?>
      <table class="table">
        <thead>
          <tr><th>#</th><th>Email</th><th>Nom</th><th>Ajouté le</th><th>Rôle d’origine</th><th>Action</th></tr>
        </thead>
        <tbody>
          <?php foreach ($gestionnaires as $g): ?>
            <tr>
              <td><?= (int)$g['id_user'] ?></td>
              <td><?= htmlspecialchars($g['email']) ?></td>
              <td><?= htmlspecialchars(trim(($g['prenom'] ?? '').' '.($g['nom'] ?? ''))) ?></td>
              <td><?= htmlspecialchars($g['created_at']) ?></td>
              <td><span class="rolepill"><?= htmlspecialchars($g['previous_role'] ?? 'client') ?></span></td>
              <td>
                <form method="post" onsubmit="return confirm('Retirer l’accès gestionnaire et restaurer le rôle d’origine ?');" style="display:inline">
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                  <input type="hidden" name="form" value="gest_remove">
                  <input type="hidden" name="id_user" value="<?= (int)$g['id_user'] ?>">
                  <button class="btn danger">Retirer</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>

  <!-- Rechercher un utilisateur -->
  <section class="card">
    <h3 style="margin-bottom:10px;color:#c4b5fd">Rechercher un utilisateur</h3>
    <form method="get" class="grid2" style="align-items:end;margin-bottom:8px">
      <div style="grid-column:1 / span 2">
        <label class="small" for="q">Nom / Prénom / Email</label>
        <input id="q" class="input" type="text" name="q" value="<?= htmlspecialchars($q, ENT_QUOTES) ?>" placeholder="ex: jean, dupont, jean@exemple.com">
      </div>
      <div style="grid-column:2 / span 1; text-align:right">
        <button class="btn">Rechercher</button>
      </div>
    </form>

    <?php if ($q !== ''): ?>
      <?php if (!$users): ?>
        <p class="small">Aucun utilisateur trouvé pour « <?= htmlspecialchars($q) ?> ».</p>
      <?php else: ?>
        <table class="table">
          <thead><tr><th>#</th><th>Email</th><th>Nom</th><th>Rôle actuel</th><th></th></tr></thead>
          <tbody>
            <?php foreach ($users as $u): ?>
              <tr>
                <td><?= (int)$u['id_user'] ?></td>
                <td><?= htmlspecialchars($u['email']) ?></td>
                <td><?= htmlspecialchars(trim(($u['prenom'] ?? '').' '.($u['nom'] ?? ''))) ?></td>
                <td><span class="rolepill"><?= htmlspecialchars($u['role']) ?></span></td>
                <td style="text-align:right">
                  <form method="post" style="display:inline">
                    <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                    <input type="hidden" name="form" value="gest_add">
                    <input type="hidden" name="email" value="<?= htmlspecialchars($u['email'], ENT_QUOTES) ?>">
                    <button class="btn">Promouvoir</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    <?php endif; ?>
  </section>
  <style>
    :root{
      --bg:#0d0d0d; --card:#161616; --text:#f5f5f5; --muted:#aaaaaa;
      --primary:#8b5cf6; --primary-dark:#6d28d9; --danger:#e74c3c; --ok:#12b981;
    }
    *{box-sizing:border-box;margin:0;padding:0}
    body{background:var(--bg);color:var(--text);font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;line-height:1.55}
    a{color:var(--primary);text-decoration:none}
    a:hover{text-decoration:underline}
    .header,.footer{background:#111;padding:14px 20px;border-bottom:1px solid #222}
    .footer{border-top:1px solid #222;border-bottom:none;text-align:center;color:#c4b5fd}
    .container{max-width:1100px;margin:0 auto;padding:0 16px}
    .toolbar{display:flex;gap:10px;align-items:center}
    .btn{display:inline-block;padding:8px 12px;border-radius:8px;border:none;background:var(--primary);color:#fff;font-weight:700;cursor:pointer}
    .btn:hover{background:var(--primary-dark)}
    .btn.ghost{background:transparent;border:1px solid var(--primary);color:var(--primary)}
    .btn.danger{background:var(--danger)}
    .card{background:var(--card);border:1px solid #27272a;border-radius:12px;padding:16px;box-shadow:0 8px 24px rgba(0,0,0,.35)}
    .grid2{display:grid;grid-template-columns:1fr 1fr;gap:12px}
    .input{width:100%;padding:10px;border-radius:10px;border:1px solid #2a2a2a;background:#0d0d0d;color:#fff}
    .small{font-size:13px;color:var(--muted)}
    .table{width:100%;border-collapse:collapse;margin-top:10px}
    .table th,.table td{padding:10px;border-bottom:1px solid #2a2a2a;text-align:left;vertical-align:top}
    .table th{background:#111;color:#c4b5fd}
    .banner{padding:10px;border-radius:10px;margin:10px 0;border:1px solid #2a2a2a}
    .banner.ok{background:#0f2a12;border-color:#14532d;color:#86efac}
    .banner.err{background:#2a0f10;border-color:#6d1f2a;color:#fecaca}
    .rolepill{display:inline-block;padding:2px 6px;border-radius:999px;border:1px solid #2a2a2a;font-size:12px;background:#0e0e0e}
  </style>
</main>

<footer class="footer">© Admin</footer>
</body>
</html>
