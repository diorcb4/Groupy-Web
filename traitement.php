<?php
// --- Paramètres de connexion à la base ---
$host = "localhost";   // ou ton serveur
$dbname = "achats_partage"; // à changer
$username = "root";    // ton utilisateur
$password = "root";        // ton mot de passe

try {
    // Connexion à MySQL
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // Vérification si le formulaire est soumis
    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        $nom_entreprise   = htmlspecialchars($_POST['nom_entreprise']);
        $siret            = htmlspecialchars($_POST['siret']);
        $email_pro        = htmlspecialchars($_POST['email']);
        $adresse          = htmlspecialchars($_POST['adresse']);
        $telephone        = htmlspecialchars($_POST['telephone']);

        // Préparation de la requête
        $sql = "INSERT INTO vendeur (nom_entreprise, siret, adresse_entreprise, email_pro, telephone) 
                VALUES (:nom_entreprise, :siret, :adresse, :email_pro, :telephone)";
        $stmt = $pdo->prepare($sql);

        // Exécution
        $stmt->execute([
            ':nom_entreprise' => $nom_entreprise,
            ':siret'          => $siret,
            ':adresse'        => $adresse,
            ':email_pro'      => $email_pro,
            ':telephone'      => $telephone
        ]);

        echo "<h2 style='color:green;text-align:center;'>Entreprise ajoutée avec succès ✅</h2>";
    }
} catch (PDOException $e) {
    echo "Erreur : " . $e->getMessage();
}
?>
<p style="text-align:center; margin-top:20px;">
  <a href="dvendeur.php" style="color:#00c3ff; text-decoration:none; font-weight:bold;">⬅ Retour au dashboard</a>
</p>