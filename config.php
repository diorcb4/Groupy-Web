<?php
declare(strict_types=1);

$dbname   = "achats_partage";
$username = "root";
$password = "root";

$dsn = "mysql:unix_socket=/Applications/MAMP/tmp/mysql/mysql.sock;dbname={$dbname};charset=utf8mb4";

$ADMIN_CODE = getenv('ADMIN_CODE') ?: 'aaaddd';

function pdo(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO("mysql:host=localhost;dbname=achats_partage;charset=utf8", "root", "root");
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    return $pdo;
}


try {
    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
} catch (PDOException $e) {
    die("Erreur de connexion : " . $e->getMessage());
}
