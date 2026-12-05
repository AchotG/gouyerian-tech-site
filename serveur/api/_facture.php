<?php
/* Gouyerian Tech : facture acquittée remise au client quand l'appareil est rendu.
   - Numéro unique et chronologique par année (F-2026-0001…), attribué une seule fois.
   - Le contenu est figé au moment de la remise (copie JSON dans gt_reparations.facture) : la facture ne change plus ensuite.
   - Le PDF est fabriqué à la demande à partir de cette copie, sans bibliothèque externe (polices standard Helvetica). */
declare(strict_types=1);

const MODES_PAIEMENT = [
  'especes'  => 'Espèces',
  'cb'       => 'Carte bancaire',
  'sumup'    => 'Paiement en ligne (carte bancaire)',
  'virement' => 'Virement bancaire',
  'cheque'   => 'Chèque',
  'gratuit'  => 'Aucun paiement (sous garantie ou geste commercial)',
];

const VENDEUR = [
  'nom'     => 'GOUYERIAN TECH',
  'titulaire' => 'Achot Gouyerian, entrepreneur individuel (EI)',
  'adresse' => '1 route de Segonzac, 16130 Saint-Fort-sur-le-Né',
  'siret'   => '98489954200026',
  'tel'     => '06 05 79 48 94',
  'mail'    => 'contact@gouyerian-tech.fr',
  'site'    => 'gouyerian-tech.fr',
];

/* Crée la facture d'une réparation rendue (une seule fois) et renvoie sa copie figée */
function creer_facture(array $r, string $mode, float $montant): array {
  if (!empty($r['facture'])) return json_decode((string)$r['facture'], true) ?: [];
  if (!isset(MODES_PAIEMENT[$mode])) fail('Choisissez le mode de paiement.');
  if ($mode === 'gratuit') $montant = 0.0;
  if ($montant < 0 || $montant > 100000) fail('Montant payé invalide.');
  $pdo = db();
  $an = date('Y');
  $pdo->beginTransaction();
  try {
    $n = (int)meta("facture_$an", '0') + 1;
    meta_set("facture_$an", (string)$n);
    $num = sprintf('F-%s-%04d', $an, $n);
    /* lignes : le détail des travaux s'il correspond au montant payé, sinon une ligne unique */
    $tv = json_decode((string)($r['travaux'] ?? ''), true) ?: [];
    $lignes = [];
    foreach ($tv as $x) $lignes[] = ['l' => (string)$x['l'], 'p' => round((float)$x['p'], 2)];
    if (!$lignes || abs(array_sum(array_column($lignes, 'p')) - $montant) > 0.009)
      $lignes = [['l' => 'Réparation : ' . trim((string)$r['appareil']) . (trim((string)$r['panne']) !== '' ? ' (' . mb_substr(preg_split('/\R/', trim((string)$r['panne']))[0], 0, 80) . ')' : ''), 'p' => round($montant, 2)]];
    $fin = fin_garantie($r);
    $f = [
      'num' => $num, 'le' => now(), 'reparation' => $r['numero'], 'appareil' => $r['appareil'],
      'client' => ['nom' => $r['nom'], 'adresse' => adresse_reparation((int)$r['id']), 'telephone' => $r['telephone'], 'email' => $r['email']],
      'depose_le' => $r['cree_le'], 'lignes' => $lignes, 'total' => round($montant, 2),
      'mode' => $mode, 'mode_lib' => MODES_PAIEMENT[$mode],
      'garantie_mois' => (int)$r['garantie_mois'], 'garantie_fin' => $fin,
    ];
    $pdo->prepare('UPDATE gt_reparations SET facture_num = ?, facture = ?, paiement_mode = ? WHERE id = ?')
      ->execute([$num, json_encode($f, JSON_UNESCAPED_UNICODE), $mode, $r['id']]);
    $pdo->prepare('INSERT INTO gt_factures (num, le, reparation_id, numero_rep, email, total, mode, data) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
      ->execute([$num, $f['le'], (int)$r['id'], (string)$r['numero'], strtolower((string)$r['email']), $f['total'], $mode, json_encode($f, JSON_UNESCAPED_UNICODE)]);
    $pdo->commit();
  } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
  return $f;
}

function facture_de(array $r): ?array {
  if (empty($r['facture'])) return null;
  return json_decode((string)$r['facture'], true) ?: null;
}
/* Facture lue dans le registre (fonctionne aussi après l'effacement de la fiche de réparation) */
function facture_registre(string $numero_rep, string $email = '', int $rid = 0): ?array {
  $q = db()->prepare('SELECT data FROM gt_factures WHERE numero_rep = ?' . ($email !== '' ? ' AND email = ?' : '') . ($rid ? ' AND reparation_id = ?' : '') . ' ORDER BY le DESC LIMIT 1');
  $q->execute(array_merge([$numero_rep], $email !== '' ? [strtolower($email)] : [], $rid ? [$rid] : []));
  $d = $q->fetchColumn();
  return $d ? (json_decode((string)$d, true) ?: null) : null;
}

function date_fr(string $d): string { return $d !== '' ? date('d/m/Y', strtotime($d)) : ''; }

/* ---------- PDF (A4, Helvetica, texte en Windows-1252) ---------- */
function pdf_txt(string $s): string {
  $s = str_replace(["\u{202F}", "\u{00A0}"], ' ', $s);
  $s = (string)iconv('UTF-8', 'CP1252//TRANSLIT', $s);
  return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $s);
}
function pdf_larg(string $s, float $taille, bool $gras = false): float {
  static $w = null;
  if ($w === null) {
    $w = array_combine(range(32, 126), [278,278,355,556,556,889,667,191,333,333,389,584,278,333,278,278,556,556,556,556,556,556,556,556,556,556,278,278,584,584,584,556,1015,667,667,722,722,667,611,778,722,278,500,667,556,833,722,778,667,778,722,667,611,722,667,944,667,667,611,278,278,278,469,556,333,556,556,500,556,556,278,556,556,222,222,500,222,833,556,556,556,556,333,500,278,556,500,722,500,500,500,334,260,334,584]);
  }
  $s = (string)iconv('UTF-8', 'CP1252//TRANSLIT', $s); $t = 0;
  for ($i = 0, $n = strlen($s); $i < $n; $i++) { $c = ord($s[$i]); $t += $w[$c] ?? ($c >= 192 ? 560 : 556); }
  return $t * $taille / 1000 * ($gras ? 1.06 : 1);
}
/* Coupe un texte en lignes qui tiennent dans $max points */
function pdf_couper(string $s, float $taille, float $max, bool $gras = false): array {
  $out = []; $l = '';
  foreach (preg_split('/\s+/u', trim($s)) ?: [] as $mot) {
    /* mot plus large que la colonne (e-mail, nom composé…) : coupé au caractère */
    while (pdf_larg($mot, $taille, $gras) > $max && mb_strlen($mot) > 1) {
      if ($l !== '') { $out[] = $l; $l = ''; }
      $k = mb_strlen($mot) - 1;
      while ($k > 1 && pdf_larg(mb_substr($mot, 0, $k), $taille, $gras) > $max) $k--;
      $out[] = mb_substr($mot, 0, $k); $mot = mb_substr($mot, $k);
    }
    $essai = $l === '' ? $mot : "$l $mot";
    if ($l !== '' && pdf_larg($essai, $taille, $gras) > $max) { $out[] = $l; $l = $mot; } else $l = $essai;
  }
  if ($l !== '') $out[] = $l;
  return $out ?: [''];
}

function facture_pdf(array $f): string {
  $ops = [];
  $txt = function (float $x, float $y, string $s, float $t = 10, bool $g = false, string $coul = '0.10 0.13 0.20', string $align = 'g') use (&$ops) {
    if ($align === 'd') $x -= pdf_larg($s, $t, $g);
    elseif ($align === 'c') $x -= pdf_larg($s, $t, $g) / 2;
    $ops[] = sprintf('BT %s rg /%s %.1f Tf %.2f %.2f Td (%s) Tj ET', $coul, $g ? 'F2' : 'F1', $t, $x, $y, pdf_txt($s));
  };
  $rect = function (float $x, float $y, float $w, float $h, string $coul) use (&$ops) { $ops[] = sprintf('%s rg %.2f %.2f %.2f %.2f re f', $coul, $x, $y, $w, $h); };
  $trait = function (float $x1, float $y, float $x2, string $coul = '0.85 0.88 0.93', float $ep = 0.8) use (&$ops) { $ops[] = sprintf('%s RG %.2f w %.2f %.2f m %.2f %.2f l S', $coul, $ep, $x1, $y, $x2, $y); };
  $eur = fn(float $n) => str_replace(',00', '', number_format($n, 2, ',', ' ')) . ' €';
  $V = VENDEUR; $gris = '0.36 0.40 0.47'; $bleu = '0.15 0.39 0.92'; $G = 50; $D = 545;
  $pages = []; $y = 0;
  /* nouvelle page si le bloc de hauteur $h ne tient plus au-dessus du pied de page */
  $place = function (float $h) use (&$ops, &$pages, &$y, $txt, $trait, $f, $G, $D, $gris) {
    if ($y - $h >= 90) return;
    $pages[] = $ops; $ops = [];
    $txt($G, 800, 'GOUYERIAN TECH', 11, true);
    $txt($D, 800, 'Facture N° ' . $f['num'] . ' (suite)', 10, false, $gris, 'd');
    $trait($G, 790, $D);
    $y = 765;
  };

  /* bandeau */
  $rect(0, 772, 595, 70, '0.04 0.08 0.15');
  $txt($G, 806, $V['nom'], 20, true, '1 1 1');
  $txt($G, 788, 'Réparation informatique, téléphones, tablettes et consoles', 9.5, false, '0.75 0.80 0.88');
  $txt($D, 806, 'FACTURE', 18, true, '1 1 1', 'd');
  $txt($D, 788, 'N° ' . $f['num'], 10, false, '0.75 0.80 0.88', 'd');

  /* vendeur / client */
  $y = 740;
  $txt($G, $y, 'ÉMETTEUR', 8, true, $gris);
  $txt(320, $y, 'CLIENT', 8, true, $gris);
  $y -= 16;
  $gauche = [[$V['nom'], true], [$V['titulaire'], false], [$V['adresse'], false], ['SIRET : ' . $V['siret'], false], [$V['tel'] . ' · ' . $V['mail'], false]];
  $c = $f['client'];
  $droite = [];
  foreach (pdf_couper((string)($c['nom'] ?: 'Client'), 10, 225, true) as $l) $droite[] = [$l, true];
  foreach (['adresse', 'telephone', 'email'] as $k) if ((string)$c[$k] !== '') foreach (pdf_couper((string)$c[$k], 10, 225) as $l) if ($l !== '') $droite[] = [$l, false];
  for ($i = 0, $n = max(count($gauche), count($droite)); $i < $n; $i++, $y -= 14) {
    if (isset($gauche[$i])) $txt($G, $y, $gauche[$i][0], 10, $gauche[$i][1]);
    if (isset($droite[$i])) $txt(320, $y, $droite[$i][0], 10, $droite[$i][1]);
  }

  /* références */
  $y -= 10;
  $rect($G, $y - 34, $D - $G, 44, '0.95 0.96 0.98');
  $refs = [['Date de facture', date_fr($f['le'])], ['Réparation', $f['reparation']], ['Appareil', $f['appareil']], ['Déposé le', date_fr((string)$f['depose_le'])]];
  $x = $G + 12;
  foreach ($refs as [$k, $v]) {
    $txt($x, $y - 6, mb_strtoupper($k), 7.5, true, $gris);
    $v2 = $v; while (pdf_larg($v2, 10, true) > 112 && mb_strlen($v2) > 4) $v2 = mb_substr($v2, 0, -2) . '…';
    $txt($x, $y - 22, $v2, 10, true);
    $x += 124;
  }
  $y -= 64;

  /* lignes */
  $txt($G, $y, 'DÉSIGNATION', 8, true, $gris);
  $txt($D, $y, 'MONTANT', 8, true, $gris, 'd');
  $y -= 8; $trait($G, $y, $D, '0.10 0.13 0.20', 1);
  foreach ($f['lignes'] as $l) {
    $ls = pdf_couper((string)$l['l'], 10.5, 370);
    $place(26 + 14 * (count($ls) - 1));
    $y -= 18;
    $txt($G, $y, $ls[0], 10.5);
    $txt($D, $y, $eur((float)$l['p']), 10.5, false, '0.10 0.13 0.20', 'd');
    for ($i = 1; $i < count($ls); $i++) { $y -= 14; $txt($G, $y, $ls[$i], 10.5); }
    $y -= 8; $trait($G, $y, $D);
  }
  $place(50);
  $y -= 26;
  $txt(360, $y, 'Total', 12, true);
  $txt($D, $y, $eur((float)$f['total']), 14, true, '0.10 0.13 0.20', 'd');
  $y -= 16;
  $txt($D, $y, 'TVA non applicable, art. 293 B du CGI', 8.5, false, $gris, 'd');

  /* paiement */
  $place(84);
  $y -= 36;
  $rect($G, $y - 44, $D - $G, 56, '0.92 0.97 0.93');
  $paye = $f['mode'] === 'gratuit';
  $txt($G + 14, $y - 6, $paye ? 'AUCUN MONTANT À PAYER' : 'FACTURE ACQUITTÉE', 9, true, '0.09 0.50 0.24');
  $txt($G + 14, $y - 24, ($paye ? 'Règlement : ' : 'Payée le ' . date_fr($f['le']) . ' · mode de paiement : ') . ($paye ? $f['mode_lib'] : mb_strtolower(mb_substr($f['mode_lib'], 0, 1)) . mb_substr($f['mode_lib'], 1)), 10.5);
  $txt($G + 14, $y - 38, $paye ? 'Montant : 0 €' : 'Montant réglé : ' . $eur((float)$f['total']), 10.5, true);
  $y -= 76;

  /* garantie */
  $m = (int)$f['garantie_mois'];
  $gar = $m > 0
    ? "Cette réparation est garantie $m mois" . ($f['garantie_fin'] ? ', jusqu’au ' . date_fr($f['garantie_fin']) : '') . ' (pièce remplacée et main-d’œuvre). La garantie ne couvre pas la casse, l’oxydation, une nouvelle chute ou une intervention extérieure.'
    : 'Cette intervention n’est pas couverte par une garantie.';
  $gl = pdf_couper($gar, 10, $D - $G);
  $nl = pdf_couper('Gardez cette facture : elle vous sera demandée en cas de retour sous garantie. Votre garantie est aussi visible dans votre espace client sur ' . $V['site'] . '.', 9, $D - $G);
  $place(20 + 14 * count($gl) + 4 + 12 * count($nl));
  $txt($G, $y, 'GARANTIE', 8, true, $gris);
  $y -= 16;
  foreach ($gl as $l) { $txt($G, $y, $l, 10); $y -= 14; }
  $y -= 4;
  foreach ($nl as $l) { $txt($G, $y, $l, 9, false, $gris); $y -= 12; }

  /* pied de page sur chaque page, puis assemblage du fichier PDF */
  $pages[] = $ops; $np = count($pages);
  $objs = ['<< /Type /Catalog /Pages 2 0 R >>', '', '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>', '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>'];
  $kids = [];
  foreach ($pages as $i => $po) {
    $ops = $po;
    $trait($G, 70, $D);
    $txt(297.5, 54, 'Merci de votre confiance !', 10, true, $bleu, 'c');
    $txt(297.5, 40, $V['nom'] . ' · ' . $V['titulaire'] . ' · SIRET ' . $V['siret'], 7.5, false, $gris, 'c');
    $txt(297.5, 29, $V['adresse'] . ' · ' . $V['tel'] . ' · ' . $V['mail'] . ' · ' . $V['site'], 7.5, false, $gris, 'c');
    if ($np > 1) $txt($D, 54, 'Page ' . ($i + 1) . '/' . $np, 7.5, false, $gris, 'd');
    $flux = implode("\n", $ops);
    $n = count($objs) + 1; $kids[] = "$n 0 R";
    $objs[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($n + 1) . ' 0 R >>';
    $objs[] = '<< /Length ' . strlen($flux) . " >>\nstream\n" . $flux . "\nendstream";
  }
  $objs[1] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $np . ' >>';
  $objs[] = '<< /Title (' . pdf_txt('Facture ' . $f['num']) . ') /Author (' . pdf_txt($V['nom']) . ') /CreationDate (D:' . date('YmdHis', strtotime($f['le'])) . ') >>';
  $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n"; $pos = [];
  foreach ($objs as $i => $o) { $pos[] = strlen($pdf); $pdf .= ($i + 1) . " 0 obj\n$o\nendobj\n"; }
  $xref = strlen($pdf);
  $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
  foreach ($pos as $p) $pdf .= sprintf("%010d 00000 n \n", $p);
  $pdf .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R /Info " . count($objs) . " 0 R >>\nstartxref\n$xref\n%%EOF\n";
  return $pdf;
}

/* Envoie le PDF au navigateur */
function envoyer_facture(array $f, bool $telecharger = false): void {
  $pdf = facture_pdf($f);
  header('Content-Type: application/pdf');
  header('Content-Length: ' . strlen($pdf));
  header('Content-Disposition: ' . ($telecharger ? 'attachment' : 'inline') . '; filename="Facture-' . $f['num'] . '.pdf"');
  header('Cache-Control: private, no-store');
  header('X-Content-Type-Options: nosniff');
  echo $pdf; exit;
}
