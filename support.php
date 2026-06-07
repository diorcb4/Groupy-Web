<?php
session_start();

/* ===== CONNEXION BDD ===== */
$host = "localhost";
$dbname = "achats_partage";
$user = "root";
$pass = "root";

try {
  $pdo = new PDO(
    "mysql:host=$host;dbname=$dbname;charset=utf8mb4",
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
  );
} catch (Exception $e) {
  die("Erreur connexion BDD : " . $e->getMessage());
}

/* ===== SÉCURITÉ LOGIN =====
   Ton login.php stocke l'ID dans $_SESSION['id'] (et aussi $_SESSION['user']['id'])
*/
if (empty($_SESSION['id']) && empty($_SESSION['user']['id'])) {
  header("Location: login.php");
  exit;
}

$id_client = (int)($_SESSION['id'] ?? $_SESSION['user']['id']);
$email = $_SESSION['email'] ?? ($_SESSION['user']['username'] ?? '');

/* ===== CSRF =====
   Ton login.php utilise csrf_token, donc on utilise la même clé ici.
*/
$CSRF = $_SESSION['csrf_token'] ?? bin2hex(random_bytes(32));
$_SESSION['csrf_token'] = $CSRF;

if (!function_exists('csrf_check')) {
  function csrf_check(): void {
    if (
      empty($_POST['csrf_token']) ||
      empty($_SESSION['csrf_token']) ||
      !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
    ) {
      http_response_code(403);
      exit("CSRF invalide");
    }
  }
}

/* ===== LITIGES ===== */
function fetch_litiges(PDO $pdo, int $id_client): array {
  $sql = "
    SELECT l.litige, l.sujet, l.message, l.statut, l.created_at, l.updated_at,
           v.nom_entreprise, v.email_pro, v.telephone, v.id_user AS id_vendeur,
           CASE WHEN b.id_blocage IS NULL THEN 0 ELSE 1 END AS vendeur_bloque
    FROM litige l
    LEFT JOIN vendeur v ON v.id_user = l.id_vendeur
    LEFT JOIN vendeur_blocage b ON b.id_client = l.id_client AND b.id_vendeur = l.id_vendeur
    WHERE l.id_client = :id_client
    ORDER BY l.created_at DESC
  ";
  $st = $pdo->prepare($sql);
  $st->execute([':id_client' => $id_client]);
  return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

$flash = ['type' => 'info', 'msg' => null];

/* ===== ACTIONS POST ===== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  csrf_check();
  $form = $_POST['form'] ?? '';

  // 1) Créer un litige
  if ($form === 'litige_new') {
    $id_vendeur = (int)($_POST['id_vendeur'] ?? 0);
    $sujet = trim((string)($_POST['sujet'] ?? ''));
    $message = trim((string)($_POST['message'] ?? ''));

    if ($id_vendeur <= 0 || $sujet === '') {
      $flash = ['type'=>'danger','msg'=>"Champs obligatoires : ID vendeur + sujet."];
    } else {
      $sql = "INSERT INTO litige (id_client, id_vendeur, sujet, message, statut)
              VALUES (:id_client, :id_vendeur, :sujet, :message, 'ouvert')";
      $st = $pdo->prepare($sql);
      $st->execute([
        ':id_client' => $id_client,
        ':id_vendeur' => $id_vendeur,
        ':sujet' => $sujet,
        ':message' => ($message === '' ? null : $message)
      ]);
      header("Location: support.php");
      exit;
    }
  }

  // 2) Mise à jour statut litige
  if ($form === 'litige_update') {
    $litige = (int)($_POST['litige'] ?? 0);
    $statut = (string)($_POST['statut'] ?? 'ouvert');

    $allowed = ['ouvert','en_cours','resolu','rejete'];
    if ($litige <= 0 || !in_array($statut, $allowed, true)) {
      $flash = ['type'=>'danger','msg'=>"Mise à jour invalide."];
    } else {
      $sql = "UPDATE litige
              SET statut = :statut
              WHERE litige = :litige AND id_client = :id_client";
      $st = $pdo->prepare($sql);
      $st->execute([
        ':statut' => $statut,
        ':litige' => $litige,
        ':id_client' => $id_client
      ]);
      header("Location: support.php");
      exit;
    }
  }

  // 3) Bloquer vendeur
  if ($form === 'vendeur_block') {
    $id_vendeur = (int)($_POST['id_vendeur'] ?? 0);
    $motif = trim((string)($_POST['motif'] ?? ''));

    if ($id_vendeur <= 0) {
      $flash = ['type'=>'danger','msg'=>"ID vendeur invalide."];
    } else {
      $chk = $pdo->prepare("SELECT 1 FROM litige WHERE id_client=:c AND id_vendeur=:v LIMIT 1");
      $chk->execute([':c'=>$id_client, ':v'=>$id_vendeur]);

      if (!$chk->fetchColumn()) {
        $flash = ['type'=>'danger','msg'=>"Tu ne peux bloquer que des vendeurs avec lesquels tu as un litige."];
      } else {
        $sql = "INSERT INTO vendeur_blocage (id_client, id_vendeur, motif)
                VALUES (:c, :v, :m)
                ON DUPLICATE KEY UPDATE motif = VALUES(motif)";
        $st = $pdo->prepare($sql);
        $st->execute([
          ':c' => $id_client,
          ':v' => $id_vendeur,
          ':m' => ($motif === '' ? null : $motif)
        ]);
        header("Location: support.php");
        exit;
      }
    }
  }

  // 4) Débloquer vendeur
  if ($form === 'vendeur_unblock') {
    $id_vendeur = (int)($_POST['id_vendeur'] ?? 0);
    if ($id_vendeur > 0) {
      $st = $pdo->prepare("DELETE FROM vendeur_blocage WHERE id_client=:c AND id_vendeur=:v");
      $st->execute([':c'=>$id_client, ':v'=>$id_vendeur]);
      header("Location: support.php");
      exit;
    }
  }
}

$litiges = fetch_litiges($pdo, $id_client);
?>
<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <title>Support</title>
  <link rel="stylesheet" href="assets/style.css">
</head>
<body>

<header class="header">
  <div class="container" style="display:flex;align-items:center;gap:16px;justify-content:space-between">
    <strong>Achats groupés — Support</strong>
    <nav class="toolbar" style="display:flex;gap:8px;align-items:center">
      <span class="small">Connecté : <b><?= htmlspecialchars($email, ENT_QUOTES) ?></b></span>
      <a class="btn ghost" href="dclient.php?tab=litiges#litige-form">Litiges (dashboard)</a>
      <a class="btn danger" href="logout.php">Déconnexion</a>
    </nav>
  </div>
</header>

<main class="container" style="padding:18px 0;">
  <?php if (!empty($flash['msg'])): ?>
    <div class="card" style="padding:12px;">
      <?= htmlspecialchars($flash['msg']) ?>
    </div>
  <?php endif; ?>

  <section class="card" style="padding:14px;">
    <div class="row" style="justify-content:space-between; align-items:flex-start;">
      <h3 style="margin:0">Support — Litiges & blocage vendeur</h3>

      <details id="litige-form" open>
        <summary class="btn ghost">Signaler un litige</summary>

        <form method="post" class="grid2" style="margin-top:10px">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($CSRF) ?>">
          <input type="hidden" name="form" value="litige_new">

          <div>
            <label class="muted">ID Vendeur *</label>
            <input class="input" type="number" name="id_vendeur" min="1" required placeholder="ex : 7">
          </div><br>

          <div>
            <label class="muted">Sujet *</label>
            <input class="input" name="sujet" required placeholder="Objet du litige">
          </div><br>

          <div style="grid-column:1 / span 2;">
            <label class="muted">Message</label>
            <input class="input" name="message" placeholder="Description / Contexte">
          </div><br>

          <div style="grid-column:1 / span 2; text-align:right">
            <button class="btn primary">Créer</button>
          </div>
        </form>
      </details>
    </div>

    <table class="table" style="margin-top:14px">
      <thead>
        <tr>
          <th>#</th>
          <th>Sujet</th>
          <th>Vendeur</th>
          <th>Statut</th>
          <th>Créé</th>
          <th>Maj</th>
          <th>Blocage</th>
        </tr>
      </thead>
      <tbody>
      <?php if (!$litiges): ?>
        <tr><td colspan="7" class="muted">Aucun litige pour le moment.</td></tr>
      <?php endif; ?>

      <?php foreach ($litiges as $l): ?>
        <tr>
          <td><?= (int)$l['litige'] ?></td>

          <td>
            <div style="font-weight:600"><?= htmlspecialchars($l['sujet']) ?></div>
            <?php if (!empty($l['message'])): ?>
              <div class="muted"><?= htmlspecialchars(mb_strimwidth((string)$l['message'],0,120,'…')) ?></div>
            <?php endif; ?>
          </td>

          <td class="muted">
            ID: <?= (int)$l['id_vendeur'] ?><br>
            <?= htmlspecialchars($l['nom_entreprise'] ?? '(entreprise inconnue)') ?><br>
            <?= htmlspecialchars($l['email_pro'] ?? '(email inconnu)') ?><br>
            <?= htmlspecialchars($l['telephone'] ?? '') ?>
          </td>

          <td>
            <form method="post" class="inline">
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($CSRF) ?>">
              <input type="hidden" name="form" value="litige_update">
              <input type="hidden" name="litige" value="<?= (int)$l['litige'] ?>">

              <select class="input" name="statut">
                <?php
                  $current = $l['statut'] ?? 'ouvert';
                  $choices = [
                    'ouvert'   => 'Ouvert',
                    'en_cours' => 'En cours',
                    'resolu'   => 'Résolu',
                    'rejete'   => 'Rejeté'
                  ];
                  foreach ($choices as $v => $lbl):
                ?>
                  <option value="<?= $v ?>" <?= ($current===$v)?'selected':'' ?>>
                    <?= htmlspecialchars($lbl) ?>
                  </option>
                <?php endforeach; ?>
              </select>
          </td>

          <td class="muted"><?= htmlspecialchars($l['created_at']) ?></td>
          <td class="muted"><?= htmlspecialchars($l['updated_at']) ?></td>

          <td style="white-space:nowrap; display:flex; gap:8px; align-items:center;">
            <button class="btn">Enregistrer</button>
            </form>

            <?php if (empty($l['vendeur_bloque'])): ?>
              <form method="post" class="inline" onsubmit="return confirm('Bloquer ce vendeur ?');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($CSRF) ?>">
                <input type="hidden" name="form" value="vendeur_block">
                <input type="hidden" name="id_vendeur" value="<?= (int)$l['id_vendeur'] ?>">
                <input type="hidden" name="motif" value="Litige #<?= (int)$l['litige'] ?>">
                <button class="btn danger">Bloquer</button>
              </form>
            <?php else: ?>
              <form method="post" class="inline" onsubmit="return confirm('Débloquer ce vendeur ?');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($CSRF) ?>">
                <input type="hidden" name="form" value="vendeur_unblock">
                <input type="hidden" name="id_vendeur" value="<?= (int)$l['id_vendeur'] ?>">
                <button class="btn ghost">Débloquer</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </section>
</main>

</body>
</html>
