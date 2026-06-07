<?php
declare(strict_types=1);
session_start();

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/fpdf/fpdf.php';

// ---------- 1) Sécurité / session ----------
if (empty($_SESSION['user'])) {
    http_response_code(403);
    echo "<h1>403</h1><p>Veuillez vous connecter pour payer.</p>";
    exit;
}

$user   = $_SESSION['user'];
$idUser = (int)($user['id'] ?? 0);
if ($idUser <= 0) {
    http_response_code(400);
    echo "<h1>Erreur</h1><p>Identifiant utilisateur invalide.</p>";
    exit;
}

// ---------- 2) Panier ----------
$panier = $_SESSION['panier'] ?? [];
if (!$panier || !is_array($panier)) {
    echo "<h1>Panier vide</h1><p>Aucun produit à payer.</p>";
    exit;
}

// Nettoyage/validation des lignes + total
$total = 0.0;
$lignes = [];
foreach ($panier as $row) {
    $idProduit = (int)($row['id'] ?? 0);
    $nom       = (string)($row['nom'] ?? '');
    $prix      = (float)($row['prix'] ?? 0);
    $quantite  = (int)($row['quantite'] ?? 0);

    if ($idProduit <= 0 || $nom === '' || $prix < 0 || $quantite <= 0) {
        continue; // On ignore les lignes invalides
    }

    $sousTotal = $prix * $quantite;
    $total    += $sousTotal;

    $lignes[] = [
        'id'        => $idProduit,
        'nom'       => $nom,
        'prix'      => $prix,
        'quantite'  => $quantite,
        'sousTotal' => $sousTotal,
    ];
}

if ($total <= 0 || empty($lignes)) {
    echo "<h1>Panier vide</h1><p>Aucun produit valide à payer.</p>";
    exit;
}

// ---------- 3) Génération PDF (FPDF) ----------
$toLatin1 = static function ($s) {
    return is_string($s) ? iconv('UTF-8', 'ISO-8859-1//TRANSLIT', $s) : $s;
};

$client = (string)($user['username'] ?? ($user['email'] ?? ''));

$facturesDir = __DIR__ . '/factures';
if (!is_dir($facturesDir)) {
    mkdir($facturesDir, 0775, true);
}

// Création du PDF
$pdf = new FPDF();
$pdf->AddPage();

$pdf->SetFont('Arial','B',16);
$pdf->Cell(0,10,$toLatin1('Facture - Achats groupés'),0,1,'C');

$pdf->SetFont('Arial','',12);
$pdf->Cell(0,8,$toLatin1('Client : ' . $client),0,1);
$pdf->Cell(0,8,$toLatin1('Date : ' . date('d/m/Y H:i')),0,1);
$pdf->Ln(4);

$pdf->SetFont('Arial','B',12);
$pdf->Cell(90,10,$toLatin1('Produit'),1);
$pdf->Cell(30,10,$toLatin1('Prix'),1);
$pdf->Cell(20,10,$toLatin1('Qté'),1);
$pdf->Cell(50,10,$toLatin1('Sous-total'),1,1);

$pdf->SetFont('Arial','',12);
foreach ($lignes as $li) {
    $pdf->Cell(90,10,$toLatin1($li['nom']),1);
    $pdf->Cell(30,10,number_format($li['prix'],2,',',' ') . $toLatin1(' €'),1,0,'R');
    $pdf->Cell(20,10,(string)$li['quantite'],1,0,'C');
    $pdf->Cell(50,10,number_format($li['sousTotal'],2,',',' ') . $toLatin1(' €'),1,1,'R');
}

$pdf->SetFont('Arial','B',12);
$pdf->Cell(140,10,$toLatin1('TOTAL'),1);
$pdf->Cell(50,10,number_format($total,2,',',' ') . $toLatin1(' €'),1,1,'R');

// Sauvegarde
$factureFile = 'facture_' . time() . '_' . $idUser . '.pdf';
$facturePath = $facturesDir . '/' . $factureFile;
$pdf->Output('F', $facturePath);

// ---------- 4) Enregistrement DB ----------
try {
    foreach ($lignes as $li) {
        $stmt = pdo()->prepare("
            INSERT INTO facture (
                date_facture, id_user, id_produit, id_prevente, quantite, montant, pdf_facture, created_AT
            ) VALUES (
                NOW(), :id_user, :id_produit, NULL, :quantite, :montant, :pdf, NOW()
            )
        ");

        $stmt->execute([
            ':id_user'    => $idUser,
            ':id_produit' => $li['id'],
            ':quantite'   => $li['quantite'],
            ':montant'    => $li['sousTotal'],
            ':pdf'        => $factureFile
        ]);
    }
} catch (Throwable $e) {
    if (file_exists($facturePath)) {
        @unlink($facturePath);
    }
    http_response_code(500);
    echo "<h1>Erreur base de données</h1><p>" . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . "</p>";
    exit;
}

// ---------- 5) Fin ----------
unset($_SESSION['panier']);
header('Location: factures.php?ok=1');
exit;
