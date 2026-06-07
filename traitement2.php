<?php
declare(strict_types=1);
session_start();


require_once __DIR__ . '/config.php';

// ======================== Récupération des données du formulaire ========================
$id_user             = (int)($_POST['id_user'] ?? 0);
$nom_client          = trim($_POST['nom_client'] ?? '');
$adresse_livraison   = trim($_POST['adresse_livraison'] ?? '');
$adresse_facturation = trim($_POST['adresse_facturation'] ?? '');

// ======================== Vérifications ========================
if ($id_user <= 0) {
    die("❌ Erreur : L'utilisateur n'est pas connecté ou id_user invalide.");
}
if ($nom_client === '') {
    die("❌ Erreur : Le nom du client est requis.");
}
if ($adresse_livraison === '' || $adresse_facturation === '') {
    die("❌ Erreur : Les adresses de livraison et de facturation sont requises.");
}

// Vérifier que l'utilisateur existe bien dans la table utilisateurs
$checkUser = pdo()->prepare("SELECT id_user FROM utilisateurs WHERE id_user = :id");
$checkUser->execute([':id' => $id_user]);
if (!$checkUser->fetch()) {
    die("❌ Erreur : L'utilisateur avec l'id $id_user n'existe pas dans la table 'utilisateurs'.");
}

// ======================== Insertion ========================
try {
    $stmt = pdo()->prepare("
        INSERT INTO clients (id_user, nom_client, adresse_livraison, adresse_facturation, created_at)
        VALUES (:id_user, :nom_client, :adresse_livraison, :adresse_facturation, NOW())
    ");
    $stmt->execute([
        ':id_user'            => $id_user,
        ':nom_client'         => $nom_client,
        ':adresse_livraison'  => $adresse_livraison,
        ':adresse_facturation'=> $adresse_facturation,
    ]);

    echo "✅ Client enregistré avec succès.";
    echo '<br><a href="dclient.php">⬅ Retour au dashboard</a>';

} catch (Throwable $e) {
    echo "❌ Erreur lors de l'enregistrement : " . htmlspecialchars($e->getMessage());
}
