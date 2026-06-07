<?php
declare(strict_types=1);
session_start();
require_once __DIR__.'/config.php';
require_once __DIR__.'/helpers.php';

(function () {
  try {
    pdo()->exec("
      CREATE TABLE IF NOT EXISTS facture (
        id_facture INT AUTO_INCREMENT PRIMARY KEY,        
        date_facture DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

        id_user INT NOT NULL,
        id_produit INT NOT NULL,
        id_prevente INT NULL,
        quantite INT NOT NULL,
        montant DECIMAL(10,2) NOT NULL,
        FOREIGN KEY (id_user) REFERENCES utilisateurs(id_user),
        FOREIGN KEY (id_produit) REFERENCES produit(id_produit),
        FOREIGN KEY (id_prevente) REFERENCES prevente(id_prevente)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
  } catch (Throwable $e) { /* silencieux */ }
})();


// Si l'utilisateur a été promu gestionnaire, on envoie vers son dashboard
if (!empty($_SESSION['user']) && (($_SESSION['user']['role'] ?? null) === 'gestionnaire')) {
  header('Location: dgestionnaire.php');
  exit;
}

// Guard client
if (empty($_SESSION['user']) || (($_SESSION['user']['role'] ?? null) !== 'client')) {
  http_response_code(403);
  echo "<h1>403</h1><p>Accès réservé aux clients.</p>";
  exit;
}

$user   = $_SESSION['user'];
$idUser = (int)($user['id'] ?? 0);
$email  = (string)($user['username'] ?? ($user['email'] ?? ''));

// CSRF
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$CSRF = $_SESSION['csrf'];

/* ================== AUTO-MIGRATION participation ================== */
/* Respecte la table existante et ajoute seulement ce qui manque (quantite + unique). */
(function () {
  try {
    // Ajoute 'quantite' si absente
    $hasQuant = pdo()->query("SHOW COLUMNS FROM participation LIKE 'quantite'")->fetch();
    if (!$hasQuant) {
      pdo()->exec("ALTER TABLE participation ADD COLUMN quantite INT NOT NULL DEFAULT 1 AFTER id_user");
    }
    // Ajoute contrainte d'unicité (id_prevente, id_user) si absente
    $hasIdx = pdo()->query("SHOW INDEX FROM participation WHERE Key_name='uniq_user_prevente'")->fetch();
    if (!$hasIdx) {
      pdo()->exec("ALTER TABLE participation ADD UNIQUE KEY uniq_user_prevente (id_prevente, id_user)");
    }
  } catch (Throwable $e) { /* silencieux */ }
})();

/* ============================= Filtres ============================= */
$catId = isset($_GET['cat']) ? max(0, (int)$_GET['cat']) : 0;
$q     = trim((string)($_GET['q'] ?? ''));
$tab   = $_GET['tab'] ?? ''; // ← toujours défini

/* ========================= Catégories ============================== */
$categories = [];
try {
  $stmt = pdo()->query("SELECT id_categorie, libelle FROM categorie ORDER BY libelle");
  $categories = $stmt->fetchAll();
} catch (Throwable $e) {
  $categories = [];
}

/* ============================== POST =============================== */
$flash = ['ok'=>null, 'err'=>null];

try {
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($CSRF, $_POST['csrf'] ?? '')) {
      throw new RuntimeException('Jeton CSRF invalide.');
    }

    // --- Paiement d’un produit classique ---
    if (($_POST['action'] ?? '') === 'payer') {
        $idProduit = (int)($_POST['id_produit'] ?? 0);

        // Vérifie que le produit existe
        $st = pdo()->prepare("SELECT id_produit, nom, prix FROM produit WHERE id_produit = :id");
        $st->execute([':id' => $idProduit]);
        $prod = $st->fetch();
        if (!$prod) throw new RuntimeException("Produit introuvable.");

        // Génération du PDF de facture
        $pdfPath = __DIR__."/factures/facture_".time()."_".$idUser.".pdf";
        generate_facture_pdf($prod, $user, $pdfPath);

        // Insertion dans la table facture
        $sql = "INSERT INTO facture (
                  date_facture, id_user, id_produit, id_prevente, quantite, montant, pdf_facture, created_AT, updated_AT
                ) VALUES (
                  NOW(), :u, :p, NULL, :q, :m, :pdf, NOW(), NOW()
                )";
        $stmt = pdo()->prepare($sql);
        $stmt->execute([
            ':u'   => $idUser,
            ':p'   => $prod['id_produit'],
            ':q'   => 1,
            ':m'   => (float)$prod['prix'],
            ':pdf' => basename($pdfPath),
        ]);

        $flash['ok'] = "✅ Paiement validé et facture générée.";
    }

    // --- Participation à une prévente ---
    if (($_POST['action'] ?? '') === 'inscrire_prevente') {
        $idPrevente = (int)($_POST['id_prevente'] ?? 0);
        $quantite   = max(1, (int)($_POST['quantite'] ?? 1));

        // Vérifie que la prévente est active
        $st = pdo()->prepare("
          SELECT pv.id_prevente, pv.id_produit, pv.statut, pv.date_limite, pv.nombre_min, pv.prix_prevente,
                 p.nom AS nom_produit
          FROM prevente pv
          JOIN produit p ON p.id_produit = pv.id_produit
          WHERE pv.id_prevente = :id
            AND pv.statut = 'active'
            AND (pv.date_limite IS NULL OR pv.date_limite >= NOW())
          LIMIT 1
        ");
        $st->execute([':id'=>$idPrevente]);
        $prev = $st->fetch();
        if (!$prev) throw new RuntimeException("Prévente introuvable ou fermée.");

        // Upsert dans participation
        $sql = "INSERT INTO participation (id_prevente, id_user, quantite, date_participation)
                VALUES (:p, :u, :q, NOW())
                ON DUPLICATE KEY UPDATE quantite = VALUES(quantite), updated_AT = NOW()";
        pdo()->prepare($sql)->execute([':p'=>$idPrevente, ':u'=>$idUser, ':q'=>$quantite]);

        $flash['ok'] = "Participation enregistrée pour « ".htmlspecialchars($prev['nom_produit'])." » (x".$quantite.")";
    }

    // --- Paiement d’une prévente ---
    if (($_POST['action'] ?? '') === 'payer_prevente') {
        $idPrevente = (int)($_POST['id_prevente'] ?? 0);

        // Récupère infos prévente
        $st = pdo()->prepare("
            SELECT pv.id_prevente, pv.id_produit, pv.prix_prevente, p.nom AS nom_produit
            FROM prevente pv
            JOIN produit p ON p.id_produit = pv.id_produit
            WHERE pv.id_prevente = :id
            LIMIT 1
        ");
        $st->execute([':id' => $idPrevente]);
        $pv = $st->fetch();
        if (!$pv) throw new RuntimeException("Prévente introuvable.");

        // Participation de l’utilisateur
        $st2 = pdo()->prepare("SELECT quantite FROM participation WHERE id_prevente=:id AND id_user=:u");
        $st2->execute([':id' => $idPrevente, ':u' => $idUser]);
        $part = $st2->fetch();
        if (!$part) throw new RuntimeException("Aucune participation trouvée.");

        $quantite = (int)$part['quantite'];
        $montant  = (float)$pv['prix_prevente'] * $quantite;

        // Génération du PDF de facture
        $pdfPath = __DIR__."/factures/facture_".time()."_".$idUser."_pv".$idPrevente.".pdf";
        generate_facture_pdf($pv, $user, $pdfPath);

        // Insertion dans la table facture
        $sql = "INSERT INTO facture (
                  date_facture, id_user, id_produit, id_prevente, quantite, montant, pdf_facture, created_AT, updated_AT
                ) VALUES (
                  NOW(), :u, :p, :pv, :q, :m, :pdf, NOW(), NOW()
                )";
        $stmt = pdo()->prepare($sql);
        $stmt->execute([
            ':u'   => $idUser,
            ':p'   => $pv['id_produit'],
            ':pv'  => $idPrevente,
            ':q'   => $quantite,
            ':m'   => $montant,
            ':pdf' => basename($pdfPath),
        ]);

        $flash['ok'] = "Paiement enregistré. Facture générée pour « ".htmlspecialchars($pv['nom_produit'])." ».";
    }

    // --- Création d’un litige ---
    if (($_POST['form'] ?? '') === 'litige_new') {
        $idClient  = (int)($_POST['id_client'] ?? $idUser);
        $idVendeur = isset($_POST['id_vendeur']) && $_POST['id_vendeur'] !== '' ? (int)$_POST['id_vendeur'] : null;
        $sujet     = trim((string)($_POST['sujet'] ?? ''));
        $message   = trim((string)($_POST['message'] ?? ''));

        if ($sujet === '') throw new RuntimeException("Le sujet du litige est requis.");

        $sql = "INSERT INTO litige (id_client, id_vendeur, sujet, message, statut, created_at, updated_at)
                VALUES (:idc, :idv, :sujet, :message, 'ouvert', NOW(), NOW())";
        $stmt = pdo()->prepare($sql);
        $stmt->bindValue(':idc', $idClient, PDO::PARAM_INT);
        $stmt->bindValue(':idv', $idVendeur, $idVendeur !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stmt->bindValue(':sujet', $sujet, PDO::PARAM_STR);
        $stmt->bindValue(':message', $message, PDO::PARAM_STR);
        $stmt->execute();

        $flash['ok'] = "Litige créé avec succès.";
        header('Location: dclient.php?tab=litiges#litige-form');
        exit;
    }

    // --- Mise à jour d’un litige ---
    if (($_POST['form'] ?? '') === 'litige_update') {
        $idLitige   = (int)($_POST['id_litige'] ?? 0);
        $statut     = (string)($_POST['statut'] ?? 'ouvert');
        $noteAdmin  = (string)($_POST['note_admin'] ?? '');

        if ($idLitige <= 0) throw new RuntimeException("Litige invalide.");
        if (!in_array($statut, ['ouvert'], true)) $statut = 'ouvert';

        $sql = "UPDATE litige
                SET statut = :statut, note_admin = :note, updated_at = NOW()
                WHERE id_litige = :id";
        $stmt = pdo()->prepare($sql);
        $stmt->execute([
            ':statut' => $statut,
            ':note'   => $noteAdmin,
            ':id'     => $idLitige,
        ]);

        $flash['ok'] = "Litige mis à jour.";
        header('Location: dclient.php?tab=litiges');
        exit;
    }
  }
} catch (Throwable $e) {
  $flash['err'] = $e->getMessage();
}


/* ========= Préventes publiques + stats + ma participation ========= */
$preVentes = [];
try {
  $sqlPrev = "
    SELECT pv.id_prevente, pv.id_produit, pv.prix_prevente, pv.nombre_min, pv.date_limite, pv.statut,
           p.nom AS produit, p.image, c.libelle AS categorie
    FROM prevente pv
    JOIN produit p ON p.id_produit = pv.id_produit
    LEFT JOIN categorie c ON c.id_categorie = p.id_categorie
    WHERE pv.statut = 'active'
      AND (pv.date_limite IS NULL OR pv.date_limite >= NOW())
    ORDER BY (pv.date_limite IS NULL), pv.date_limite ASC, pv.id_prevente DESC
  ";
  $preVentes = pdo()->query($sqlPrev)->fetchAll();

  // Stats et participation (table participation)
  $statsStmt = pdo()->prepare("SELECT COALESCE(SUM(quantite),0) AS total_qte
                               FROM participation WHERE id_prevente=:id");
  $mineStmt  = pdo()->prepare("SELECT id_participation, quantite
                               FROM participation WHERE id_prevente=:id AND id_user=:u");

  foreach ($preVentes as &$pv) {
    $statsStmt->execute([':id'=>$pv['id_prevente']]);
    $s = $statsStmt->fetch() ?: ['total_qte'=>0];
    $pv['total_qte'] = (int)$s['total_qte'];

    $mineStmt->execute([':id'=>$pv['id_prevente'], ':u'=>$idUser]);
    $pv['mine'] = $mineStmt->fetch() ?: null;
  }
  unset($pv);
} catch (Throwable $e) {
  // On garde l'affichage des préventes même si les stats échouent
}

/* ============================= Produits ============================ */
$sql = "
  SELECT p.id_produit, p.nom, p.description, p.prix_reduit, p.prix, p.image, p.created_AT,
         c.libelle AS categorie, c.id_categorie,
         (SELECT id_prevente FROM prevente pv
          WHERE pv.id_produit=p.id_produit AND pv.statut='active'
            AND (pv.date_limite IS NULL OR pv.date_limite >= NOW())
          ORDER BY pv.id_prevente DESC
          LIMIT 1
         ) AS id_prevente_active
  FROM produit p
  JOIN categorie c ON c.id_categorie = p.id_categorie
  WHERE 1
";
$args = [];
if ($catId > 0) { $sql .= " AND p.id_categorie = :cat"; $args[':cat'] = $catId; }
if ($q !== '')  { $sql .= " AND (p.nom LIKE :q OR p.description LIKE :q)"; $args[':q'] = '%'.$q.'%'; }
$sql .= " ORDER BY p.created_AT DESC";

$produits = [];
try {
  $st = pdo()->prepare($sql);
  $st->execute($args);
  $produits = $st->fetchAll();
} catch (Throwable $e) {
  $produits = [];
}

/* ============================= Litiges ============================= */
$litiges = [];
if ($tab === 'litiges') {
  try {
    // Adapte les noms des colonnes/tables si besoin
    $sqlL = "SELECT l.id_litige, l.sujet, l.message, l.statut, l.note_admin, l.created_at,
                    uc.email AS email_client, uv.email AS email_vendeur
             FROM litige l
             LEFT JOIN utilisateurs uc ON uc.id_user = l.id_client
             LEFT JOIN utilisateurs uv ON uv.id_user = l.id_vendeur
             ORDER BY l.created_at DESC";
    $litiges = pdo()->query($sqlL)->fetchAll();
  } catch (Throwable $e) {
    $litiges = [];
  }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <title>Dashboard Client</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <style>
  :root {
    --bg:#0d0d0d; --card:#161616; --text:#f5f5f5; --muted:#aaaaaa;
    --primary:#27ae60; --primary-dark:#1e874b; --danger:#e74c3c; --wait:#f39c12;
  }
  * { box-sizing:border-box; margin:0; padding:0; }
  html { scroll-behavior: smooth; }
  body { background:var(--bg); color:var(--text); font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif; line-height:1.6; }
  a { color:var(--primary); text-decoration:none; } a:hover { text-decoration:underline; }
  .header, .footer { background:var(--card); padding:16px 24px; border-bottom:1px solid #222; }
  .footer { border-top:1px solid #222; border-bottom:none; text-align:center; }
  .container { max-width:1280px; margin:0 auto; padding:0 16px; }
  .card { background:var(--card); border:1px solid #222; border-radius:14px; padding:20px; box-shadow:0 6px 16px rgba(0,0,0,.45); }
  h3 { margin-bottom:14px; color:var(--primary); font-size:1.25rem; }
  .table { width:100%; border-collapse:collapse; font-size:.95rem; }
  .table th, .table td { padding:12px 14px; border-bottom:1px solid #2a2a2a; text-align:left; vertical-align:top; }
  .table th { background:#111; font-weight:600; color:var(--muted); }
  .btn { display:inline-block; padding:10px 16px; border-radius:10px; font-size:1rem; background:var(--primary); color:#fff; font-weight:600; border:none; cursor:pointer; text-decoration:none; transition:transform .06s ease, background .2s; }
  .btn:hover { background:var(--primary-dark); transform:translateY(-1px); }
  .btn.ghost { background:transparent; border:1px solid #27ae60; color:#27ae60; }
  .btn.danger { background:var(--danger); } .btn.danger:hover { background:#c0392b; }
  .input { padding:10px 14px; border-radius:10px; border:1px solid #333; background:#0f0f0f; color:#fff; font-size:1rem; }
  .input:focus { outline:none; border-color:var(--primary); }
  .small { font-size:.95rem; color:var(--muted); }
  .alert { padding:10px 12px; border-radius:8px; margin-bottom:12px; border:1px solid #2d2d2d; }
  .alert.success { background:#112617; }
  .alert.error { background:#2a1412; }
  .progress { position:relative; height:10px; background:#0f0f0f; border:1px solid #333; border-radius:999px; overflow:hidden; }
  .progress > span { position:absolute; left:0; top:0; bottom:0; display:block; background:var(--primary); }
  .inlineform { display:inline-flex; gap:10px; align-items:center; }
  .table tr[id^="prevente-"]:target > td,
  .table tr.pv-focus > td {
    background: #112617; border-top: 1px solid #2f6a43; border-bottom: 1px solid #2f6a43;
    box-shadow: 0 0 0 2px #27ae60 inset, 0 8px 24px rgba(39,174,96,.25);
    padding-top: 16px; padding-bottom: 16px; transition: background .25s, box-shadow .25s, padding .2s;
  }
  .table tr[id^="prevente-"]:target > td,
  .table tr[id^="prevente-"]:target > td *,
  .table tr.pv-focus > td,
  .table tr.pv-focus > td * { font-size: 1.1em; line-height: 1.45; }
  .table tr[id^="prevente-"]:target > td:first-child::before,
  .table tr.pv-focus > td:first-child::before { content: "🎯"; margin-right: 6px; }
  @media (max-width: 900px) {
    main.container { grid-template-columns: 1fr; gap:18px; }
    .toolbar { flex-wrap: wrap; gap:10px; }
    .table th, .table td { padding:10px 12px; }
  }
  </style>
</head>
<body>
<header class="header">
  <div class="container" style="display:flex;align-items:center;gap:16px;justify-content:space-between">
    <strong>Achats groupés — Client</strong>

    <nav class="toolbar" style="display:flex;gap:8px;align-items:center">
      <span class="small">Connecté : <b><?= htmlspecialchars($email, ENT_QUOTES) ?></b></span>

      <a class="btn ghost" href="formulairedashc.php">Facturation & Livraison</a>
      <a class="btn" href="factures.php">Mes factures</a>
      <a class="btn ghost" href="dclient.php?tab=litiges#litige-form">Litiges</a>
      <a class="btn ghost" href="support.php">Support</a>

      <?php if (is_gestionnaire()) : ?>
        <a class="btn" href="dgestionnaire.php" title="Espace gestionnaire">Espace gestionnaire</a>
      <?php endif; ?>

      <a class="btn danger" href="logout.php">Déconnexion</a>
    </nav>
  </div>
</header>


<main class="container" style="display:grid;grid-template-columns:300px 1fr;gap:22px;margin-top:22px">
  <aside class="card">
    <h3>Catégories</h3>
    <ul style="list-style:none;padding-left:0;display:grid;gap:6px">
      <li><a class="btn <?= $catId===0 ? '' : 'ghost' ?>" href="dclient.php">Toutes</a></li>
      <?php foreach($categories as $c): ?>
        <li>
          <a class="btn <?= ($catId===(int)$c['id_categorie']) ? '' : 'ghost' ?>" href="dclient.php?cat=<?= (int)$c['id_categorie'] ?>">
            <?= htmlspecialchars($c['libelle']) ?>
          </a>
        </li>
      <?php endforeach; ?>
    </ul>
    <hr style="border:0;border-top:1px solid #333;margin:10px 0">
    <div class="small" style="color:var(--muted)">Filtre actif :
      <b>
        <?php
          $label = 'Toutes';
          foreach($categories as $c){ if((int)$c['id_categorie']===$catId){ $label=$c['libelle']; break; } }
          echo htmlspecialchars($label);
        ?>
      </b>
    </div>
  </aside>

  <section>
    <?php if ($flash['ok']): ?>
      <div class="alert success">✅ <?= htmlspecialchars($flash['ok']) ?></div>
    <?php elseif ($flash['err']): ?>
      <div class="alert error">⚠️ <?= htmlspecialchars($flash['err']) ?></div>
    <?php endif; ?>

    <section class="card">
      <h3>Préventes en cours</h3>
      <?php if (!$preVentes): ?>
        <p class="small" style="color:var(--muted)">Aucune prévente ouverte pour le moment.</p>
      <?php else: ?>
        <table class="table">
          <thead><tr><th>Visuel</th><th>Produit</th><th>Catégorie</th><th>Progression</th><th>Prix prévente</th><th>Action</th></tr></thead>
          <tbody>
          <?php foreach ($preVentes as $pv): ?>
            <?php
              $min      = (int)($pv['nombre_min'] ?? 0);
              $qteTot   = (int)($pv['total_qte'] ?? 0);
              $ratio    = $min > 0 ? min(100, (int)floor(($qteTot / $min) * 100)) : 0;
              $deadline = $pv['date_limite'] ? date('d/m/Y H:i', strtotime((string)$pv['date_limite'])) : '—';
              $aMoi     = $pv['mine'] ?? null;
            ?>
            <tr id="prevente-<?= (int)$pv['id_prevente'] ?>">
              <td style="width:84px">
                <?php if (!empty($pv['image'])): ?>
                  <img src="<?= htmlspecialchars($pv['image']) ?>" alt="" style="width:72px;height:72px;object-fit:cover;border-radius:10px;border:1px solid #333">
                <?php else: ?><span class="small" style="color:var(--muted)">—</span><?php endif; ?>
              </td>
              <td>
                <div style="font-weight:600"><?= htmlspecialchars($pv['produit']) ?></div>
                <div class="small" style="color:var(--muted)">Seuil : <?= $min ?: '—' ?><?= $min ? ' unités' : '' ?> • Fin : <?= $deadline ?></div>
              </td>
              <td><?= htmlspecialchars($pv['categorie'] ?? '—') ?></td>
              <td style="min-width:220px">
                <?php if ($min > 0): ?>
                  <div class="progress"><span style="width: <?= $ratio ?>%"></span></div>
                  <div class="small" style="color:var(--muted)"><?= (int)$qteTot ?> / <?= (int)$min ?> unités (<?= $ratio ?>%)</div>
                <?php else: ?><div class="small" style="color:var(--muted)">Pas de seuil minimum</div><?php endif; ?>
              </td>
              <td>€ <?= number_format((float)$pv['prix_prevente'], 2, ',', ' ') ?></td>
              <td style="text-align:right">
                <form method="post" class="inlineform">
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                  <input type="hidden" name="action" value="inscrire_prevente">
                  <input type="hidden" name="id_prevente" value="<?= (int)$pv['id_prevente'] ?>">
                  <input class="input" type="number" min="1" name="quantite" value="<?= (int)($aMoi['quantite'] ?? 1) ?>" style="width:90px">
                  <button class="btn"> <?= $aMoi ? 'Mettre à jour' : 'Participer' ?> </button>
                </form>
                <?php if ($aMoi): ?>
                <form method="post" style="display:inline">
                  <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
                  <input type="hidden" name="action" value="payer_prevente">
                  <input type="hidden" name="id_prevente" value="<?= (int)$pv['id_prevente'] ?>">
                  <button class="btn">Payer</button>
                </form>
<?php endif; ?>

              </td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </section><br>

    <section class="card">
      <h3>Produits disponibles</h3>
      <div class="toolbar" style="margin-bottom:10px">
        <form method="get" style="display:flex;gap:8px;width:100%">
          <?php if ($catId): ?><input type="hidden" name="cat" value="<?= (int)$catId ?>"><?php endif; ?>
          <input class="input" name="q" value="<?= htmlspecialchars($q, ENT_QUOTES) ?>" placeholder="Rechercher un produit…">
          <button class="btn">Filtrer</button>
          <?php if ($q || $catId): ?><a class="btn ghost" href="dclient.php">Réinitialiser</a><?php endif; ?>
        </form>
      </div>

      <?php if (!$produits): ?>
        <p class="small" style="color:var(--muted)">Aucun produit trouvé.</p>
      <?php else: ?>
        <table class="table">
          <thead><tr><th>Visuel</th><th>Produit</th><th>Catégorie</th><th>Prix</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($produits as $p): ?>
            <tr>
              <td style="width:84px">
                <?php if (!empty($p['image'])): ?>
                  <img src="<?= htmlspecialchars($p['image']) ?>" alt="" style="width:72px;height:72px;object-fit:cover;border-radius:10px;border:1px solid #333">
                <?php else: ?><span class="small" style="color:var(--muted)">—</span><?php endif; ?>
              </td>
              <td>
                <div style="font-weight:600"><?= htmlspecialchars($p['nom']) ?></div>
                <?php if (!empty($p['description'])): ?>
                  <div class="small" style="color:var(--muted)"><?= htmlspecialchars(mb_strimwidth($p['description'], 0, 120, '…')) ?></div>
                <?php endif; ?>
              </td>
              <td><?= htmlspecialchars($p['categorie']) ?></td>
              <td>
                <?php if (!empty($p['id_prevente_active'])): ?>
                  <div class="small" style="color:var(--muted)">Prévente en cours</div>
                <?php endif; ?>
                € <?= number_format((float)($p['prix'] ?? $p['prix_reduit']), 2, ',', ' ') ?>
              </td>
              <td style="text-align:right">
                <a class="btn" href="ajouter.php?pid=<?= (int)$p['id_produit'] ?>">Ajouter au panier</a>
                <?php if (!empty($p['id_prevente_active'])): ?>
                  <a class="btn ghost" href="#prevente-<?= (int)$p['id_prevente_active'] ?>">Voir prévente</a>
                <?php endif; ?>
              </td>
              <?php if (!empty($p['id_prevente_active']) && ($pv['total_qte'] ?? 0) >= ($pv['nombre_min'] ?? 0)): ?>
  <form method="post" style="display:inline">
    <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
    <input type="hidden" name="action" value="payer">
    <input type="hidden" name="id_produit" value="<?= (int)$p['id_produit'] ?>">
    <button class="btn">Payer</button>
  </form>
<?php endif; ?>

            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </section>
  </section>

  <?php if ($tab==='litiges'): ?>
    <section class="card" style="grid-column: 2 / span 1;">
      <div class="row" style="justify-content:space-between">
        <h3 style="margin:0">Litiges</h3>
        <details id="litige-form" open>
          <summary class="btn ghost">Signaler un litige</summary>
          <form method="post" class="grid2" style="margin-top:10px">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF) ?>">
            <input type="hidden" name="form" value="litige_new">
            <div>
              <label class="muted">ID Client</label>
              <input class="input" type="number" name="id_client" min="0" placeholder="ex : 12">
            </div><br>
            <div>
              <label class="muted">ID Vendeur</label>
              <input class="input" type="number" name="id_vendeur" min="0" placeholder="ex : 7">
            </div><br>
            <div>
              <label class="muted">Sujet *</label>
              <input class="input" name="sujet" required placeholder="Objet du litige">
            </div><br>
            <div>
              <label class="muted">Message</label>
              <input class="input" name="message" placeholder="Description / Contexte">
            </div><br>
            <div style="grid-column:1 / span 2; text-align:right">
              <button class="btn primary">Créer</button>
            </div>
          </form>
        </details>
      </div>

      <table class="table" style="margin-top:10px">
        <thead>
          <tr>
            <th>#</th><th>Sujet</th><th>Parties</th><th>Statut</th><th>Créé</th><th>Action</th>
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
                    foreach (['ouvert'=>'Ouvert'] as $v=>$lbl):
                  ?>
                    <option value="<?= $v ?>" <?= ($current===$v)?'selected':'' ?>><?= $lbl ?></option>
                  <?php endforeach; ?>
                </select>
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
</main>

<footer class="footer">© Achats groupés — Client</footer>

<script>
(function(){
  function applyFocusById(id){
    document.querySelectorAll('tr.pv-focus').forEach(function(tr){ tr.classList.remove('pv-focus'); });
    var tr = document.getElementById(id);
    if (tr) { tr.classList.add('pv-focus'); tr.scrollIntoView({behavior:'smooth', block:'center'}); }
  }
  document.querySelectorAll('a[href^="#prevente-"]').forEach(function(a){
    a.addEventListener('click', function(e){
      var id = a.getAttribute('href').slice(1);
      if (location.hash === '#'+id) { e.preventDefault(); history.replaceState(null,'',' '); requestAnimationFrame(function(){ location.hash = '#'+id; }); }
      applyFocusById(id);
    });
  });
  window.addEventListener('load', function(){ if (location.hash && location.hash.startsWith('#prevente-')) applyFocusById(location.hash.substring(1)); });
  window.addEventListener('hashchange', function(){ if (location.hash && location.hash.startsWith('#prevente-')) applyFocusById(location.hash.substring(1)); });
})();
</script>
</body>
</html>
