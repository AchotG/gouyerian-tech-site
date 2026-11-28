<?php
/* Tests de la télécommande maison (php outils/test_maison.php [filtre]).
   Aucun framework : chaque test lève une exception s'il échoue. */
declare(strict_types=1);
error_reporting(E_ALL);

$api = dirname(__DIR__) . '/serveur/api';
$tmp = sys_get_temp_dir() . '/maison-test-' . getmypid();
@mkdir($tmp, 0700, true);
file_put_contents($tmp . '/gt-config.php', "<?php\nreturn [];\n");
putenv('GT_CONFIG=' . $tmp . '/gt-config.php');
require $api . '/_lib.php';
if (is_file($api . '/_maison.php')) require $api . '/_maison.php';
if (is_file($api . '/_maison_verisure.php')) require $api . '/_maison_verisure.php';

$TESTS = [];
function t(string $nom, callable $f): void { $GLOBALS['TESTS'][$nom] = $f; }
function verifie(bool $ok, string $msg): void { if (!$ok) throw new RuntimeException($msg); }

t('test_cfg_absente_renvoie_tableau_vide', function () use ($tmp) {
  verifie(function_exists('maison_cfg'), 'maison_cfg() n’existe pas');
  @unlink($tmp . '/maison-config.php');
  verifie(maison_cfg() === [], 'sans fichier, maison_cfg() doit renvoyer []');
  file_put_contents($tmp . '/maison-config.php', "<?php\nreturn ['verisure_user' => 'x'];\n");
  verifie((maison_cfg()['verisure_user'] ?? '') === 'x', 'avec fichier, maison_cfg() doit renvoyer son contenu');
  unlink($tmp . '/maison-config.php');
});

t('test_jeton_diag_refuse_sans_en_tete', function () use ($tmp) {
  verifie(function_exists('maison_jeton_diag'), 'maison_jeton_diag() n’existe pas');
  file_put_contents($tmp . '/maison-diag-token', 'abc123');
  unset($_SERVER['HTTP_X_DIAG']);
  verifie(maison_jeton_diag() === false, 'sans en-tête X-Diag, le jeton doit être refusé');
  verifie(!is_file($tmp . '/maison-diag-token'), 'le jeton doit être effacé même après un refus');
});

t('test_jeton_diag_accepte_le_bon_jeton_une_seule_fois', function () use ($tmp) {
  verifie(function_exists('maison_jeton_diag'), 'maison_jeton_diag() n’existe pas');
  file_put_contents($tmp . '/maison-diag-token', 'abc123');
  $_SERVER['HTTP_X_DIAG'] = 'abc123';
  verifie(maison_jeton_diag() === true, 'le bon jeton doit être accepté');
  verifie(maison_jeton_diag() === false, 'le jeton ne doit servir qu’une fois');
});

t('test_jeton_diag_expire_apres_10_minutes', function () use ($tmp) {
  verifie(function_exists('maison_jeton_diag'), 'maison_jeton_diag() n’existe pas');
  file_put_contents($tmp . '/maison-diag-token', 'abc123');
  touch($tmp . '/maison-diag-token', time() - 601);
  $_SERVER['HTTP_X_DIAG'] = 'abc123';
  verifie(maison_jeton_diag() === false, 'un jeton de plus de 10 minutes doit être refusé');
});

t('test_rapport_hebergement_ne_contient_aucun_secret', function () use ($tmp) {
  verifie(function_exists('maison_rapport_hebergement'), 'maison_rapport_hebergement() n’existe pas');
  file_put_contents($tmp . '/maison-config.php', "<?php\nreturn ['verisure_user' => 'jean@exemple.fr', 'verisure_pass' => 'SECRET123', 'gree_user' => 'g', 'gree_pass' => 'SECRET456'];\n");
  $r = maison_rapport_hebergement(false);
  $json = json_encode($r, JSON_UNESCAPED_UNICODE);
  foreach (['SECRET123', 'SECRET456', 'jean@exemple.fr'] as $secret) verifie(strpos($json, $secret) === false, "le rapport contient $secret");
  foreach (['php', 'extensions', 'config'] as $cle) verifie(array_key_exists($cle, $r), "clé $cle manquante");
  verifie($r['config']['verisure'] === true && $r['config']['gree'] === true, 'la présence des identifiants doit être signalée par true');
  unlink($tmp . '/maison-config.php');
});

t('test_verisure_traduit_les_codes_d_etat', function () {
  verifie(function_exists('verisure_traduit_etat'), 'verisure_traduit_etat() n’existe pas');
  foreach (['D' => 'desarmee', 'T' => 'totale', 'P' => 'partielle_jour', 'Q' => 'partielle_nuit', 'E' => 'perimetre'] as $code => $attendu)
    verifie(verisure_traduit_etat($code) === $attendu, "le code $code doit donner $attendu");
  foreach (['', 'Z', '??', null] as $inconnu)
    verifie(verisure_traduit_etat($inconnu) === 'inconnu', 'un code inconnu ou vide ne doit jamais devenir « desarmee »');
});

t('test_verisure_requete_login_et_en_tetes', function () {
  verifie(function_exists('verisure_requete_login') && function_exists('verisure_en_tetes'), 'fonctions de requête manquantes');
  $id = ['device_id' => 'dev-1', 'uuid' => 'uu-1', 'indigitall' => 'in-1'];
  $r = verisure_requete_login('jean@exemple.fr', 'Mdp"\\é', $id);
  verifie($r['operationName'] === 'mkLoginToken', 'opération de connexion attendue');
  verifie($r['variables']['country'] === 'FR' && $r['variables']['lang'] === 'fr', 'pays FR et langue fr attendus');
  verifie($r['variables']['password'] === 'Mdp"\\é', 'le mot de passe doit passer tel quel (échappement par json_encode)');
  verifie($r['variables']['idDevice'] === 'dev-1' && $r['variables']['uuid'] === 'uu-1', 'identité de l’appareil attendue');
  $h = verisure_en_tetes('CheckAlarm', 'jean@exemple.fr', 'JETON', ['numinst' => '123', 'panel' => 'SDVFAST']);
  verifie($h['X-APOLLO-OPERATION-NAME'] === 'CheckAlarm', 'nom d’opération en en-tête attendu');
  $auth = json_decode($h['auth'], true);
  verifie($auth['hash'] === 'JETON' && $auth['country'] === 'FR' && $auth['callby'] === 'OWA_10', 'en-tête auth attendu');
  verifie($h['numinst'] === '123' && $h['panel'] === 'SDVFAST', 'en-têtes installation attendus');
});

t('test_verisure_login_reponse_double_authentification', function () {
  verifie(function_exists('verisure_analyse_login'), 'verisure_analyse_login() n’existe pas');
  $a = verisure_analyse_login(['data' => ['xSLoginToken' => ['res' => 'OK', 'hash' => null, 'needDeviceAuthorization' => true]]]);
  verifie($a['raison'] === 'double_authentification' && $a['ok'] === false, 'needDeviceAuthorization doit donner double_authentification');
  $b = verisure_analyse_login(['data' => ['xSLoginToken' => ['res' => 'OK', 'hash' => 'JWT', 'refreshToken' => 'RT', 'needDeviceAuthorization' => false]]]);
  verifie($b['ok'] === true && $b['hash'] === 'JWT' && $b['refresh'] === 'RT', 'une connexion réussie doit rendre hash et refresh');
  $c = verisure_analyse_login(['errors' => [['message' => 'Invalid credentials']]]);
  verifie($c['ok'] === false && $c['raison'] === 'refuse', 'des erreurs GraphQL doivent donner refuse');
  $d = verisure_analyse_login(null);
  verifie($d['raison'] === 'indisponible', 'pas de réponse = indisponible');
});

$filtre = $argv[1] ?? '';
$echecs = 0; $n = 0;
foreach ($TESTS as $nom => $f) {
  if ($filtre !== '' && strpos($nom, $filtre) === false) continue;
  $n++;
  try { $f(); echo "  ok  $nom\n"; }
  catch (Throwable $e) { $echecs++; echo "  ÉCHEC $nom : " . $e->getMessage() . "\n"; }
}
array_map('unlink', glob($tmp . '/*') ?: []); @rmdir($tmp);
echo $echecs === 0 ? "OK ($n tests)\n" : "$echecs échec(s) sur $n\n";
exit($echecs === 0 ? 0 : 1);
