<?php
declare(strict_types=1);
session_start();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <title>Formulaire Client</title>
  <style>
    body {
      font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
      background: linear-gradient(135deg, #23a423ff, #045a2dff, #163519ff);
      display: flex;
      justify-content: center;
      align-items: center;
      height: 100vh;
      margin: 0;
      color: #fff;
    }

    form {
      background: rgba(20, 20, 20, 0.95);
      padding: 30px;
      border-radius: 15px;
      box-shadow: 0 0 15px rgba(11, 151, 50, 0.5);
      width: 380px;
      backdrop-filter: blur(6px);
      animation: fadeIn 1s ease-in-out;
    }

    form h2 {
      text-align: center;
      margin-bottom: 25px;
      color: #147e0bff;
      font-size: 22px;
      letter-spacing: 1px;
      text-transform: uppercase;
    }

    label {
      display: block;
      margin-bottom: 6px;
      font-weight: 600;
      color: #ccc;
      font-size: 14px;
    }

    input, textarea {
      width: 100%;
      padding: 12px;
      margin-bottom: 18px;
      border: none;
      border-radius: 8px;
      font-size: 14px;
      background: #0d0d0d;
      color: #fff;
      box-shadow: inset 0 0 8px rgba(0, 195, 255, 0.3);
      transition: 0.3s;
    }

    input:focus, textarea:focus {
      box-shadow: 0 0 12px rgba(59, 211, 17, 0.8);
      outline: none;
    }

    button {
      width: 100%;
      padding: 14px;
      background: linear-gradient(90deg, #0c9c6eff, #0f9e3aff);
      border: none;
      border-radius: 8px;
      color: white;
      font-size: 16px;
      cursor: pointer;
      font-weight: bold;
      text-transform: uppercase;
      letter-spacing: 1px;
      transition: 0.3s;
    }

    button:hover {
      background: linear-gradient(90deg, #09904fff, #0bb264ff);
      transform: scale(1.05);
      box-shadow: 0 0 12px rgba(77, 179, 23, 0.7);
    }

    @keyframes fadeIn {
      from {opacity: 0; transform: translateY(-20px);}
      to {opacity: 1; transform: translateY(0);}
    }
  </style>
</head>
<body>

  <form action="traitement2.php" method="post">
    <h2>Formulaire Client</h2>

    <!-- id_user caché : on prend bien la clé "id" de la session -->
<input type="hidden" name="id_user" 
       value="<?= (int)($_SESSION['user']['id'] ?? ($_SESSION['id'] ?? 0)) ?>">

    <label for="nom_client">Nom</label>
    <input type="text" id="nom_client" name="nom_client"
           value="<?= htmlspecialchars($_SESSION['user']['nom'] ?? '') ?>" required>

    <label for="adresse_livraison">Adresse de livraison</label>
    <textarea id="adresse_livraison" name="adresse_livraison" rows="3" required></textarea>

    <label for="adresse_facturation">Adresse de facturation</label>
    <textarea id="adresse_facturation" name="adresse_facturation" rows="3" required></textarea>

    <button type="submit">Envoyer</button>
  </form>

  <p style="text-align:center; margin-top:20px;">
    <a href="dclient.php" style="color:#00c3ff; text-decoration:none; font-weight:bold;">⬅ Retour au dashboard</a>
  </p>

</body>
</html>