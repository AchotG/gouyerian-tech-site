<?php
/* Gouyerian Tech : télécommande de la maison (alarme Verisure, clims Gree+), logique commune sans réseau.
   Ce fichier n'affiche rien et ne s'ouvre pas directement (voir api/.htaccess).
   Les identifiants ne sont jamais dans le dépôt : ils sont écrits au déploiement dans /prive/maison-config.php. */
declare(strict_types=1);
require_once __DIR__ . '/_lib.php';

/* Configuration de la télécommande (hors du site) ; tableau vide si elle n'existe pas encore. */
function maison_cfg(): array {
  $f = prive_dir() . '/maison-config.php';
  if (!is_file($f)) return [];
  $c = require $f;
  return is_array($c) ? $c : [];
}

/* Jeton à usage unique déposé par SFTP (/prive/maison-diag-token), valable 10 minutes, effacé dès le premier essai. */
function maison_jeton_diag(): bool {
  $f = prive_dir() . '/maison-diag-token';
  $jeton = is_file($f) ? trim((string)file_get_contents($f)) : '';
  $age = is_file($f) ? time() - (int)filemtime($f) : 9999;
  if (is_file($f)) @unlink($f);
  return $jeton !== '' && $age <= 600 && hash_equals($jeton, (string)($_SERVER['HTTP_X_DIAG'] ?? ''));
}

/* Rapport de la phase 0 sur ce que l'hébergement permet. Ne contient jamais d'identifiant : seulement des oui/non. */
function maison_rapport_hebergement(bool $reseau = true): array {
  $c = maison_cfg();
  $r = [
    'php' => PHP_VERSION,
    'extensions' => ['curl' => extension_loaded('curl'), 'openssl' => extension_loaded('openssl'),
                     'sockets' => extension_loaded('sockets'), 'pdo_mysql' => extension_loaded('pdo_mysql')],
    'allow_url_fopen' => (bool)ini_get('allow_url_fopen'),
    'config' => ['presente' => $c !== [],
                 'verisure' => !empty($c['verisure_user']) && !empty($c['verisure_pass']),
                 'gree' => !empty($c['gree_user']) && !empty($c['gree_pass']),
                 'page' => !empty($c['maison_page_hash']), 'code' => !empty($c['maison_code_hash'])],
  ];
  $dsn = cfg()['dsn'] ?? '';
  try { new PDO($dsn, cfg()['db_user'] ?? null, cfg()['db_pass'] ?? null); $r['mysql'] = true; }
  catch (Throwable $e) { $r['mysql'] = false; }
  if ($reseau && function_exists('curl_init')) {
    $ch = curl_init('https://example.org/');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => true, CURLOPT_TIMEOUT => 8]);
    curl_exec($ch);
    $r['https_sortant'] = curl_errno($ch) === 0 && curl_getinfo($ch, CURLINFO_HTTP_CODE) >= 200;
    curl_close($ch);
  } else {
    $r['https_sortant'] = null;
  }
  return $r;
}
