<?php
/* Gouyerian Tech : diagnostic de la télécommande (phase 0), appelé par l'action GitHub « Maison : diagnostic ».
   Protégé par un jeton à usage unique déposé par SFTP dans /prive (maison-diag-token), comme api/diag.php.
   Ne renvoie ni nom, ni adresse, ni identifiant : seulement des résultats oui/non. */
declare(strict_types=1);
require __DIR__ . '/_maison.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail('Méthode non autorisée.', 405);
if (!maison_jeton_diag()) fail('Accès refusé.', 403);
out(['ok' => true, 'hebergement' => maison_rapport_hebergement()]);
