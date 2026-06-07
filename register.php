<?php
session_start();
if (empty($_SESSION['csrf_token'])) {
  $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>Page d'inscription</title>
</head>
<body>
  <div class="wrap">
    <div class="container">
      <p style="text-align:center; color:var(--muted); margin-bottom:8px; font-size:0.85rem; letter-spacing:0.05em;">Site web de vente groupée</p>
      <h1>Créer un compte</h1>

      <div class="role-toggle" role="tablist" aria-label="Choix du rôle">
        <button type="button" class="role-btn client" id="btn-client">Client</button>
        <button type="button" class="role-btn vendeur" id="btn-vendeur">Vendeur</button>
      </div>

      <section class="card client-card form-card" id="card-client" aria-labelledby="btn-client" aria-hidden="true">
        <div class="role-bar"></div>
        <center><h2 class="title-sm"> FORMULAIRE CLIENT </h2></center><br><br>
        <form action="signup.php" method="post" class="signup-form" id="form-client" autocomplete="off" novalidate>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES) ?>">
          <input type="hidden" name="role" value="client">

          <div class="grid">
            <div>
              <label class="client" for="nom_client">Nom</label>
              <input type="text" id="nom_client" name="nom" placeholder="Dupond" required>
            </div>

            <div>
              <label class="client" for="prenom_client">Prénom</label>
              <input type="text" id="prenom_client" name="prenom" placeholder="Camille" required>
            </div>
          </div>

          <label class="client" for="email_client">Email (identifiant de connexion)</label>
          <input type="email" id="email_client" name="email" placeholder="camille@example.com" required>

          <label class="client" for="adresse_client">Adresse</label>
          <input type="text" id="adresse_client" name="adresse" placeholder="64 rue Gay Lussac, 75005 PARIS" required>

          <label class="client" for="tel_client">Téléphone</label>
          <input type="text" id="tel_client" name="telephone" placeholder="07.06.05.04.03" required>

          <label class="client" for="adresse_facturation">Adresse de facturation</label>
          <input type="text" id="adresse_facturation" name="adresse_facturation" placeholder="10 rue Exemple, 75000 PARIS" required>

          <label class="client" for="adresse_livraison">Adresse de livraison</label>
          <input type="text" id="adresse_livraison" name="adresse_livraison" placeholder="20 avenue Exemple, 75000 PARIS" required>

          <div class="grid">
            <div>
              <label class="client" for="pwd_client">Mot de passe</label>
              <input type="password" id="pwd_client" name="password" minlength="6" placeholder="******" required>
            </div>

            <div>
              <label class="client" for="pwdc_client">Confirmer le mot de passe</label>
              <input type="password" id="pwdc_client" name="password_confirm" minlength="6" placeholder="******" required>
            </div>
          </div>

          <button class="submit" type="submit">Créer le compte client</button>
        </form>
      </section>

      <section class="card vendeur-card form-card" id="card-vendeur" aria-labelledby="btn-vendeur" aria-hidden="true">
        <div class="role-bar"></div>
        <center><h2 class="title-sm">FORMULAIRE VENDEUR</h2></center><br><br>
        <form action="signup.php" method="post" class="signup-form" id="form-vendeur" autocomplete="off" novalidate>
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES) ?>">
          <input type="hidden" name="role" value="vendeur">

          <div class="grid">
            <div>
              <label class="vendeur" for="nom_entreprise">Entreprise</label>
              <input type="text" id="nom_entreprise" name="nom_entreprise" placeholder="Carrefour" required>
            </div>

            <div>
              <label class="vendeur" for="siret">SIRET</label>
              <input type="text" id="siret" name="siret" placeholder="123 345 456 67890" required>
            </div>
          </div>

          <label class="vendeur" for="emailpro_vendeur">Email (identifiant de connexion)</label>
          <input type="email" id="emailpro_vendeur" name="emailpro" placeholder="carrefour@example.com" required>

          <label class="vendeur" for="adresse_entreprise">Adresse</label>
          <input type="text" id="adresse_entreprise" name="adresse" placeholder="12 rue Exemple, 69000 LYON" required>

          <label class="vendeur" for="tel_vendeur">Téléphone</label>
          <input type="text" id="tel_vendeur" name="telephone" placeholder="01.02.03.04.05" required>

          <div class="grid">
            <div>
              <label class="vendeur" for="pwd_vendeur">Mot de passe</label>
              <input type="password" id="pwd_vendeur" name="password" minlength="6" placeholder="******" required>
            </div>
            <div>
              <label class="vendeur" for="pwdc_vendeur">Confirmer le mot de passe</label>
              <input type="password" id="pwdc_vendeur" name="password_confirm" minlength="6" placeholder="******" required>
            </div>
          </div>

          <button class="submit" type="submit">Créer le compte vendeur</button>
        </form>
      </section>

      <p class="lead" style="margin-top:12px">Déjà inscrit ? <a href="login.php">Se connecter</a>
      <p class="lead" style="margin-top:12px">Admin ? <a href="admin/login.php">Se connecter avec le code</a></p>
      <p class="lead" style="margin-top:12px"><a href="index.html">← Revenir au départ</a></p>
    </div>
  </div>

  <script>
    let btnClient   = document.getElementById('btn-client');
    let btnVendeur  = document.getElementById('btn-vendeur');
    let cardClient  = document.getElementById('card-client');
    let cardVendeur = document.getElementById('card-vendeur');

    function setActive(role){
      let isClient = role === 'client';

      btnClient.classList.toggle('active',  isClient);
      btnVendeur.classList.toggle('active', !isClient);

      cardClient.classList.toggle('active',  isClient);
      cardVendeur.classList.toggle('active', !isClient);

      cardClient.setAttribute('aria-hidden', (!isClient).toString());
      cardVendeur.setAttribute('aria-hidden', (isClient).toString());

      const target = (isClient ? cardClient : cardVendeur).querySelector('input,select,textarea,button');
      if (target) target.focus({ preventScroll:false });
    }

    btnClient.addEventListener('click',  () => setActive('client'));
    btnVendeur.addEventListener('click', () => setActive('vendeur'));
  </script>
  
  <style>
    :root{
      --bg:#0d0d0d; --card:#161616; --text:#f2f2f2; --muted:#bfbfbf; --field:#0d0d0d; --border:#2a2a2a;
      --green:#22c55e; --green-2:#4ade80; --blue:#3b82f6; --blue-2:#60a5fa;
    }
    *{box-sizing:border-box}
    html,body{height:100%;margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:var(--text);
      background:radial-gradient(1200px 600px at 50% -10%, rgba(139,92,246,.08), transparent 50%),var(--bg)}
    .wrap{min-height:100%;display:flex;align-items:center;justify-content:center;padding:24px}
    .container{width:min(1200px,96vw)}
    h1{text-align:center;margin:0 0 14px}
    .lead{text-align:center;margin:0 0 22px;color:var(--muted)}

    /* Sélecteur rôle */
    .role-toggle{display:flex;justify-content:center;gap:8px;margin:0 auto 16px;max-width:540px;background:#0c0c0c;border:1px solid #262626;border-radius:12px;padding:6px}
    .role-btn{flex:1;padding:10px 12px;border-radius:10px;border:1px solid transparent;background:transparent;color:var(--muted);cursor:pointer;font-weight:700}
    .role-btn.active.client{background:linear-gradient(90deg,var(--green),var(--green-2));color:#001b0b;border-color:rgba(34,197,94,.5)}
    .role-btn.active.vendeur{background:linear-gradient(90deg,var(--blue),var(--blue-2));color:#001226;border-color:rgba(59,130,246,.5)}

    /* IMPORTANT : un seul visible à la fois */
    .form-card{display:none}
    .form-card.active{display:block}

    .card{border-radius:16px;padding:24px;background:linear-gradient(180deg, rgba(139,92,246,.06), transparent);
      border:1px solid rgba(139,92,246,.25);box-shadow:0 10px 30px rgba(0,0,0,.4), inset 0 1px 0 rgba(255,255,255,.03)}
    .role-bar{height:8px;border-radius:10px;margin:0 0 14px}
    .title-sm{margin:0 0 6px}
    .muted{color:var(--muted);margin:0 0 16px}

    .grid{display:grid;grid-template-columns:1fr 1fr;gap:14px}
    @media (max-width:560px){.grid{grid-template-columns:1fr}}

    label{display:block;margin-bottom:6px;font-size:14px;color:var(--muted)}
    input,select,textarea{width:100%;padding:12px;border-radius:10px;border:1px solid var(--border);background:var(--field);color:var(--text);margin-bottom:14px}
    input:focus,select:focus,textarea:focus{outline:none;border-color:currentColor;box-shadow:0 0 0 3px rgba(255,255,255,.05)}
    .fieldset{border:1px dashed rgba(255,255,255,.2);padding:14px;border-radius:12px;margin:8px 0}
    .fieldset legend{padding:0 8px;font-size:14px}

    .submit{width:100%;padding:12px;border:none;border-radius:10px;font-weight:800;letter-spacing:.6px;cursor:pointer}

    /* Client (vert) */
    .client-card{border-color:rgba(34,197,94,.35)}
    .client-card .role-bar{background:linear-gradient(90deg,var(--green),var(--green-2))}
    .client-card h2,.client-card .fieldset legend,label.client{color:var(--green)}
    .client-card input:focus,.client-card select:focus,.client-card textarea:focus{border-color:rgba(34,197,94,.7);box-shadow:0 0 0 3px rgba(34,197,94,.22)}
    .client-card .submit{background:linear-gradient(90deg,var(--green),var(--green-2));color:#001b0b}

    /* Vendeur (bleu) */
    .vendeur-card{border-color:rgba(59,130,246,.35)}
    .vendeur-card .role-bar{background:linear-gradient(90deg,var(--blue),var(--blue-2))}
    .vendeur-card h2,.vendeur-card .fieldset legend,label.vendeur{color:var(--blue)}
    .vendeur-card input:focus,.vendeur-card select:focus,.vendeur-card textarea:focus{border-color:rgba(59,130,246,.7);box-shadow:0 0 0 3px rgba(59,130,246,.22)}
    .vendeur-card .submit{background:linear-gradient(90deg,var(--blue),var(--blue-2));color:#001226}

    a{color:#a78bfa;text-decoration:none}
    a:hover{text-decoration:underline}
  </style>
</body>
</html>
