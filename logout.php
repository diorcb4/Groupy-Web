<?php
// logout.php — NE RIEN METTRE AVANT/APRÈS CE BLOC

// (débogage temporaire si besoin)
// ini_set('display_errors', 1);
// error_reporting(E_ALL);

session_start();

// 1) Vider la session en mémoire
$_SESSION = [];

// 2) Supprimer le cookie de session (mêmes paramètres qu’à la création)
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'] ?: '/',
        $params['domain'] ?: '',
        !empty($params['secure']),
        true // httponly
    );
}

// 3) Détruire la session serveur
session_destroy();

// 4) Rediriger (303 = See Other, fiable après POST)
$location = 'login.php'; // <-- adapte le chemin si login.php n’est pas à la racine
header('Location: ' . $location, true, 303);
exit;