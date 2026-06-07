<?php
declare(strict_types=1);
session_start();

/**
 * Prérequis :
 * - config.php doit définir $pdo (PDO) et que l'utilisateur connecté possède role = 'admin'
 * - login.php redirige les admins vers /admin/dashboard.php (ou index.php)
 */
require_once __DIR__ . '/config.php';

if (empty($_SESSION['user']) || (($_SESSION['user']['role'] ?? '') !== 'gestionnaire')) {
  http_response_code(403);
  echo "<h1>403</h1><p>Accès réservé au gestionnaire.</p>";
  exit;
}

$me = $_SESSION['user'];

// ----------------------------------------------------------------------------
// CSRF
// ----------------------------------------------------------------------------
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$CSRF = $_SESSION['csrf'];
function csrf_ok(string $t): bool { return hash_equals($_SESSION['csrf'] ?? '', $t); }

// ----------------------------------------------------------------------------
// AUTO-MIGRATIONS MINIMALES
// ----------------------------------------------------------------------------
try {
  // statut de validation vendeur
  $col = $pdo->query("SHOW COLUMNS FROM utilisateurs LIKE 'vendeur_statut'")->fetch();
  if (!$col) {
    $pdo->exec("
      ALTER TABLE utilisateurs
      ADD COLUMN vendeur_statut ENUM('en_attente','valide','bloque') NULL DEFAULT NULL
      AFTER role
    ");
    // Initialiser automatiquement les vendeurs connus
    $pdo->exec("UPDATE utilisateurs SET vendeur_statut='valide' WHERE role='vendeur' AND vendeur_statut IS NULL");
  }
} catch (Throwable $e) { /* silencieux */ }

try {
  // table litige
  $pdo->exec("
    CREATE TABLE IF NOT EXISTS litige (
      id_litige INT AUTO_INCREMENT PRIMARY KEY,
      id_client INT NULL,
      id_vendeur INT NULL,
      sujet VARCHAR(255) NOT NULL,
      message TEXT NULL,
      statut ENUM('ouvert','en_cours','resolu','rejete') NOT NULL DEFAULT 'ouvert',
      note_admin TEXT NULL,
      created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      INDEX (id_client),
      INDEX (id_vendeur)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  ");
} catch (Throwable $e) { /* silencieux */ }

// ----------------------------------------------------------------------------
// HELPERS
// ----------------------------------------------------------------------------
function redirect_self(array $params = []): never {
  $base = strtok($_SERVER['REQUEST_URI'], '?');
  $qs   = http_build_query($params);
  header('Location: '.$base.($qs ? '?'.$qs : ''));
  exit;
}

// ----------------------------------------------------------------------------
$tab   = $_GET['tab'] ?? 'users';  // users | categories | litiges
$flash = ['ok'=>null, 'err'=>null];

// ----------------------------------------------------------------------------
// ACTIONS POST
// ----------------------------------------------------------------------------
try {
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok($_POST['csrf'] ?? '')) throw new RuntimeException('CSRF invalide, réessayez.');

    // --- Utilisateurs : changer rôle
    if (($_POST['form'] ?? '') === 'user_role') {
      $uid  = (int)($_POST['id_user'] ?? 0);
      $role = trim((string)($_POST['role'] ?? ''));
      if (!in_array($role, ['client','vendeur','admin'], true)) throw new RuntimeException('Rôle invalide.');
      // éviter de se dégrader soi-même sans ref
      if ($uid === (int)($_SESSION['user']['id'] ?? 0) && $role !== 'admin') throw new RuntimeException("Impossible de retirer votre rôle admin vous-même.");
      $st = $pdo->prepare("UPDATE utilisateurs SET role=:r WHERE id_user=:id");
      $st->execute([':r'=>$role, ':id'=>$uid]);
      // Ajustement vendeur_statut
      if ($role === 'vendeur') {
        $pdo->prepare("UPDATE utilisateurs SET vendeur_statut=COALESCE(vendeur_statut,'en_attente') WHERE id_user=?")->execute([$uid]);
      } else {
        $pdo->prepare("UPDATE utilisateurs SET vendeur_statut=NULL WHERE id_user=?")->execute([$uid]);
      }
      $flash['ok'] = "Rôle mis à jour.";
    }

    // --- Vendeurs : changer statut (en_attente|valide|bloque)
    if (($_POST['form'] ?? '') === 'vendeur_statut') {
      $uid    = (int)($_POST['id_user'] ?? 0);
      $statut = trim((string)($_POST['vendeur_statut'] ?? ''));
      if (!in_array($statut, ['en_attente','valide','bloque'], true)) throw new RuntimeException('Statut invalide.');
      $st = $pdo->prepare("UPDATE utilisateurs SET vendeur_statut=:s WHERE id_user=:id AND role='vendeur'");
      $st->execute([':s'=>$statut, ':id'=>$uid]);
      $flash['ok'] = "Statut vendeur mis à jour.";
    }

    // --- Catégories : renommer
    if (($_POST['form'] ?? '') === 'rename_cat') {
      $cid  = (int)($_POST['id_categorie'] ?? 0);
      $name = trim((string)($_POST['libelle'] ?? ''));
      if ($name === '') throw new RuntimeException("Libellé requis.");
      $st = $pdo->prepare("UPDATE categorie SET libelle=:n WHERE id_categorie=:id");
      $st->execute([':n'=>$name, ':id'=>$cid]);
      $flash['ok'] = "Catégorie renommée.";
      $tab='categories';
    }

    // --- Catégories : supprimer si non utilisée
    if (($_POST['form'] ?? '') === 'delete_cat') {
      $cid = (int)($_POST['id_categorie'] ?? 0);
      // vérifier utilisation
      $cnt = (int)$pdo->prepare("SELECT COUNT(*) FROM produit WHERE id_categorie=?")->execute([$cid]) ?: 0;
      $stc = $pdo->prepare("SELECT COUNT(*) AS n FROM produit WHERE id_categorie=?");
      $stc->execute([$cid]); $row=$stc->fetch(); $inuse=(int)($row['n'] ?? 0);
      if ($inuse > 0) throw new RuntimeException("Catégorie utilisée par des produits.");
      $pdo->prepare("DELETE FROM categorie WHERE id_categorie=?")->execute([$cid]);
      $flash['ok'] = "Catégorie supprimée.";
      $tab='categories';
    }

    // --- Litiges : changer statut + note
    if (($_POST['form'] ?? '') === 'litige_update') {
      $lid   = (int)($_POST['id_litige'] ?? 0);
      $stat  = trim((string)($_POST['statut'] ?? ''));
      $note  = trim((string)($_POST['note_admin'] ?? ''));
      if (!in_array($stat, ['ouvert','en_cours','resolu','rejete'], true)) throw new RuntimeException('Statut litige invalide.');
      $st = $pdo->prepare("UPDATE litige SET statut=:s, note_admin=:n WHERE id_litige=:id");
      $st->execute([':s'=>$stat, ':n'=>$note !== '' ? $note : null, ':id'=>$lid]);
      $flash['ok'] = "Litige mis à jour.";
      $tab='litiges';
    }

    // --- Litiges : créer (outil interne pour test)
    if (($_POST['form'] ?? '') === 'litige_new') {
      $id_client  = (int)($_POST['id_client'] ?? 0);
      $id_vendeur = (int)($_POST['id_vendeur'] ?? 0);
      $sujet      = trim((string)($_POST['sujet'] ?? ''));
      $message    = trim((string)($_POST['message'] ?? ''));
      if ($sujet === '') throw new RuntimeException("Sujet requis.");
      $st = $pdo->prepare("INSERT INTO litige (id_client,id_vendeur,sujet,message) VALUES (:c,:v,:s,:m)");
      $st->execute([':c'=>$id_client?:null, ':v'=>$id_vendeur?:null, ':s'=>$sujet, ':m'=>$message?:null]);
      $flash['ok'] = "Litige créé.";
      $tab='litiges';
    }

  }
} catch (Throwable $e) {
  $flash['err'] = $e->getMessage();
}
// --- signalements
$signalements = [];
try {
  $signalements = $pdo->query("
    SELECT s.id_signal, s.id_user, u.email AS email_user, s.id_produit, p.nom_produit, s.date_signal
    FROM signaler s
    LEFT JOIN utilisateurs u ON u.id_user = s.id_user
    LEFT JOIN produit p ON p.id_produit = s.id_produit
    ORDER BY s.date_signal DESC
  ")->fetchAll();
} catch (Throwable $e) { $signalements=[]; }

// --- vendeurs bloqués (dernier blocage sans déblocage)
$blocked = [];
try {
  $blocked = $pdo->query("
    SELECT u.id_user, u.nom, u.prenom, u.email, b.date_blocage
    FROM utilisateurs u
    JOIN bloquer b ON b.id_user = u.id_user
    LEFT JOIN debloquer d ON d.id_user = u.id_user 
       AND d.date_deblocage > b.date_blocage
    WHERE u.role='vendeur'
      AND d.id_debloquer IS NULL
    ORDER BY b.date_blocage DESC
  ")->fetchAll();
} catch (Throwable $e) { $blocked=[]; }

// --- Débloquer un vendeur
if (($_POST['form'] ?? '') === 'vendeur_unblock') {
    $uid = (int)$_POST['id_user'];
    $st = $pdo->prepare("INSERT INTO debloquer (id_user, date_deblocage) VALUES (?, NOW())");
    $st->execute([$uid]);
    $flash['ok'] = "Vendeur débloqué.";
    $tab = 'vendeurs_bloques';
}



// ----------------------------------------------------------------------------
// DONNÉES
// ----------------------------------------------------------------------------

// --- utilisateurs
$search = trim((string)($_GET['q'] ?? ''));
$sqlU = "SELECT id_user, nom, prenom, email, role, vendeur_statut FROM utilisateurs WHERE 1";
$argsU = [];
if ($search !== '') {
  $sqlU .= " AND (email LIKE :q OR nom LIKE :q OR prenom LIKE :q)";
  $argsU[':q'] = '%'.$search.'%';
}
$sqlU .= " ORDER BY FIELD(role,'admin','vendeur','client'), email ASC";
$users = [];
try { $st=$pdo->prepare($sqlU); $st->execute($argsU); $users=$st->fetchAll(); } catch (Throwable $e) { $users=[]; }

// --- catégories
$cats = [];
try {
  $cats = $pdo->query("
    SELECT c.id_categorie, c.libelle,
           (SELECT COUNT(*) FROM produit p WHERE p.id_categorie = c.id_categorie) AS nb_produits,
           (SELECT COALESCE(u.email,'(inconnu)') FROM utilisateurs u WHERE u.id_user = c.id_user LIMIT 1) AS proprietaire
    FROM categorie c
    ORDER BY c.libelle
  ")->fetchAll();
} catch (Throwable $e) { $cats=[]; }

// --- litiges
$litiges = [];
try {
  $litiges = $pdo->query("
    SELECT l.*, 
           (SELECT email FROM utilisateurs WHERE id_user=l.id_client)  AS email_client,
           (SELECT email FROM utilisateurs WHERE id_user=l.id_vendeur) AS email_vendeur
    FROM litige l
    ORDER BY FIELD(statut,'ouvert','en_cours','resolu','rejete'), created_at DESC
  ")->fetchAll();
} catch (Throwable $e) { $litiges=[]; }

// ----------------------------------------------------------------------------
// RENDU
// ----------------------------------------------------------------------------
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <title>Dashboard Gestionnaire</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <style>
    :root{--bg:#0d0d0d;--card:#161616;--text:#f5f5f5;--muted:#aaaaaa;--p:#27ae60;--pd:#1e874b;--danger:#e74c3c;--warn:#f39c12}
    *{box-sizing:border-box} body{margin:0;background:var(--bg);color:var(--text);font-family:system-ui,Segoe UI,Roboto,Arial,sans-serif}
    a{color:var(--p)}
    header,footer{background:#111;padding:14px 18px;border-bottom:1px solid #222}
    .wrap{max-width:1200px;margin:0 auto;padding:0 16px}
    .tabs{display:flex;gap:8px;margin:14px 0}
    .btn{display:inline-block;padding:8px 12px;border-radius:10px;border:1px solid #2a2a2a;background:#0f0f0f;color:#fff;text-decoration:none;cursor:pointer}
    .btn.primary{background:var(--p)} .btn.primary:hover{background:var(--pd)}
    .btn.ghost{background:transparent;border-color:var(--p);color:var(--p)}
    .btn.danger{background:var(--danger);border-color:#bd3a2e}
    .card{background:var(--card);border:1px solid #222;border-radius:12px;padding:14px;margin-bottom:14px}
    .grid2{display:grid;grid-template-columns:1fr 1fr;gap:12px}
    .table{width:100%;border-collapse:collapse}
    .table th,.table td{padding:10px;border-bottom:1px solid #2a2a2a;text-align:left;vertical-align:top}
    .table th{background:#101010;color:var(--muted)}
    .badge{padding:2px 6px;border-radius:8px;border:1px solid #2b2b2b;font-size:12px}
    .ok{background:#0e2a19;color:#93e6b8;border-color:#144a2a}
    .wait{background:#2a230e;color:#e9cf8a;border-color:#4a3f14}
    .block{background:#2a1412;color:#f3a6a8;border-color:#4a1f1b}
    .muted{color:var(--muted);font-size:.95rem}
    .input{width:100%;padding:9px;border-radius:10px;border:1px solid #333;background:#0f0f0f;color:#fff}
    .row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
    .alert{padding:10px;border-radius:10px;border:1px solid #2d2d2d;margin:10px 0}
    .alert.ok{background:#112617} .alert.err{background:#2a1412}
    form.inline{display:inline}
    textarea.input{min-height:80px}
    @media (max-width: 900px){.grid2{grid-template-columns:1fr}}
  </style>
</head>
<body>
<header>
  <div class="wrap" style="display:flex;justify-content:space-between;align-items:center">
    <strong>Dashboard Gestionnaire</strong>
    <div class="row">
      <span class="muted">Connecté : <b><?= htmlspecialchars($me['username'] ?? 'admin') ?></b> (gestionnaire)</span>
      <a class="btn danger" href="logout.php">Déconnexion</a>
    </div>
  </div>
</header>

<main class="wrap" style="margin-top:14px">
  <?php if ($flash['ok']): ?><div class="alert ok">✅ <?= htmlspecialchars($flash['ok']) ?></div><?php endif; ?>
  <?php if ($flash['err']): ?><div class="alert err">⚠️ <?= htmlspecialchars($flash['err']) ?></div><?php endif; ?>

  <nav class="tabs">
    <a class="btn <?= $tab==='users'?'primary':'ghost' ?>" href="?tab=users">Utilisateurs</a>
    <a class="btn <?= $tab==='categories'?'primary':'ghost' ?>" href="?tab=categories">Catégories</a>
    <a class="btn <?= $tab==='litiges'?'primary':'ghost' ?>" href="?tab=litiges">Litiges</a>
    <a class="btn <?= $tab==='signalements'?'primary':'ghost' ?>" href="?tab=signalements">Signalements</a>
    <a class="btn <?= $tab==='vendeurs_bloques'?'primary':'ghost' ?>" href="?tab=vendeurs_bloques">Vendeurs bloqués</a>

  </nav>

  <!-- =================== UTILISATEURS =================== -->
  <?php if ($tab==='users'): ?>
    <section class="card">
      <div class="row" style="justify-content:space-between">
        <h3 style="margin:0">Supervision des utilisateurs</h3>
        <form method="get" class="row" style="gap:6px">
          <input type="hidden" name="tab" value="users">
          <input class="input" style="width:260px" name="q" value="<?= htmlspecialchars($search,ENT_QUOTES) ?>" placeholder="Rechercher (email/nom/prénom)">
          <button class="btn">Filtrer</button>
          <?php if ($search!==''): ?><a class="btn ghost" href="?tab=users">Réinitialiser</a><?php endif; ?>
        </form>
      </div>

      <div class="muted" style="margin:6px 0">Total : <?= count($users) ?></div>

      <table class="table">
        <thead>
          <tr><th>#</th><th>Identité</th><th>Email</th><th>Rôle</th><th>Statut vendeur</th><th>Actions</th></tr>
        </thead>
        <tbody>
        <?php foreach ($users as $u): ?>
          <tr>
            <td><?= (int)$u['id_user'] ?></td>
            <td><?= htmlspecialchars(trim(($u['prenom'] ?? '').' '.($u['nom'] ?? ''))) ?></td>
            <td><?= htmlspecialchars($u['email']) ?></td>
            <td>
              <form method="post" class="inline">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                <input type="hidden" name="form" value="user_role">
                <input type="hidden" name="id_user" value="<?= (int)$u['id_user'] ?>">
                <select class="input" name="role" onchange="this.form.submit()">
                  <?php foreach (['client'=>'client','vendeur'=>'vendeur','admin'=>'admin','gestionnaire'=>'gestionnaire'] as $rv=>$rl): ?>
                    <option value="<?= $rv ?>" <?= ($u['role']===$rv)?'selected':'' ?>><?= $rl ?></option>
                  <?php endforeach; ?>
                </select>
              </form>
            </td>
            <td>
              <?php if ($u['role'] !== 'vendeur'): ?>
                <span class="muted">—</span>
              <?php else: ?>
                <form method="post" class="inline">
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                  <input type="hidden" name="form" value="vendeur_statut">
                  <input type="hidden" name="id_user" value="<?= (int)$u['id_user'] ?>">
                  <select class="input" name="vendeur_statut" onchange="this.form.submit()">
                    <?php
                      $vs = $u['vendeur_statut'] ?? 'en_attente';
                      $map = ['en_attente'=>'En attente','valide'=>'Validé','bloque'=>'Bloqué'];
                      foreach ($map as $val=>$label):
                    ?>
                      <option value="<?= $val ?>" <?= ($vs===$val)?'selected':'' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                  </select>
                </form>
                <?php if (($u['vendeur_statut'] ?? '')==='valide'): ?>
                  <span class="badge ok">OK</span>
                <?php elseif (($u['vendeur_statut'] ?? '')==='bloque'): ?>
                  <span class="badge block">Bloqué</span>
                <?php else: ?>
                  <span class="badge wait">En attente</span>
                <?php endif; ?>
              <?php endif; ?>
            </td>
            <td class="muted">n/a</td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </section>
  <?php endif; ?>

  <!-- =================== CATEGORIES =================== -->
  <?php if ($tab==='categories'): ?>
    <section class="card">
      <h3>Supervision des catégories</h3>
      <table class="table">
        <thead>
          <tr><th>#</th><th>Libellé</th><th>Propriétaire</th><th>Produits liés</th><th>Actions</th></tr>
        </thead>
        <tbody>
        <?php foreach ($cats as $c): ?>
          <tr>
            <td><?= (int)$c['id_categorie'] ?></td>
            <td>
              <form method="post" class="inline row" style="gap:6px">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                <input type="hidden" name="form" value="rename_cat">
                <input type="hidden" name="id_categorie" value="<?= (int)$c['id_categorie'] ?>">
                <input class="input" name="libelle" value="<?= htmlspecialchars($c['libelle'], ENT_QUOTES) ?>" style="min-width:240px">
                <button class="btn">Renommer</button>
              </form>
            </td>
            <td class="muted"><?= htmlspecialchars((string)$c['proprietaire']) ?></td>
            <td><?= (int)$c['nb_produits'] ?></td>
            <td>
              <form method="post" class="inline" onsubmit="return confirm('Supprimer cette catégorie ? (impossible si utilisée)')">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                <input type="hidden" name="form" value="delete_cat">
                <input type="hidden" name="id_categorie" value="<?= (int)$c['id_categorie'] ?>">
                <button class="btn danger" <?= ((int)$c['nb_produits']>0)?'disabled title="Catégorie utilisée"':'' ?>>Supprimer</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </section>
  <?php endif; ?>

  <!-- =================== LITIGES =================== -->
  <?php if ($tab==='litiges'): ?>
    <section class="card">
      <div class="row" style="justify-content:space-between">
        <h3 style="margin:0">Gestion des litiges</h3>
        <details>
          <summary class="btn ghost">Créer un litige (test)</summary>
          <form method="post" class="grid2" style="margin-top:10px">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
            <input type="hidden" name="form" value="litige_new">
            <div>
              <label class="muted">ID Client (optionnel)</label>
              <input class="input" type="number" name="id_client" min="0" placeholder="ex : 12">
            </div>
            <div>
              <label class="muted">ID Vendeur (optionnel)</label>
              <input class="input" type="number" name="id_vendeur" min="0" placeholder="ex : 7">
            </div>
            <div>
              <label class="muted">Sujet *</label>
              <input class="input" name="sujet" required placeholder="Objet du litige">
            </div>
            <div>
              <label class="muted">Message</label>
              <input class="input" name="message" placeholder="Description / Contexte">
            </div>
            <div style="grid-column:1 / span 2; text-align:right">
              <button class="btn primary">Créer</button>
            </div>
          </form>
        </details>
      </div>

      <table class="table" style="margin-top:10px">
        <thead>
          <tr>
            <th>#</th><th>Sujet</th><th>Parties</th><th>Statut</th><th>Note admin</th><th>Créé</th><th>Action</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($litiges as $l): ?>
          <tr>
            <td><?= (int)$l['id_litige'] ?></td>
            <td>
              <div style="font-weight:600"><?= htmlspecialchars($l['sujet']) ?></div>
              <?php if (!empty($l['message'])): ?>
                <div class="muted"><?= htmlspecialchars(mb_strimwidth((string)$l['message'],0,120,'…')) ?></div>
              <?php endif; ?>
            </td>
            <td class="muted">
              Client: <?= htmlspecialchars($l['email_client'] ?? '(n/a)') ?><br>
              Vendeur: <?= htmlspecialchars($l['email_vendeur'] ?? '(n/a)') ?>
            </td>
            <td>
              <form method="post" class="inline">
                <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                <input type="hidden" name="form" value="litige_update">
                <input type="hidden" name="id_litige" value="<?= (int)$l['id_litige'] ?>">
                <select class="input" name="statut">
                  <?php
                    $current = $l['statut'];
                    foreach (['ouvert'=>'Ouvert','en_cours'=>'En cours','resolu'=>'Résolu','rejete'=>'Rejeté'] as $v=>$lbl):
                  ?>
                    <option value="<?= $v ?>" <?= ($current===$v)?'selected':'' ?>><?= $lbl ?></option>
                  <?php endforeach; ?>
                </select>
            </td>
            <td style="min-width:220px">
                <textarea class="input" name="note_admin" placeholder="Note interne…"><?= htmlspecialchars((string)($l['note_admin'] ?? '')) ?></textarea>
            </td>
            <td class="muted"><?= htmlspecialchars($l['created_at']) ?></td>
            <td><button class="btn">Enregistrer</button></td>
              </form>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </section>
  <?php endif; ?>

  <?php if ($tab==='signalements'): ?>
  <section class="card">
    <h3>Signalements</h3>
    <table class="table">
      <thead>
        <tr><th>#</th><th>Utilisateur</th><th>Produit</th><th>Date</th></tr>
      </thead>
      <tbody>
      <?php foreach ($signalements as $s): ?>
        <tr>
          <td><?= (int)$s['id_signal'] ?></td>
          <td><?= htmlspecialchars($s['email_user'] ?? '(n/a)') ?></td>
          <td><?= htmlspecialchars($s['nom_produit'] ?? 'Produit #'.$s['id_produit']) ?></td>
          <td class="muted"><?= htmlspecialchars($s['date_signal']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
<?php endif; ?>

<?php if ($tab==='vendeurs_bloques'): ?>
  <section class="card">
    <h3>Vendeurs bloqués</h3>
    <div class="muted" style="margin:6px 0">Total : <?= count($blocked) ?></div>
    <table class="table">
      <thead>
        <tr><th>#</th><th>Identité</th><th>Email</th><th>Date blocage</th><th>Actions</th></tr>
      </thead>
      <tbody>
      <?php foreach ($blocked as $v): ?>
        <tr>
          <td><?= (int)$v['id_user'] ?></td>
          <td><?= htmlspecialchars(trim(($v['prenom'] ?? '').' '.($v['nom'] ?? ''))) ?></td>
          <td><?= htmlspecialchars($v['email']) ?></td>
          <td class="muted"><?= htmlspecialchars($v['date_blocage']) ?></td>
          <td>
            <!-- Débloquer -->
            <form method="post" class="inline" onsubmit="return confirm('Débloquer ce vendeur ?')">
              <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
              <input type="hidden" name="form" value="vendeur_unblock">
              <input type="hidden" name="id_user" value="<?= (int)$v['id_user'] ?>">
              <button class="btn ok">Débloquer</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
<?php endif; ?>




</main>

<footer><div class="wrap muted">© Admin — Achats groupés</div></footer>
</body>
</html>