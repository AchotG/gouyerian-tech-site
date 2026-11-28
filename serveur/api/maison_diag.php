<?php
/* Gouyerian Tech : diagnostic de la télécommande (phase 0), appelé par l'action GitHub « Maison : diagnostic ».
   Protégé par un jeton à usage unique déposé par SFTP dans /prive (maison-diag-token), comme api/diag.php.
   Ne renvoie ni nom, ni adresse, ni identifiant : seulement des résultats oui/non. */
declare(strict_types=1);
require __DIR__ . '/_maison.php';
require __DIR__ . '/_maison_verisure.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Méthode non autorisée.', 405);
if (!maison_jeton_diag()) fail('Accès refusé.', 403);
$in = json_decode((string)file_get_contents('php://input'), true);
$action = is_array($in) && is_string($in['action'] ?? null) ? $in['action'] : 'hebergement';
if ($action === 'verisure') out(['ok' => true, 'verisure' => verisure_login()]);
if ($action === 'verisure_sms') out(['ok' => true, 'verisure' => verisure_appairage_demander()]);
if ($action === 'verisure_code') out(['ok' => true, 'verisure' => verisure_appairage_valider(is_string($in['code'] ?? null) ? $in['code'] : '')]);
if ($action === 'verisure_etat') out(['ok' => true, 'verisure' => verisure_lire_etat()]);
out(['ok' => true, 'hebergement' => maison_rapport_hebergement()]);
