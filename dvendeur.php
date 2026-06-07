<?php
declare(strict_types=1);
session_start();
require_once __DIR__.'/config.php';
require_once __DIR__.'/helpers.php';

$UPLOAD_FS_BASE = __DIR__ . '/../uploads/products';
$UPLOAD_WEB_BASE = '/uploads/products';

// Guard vendeur
if (empty($_SESSION['user']) || (($_SESSION['user']['role'] ?? null) !== 'vendeur')) {
  http_response_code(403);
  echo "<h1>403</h1><p>Accès réservé aux vendeurs.</p>";
  exit;
}

/* ============================ HELPERS GÉNÉRAUX ============================ */
$user      = $_SESSION['user'];
$vendeurId = (int)($user['id'] ?? 0);
$email     = (string)($user['username'] ?? ($user['email'] ?? ''));

if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$CSRF = $_SESSION['csrf'];

function redirect_self(array $params = []): never {
  $base = strtok($_SERVER['REQUEST_URI'], '?');
  $qs   = http_build_query($params);
  header('Location: '.$base.($qs ? '?'.$qs : '')); exit;
}
// Fenêtre d’alerte avant échéance (en heures)
$DEADLINE_WINDOW_HOURS = 72; // mets 24, 72, etc. selon ton besoin

/**
 * Flux d’événements côté client pour ce vendeur.
 * - signaler : on a le produit (via JOIN produit)
 * - bloquer / debloquer : tables sans id_produit -> notification générique
 */
function get_client_events_by_seller(int $vendeurId, int $limit = 50): array {
  $sql = "
    SELECT 'signaler' AS evt_type, s.date_signal AS evt_date, s.id_user, s.id_produit, p.nom AS produit
    FROM signaler s
    JOIN produit p ON p.id_produit = s.id_produit
    WHERE p.id_user = :uid

    UNION ALL

    SELECT 'bloquer' AS evt_type, b.date_blocage AS evt_date, b.id_user, NULL AS id_produit, NULL AS produit
    FROM bloquer b

    UNION ALL

    SELECT 'debloquer' AS evt_type, d.date_deblocage AS evt_date, d.id_user, NULL AS id_produit, NULL AS produit
    FROM debloquer d

    ORDER BY evt_date DESC
    LIMIT :lim
  ";
  $st = pdo()->prepare($sql);
  $st->bindValue(':uid', $vendeurId, PDO::PARAM_INT);
  $st->bindValue(':lim', $limit, PDO::PARAM_INT);
  $st->execute();
  return $st->fetchAll();
}

/**
 * (ré)utilisé pour calculer précisément participants/preventes
 */
function get_participants_by_prevente_ids(array $preventeIds): array {
  if (!$preventeIds) return [];
  $in  = implode(',', array_fill(0, count($preventeIds), '?'));
  $sql = "SELECT id_prevente, COUNT(DISTINCT id_user) AS participants
          FROM participation
          WHERE id_prevente IN ($in)
          GROUP BY id_prevente";
  $st = pdo()->prepare($sql);
  $st->execute($preventeIds);
  $out = [];
  foreach ($st->fetchAll() as $r) $out[(int)$r['id_prevente']] = (int)$r['participants'];
  return $out;
}


/* ============================ AUTO-MIGRATIONS ============================ */
(function () {
  try {
    $pdo = pdo();
    if (!$pdo->query("SHOW COLUMNS FROM produit LIKE 'seuil_minimum'")->fetch()) {
      $pdo->exec("ALTER TABLE produit ADD COLUMN seuil_minimum INT NULL AFTER image");
    }
    if (!$pdo->query("SHOW COLUMNS FROM produit LIKE 'deadline_at'")->fetch()) {
      $pdo->exec("ALTER TABLE produit ADD COLUMN deadline_at DATETIME NULL AFTER seuil_minimum");
    }
  } catch (Throwable $e) { /* silencieux */ }
})();

// --- PREVENTE: table si inexistante ---
(function () {
  try {
    pdo()->exec("
      CREATE TABLE IF NOT EXISTS prevente (
        id_prevente INT AUTO_INCREMENT PRIMARY KEY,
        id_produit INT NOT NULL,
        date_limite DATETIME NULL,
        nombre_min INT NULL,
        statut VARCHAR(20) NOT NULL DEFAULT 'brouillon',
        prix_prevente DECIMAL(10,2) NOT NULL,
        created_AT DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_AT DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        CONSTRAINT fk_prevente_produit FOREIGN KEY (id_produit)
          REFERENCES produit (id_produit) ON DELETE CASCADE
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
  } catch (Throwable $e) { /* silencieux */ }
})();

/* ============================ HELPERS SQL ============================ */
function get_categories_by_user(int $userId): array {
  $st = pdo()->prepare('SELECT id_categorie, libelle FROM categorie WHERE id_user = ? ORDER BY libelle');
  $st->execute([$userId]);
  return $st->fetchAll();
}
function get_products_by_seller(int $vendeurId): array {
  $st = pdo()->prepare(
    'SELECT p.*, c.libelle AS categorie
     FROM produit p
     JOIN categorie c ON c.id_categorie = p.id_categorie
     WHERE p.id_user = ?
     ORDER BY p.created_AT DESC'
  );
  $st->execute([$vendeurId]);
  return $st->fetchAll();
}
function get_product_owned(int $id_produit, int $vendeurId): ?array {
  $st = pdo()->prepare(
    'SELECT p.*, c.libelle AS categorie
     FROM produit p
     JOIN categorie c ON c.id_categorie = p.id_categorie
     WHERE p.id_produit = ? AND p.id_user = ? LIMIT 1'
  );
  $st->execute([$id_produit, $vendeurId]);
  $row = $st->fetch();
  return $row ?: null;
}

/* === MODIFIÉ : on ajoute le nombre de participants (utilisateurs distincts) === */
function get_preventes_by_seller(int $vendeurId): array {
  $st = pdo()->prepare(
    'SELECT pv.*,
            p.nom AS produit,
            COALESCE(pp.participants, 0) AS participants
     FROM prevente pv
     JOIN produit p
       ON p.id_produit = pv.id_produit
     LEFT JOIN (
       SELECT id_prevente, COUNT(DISTINCT id_user) AS participants
       FROM participation
       GROUP BY id_prevente
     ) pp ON pp.id_prevente = pv.id_prevente
     WHERE p.id_user = ?
     ORDER BY pv.created_AT DESC'
  );
  $st->execute([$vendeurId]);
  return $st->fetchAll();
}

function get_prevente_owned(int $id_prevente, int $vendeurId): ?array {
  $st = pdo()->prepare(
    'SELECT pv.*, p.nom AS produit, p.id_user
     FROM prevente pv
     JOIN produit p ON p.id_produit = pv.id_produit
     WHERE pv.id_prevente = ? AND p.id_user = ? LIMIT 1'
  );
  $st->execute([$id_prevente, $vendeurId]);
  $row = $st->fetch();
  return $row ?: null;
}
function ensure_category_for_user(int $vendeurId, ?string $input): array {
  if ($input === null || $input === '') return [null, null, 'Catégorie requise'];
  $pdo = pdo();
  if (ctype_digit($input)) {
    $id = (int)$input;
    $st = $pdo->prepare('SELECT id_categorie, libelle FROM categorie WHERE id_categorie = ? AND id_user = ?');
    $st->execute([$id, $vendeurId]);
    $row = $st->fetch();
    return $row ? [$id, $row['libelle'], null] : [null, null, 'Catégorie (ID) introuvable pour ce vendeur'];
  } else {
    $name = trim($input);
    $st = $pdo->prepare('SELECT id_categorie FROM categorie WHERE id_user = ? AND libelle = ?');
    $st->execute([$vendeurId, $name]);
    $row = $st->fetch();
    if ($row) return [(int)$row['id_categorie'], $name, null];
    $st = $pdo->prepare('INSERT INTO categorie (id_user, libelle) VALUES (?, ?)');
    $st->execute([$vendeurId, $name]);
    return [(int)pdo()->lastInsertId(), $name, null];
  }
}
function handle_image_upload(array $file, string $fsBase, string $webBase): array {
  if (empty($file['name'])) return [null, null];
  if (!is_uploaded_file($file['tmp_name'] ?? '')) return [null, 'Upload invalide'];
  if (($file['size'] ?? 0) > 5*1024*1024) return [null, 'Image trop lourde (max 5 Mo)'];
  $finfo = new finfo(FILEINFO_MIME_TYPE);
  $mime  = $finfo->file($file['tmp_name']);
  $allowed = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
  if (!isset($allowed[$mime])) return [null, 'Format image interdit (jpg/png/webp)'];
  if (!is_dir($fsBase)) mkdir($fsBase, 0775, true);
  $name = bin2hex(random_bytes(8)).'.'.$allowed[$mime];
  $dest = rtrim($fsBase,'/').'/'.$name;
  if (!move_uploaded_file($file['tmp_name'], $dest)) return [null, 'Échec déplacement fichier'];
  return [rtrim($webBase,'/').'/'.$name, null];
}

/* ============================ ROUTAGE ============================ */
$action      = $_GET['action'] ?? '';
$id_produit  = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$id_prevente = isset($_GET['pv']) ? (int)$_GET['pv'] : 0;

/* -------- CREATE/UPDATE PRODUIT (POST) -------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form'] ?? '') === 'product') {
  if (($_POST['csrf'] ?? '') !== $CSRF) redirect_self(['error'=>'CSRF invalide']);

  $mode        = $_POST['mode'] ?? 'create';
  $nom         = trim((string)($_POST['nom'] ?? ''));
  $description = trim((string)($_POST['description'] ?? ''));
  $catInput    = trim((string)($_POST['id_categorie'] ?? ''));
  $prixInit    = (float)($_POST['prix_initial'] ?? 0);
  $prixRed     = (float)($_POST['prix_reduit'] ?? 0);
  $seuilMin    = ($_POST['nombre_minimum'] ?? '') !== '' ? max(1, (int)$_POST['nombre_minimum']) : null;
  $deadlineRaw = trim((string)($_POST['deadline'] ?? ''));
  $deadlineAt  = $deadlineRaw ? str_replace('T',' ',$deadlineRaw) : null;

  $errors = [];
  if ($nom === '')           $errors[] = 'Nom obligatoire';
  if ($prixInit <= 0)        $errors[] = 'Prix initial invalide';
  if ($prixRed <= 0)         $errors[] = 'Prix réduit invalide';
  if ($prixRed >= $prixInit) $errors[] = 'Le prix réduit doit être inférieur au prix initial';
  if ($deadlineAt && !strtotime($deadlineAt)) $errors[] = 'Date limite invalide';

  [$id_categorie, $categorieName, $catErr] = ensure_category_for_user($vendeurId, $catInput);
  if ($catErr) $errors[] = $catErr;

  [$imagePath, $imgErr] = handle_image_upload($_FILES['image'] ?? [], $UPLOAD_FS_BASE, $UPLOAD_WEB_BASE);
  if ($imgErr) $errors[] = $imgErr;

  if ($errors) redirect_self(['error'=>implode(' • ', $errors), 'action'=>$mode==='update'?'edit':'']);

  try {
    if ($mode === 'update') {
      $pid = (int)($_POST['id_produit'] ?? 0);
      $row = get_product_owned($pid, $vendeurId);
      if (!$row) redirect_self(['error'=>'Produit introuvable']);

      $sql = 'UPDATE produit SET
                nom = :nom,
                description = :description,
                id_categorie = :id_categorie,
                prix_initial = :prix_initial,
                prix_reduit  = :prix_reduit,
                prix         = :prix,
                seuil_minimum = :seuil_minimum,
                deadline_at   = :deadline_at' . ($imagePath ? ', image = :image' : '') . '
              WHERE id_produit = :id_produit AND id_user = :id_user';

      $args = [
        ':nom'           => $nom,
        ':description'   => $description !== '' ? $description : null,
        ':id_categorie'  => $id_categorie,
        ':prix_initial'  => $prixInit,
        ':prix_reduit'   => $prixRed,
        ':prix'          => $prixInit,
        ':seuil_minimum' => $seuilMin,
        ':deadline_at'   => $deadlineAt,
        ':id_produit'    => $pid,
        ':id_user'       => $vendeurId,
      ];
      if ($imagePath) $args[':image'] = $imagePath;

      pdo()->prepare($sql)->execute($args);
      $qs = ['ok'=>'Produit mis à jour'];
      if ($categorieName) $qs['cat'] = $categorieName;
      redirect_self($qs);

    } else {
      $sql = 'INSERT INTO produit
              (nom, description, prix_initial, prix_reduit, prix, image, id_user, id_categorie, seuil_minimum, deadline_at)
              VALUES
              (:nom, :description, :prix_initial, :prix_reduit, :prix, :image, :id_user, :id_categorie, :seuil_minimum, :deadline_at)';
      pdo()->prepare($sql)->execute([
        ':nom'           => $nom,
        ':description'   => $description !== '' ? $description : null,
        ':prix_initial'  => $prixInit,
        ':prix_reduit'   => $prixRed,
        ':prix'          => $prixInit,
        ':image'         => $imagePath,
        ':id_user'       => $vendeurId,
        ':id_categorie'  => $id_categorie,
        ':seuil_minimum' => $seuilMin,
        ':deadline_at'   => $deadlineAt,
      ]);
      $qs = ['ok'=>'Produit ajouté'];
      if ($categorieName) $qs['cat'] = $categorieName;
      redirect_self($qs);
    }
  } catch (Throwable $e) {
    redirect_self(['error'=>'Action impossible']);
  }
}

/* -------- AJOUT/MODIF PREVENTE (POST) -------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form'] ?? '') === 'prevente') {
  if (($_POST['csrf'] ?? '') !== $CSRF) redirect_self(['error' => 'CSRF invalide']);

  $mode         = $_POST['mode'] ?? 'create';
  $id_produit   = (int)($_POST['id_produit'] ?? 0);
  $prixPrev     = (float)($_POST['prix_prevente'] ?? 0);
  $nombreMin    = ($_POST['nombre_min'] ?? '') !== '' ? max(1, (int)$_POST['nombre_min']) : null;
  $deadlineRaw  = trim((string)($_POST['date_limite'] ?? ''));
  $dateLimite   = $deadlineRaw ? str_replace('T', ' ', $deadlineRaw) : null;
  $statut       = trim((string)($_POST['statut'] ?? 'active'));
  $allowedStatus = ['brouillon','active','cloturee'];

  $errors = [];
  $prod = $id_produit ? get_product_owned($id_produit, $vendeurId) : null;
  if (!$prod) $errors[] = 'Produit introuvable ou non autorisé';
  if ($prixPrev <= 0) $errors[] = 'Prix de prévente invalide';
  if ($dateLimite && !strtotime($dateLimite)) $errors[] = 'Date limite invalide';
  if (!in_array($statut, $allowedStatus, true)) $errors[] = 'Statut invalide';

  if ($mode === 'update') {
    $id_prevente = (int)($_POST['id_prevente'] ?? 0);
    $pv = $id_prevente ? get_prevente_owned($id_prevente, $vendeurId) : null;
    if (!$pv) $errors[] = 'Prévente introuvable';
  }

  if ($errors) redirect_self(['error' => implode(' • ', $errors), 'action' => $mode==='update' ? 'edit_prevente' : '']);

  try {
    if ($mode === 'update') {
      $sql = 'UPDATE prevente SET
                id_produit = :id_produit,
                date_limite = :date_limite,
                nombre_min = :nombre_min,
                statut = :statut,
                prix_prevente = :prix_prevente
              WHERE id_prevente = :id_prevente';
      pdo()->prepare($sql)->execute([
        ':id_produit'    => $id_produit,
        ':date_limite'   => $dateLimite,
        ':nombre_min'    => $nombreMin,
        ':statut'        => $statut,
        ':prix_prevente' => $prixPrev,
        ':id_prevente'   => (int)$_POST['id_prevente'],
      ]);
      redirect_self(['ok'=>'Prévente mise à jour']);
    } else {
      $sql = 'INSERT INTO prevente (id_produit, date_limite, nombre_min, statut, prix_prevente)
              VALUES (:id_produit, :date_limite, :nombre_min, :statut, :prix_prevente)';
      pdo()->prepare($sql)->execute([
        ':id_produit'    => $id_produit,
        ':date_limite'   => $dateLimite,
        ':nombre_min'    => $nombreMin,
        ':statut'        => $statut,
        ':prix_prevente' => $prixPrev,
      ]);
      redirect_self(['ok' => 'Prévente ajoutée']);
    }
  } catch (Throwable $e) {
    redirect_self(['error' => 'Action prévente impossible']);
  }
}

/* -------- AJOUT CATEGORIE (POST) -------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['form'] ?? '') === 'category') {
  if (($_POST['csrf'] ?? '') !== $CSRF) redirect_self(['error' => 'CSRF invalide']);

  $libelle = trim((string)($_POST['libelle'] ?? ''));
  if ($libelle === '') {
    redirect_self(['error' => 'Libellé requis']);
  }

  try {
    // Vérifie si la catégorie existe déjà pour ce vendeur
    $st = pdo()->prepare('SELECT 1 FROM categorie WHERE id_user = ? AND libelle = ?');
    $st->execute([$vendeurId, $libelle]);
    if ($st->fetch()) {
      redirect_self(['error' => 'Cette catégorie existe déjà']);
    }

    // Insère la nouvelle catégorie
    $st = pdo()->prepare('INSERT INTO categorie (id_user, libelle) VALUES (?, ?)');
    $st->execute([$vendeurId, $libelle]);

    redirect_self(['ok' => 'Catégorie ajoutée', 'cat' => $libelle]);
  } catch (Throwable $e) {
    redirect_self(['error' => 'Impossible d’ajouter la catégorie']);
  }
}
 
/* -------- SUPPRESSIONS -------- */
if (($_GET['action'] ?? '') === 'delete_prevente' && $id_prevente) {
  if (($_GET['csrf'] ?? '') !== $CSRF) redirect_self(['error'=>'CSRF invalide']);
  $pv = get_prevente_owned($id_prevente, $vendeurId);
  if (!$pv) redirect_self(['error'=>'Prévente introuvable']);
  try { pdo()->prepare('DELETE FROM prevente WHERE id_prevente = ?')->execute([$id_prevente]);
       redirect_self(['ok'=>'Prévente supprimée']); }
  catch (Throwable $e) { redirect_self(['error'=>'Suppression prévente impossible']); }
}
if (($_GET['action'] ?? '') === 'delete_cat' && isset($_GET['cat'])) {
  if (($_GET['csrf'] ?? '') !== $CSRF) redirect_self(['error'=>'CSRF invalide']);
  $catId = (int)$_GET['cat'];
  $st = pdo()->prepare('SELECT 1 FROM categorie WHERE id_categorie=? AND id_user=?');
  $st->execute([$catId, $vendeurId]);
  if (!$st->fetch()) redirect_self(['error'=>'Catégorie introuvable']);
  try { pdo()->prepare('DELETE FROM categorie WHERE id_categorie=? AND id_user=?')->execute([$catId, $vendeurId]);
       redirect_self(['ok'=>'Catégorie supprimée']); }
  catch (Throwable $e) { redirect_self(['error'=>'Suppression impossible (catégorie utilisée par des produits)']); }
}
if (($_GET['action'] ?? '') === 'delete' && $id_produit) {
  if (($_GET['csrf'] ?? '') !== $CSRF) redirect_self(['error'=>'CSRF invalide']);
  $row = get_product_owned($id_produit, $vendeurId);
  if (!$row) redirect_self(['error'=>'Produit introuvable']);
  try { pdo()->prepare('DELETE FROM produit WHERE id_produit=? AND id_user=?')->execute([$id_produit, $vendeurId]);
       redirect_self(['ok'=>'Produit supprimé']); }
  catch (Throwable $e) { redirect_self(['error'=>'Suppression impossible']); }
}

/* -------- DONNÉES POUR LE RENDU -------- */
$hasLegal   = !empty($user['siret'] ?? '') && !empty($user['adresse_ligne1'] ?? '');
$categories = get_categories_by_user($vendeurId);
$produits   = get_products_by_seller($vendeurId);
$preventes  = get_preventes_by_seller($vendeurId);
// ================= NOTIFICATIONS =================
$notifications = [];

/* 2.a) Seuil non atteint / échéance proche pour les préventes */
if ($preventes) {
  $ids = array_map(fn($r)=>(int)$r['id_prevente'], $preventes);
  $participantsMap = get_participants_by_prevente_ids($ids);
  $now = new DateTimeImmutable('now');

  foreach ($preventes as $pv) {
    $pid   = (int)$pv['id_prevente'];
    $name  = (string)($pv['produit'] ?? ('Produit #'.$pv['id_produit']));
    $min   = isset($pv['nombre_min']) ? (int)$pv['nombre_min'] : null;
    $stat  = (string)$pv['statut'];
    $dlStr = $pv['date_limite'] ?? null;

    $participants = $participantsMap[$pid] ?? 0;

    if ($min !== null && $stat === 'active' && $dlStr) {
      $dl = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dlStr) ?: new DateTimeImmutable($dlStr);

    // Validation automatique des préventes
if ($min !== null && $stat === 'active' && $dlStr) {
    $dl = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dlStr) ?: new DateTimeImmutable($dlStr);

    // ✅ Cas 1 : seuil atteint avant deadline → bascule en vente (prix réduit)
    if ($participants >= $min && $dl >= $now) {
        // maj du produit au prix réduit
        pdo()->prepare("UPDATE produit SET prix = prix_reduit WHERE id_produit=?")
            ->execute([$pv['id_produit']]);

        // clôturer la prévente
        pdo()->prepare("UPDATE prevente SET statut='cloturee' WHERE id_prevente=?")
            ->execute([$pid]);

        $notifications[] = [
          'type' => 'ok',
          'title'=> "Prévente validée 🎉",
          'text' => "Le produit $name a atteint son seuil ($participants / $min). Prix réduit activé.",
          'link'=> $_SERVER['PHP_SELF'].'?action=edit&id='.$pv['id_produit'],
        ];
    }

    // ❌ Cas 2 : deadline dépassée et seuil non atteint → prévente perdue
    elseif ($dl < $now && $participants < $min) {
        pdo()->prepare("UPDATE prevente SET statut='cloturee' WHERE id_prevente=?")
            ->execute([$pid]);

        $notifications[] = [
          'type' => 'danger',
          'title'=> "Prévente expirée",
          'text' => "$name n’a pas atteint son seuil ($participants / $min).",
          'link'=> $_SERVER['PHP_SELF'].'?action=edit_prevente&pv='.$pid,
        ];
    }
}


      // Échéance dépassée et seuil non atteint -> ALERTE ROUGE
      if ($dl < $now && $participants < $min) {
        $notifications[] = [
          'type' => 'danger',
          'title'=> "Seuil non atteint à l’échéance",
          'text' => "Prévente #$pid ($name) expirée sans atteindre le minimum ($participants / $min).",
          'link'=> $_SERVER['PHP_SELF'].'?action=edit_prevente&pv='.$pid,
        ];
      }
      // Échéance dans 48h et seuil non atteint -> ALERTE ORANGE
elseif ($dl >= $now && $dl <= $now->modify('+' . (int)$DEADLINE_WINDOW_HOURS . ' hours') && $participants < $min) {
        $restant = $min - $participants;
        $notifications[] = [
          'type' => 'warn',
          'title'=> "Échéance proche (≤ {$DEADLINE_WINDOW_HOURS}h) : seuil non atteint",
          'text' => "Prévente #$pid ($name) se termine bientôt. Il manque $restant participant(s) ($participants / $min).",
          'link'=> $_SERVER['PHP_SELF'].'?action=edit_prevente&pv='.$pid,
        ];
      }
    }
  }
}

/* 2.b) Événements client : signaler / bloquer / débloquer */
$events = get_client_events_by_seller($vendeurId, 50);
foreach ($events as $e) {
  $evt   = (string)$e['evt_type'];              // signaler | bloquer | debloquer
  $pid   = isset($e['id_produit']) ? (int)$e['id_produit'] : 0;
  $pname = $e['produit'] ?? ($pid ? "Produit #$pid" : null);
  $link  = $pid ? ($_SERVER['PHP_SELF'].'?action=edit&id='.$pid) : null;

  if ($evt === 'signaler') {
    $notifications[] = [
      'type' => 'warn',
      'title'=> "Signalement client",
      'text' => $pname ? "$pname a été signalé par un client." : "Un produit a été signalé par un client.",
      'link' => $link,
    ];
  } elseif ($evt === 'bloquer') {
    // Sans id_produit en base -> notification générique (produit non spécifié)
    $notifications[] = [
      'type' => 'danger',
      'title'=> "Produit bloqué (client)",
      'text' => $pname ? "$pname a été marqué comme bloqué." : "Un client a marqué un produit comme bloqué (produit non spécifié).",
      'link' => $link,
    ];
  } elseif ($evt === 'debloquer') {
    $notifications[] = [
      'type' => 'ok',
      'title'=> "Produit débloqué (client)",
      'text' => $pname ? "$pname a été marqué comme débloqué." : "Un client a marqué un produit comme débloqué (produit non spécifié).",
      'link' => $link,
    ];
  }
}


// Pré-chargement éventuel d'une prévente à éditer
$editPrevente = null;
if ($action === 'edit_prevente' && $id_prevente) {
  $editPrevente = get_prevente_owned($id_prevente, $vendeurId) ?: null;
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <title>Dashboard Vendeur</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <style>
    :root{
      --bg:#0d0d0d; --card:#161616; --text:#f5f5f5; --muted:#aaaaaa;
      --primary:#00aaff; --primary-dark:#0088cc; --danger:#cc0000; --warn:#ffaa00; --ok:#1b8cfe;
    }
    *{box-sizing:border-box;margin:0;padding:0}
    body{background:var(--bg);color:var(--text);font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;line-height:1.5}
    a{color:var(--primary);text-decoration:none} a:hover{text-decoration:underline}
    .header,.footer{background:#111;color:var(--primary);padding:14px 20px;border-bottom:1px solid #222}
    .footer{border-top:1px solid #222;border-bottom:none;text-align:center;color:#8ad0ff}
    .container{max-width:1200px;margin:0 auto;padding:0 15px}
    .toolbar a{margin-left:10px}
    .btn{display:inline-block;padding:6px 12px;border:none;cursor:pointer;border-radius:6px;text-decoration:none;background:var(--primary);color:#fff;font-weight:600;transition:.2s}
    .btn:hover{background:var(--primary-dark)} .btn.ghost{background:transparent;border:1px solid var(--primary);color:var(--primary)}
    .btn.danger{background:var(--danger)} .btn.warn{background:var(--warn); color:#000}
    .row{display:flex;gap:14px;flex-wrap:wrap}
    .cols-2 > *{flex:1 1 calc(50% - 7px)}
    .card{background:var(--card);border:1px solid #222;border-radius:10px;padding:14px;box-shadow:0 0 6px rgba(0,170,255,.2)}
    .card h3{margin-top:0;color:var(--primary)}
    .banner{background:#1f1300;border:1px solid #5a3c00;color:#ffdf9b;padding:12px;border-radius:10px;margin-bottom:14px}
    .banner.ok{background:#0f2a12;border-color:#1f6d2a;color:#b8f5c2}
    .banner.err{background:#2a0f10;border-color:#6d1f2a;color:#f5b8c2}
    .badge{padding:2px 6px;border-radius:6px;font-size:12px;background:#333;color:#fff}
    .badge.ok{background:var(--ok)} .badge.wait{background:var(--warn);color:#000} .badge.danger{background:var(--danger)}
    .input{width:100%;padding:8px;border-radius:6px;border:1px solid #333;background:#111;color:#eee}
    .table{width:100%;border-collapse:collapse;margin-top:10px}
    .table th,.table td{padding:8px;border:1px solid #333;text-align:left;vertical-align:top}
    .table th{background:#111;color:var(--primary)}
    .grid{display:grid;gap:10px} .grid.cols-2{grid-template-columns:1fr 1fr}
    .small{font-size:13px;color:var(--muted)}
    .img-thumb{width:56px;height:56px;object-fit:cover;border-radius:6px;border:1px solid #333}
  </style>
</head>
<body>
<header class="header">
  <div class="container" style="display:flex;align-items:center;gap:16px;justify-content:space-between">
    <strong>Achats groupés — Vendeur</strong>
    <nav class="toolbar">
      <span class="small">Connecté : <b><?= htmlspecialchars($email, ENT_QUOTES) ?></b> (vendeur)</span>
      <?php if (is_gestionnaire()) : ?>
        <a class="btn" href="dgestionnaire.php" title="Espace gestionnaire">Espace gestionnaire</a>
      <?php endif; ?>
      <a class="btn danger" href="logout.php">Déconnexion</a>
    </nav>
  </div>
</header>

<main class="container" style="margin-top:14px">
  <?php if (!$hasLegal): ?>
    <div class="banner">⚠️ <b>Complétez vos informations légales</b> (SIRET, adresse pro, etc.)
      <a class="btn warn" style="margin-left:8px" href="info.php">Compléter maintenant</a>
    </div>
  <?php endif; ?>

  <?php if (!empty($_GET['ok'])): ?>
    <div class="banner ok">✅ <?= htmlspecialchars($_GET['ok']) ?><?php if (!empty($_GET['cat'])): ?> — Catégorie : <b><?= htmlspecialchars($_GET['cat']) ?></b><?php endif; ?></div>
  <?php endif; ?>
  <?php if (!empty($_GET['error'])): ?>
    <div class="banner err">❌ <?= htmlspecialchars($_GET['error']) ?></div>
  <?php endif; ?>
  <section class="card" style="margin-bottom:14px">
  <h3>Notifications</h3>
  <?php if (empty($notifications)): ?>
    <p class="small">Aucune notification pour le moment.</p>
  <?php else: ?>
    <ul style="list-style:none;display:grid;gap:10px;margin-top:10px">
      <?php foreach ($notifications as $n):
        $cls = $n['type']==='danger' ? 'danger' : ($n['type']==='warn' ? 'wait' : 'ok'); ?>
        <li style="border:1px solid #333;border-radius:10px;padding:10px;background:#121212">
          <div style="display:flex;align-items:center;gap:8px;justify-content:space-between;flex-wrap:wrap">
            <div>
              <span class="badge <?= $cls ?>" style="margin-right:8px;text-transform:uppercase">
                <?= htmlspecialchars($n['type']) ?>
              </span>
              <strong><?= htmlspecialchars($n['title']) ?></strong>
              <div class="small" style="margin-top:4px"><?= htmlspecialchars($n['text']) ?></div>
            </div>
            <?php if (!empty($n['link'])): ?>
              <a class="btn" href="<?= htmlspecialchars($n['link']) ?>">Voir</a>
            <?php endif; ?>
          </div>
        </li>
      <?php endforeach; ?>
    </ul>
  <?php endif; ?>
</section>


  <div class="row cols-2">
    <!-- PRODUITS -->
    <section class="card">
      <h3><?= ($action==='edit' && $id_produit) ? 'Éditer le produit' : 'Ajouter un produit' ?></h3>
      <?php
        $editProduct = null;
        if ($action==='edit' && $id_produit) {
          $editProduct = get_product_owned($id_produit, $vendeurId);
          if (!$editProduct) { echo '<p class="small">Produit introuvable ou non autorisé.</p>'; $editProduct = null; }
        }
      ?>
      <form class="grid cols-2" action="<?= htmlspecialchars($_SERVER['PHP_SELF'], ENT_QUOTES) ?>" method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES) ?>">
        <input type="hidden" name="form" value="product">
        <input type="hidden" name="mode" value="<?= $editProduct ? 'update' : 'create' ?>">
        <?php if ($editProduct): ?><input type="hidden" name="id_produit" value="<?= (int)$editProduct['id_produit'] ?>"><?php endif; ?>

        <div style="grid-column:1 / span 2">
          <label class="small">Nom du produit</label>
          <input class="input" name="nom" required value="<?= htmlspecialchars($editProduct['nom'] ?? '', ENT_QUOTES) ?>">
        </div>

        <div style="grid-column:1 / span 2">
          <label class="small">Description</label>
          <textarea class="input" name="description" rows="3" placeholder="Détails, composition, usage…"><?= htmlspecialchars($editProduct['description'] ?? '') ?></textarea>
        </div>

        <div style="grid-column:1 / span 2">
          <label class="small">Catégorie (ID ou libellé)</label>
          <input class="input" name="id_categorie" list="cats" placeholder="ex. 3 ou Cafés & Thés" value="<?= htmlspecialchars($editProduct['categorie'] ?? '', ENT_QUOTES) ?>">
          <datalist id="cats">
            <?php foreach ($categories as $c): ?>
              <option value="<?= (int)$c['id_categorie'] ?>"><?= htmlspecialchars($c['libelle']) ?></option>
            <?php endforeach; ?>
          </datalist>
        </div>

        <div>
          <label class="small">Prix initial (€)</label>
          <input class="input" type="number" step="0.01" min="0" name="prix_initial" required value="<?= htmlspecialchars((string)($editProduct['prix_initial'] ?? ''), ENT_QUOTES) ?>">
        </div>

        <div>
          <label class="small">Prix réduit (€)</label>
          <input class="input" type="number" step="0.01" min="0" name="prix_reduit" required value="<?= htmlspecialchars((string)($editProduct['prix_reduit'] ?? ''), ENT_QUOTES) ?>">
        </div>

        <div style="grid-column:1 / span 2">
          <label class="small">Image du produit (jpg/png/webp, max 5 Mo)</label>
          <input class="input" type="file" name="image" accept="image/*">
          <?php if (!empty($editProduct['image'])): ?>
            <div class="small" style="margin-top:6px">Image actuelle : <a href="<?= htmlspecialchars($editProduct['image']) ?>" target="_blank">voir</a></div>
          <?php endif; ?>
        </div>

        <div>
          <label class="small">Nombre minimum de clients</label>
          <input class="input" type="number" min="1" name="nombre_minimum" value="<?= htmlspecialchars((string)($editProduct['seuil_minimum'] ?? ''), ENT_QUOTES) ?>">
        </div>

        <div>
          <?php $dl = !empty($editProduct['deadline_at']) ? date('Y-m-d\TH:i', strtotime($editProduct['deadline_at'])) : ''; ?>
          <label class="small">Date limite</label>
          <input class="input" type="datetime-local" name="deadline" value="<?= htmlspecialchars($dl, ENT_QUOTES) ?>">
        </div>

        <div style="grid-column:1 / span 2; display:flex;gap:8px;justify-content:flex-end">
          <?php if ($editProduct): ?>
            <a class="btn ghost" href="<?= htmlspecialchars($_SERVER['PHP_SELF']) ?>">Annuler</a>
            <button class="btn" type="submit">Enregistrer</button>
          <?php else: ?>
            <button class="btn ghost" type="reset">Effacer</button>
            <button class="btn" type="submit">Publier</button>
          <?php endif; ?>
        </div>
      </form>
    </section>

    <section class="card">
      <h3>Mes catégories</h3>
      <form action="<?= htmlspecialchars($_SERVER['PHP_SELF'], ENT_QUOTES) ?>" method="post" class="grid cols-2" style="margin-bottom:10px">
        <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES) ?>">
        <input type="hidden" name="form" value="category">
        <div style="grid-column:1 / span 2">
          <label class="small">Ajouter une catégorie</label>
          <input class="input" name="libelle" placeholder="Ex : Cafés & Thés" required>
        </div>
        <div style="grid-column:1 / span 2; display:flex;justify-content:flex-end">
          <button class="btn" type="submit">Ajouter</button>
        </div>
      </form>

      <?php if (!$categories): ?>
        <p class="small">Aucune catégorie pour le moment.</p>
      <?php else: ?>
        <table class="table">
          <thead><tr><th>#</th><th>Libellé</th><th>Action</th></tr></thead>
          <tbody>
            <?php foreach ($categories as $c): ?>
              <tr>
                <td><?= (int)$c['id_categorie'] ?></td>
                <td><?= htmlspecialchars($c['libelle']) ?></td>
                <td>
                  <a class="btn danger" href="<?= htmlspecialchars($_SERVER['PHP_SELF']) ?>?action=delete_cat&cat=<?= (int)$c['id_categorie'] ?>&csrf=<?= urlencode($CSRF) ?>" onclick="return confirm('Supprimer cette catégorie ? (Impossible si utilisée par des produits)');">Supprimer</a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </section>
  </div>

  <!-- ===================== PREVENTES ===================== -->
  <section class="card" style="margin-top:14px">
    <h3><?= $editPrevente ? 'Éditer une prévente' : 'Ajouter une prévente' ?></h3>
    <form class="grid cols-2" action="<?= htmlspecialchars($_SERVER['PHP_SELF'], ENT_QUOTES) ?>" method="post">
      <input type="hidden" name="csrf" value="<?= htmlspecialchars($CSRF, ENT_QUOTES) ?>">
      <input type="hidden" name="form" value="prevente">
      <input type="hidden" name="mode" value="<?= $editPrevente ? 'update' : 'create' ?>">
      <?php if ($editPrevente): ?><input type="hidden" name="id_prevente" value="<?= (int)$editPrevente['id_prevente'] ?>"><?php endif; ?>

      <div style="grid-column:1 / span 2">
        <label class="small">Produit concerné</label>
        <select class="input" name="id_produit" required>
          <option value="">— Choisir un produit —</option>
          <?php foreach ($produits as $p): ?>
            <option value="<?= (int)$p['id_produit'] ?>" <?= $editPrevente && (int)$editPrevente['id_produit']===(int)$p['id_produit'] ? 'selected' : '' ?>>
              #<?= (int)$p['id_produit'] ?> — <?= htmlspecialchars($p['nom']) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <?php if (!$produits): ?><div class="small" style="margin-top:6px">Aucun produit disponible. Créez un produit avant d’ajouter une prévente.</div><?php endif; ?>
      </div>

      <div>
        <label class="small">Prix de prévente (€)</label>
        <input class="input" type="number" step="0.01" min="0.01" name="prix_prevente" required value="<?= htmlspecialchars((string)($editPrevente['prix_prevente'] ?? ''), ENT_QUOTES) ?>">
      </div>

      <div>
        <label class="small">Nombre minimum de clients</label>
        <input class="input" type="number" min="1" name="nombre_min" placeholder="ex. 10" value="<?= htmlspecialchars((string)($editPrevente['nombre_min'] ?? ''), ENT_QUOTES) ?>">
      </div>

      <div>
        <?php $dlpv = !empty($editPrevente['date_limite']) ? date('Y-m-d\TH:i', strtotime($editPrevente['date_limite'])) : ''; ?>
        <label class="small">Date limite</label>
        <input class="input" type="datetime-local" name="date_limite" value="<?= htmlspecialchars($dlpv, ENT_QUOTES) ?>">
      </div>

      <div>
        <label class="small">Statut</label>
        <select class="input" name="statut">
          <?php
            $stat = $editPrevente['statut'] ?? 'active';
            $opts = ['brouillon'=>'Brouillon', 'active'=>'Active', 'cloturee'=>'Clôturée'];
            foreach ($opts as $val=>$label) {
              $sel = ($stat === $val) ? 'selected' : '';
              echo "<option value=\"".htmlspecialchars($val,ENT_QUOTES)."\" $sel>".htmlspecialchars($label)."</option>";
            }
          ?>
        </select>
      </div>

      <div style="grid-column:1 / span 2; display:flex;gap:8px;justify-content:flex-end">
        <?php if ($editPrevente): ?>
          <a class="btn ghost" href="<?= htmlspecialchars($_SERVER['PHP_SELF']) ?>">Annuler</a>
          <button class="btn" type="submit" <?= !$produits ? 'disabled' : '' ?>>Enregistrer</button>
        <?php else: ?>
          <button class="btn ghost" type="reset">Effacer</button>
          <button class="btn" type="submit" <?= !$produits ? 'disabled' : '' ?>>Créer la prévente</button>
        <?php endif; ?>
      </div>
    </form>
  </section>

  <section class="card" style="margin-top:14px">
    <h3>Mes préventes</h3>
    <?php if (!$preventes): ?>
      <p class="small">Aucune prévente pour le moment.</p>
    <?php else: ?>
      <table class="table">
        <thead>
          <tr>
            <th>#</th>
            <th>Produit</th>
            <th>Prix prévente</th>
            <th>Min.</th>
            <th>Échéance</th>
            <th>Participants</th>
            <th>Statut</th>
            <th>Créée le</th>
            <th>Mise à jour</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($preventes as $pv): ?>
            <tr>
              <td><?= (int)$pv['id_prevente'] ?></td>
              <td><?= htmlspecialchars($pv['produit']) ?> (ID <?= (int)$pv['id_produit'] ?>)</td>
              <td>€ <?= number_format((float)$pv['prix_prevente'], 2, ',', ' ') ?></td>
              <td><?= $pv['nombre_min'] !== null ? (int)$pv['nombre_min'] : '—' ?></td>
              <td><?= !empty($pv['date_limite']) ? htmlspecialchars(date('d/m/Y H:i', strtotime($pv['date_limite']))) : '—' ?></td>
              <td><?= (int)$pv['participants'] ?></td>
              <td><span class="badge <?= $pv['statut']==='active'?'ok':($pv['statut']==='cloturee'?'danger':'wait') ?>"><?= htmlspecialchars($pv['statut']) ?></span></td>
              <td><?= htmlspecialchars($pv['created_AT']) ?></td>
              <td><?= htmlspecialchars($pv['updated_AT']) ?></td>
              <td style="display:flex;gap:6px;flex-wrap:wrap">
                <a class="btn" href="<?= htmlspecialchars($_SERVER['PHP_SELF']) ?>?action=edit_prevente&pv=<?= (int)$pv['id_prevente'] ?>">Éditer</a>
                <a class="btn danger" href="<?= htmlspecialchars($_SERVER['PHP_SELF']) ?>?action=delete_prevente&pv=<?= (int)$pv['id_prevente'] ?>&csrf=<?= urlencode($CSRF) ?>" onclick="return confirm('Supprimer définitivement cette prévente ?');">Supprimer</a>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </section>

  <section class="card" style="margin-top:14px">
    <h3>Mes produits</h3>
    <?php if (!$produits): ?>
      <p class="small">Aucun produit pour le moment.</p>
    <?php else: ?>
      <table class="table">
        <thead>
          <tr><th>#</th><th>Visuel</th><th>Nom</th><th>Catégorie</th><th>Prix init.</th><th>Prix réduit</th><th>Seuil</th><th>Échéance</th><th>Prix (actif)</th><th>Créé le</th><th>Actions</th></tr>
        </thead>
        <tbody>
          <?php foreach ($produits as $p): ?>
            <tr>
              <td><?= (int)$p['id_produit'] ?></td>
              <td><?php if (!empty($p['image'])): ?><img class="img-thumb" src="<?= htmlspecialchars($p['image']) ?>" alt=""><?php else: ?><span class="small">—</span><?php endif; ?></td>
              <td><?= htmlspecialchars($p['nom']) ?></td>
              <td><?= htmlspecialchars($p['categorie'] ?? '—') ?></td>
              <td>€ <?= number_format((float)$p['prix_initial'], 2, ',', ' ') ?></td>
              <td>€ <?= number_format((float)$p['prix_reduit'], 2, ',', ' ') ?></td>
              <td><?= $p['seuil_minimum'] !== null ? (int)$p['seuil_minimum'] : '—' ?></td>
              <td><?= !empty($p['deadline_at']) ? htmlspecialchars(date('d/m/Y H:i', strtotime($p['deadline_at']))) : '—' ?></td>
              <td>€ <?= number_format((float)$p['prix'], 2, ',', ' ') ?></td>
              <td><?= htmlspecialchars($p['created_AT']) ?></td>
              <td style="display:flex;gap:6px;flex-wrap:wrap">
                <a class="btn" href="<?= htmlspecialchars($_SERVER['PHP_SELF']) ?>?action=edit&id=<?= (int)$p['id_produit'] ?>">Éditer</a>
                <a class="btn danger" href="<?= htmlspecialchars($_SERVER['PHP_SELF']) ?>?action=delete&id=<?= (int)$p['id_produit'] ?>&csrf=<?= urlencode($CSRF) ?>" onclick="return confirm('Supprimer définitivement ce produit ?');">Supprimer</a>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <p class="small" style="margin-top:8px">Le <b>Prix (actif)</b> reste au <b>prix initial</b> tant que le seuil n’est pas atteint avant la date limite.</p>
    <?php endif; ?>
  </section>
</main>

<footer class="footer">© Achats groupés — Vendeur</footer>
</body>
</html>
