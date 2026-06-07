<?php
require_once __DIR__.'/config.php';
session_start();

$stmt = pdo()->query("SELECT id_facture, date_facture, pdf_facture FROM facture ORDER BY date_facture DESC");
$factures = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <title>Mes Factures</title>
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <style>
    :root{
      --bg:#0b0b0c;
      --card:#121214;
      --muted:#a3a3a3;
      --text:#f5f5f5;
      --border:#222326;
      --primary:#dc2626;        /* rouge principal */
      --primary-700:#b91c1c;    /* hover */
      --primary-950:#3f0a0a;    /* léger fond */
      --accent:#ef4444;
      --success:#16a34a;
    }
    *{box-sizing:border-box}
    html{scroll-behavior:smooth}
    body{margin:0;background:var(--bg);color:var(--text);font-family:system-ui,-apple-system,Segoe UI,Roboto,Arial,sans-serif;line-height:1.6}
    .wrap{max-width:1100px;margin:0 auto;padding:24px}
    .topbar{
      background:linear-gradient(180deg, #17171a, #121214);
      border-bottom:1px solid var(--border);
      position:sticky;top:0;z-index:10;
    }
    .topbar .inner{max-width:1100px;margin:0 auto;padding:16px 24px;display:flex;align-items:center;justify-content:space-between;gap:12px}
    .brand{display:flex;align-items:center;gap:10px;font-weight:700;letter-spacing:.2px}
    .badge{
      padding:4px 10px;border:1px solid #2a2a2d;border-radius:999px;font-size:.85rem;color:var(--muted)
    }

    .card{
      background:var(--card);
      border:1px solid var(--border);
      border-radius:16px;
      box-shadow:0 10px 30px rgba(0,0,0,.35);
    }
    .card-header{
      padding:18px 20px;border-bottom:1px solid var(--border);
      display:flex;align-items:center;justify-content:space-between;gap:12px
    }
    .card-header h1{
      margin:0;font-size:1.25rem;color:#fff;display:flex;align-items:center;gap:10px
    }
    .pill{
      display:inline-flex;align-items:center;gap:8px;
      background:linear-gradient(180deg, rgba(220,38,38,.12), rgba(220,38,38,.06));
      border:1px solid rgba(220,38,38,.35);
      color:#fff;padding:6px 12px;border-radius:999px;font-size:.9rem
    }
    .card-body{padding:16px 20px}

    /* Table */
    .table-wrap{overflow:auto;border-radius:12px;border:1px solid var(--border)}
    table{width:100%;border-collapse:separate;border-spacing:0;min-width:680px}
    thead th{
      position:sticky;top:0;z-index:1;
      background:#16161a;border-bottom:1px solid var(--border);
      color:var(--muted);text-align:left;font-weight:600;font-size:.9rem;
      padding:12px 14px;
    }
    tbody td{
      padding:14px;border-bottom:1px solid #1f2023;vertical-align:middle;
    }
    tbody tr{
      transition:background .18s ease, transform .05s ease;
    }
    tbody tr:hover{
      background:rgba(220,38,38,.06);
    }
    tbody tr:nth-child(2n){
      background:rgba(255,255,255,.01);
    }

    /* Boutons */
    .btn{
      display:inline-flex;align-items:center;gap:8px;
      padding:10px 14px;border-radius:10px;border:1px solid rgba(255,255,255,.08);
      text-decoration:none;font-weight:600;color:#fff;background:var(--primary);
      box-shadow:0 8px 18px rgba(220,38,38,.25);
      transition:transform .06s ease, background .18s ease, box-shadow .2s ease;
      white-space:nowrap
    }
    .btn:hover{background:var(--primary-700);transform:translateY(-1px);box-shadow:0 12px 24px rgba(220,38,38,.3)}
    .btn.ghost{
      background:transparent;border-color:#2a2a2d;color:#fff;box-shadow:none
    }
    .btn.ghost:hover{background:rgba(220,38,38,.1);border-color:rgba(220,38,38,.4)}
    .btn.small{padding:8px 12px;font-size:.95rem;border-radius:9px}

    .empty{
      padding:24px;border:1px dashed #303136;border-radius:14px;text-align:center;color:var(--muted);
      background:linear-gradient(180deg, rgba(220,38,38,.05), rgba(255,255,255,0));
    }
    .meta{color:var(--muted);font-size:.95rem}

    /* Responsive */
    @media (max-width:760px){
      .card-header h1{font-size:1.05rem}
      .badge{display:none}
      .wrap{padding:16px}
      .btn.small{font-size:.9rem}
    }
  </style>
</head>
<body>
  <header class="topbar">
    <div class="inner">
      <div class="brand">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" aria-hidden="true">
          <circle cx="12" cy="12" r="10" stroke="rgba(239,68,68,.9)" stroke-width="2"/>
          <path d="M7 13l3 3 7-7" stroke="rgba(239,68,68,.9)" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
        <span>Mes factures</span>
      </div>
      <span class="badge"><?= count($factures) ?> facture<?= count($factures)>1?'s':'' ?></span>
    </div>
  </header>

  <main class="wrap">
    <section class="card">
      <div class="card-header">
        <h1>
          <span class="pill">📄 Historique des factures</span>
        </h1>
        <a class="btn small ghost" href="dclient.php">← Retour au dashboard</a>
      </div>
      <div class="card-body">
        <?php if (empty($factures)): ?>
          <div class="empty">
            Aucune facture pour le moment. Vos factures apparaitront ici après un achat.
          </div>
        <?php else: ?>
          <div class="table-wrap">
            <table>
              <thead>
                <tr>
                  <th style="width:110px">ID</th>
                  <th>Date</th>
                  <th style="width:180px">Télécharger</th>
                </tr>
              </thead>
              <tbody>
              <?php foreach ($factures as $f): ?>
                <tr>
                  <td>#<?= (int)$f['id_facture'] ?></td>
                  <td class="meta"><?= htmlspecialchars($f['date_facture']) ?></td>
                  <td>
                    <a class="btn small" href="factures/<?= htmlspecialchars($f['pdf_facture']) ?>" target="_blank" rel="noopener">
                      📥 Télécharger
                    </a>
                  </td>
                </tr>
              <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </section>
  </main>
</body>
</html>
