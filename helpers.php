<?php

function is_gestionnaire(): bool {
    return !empty($_SESSION['user']) && (($_SESSION['user']['role'] ?? '') === 'gestionnaire');
}

function require_role(array $roles, string $onError = '403'): void {
    if (empty($_SESSION['user']) || !in_array($_SESSION['user']['role'] ?? '', $roles, true)) {
        http_response_code(403);
        if ($onError === '403') {
            echo "<h1>403</h1><p>Accès interdit.</p>";
        } else {
            header("Location: ".$onError);
        }
        exit;
    }
}

function generate_facture_pdf(array $prod, array $user, string $pdfPath): void {
    require_once __DIR__ . '/fpdf/fpdf.php'; // si tu utilises Composer avec FPDF
    $pdf = new FPDF();
    $pdf->AddPage();
    $pdf->SetFont('Arial','B',16);

    // Titre
    $pdf->Cell(0,10,'FACTURE',0,1,'C');

    $pdf->SetFont('Arial','',12);
    $pdf->Ln(5);

    // Infos client
    $pdf->Cell(0,10,'Client : '.($user['username'] ?? $user['email'] ?? 'inconnu'),0,1);
    $pdf->Cell(0,10,'Date : '.date('d/m/Y H:i'),0,1);

    $pdf->Ln(5);

    // Produit ou prévente
    $nomProduit = $prod['nom'] ?? ($prod['nom_produit'] ?? 'Produit');
    $prix       = $prod['prix'] ?? ($prod['prix_prevente'] ?? 0);

    $pdf->Cell(0,10,'Produit : '.$nomProduit,0,1);
    $pdf->Cell(0,10,'Montant : '.number_format((float)$prix,2,',',' ').' EUR',0,1);

    // Sauvegarde du fichier
    if (!is_dir(dirname($pdfPath))) {
        mkdir(dirname($pdfPath),0777,true);
    }
    $pdf->Output('F', $pdfPath);
}
