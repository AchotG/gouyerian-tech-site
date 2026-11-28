<?php
/* Client Verisure France (API non officielle « OWA », GraphQL).
   Référence : projet communautaire guerrerotook/securitas-direct-new-api.
   Aucun secret n'est écrit dans les journaux ni dans les réponses. */
declare(strict_types=1);

const VERISURE_URL = 'https://customers.securitasdirect.fr/owa-api/graphql';
const VERISURE_CALLBY = 'OWA_10';
const VERISURE_DELAI = 8;

const VERISURE_Q_LOGIN = 'mutation mkLoginToken($user: String!, $password: String!, $id: String!, $country: String!, $lang: String!, $callby: String!, $idDevice: String!, $idDeviceIndigitall: String!, $deviceType: String!, $deviceVersion: String!, $deviceResolution: String!, $deviceName: String!, $deviceBrand: String!, $deviceOsVersion: String!, $uuid: String!) { xSLoginToken(user: $user, password: $password, country: $country, lang: $lang, callby: $callby, id: $id, idDevice: $idDevice, idDeviceIndigitall: $idDeviceIndigitall, deviceType: $deviceType, deviceVersion: $deviceVersion, deviceResolution: $deviceResolution, deviceName: $deviceName, deviceBrand: $deviceBrand, deviceOsVersion: $deviceOsVersion, uuid: $uuid) { __typename res msg hash refreshToken legals changePassword needDeviceAuthorization mainUser } }';
const VERISURE_Q_VALIDER = "mutation mkValidateDevice(\$idDevice: String, \$idDeviceIndigitall: String, \$uuid: String, \$deviceName: String, \$deviceBrand: String, \$deviceOsVersion: String, \$deviceVersion: String) {\n  xSValidateDevice(idDevice: \$idDevice, idDeviceIndigitall: \$idDeviceIndigitall, uuid: \$uuid, deviceName: \$deviceName, deviceBrand: \$deviceBrand, deviceOsVersion: \$deviceOsVersion, deviceVersion: \$deviceVersion) {\n    res\n    msg\n    hash\n    refreshToken\n    legals\n  }\n}\n";
const VERISURE_Q_OTP = "mutation mkSendOTP(\$recordId: Int!, \$otpHash: String!) {\n  xSSendOtp(recordId: \$recordId, otpHash: \$otpHash) {\n    res\n    msg\n  }\n}\n";
const VERISURE_Q_INSTALLATIONS = "query mkInstallationList {\n  xSInstallations {\n    installations {\n      numinst\n      alias\n      panel\n      type\n    }\n  }\n}\n";
const VERISURE_Q_CHECK = "query CheckAlarm(\$numinst: String!, \$panel: String!) {\n  xSCheckAlarm(numinst: \$numinst, panel: \$panel) {\n    res\n    msg\n    referenceId\n  }\n}\n";
const VERISURE_Q_CHECK_STATUT = "query CheckAlarmStatus(\$numinst: String!, \$idService: String!, \$panel: String!, \$referenceId: String!) {\n  xSCheckAlarmStatus(numinst: \$numinst, idService: \$idService, panel: \$panel, referenceId: \$referenceId) {\n    res\n    msg\n    status\n    numinst\n    protomResponse\n    protomResponseDate\n  }\n}\n";

/* Code d'état du panneau -> état lisible. Tout code inconnu donne « inconnu » :
   on n'affiche JAMAIS « désarmée » par défaut. */
function verisure_traduit_etat($code): string {
  $table = ['D' => 'desarmee', 'T' => 'totale', 'P' => 'partielle_jour', 'Q' => 'partielle_nuit', 'E' => 'perimetre'];
  return is_string($code) && isset($table[$code]) ? $table[$code] : 'inconnu';
}

/* Identité stable de la « tablette » vue par Verisure (créée une fois, gardée en privé). */
function verisure_identite(): array {
  $f = prive_dir() . '/maison-verisure.json';
  $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
  if (!is_array($d)) $d = [];
  if (empty($d['device_id'])) {
    $u = static function (): string {
      $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
      return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    };
    $d['device_id'] = $u(); $d['uuid'] = $u(); $d['indigitall'] = $u();
    verisure_etat_ecrire($d);
  }
  return $d;
}
function verisure_etat_lire(): array {
  $f = prive_dir() . '/maison-verisure.json';
  $d = is_file($f) ? json_decode((string)file_get_contents($f), true) : null;
  return is_array($d) ? $d : [];
}
function verisure_etat_ecrire(array $d): void {
  $f = prive_dir() . '/maison-verisure.json';
  file_put_contents($f, json_encode($d), LOCK_EX);
  @chmod($f, 0600);
}

function verisure_id_requete(string $user): string {
  return 'OWA_______________' . $user . '_______________' . date('YnjGi') . (string)random_int(0, 999999);
}

function verisure_appareil(array $id): array {
  return [
    'idDevice' => $id['device_id'], 'idDeviceIndigitall' => $id['indigitall'], 'uuid' => $id['uuid'],
    'deviceType' => '', 'deviceVersion' => '10.102.0', 'deviceResolution' => '',
    'deviceName' => 'SM-S901U', 'deviceBrand' => 'samsung', 'deviceOsVersion' => '12',
  ];
}

function verisure_requete_login(string $user, string $pass, array $id): array {
  return [
    'operationName' => 'mkLoginToken',
    'variables' => array_merge([
      'user' => $user, 'password' => $pass, 'id' => verisure_id_requete($user),
      'country' => 'FR', 'callby' => VERISURE_CALLBY, 'lang' => 'fr',
    ], verisure_appareil($id)),
    'query' => VERISURE_Q_LOGIN,
  ];
}

/* En-têtes d'une opération. $jeton = JWT d'authentification ; $inst = ['numinst','panel'] ;
   $otp = ['hash','code'] pour valider l'appareil par SMS. */
function verisure_en_tetes(string $operation, string $user, ?string $jeton, ?array $inst = null, ?array $otp = null, bool $auth_vide = false): array {
  $h = [
    'app' => json_encode(['appVersion' => '10.102.0', 'origin' => 'native']),
    'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/102.0.5005.124 Safari/537.36 Edg/102.0.1245.41',
    'X-APOLLO-OPERATION-ID' => bin2hex(random_bytes(16)),
    'X-APOLLO-OPERATION-NAME' => $operation,
    'extension' => '{"mode":"full"}',
  ];
  if ($inst) { $h['numinst'] = (string)$inst['numinst']; $h['panel'] = (string)$inst['panel']; }
  if ($auth_vide || $jeton !== null) {
    $h['auth'] = json_encode([
      'loginTimestamp' => (int)(microtime(true) * 1000), 'user' => $user,
      'id' => verisure_id_requete($user), 'country' => 'FR', 'lang' => 'fr', 'callby' => VERISURE_CALLBY,
      'hash' => $auth_vide ? '' : $jeton,
    ] + ($auth_vide ? ['refreshToken' => ''] : []));
  }
  if ($otp) $h['security'] = json_encode(['token' => $otp['code'], 'type' => 'OTP', 'otpHash' => $otp['hash']]);
  return $h;
}

/* Une requête GraphQL. Renvoie le JSON décodé, ou null si injoignable / illisible. */
function verisure_post(array $contenu, array $en_tetes): ?array {
  $ch = curl_init(VERISURE_URL);
  $lignes = ['content-type: application/json; charset=utf-8', 'accept: application/json'];
  foreach ($en_tetes as $k => $v) $lignes[] = $k . ': ' . $v;
  curl_setopt_array($ch, [
    CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($contenu, JSON_UNESCAPED_UNICODE),
    CURLOPT_HTTPHEADER => $lignes, CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => VERISURE_DELAI,
  ]);
  $rep = curl_exec($ch);
  curl_close($ch);
  if (!is_string($rep) || $rep === '') return null;
  $j = json_decode($rep, true);
  return is_array($j) ? $j : null;
}

/* Résultat d'une réponse de connexion. */
function verisure_analyse_login(?array $rep): array {
  $vide = ['ok' => false, 'raison' => 'indisponible', 'hash' => null, 'refresh' => null];
  if ($rep === null) return $vide;
  $d = $rep['data']['xSLoginToken'] ?? null;
  if (is_array($d) && !empty($d['needDeviceAuthorization'])) return ['raison' => 'double_authentification'] + $vide + [];
  if (!empty($rep['errors'])) {
    $e = $rep['errors'][0]['data'] ?? [];
    if (is_array($e) && (isset($e['auth-otp-hash']) || isset($e['auth-phones']))) return ['raison' => 'double_authentification'] + $vide;
    return ['raison' => 'refuse'] + $vide;
  }
  if (is_array($d) && !empty($d['hash'])) return ['ok' => true, 'raison' => 'ok', 'hash' => $d['hash'], 'refresh' => $d['refreshToken'] ?? null];
  return ['raison' => 'refuse'] + $vide;
}

/* Connexion avec l'identifiant/mot de passe de la configuration. N'écrit jamais le jeton ailleurs que dans /prive. */
function verisure_login(): array {
  $c = maison_cfg();
  if (empty($c['verisure_user']) || empty($c['verisure_pass'])) return ['ok' => false, 'raison' => 'refuse', 'installations' => 0];
  $id = verisure_identite();
  $rep = verisure_post(
    verisure_requete_login($c['verisure_user'], $c['verisure_pass'], $id),
    verisure_en_tetes('mkLoginToken', $c['verisure_user'], null)
  );
  $a = verisure_analyse_login($rep);
  if (!$a['ok']) return ['ok' => false, 'raison' => $a['raison'], 'installations' => 0];
  $e = verisure_etat_lire();
  $e['jeton'] = $a['hash']; $e['refresh'] = $a['refresh']; $e['jeton_le'] = time();
  verisure_etat_ecrire($e);
  return ['ok' => true, 'raison' => 'ok', 'installations' => count(verisure_installations())];
}

/* Appairage SMS, étape 1 : demande l'envoi du code à un téléphone du compte. */
function verisure_appairage_demander(): array {
  $c = maison_cfg(); $id = verisure_identite();
  $rep = verisure_post(
    ['operationName' => 'mkValidateDevice', 'variables' => array_diff_key(verisure_appareil($id), ['deviceType' => 1, 'deviceResolution' => 1]), 'query' => VERISURE_Q_VALIDER],
    verisure_en_tetes('mkValidateDevice', (string)($c['verisure_user'] ?? ''), null, null, null, true)
  );
  $data = $rep['errors'][0]['data'] ?? null;
  $hash = is_array($data) ? ($data['auth-otp-hash'] ?? null) : null;
  $tels = is_array($data) ? ($data['auth-phones'] ?? []) : [];
  if (!$hash || !$tels) return ['ok' => false, 'raison' => $rep === null ? 'indisponible' : 'refuse', 'telephones' => 0];
  $env = verisure_post(
    ['operationName' => 'mkSendOTP', 'variables' => ['recordId' => (int)$tels[0]['id'], 'otpHash' => $hash], 'query' => VERISURE_Q_OTP],
    verisure_en_tetes('mkSendOTP', (string)($c['verisure_user'] ?? ''), null, null, null, true)
  );
  $ok = ($env['data']['xSSendOtp']['res'] ?? '') === 'OK';
  if ($ok) { $e = verisure_etat_lire(); $e['otp_hash'] = $hash; $e['otp_le'] = time(); verisure_etat_ecrire($e); }
  return ['ok' => $ok, 'raison' => $ok ? 'ok' : 'refuse', 'telephones' => count($tels)];
}

/* Appairage SMS, étape 2 : valide l'appareil avec le code reçu (6 chiffres, jamais journalisé). */
function verisure_appairage_valider(string $code): array {
  $c = maison_cfg(); $id = verisure_identite(); $e = verisure_etat_lire();
  if (empty($e['otp_hash']) || !preg_match('/^[0-9]{4,8}$/', $code)) return ['ok' => false, 'raison' => 'refuse'];
  $rep = verisure_post(
    ['operationName' => 'mkValidateDevice', 'variables' => array_diff_key(verisure_appareil($id), ['deviceType' => 1, 'deviceResolution' => 1]), 'query' => VERISURE_Q_VALIDER],
    verisure_en_tetes('mkValidateDevice', (string)($c['verisure_user'] ?? ''), null, null, ['hash' => $e['otp_hash'], 'code' => $code], true)
  );
  $d = $rep['data']['xSValidateDevice'] ?? null;
  unset($e['otp_hash'], $e['otp_le']);
  if (!is_array($d) || empty($d['hash'])) { verisure_etat_ecrire($e); return ['ok' => false, 'raison' => $rep === null ? 'indisponible' : 'refuse']; }
  $e['jeton'] = $d['hash']; $e['refresh'] = $d['refreshToken'] ?? null; $e['jeton_le'] = time();
  verisure_etat_ecrire($e);
  return ['ok' => true, 'raison' => 'ok'];
}

/* Liste des installations (numinst, panel) du compte ; [] si indisponible. */
function verisure_installations(): array {
  $c = maison_cfg(); $e = verisure_etat_lire();
  if (empty($e['jeton'])) return [];
  $rep = verisure_post(
    ['operationName' => 'mkInstallationList', 'variables' => new stdClass(), 'query' => VERISURE_Q_INSTALLATIONS],
    verisure_en_tetes('mkInstallationList', (string)($c['verisure_user'] ?? ''), $e['jeton'])
  );
  $l = $rep['data']['xSInstallations']['installations'] ?? [];
  return is_array($l) ? $l : [];
}

/* Lit l'état de l'alarme (CheckAlarm puis interrogation, 8 s maximum au total). */
function verisure_lire_etat(): array {
  $c = maison_cfg(); $e = verisure_etat_lire();
  $inst = verisure_installations()[0] ?? null;
  if (!$inst) return ['etat' => 'inconnu', 'brut' => null];
  $u = (string)($c['verisure_user'] ?? ''); $h = verisure_en_tetes('CheckAlarm', $u, $e['jeton'], $inst);
  $r = verisure_post(['operationName' => 'CheckAlarm', 'variables' => ['numinst' => $inst['numinst'], 'panel' => $inst['panel']], 'query' => VERISURE_Q_CHECK], $h);
  $ref = $r['data']['xSCheckAlarm']['referenceId'] ?? null;
  if (!$ref) return ['etat' => 'inconnu', 'brut' => null];
  $fin = microtime(true) + 6;
  while (microtime(true) < $fin) {
    usleep(1500000);
    $s = verisure_post(['operationName' => 'CheckAlarmStatus', 'variables' => ['numinst' => $inst['numinst'], 'panel' => $inst['panel'], 'referenceId' => $ref, 'idService' => '11'], 'query' => VERISURE_Q_CHECK_STATUT], verisure_en_tetes('CheckAlarmStatus', $u, $e['jeton'], $inst));
    $d = $s['data']['xSCheckAlarmStatus'] ?? null;
    if (is_array($d) && ($d['res'] ?? '') !== 'WAIT') return ['etat' => verisure_traduit_etat($d['protomResponse'] ?? null), 'brut' => (string)($d['protomResponse'] ?? '')];
  }
  return ['etat' => 'inconnu', 'brut' => null];
}
