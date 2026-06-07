<?php
declare(strict_types=1);
session_start();
require_once __DIR__.'/config.php';

// Vérifier que l’utilisateur est bien connecté
if (empty($_SESSION['user'])) {
    http_response_code(403);
    echo "<h1>403</h1><p>Vous devez être connecté pour ajouter un produit au panier.</p>";
    exit;
}

// ID produit reçu en GET
$idProduit = isset($_GET['pid']) ? (int)$_GET['pid'] : 0;
$quantite  = isset($_GET['qte']) ? max(1, (int)$_GET['qte']) : 1;

if ($idProduit <= 0) {
    http_response_code(400);
    echo "<h1>400</h1><p>Produit invalide.</p>";
    exit;
}

// Vérifier que le produit existe
$stmt = pdo()->prepare("SELECT id_produit, nom, prix FROM produit WHERE id_produit = :id");
$stmt->execute([':id' => $idProduit]);
$produit = $stmt->fetch();

if (!$produit) {
    http_response_code(404);
    echo "<h1>404</h1><p>Produit introuvable.</p>";
    exit;
}

// Initialiser le panier en session si pas encore créé
if (!isset($_SESSION['panier'])) {
    $_SESSION['panier'] = [];
}

// Ajouter ou mettre à jour la quantité
if (isset($_SESSION['panier'][$idProduit])) {
    $_SESSION['panier'][$idProduit]['quantite'] += $quantite;
} else {
    $_SESSION['panier'][$idProduit] = [
        'id'       => $produit['id_produit'],
        'nom'      => $produit['nom'],
        'prix'     => $produit['prix'],
        'quantite' => $quantite,
    ];
}

// Redirection vers la page du panier
header("Location: panier.php?ok=1");
exit;
