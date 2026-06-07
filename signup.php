<?php
session_start();
require_once __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header("Location: register.php"); exit; }

// Champs du formulaire
$nom       = trim($_POST['nom'] ?? '');
$prenom    = trim($_POST['prenom'] ?? '');
$email     = trim($_POST['email'] ?? '');
$password  = $_POST['password'] ?? '';
$confirm   = $_POST['password_confirm'] ?? '';
$role      = $_POST['role'] ?? '';
$csrf      = $_POST['csrf_token'] ?? '';

$adresse              = trim($_POST['adresse'] ?? ''); // si tu l'as dans utilisateurs
$adresse_facturation  = trim($_POST['adresse_facturation'] ?? '');
$adresse_livraison    = trim($_POST['adresse_livraison'] ?? '');

$errors = [];

// CSRF
if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) {
  $errors[] = "Session expirée. Veuillez réessayer.";
}

// Vérifs
if ($nom === '' || $prenom === '' || $email === '' || $password === '' || $confirm === '' || $role === '') {
  $errors[] = "Tous les champs obligatoires doivent être remplis.";
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
  $errors[] = "Email invalide.";
}
if ($password !== $confirm) {
  $errors[] = "Les mots de passe ne correspondent pas.";
}
if (strlen($password) < 6) {
  $errors[] = "Mot de passe trop court (6 mini).";
}
if (!in_array($role, ['client','vendeur'], true)) {
  $errors[] = "Rôle invalide.";
}
// Si client → adresses obligatoires
if ($role === 'client' && ($adresse_facturation === '' || $adresse_livraison === '')) {
  $errors[] = "Pour un client, les adresses de facturation et de livraison sont obligatoires.";
}

if ($errors) { header("Location: register.php?error=" . urlencode(implode(" ", $errors))); exit; }

try {
  // Email unique ?
  $stmt = $pdo->prepare("SELECT id_user FROM utilisateurs WHERE email = :e LIMIT 1");
  $stmt->execute([':e' => $email]);
  if ($stmt->fetch()) {
    header("Location: register.php?error=" . urlencode("Cet email est déjà utilisé.")); exit;
  }

  // Hash du mot de passe (stocké dans `password`)
  $pwd_hash = password_hash($password, PASSWORD_DEFAULT);

  // Préparer les valeurs d'adresse (si vendeur, on peut mettre vide si colonnes NOT NULL)
  if ($role !== 'client') {
    $adresse_facturation = $adresse_facturation ?: '';
    $adresse_livraison   = $adresse_livraison   ?: '';
  }

  // INSERT TOUT DANS `utilisateurs`
  // Assure-toi que ces colonnes existent dans la table:
  // id_user, nom, prenom, email, password, role, adresse, adresse_facturation, adresse_livraison
  $stmt = $pdo->prepare("
    INSERT INTO utilisateurs
      (nom, prenom, email, password, role, adresse, adresse_facturation, adresse_livraison)
    VALUES
      (:nom, :prenom, :email, :pwd, :role, :adresse, :fact, :liv)
  ");
  $stmt->execute([
    ':nom'     => $nom,
    ':prenom'  => $prenom,
    ':email'   => $email,
    ':pwd'     => $pwd_hash,
    ':role'    => $role,
    ':adresse' => $adresse,
    ':fact'    => $adresse_facturation,
    ':liv'     => $adresse_livraison,
  ]);

  $id_user = (int)$pdo->lastInsertId();

  // Connexion auto
  session_regenerate_id(true);
  $_SESSION['user'] = [
    'id'        => $id_user,
    'username'  => $email,
    'role'      => $role,
    'login_time'=> time(),
    'nom'       => $nom,
    'prenom'    => $prenom,
  ];

  // Redirection par rôle
  if ($role === 'client') { header("Location: dclient.php"); exit; }
  else { header("Location: dvendeur.php"); exit; }

} catch (Throwable $e) {
  header("Location: register.php?error=" . urlencode("Erreur BD : " . $e->getMessage())); exit;
}
