<?php
declare(strict_types=1);
session_start();

// Action : suppression d’un produit
if (isset($_GET['remove'])) {
    $idRemove = (int)$_GET['remove'];
    if (isset($_SESSION['panier'][$idRemove])) {
        unset($_SESSION['panier'][$idRemove]);
    }
    header("Location: panier.php");
    exit;
}

// Action : vider le panier
if (isset($_GET['clear'])) {
    unset($_SESSION['panier']);
    header("Location: panier.php");
    exit;
}

$panier = $_SESSION['panier'] ?? [];
$total  = 0;
foreach ($panier as $item) {
    $total += (float)$item['prix'] * (int)$item['quantite'];
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <title>Mon Panier</title>
  <style>
    body{font-family:Arial, sans-serif;background:#0b0b0c;color:#f5f5f5;margin:0;padding:20px}
    h1{color:#dc2626}
    table{width:100%;border-collapse:collapse;background:#121214;border-radius:12px;overflow:hidden}
    th,td{padding:12px 14px;border-bottom:1px solid #2a2a2d;text-align:left}
    th{background:#16161a;color:#aaa}
    tr:hover{background:rgba(220,38,38,.08)}
    .total{font-weight:bold;text-align:right;padding:14px}
    .btn{background:#dc2626;color:#fff;text-decoration:none;padding:10px 14px;border-radius:8px;display:inline-block;font-size:.95rem;cursor:pointer}
    .btn:hover{background:#b91c1c}
    .btn-danger{background:transparent;color:#f87171;border:1px solid #f87171;padding:6px 10px;border-radius:6px;font-size:.85rem;text-decoration:none}
    .btn-danger:hover{background:#7f1d1d;color:#fff}
    .actions{text-align:right}
    .payment-form{display:none;margin-top:30px;padding:20px;background:#121214;border-radius:12px;border:1px solid #2a2a2d}
    .payment-form h2{margin-top:0;color:#dc2626}
    .payment-form label{display:block;margin-bottom:6px;color:#aaa}
    .payment-form input{width:100%;padding:10px;margin-bottom:14px;border-radius:6px;border:1px solid #2a2a2d;background:#0f0f0f;color:#fff}
    .payment-form button{background:#16a34a}
    .payment-form button:hover{background:#15803d}
  </style>
</head>
<body>
  <h1>🛒 Mon panier</h1>

  <?php if (!$panier): ?>
    <p>Votre panier est vide.</p>
    <a class="btn-danger" href="dclient.php">Retour au dashboard ?</a>

  <?php else: ?>
    <table>
      <thead>
        <tr>
          <th>Produit</th>
          <th>Prix unitaire</th>
          <th>Quantité</th>
          <th>Sous-total</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
        <?php foreach($panier as $item): ?>
        <tr>
          <td><?= htmlspecialchars($item['nom']) ?></td>
          <td><?= number_format((float)$item['prix'], 2, ',', ' ') ?> €</td>
          <td><?= (int)$item['quantite'] ?></td>
          <td><?= number_format((float)$item['prix'] * (int)$item['quantite'], 2, ',', ' ') ?> €</td>
          <td class="actions">
            <a class="btn-danger" href="panier.php?remove=<?= (int)$item['id'] ?>">❌ Supprimer</a>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <p class="total">Total : <?= number_format((float)$total, 2, ',', ' ') ?> €</p>

    <div style="display:flex;gap:10px;justify-content:flex-end">
      <a class="btn-danger" href="dclient.php">Retour au dashboard ?</a>
      <a class="btn-danger" href="panier.php?clear=1">🗑 Vider le panier</a>
      <button class="btn" id="btnPaiement">Procéder au paiement</button>
    </div>

    <!-- Formulaire paiement -->
    <div class="payment-form" id="formPaiement">
      <h2>💳 Paiement sécurisé</h2>
      <form method="post" action="tt.php">
        <label>Nom sur la carte</label>
        <input type="text" name="nom" required>

        <label>Numéro de carte</label>
        <input type="text" name="carte" maxlength="16" required>

        <label>Date d'expiration</label>
        <input type="month" name="expiration" required>

        <label>CVV</label>
        <input type="text" name="cvv" maxlength="4" required>

        <input type="hidden" name="total" value="<?= (float)$total ?>">

        <button class="btn" type="submit">Payer <?= number_format((float)$total, 2, ',', ' ') ?> €</button>
      </form>
    </div>
  <?php endif; ?>

  <script>
    const btn = document.getElementById('btnPaiement');
    const form = document.getElementById('formPaiement');
    btn?.addEventListener('click', () => {
      form.style.display = 'block';
      form.scrollIntoView({behavior:'smooth'});
    });
  </script>
</body>
</html>
