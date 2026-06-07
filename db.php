<?php
// db.php
declare(strict_types=1);

$dbname   = "achats_partage";
$username = "root";
$password = "root";

// ⚠️ Ta config MAMP via unix_socket
$dsn = "mysql:unix_socket=/Applications/MAMP/tmp/mysql/mysql.sock;dbname=$dbname;charset=utf8";

try {
    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    die("Erreur de connexion : " . $e->getMessage());
}

// Petit helper pratique (optionnel)
function pdo(): PDO {
    global $pdo;
    return $pdo;
}
