<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <title>Formulaire Entreprise</title>
  <style>
    body {
      font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
      background: linear-gradient(135deg, #000000, #111111, #1a1a1a);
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
      box-shadow: 0 0 15px rgba(0, 195, 255, 0.5);
      width: 380px;
      backdrop-filter: blur(6px);
      animation: fadeIn 1s ease-in-out;
    }

    form h2 {
      text-align: center;
      margin-bottom: 25px;
      color: #00c3ff;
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
      box-shadow: 0 0 12px rgba(0, 195, 255, 0.8);
      outline: none;
    }

    button {
      width: 100%;
      padding: 14px;
      background: linear-gradient(90deg, #00c3ff, #008bbf);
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
      background: linear-gradient(90deg, #008bbf, #00c3ff);
      transform: scale(1.05);
      box-shadow: 0 0 12px rgba(0, 195, 255, 0.7);
    }

    @keyframes fadeIn {
      from {opacity: 0; transform: translateY(-20px);}
      to {opacity: 1; transform: translateY(0);}
    }
  </style>
</head>
<body>

  <form action="traitement.php" method="post">
    <h2>Formulaire Entreprise</h2>

    <label for="nom_entreprise">Nom de l'entreprise</label>
    <input type="text" id="nom_entreprise" name="nom_entreprise" required>

    <label for="siret">SIRET</label>
    <input type="text" id="siret" name="siret" pattern="[0-9]{14}" title="Le SIRET doit contenir 14 chiffres" required>

    <label for="email">Email professionnel</label>
    <input type="email" id="email" name="email" required>

    <label for="adresse">Adresse professionnelle</label>
    <textarea id="adresse" name="adresse" rows="3" required></textarea>

    <label for="telephone">Téléphone</label>
    <input type="tel" id="telephone" name="telephone" pattern="[0-9]{10}" title="Le numéro doit contenir 10 chiffres" required>

    <button type="submit">Envoyer</button>
  </form>
  <p style="text-align:center; margin-top:20px;">
  <a href="dvendeur.php" style="color:#00c3ff; text-decoration:none; font-weight:bold;">⬅ Retour au dashboard</a>
</p>

</body>
</html>
