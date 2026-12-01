<?php

declare(strict_types=1);

/**
 * HPanel phpMyAdmin Single Sign-On Handler (deploy/pma/signon.php).
 *
 * Expects `?token=<64-hex-token>`, loads credentials from `/etc/hpanel-pma.ini`
 * (root:www-data 0640 outside the webroot), redeems the one-time token via
 * POST /internal/pma/redeem signed with HMAC-SHA256, and populates the
 * phpMyAdmin SignonSession (`hpanel_pma`).
 *
 * Any request without a valid token returns HTTP 403.
 */
function denyPmaAccess(): never
{
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo 'Forbidden';
    exit;
}

$token = $_GET['token'] ?? null;
if (! is_string($token) || preg_match('/^[a-f0-9]{64}$/i', $token) !== 1) {
    denyPmaAccess();
}

$iniPath = '/etc/hpanel-pma.ini';
if (! is_readable($iniPath)) {
    error_log('HPanel phpMyAdmin SSO: configuration file /etc/hpanel-pma.ini is not readable.');
    denyPmaAccess();
}

$config = parse_ini_file($iniPath, false, INI_SCANNER_RAW);
if (! is_array($config)) {
    error_log('HPanel phpMyAdmin SSO: failed to parse /etc/hpanel-pma.ini.');
    denyPmaAccess();
}

$panelUrl = isset($config['panel_url']) ? rtrim(trim((string) $config['panel_url']), '/') : '';
$sharedSecret = isset($config['shared_secret']) ? trim((string) $config['shared_secret']) : '';
$nodeIdRaw = isset($config['node_id']) ? trim((string) $config['node_id']) : '';
$nodeId = filter_var($nodeIdRaw, FILTER_VALIDATE_INT);

if ($panelUrl === '' || $sharedSecret === '' || $nodeId === false || $nodeId <= 0) {
    error_log('HPanel phpMyAdmin SSO: incomplete configuration in /etc/hpanel-pma.ini.');
    denyPmaAccess();
}

$timestamp = (string) time();
$canonical = $timestamp.'.'.$token.'.'.$nodeId;
$signature = hash_hmac('sha256', $canonical, $sharedSecret);
$payload = json_encode([
    'token' => $token,
    'node_id' => $nodeId,
], JSON_THROW_ON_ERROR);

$redeemUrl = $panelUrl.'/internal/pma/redeem';

$ch = curl_init($redeemUrl);
if ($ch === false) {
    denyPmaAccess();
}

curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => $payload,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Accept: application/json',
        'X-PMA-Timestamp: '.$timestamp,
        'X-PMA-Signature: '.$signature,
    ],
]);

$responseBody = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);
curl_close($ch);

if ($responseBody === false || $httpCode !== 200) {
    error_log('HPanel phpMyAdmin SSO: redeem failed with HTTP '.$httpCode.' '.$curlError);
    denyPmaAccess();
}

$data = json_decode((string) $responseBody, true);
if (! is_array($data) || empty($data['user']) || empty($data['password'])) {
    denyPmaAccess();
}

session_name('hpanel_pma');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Lax',
]);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

session_regenerate_id(true);

$_SESSION['PMA_single_signon_user'] = (string) $data['user'];
$_SESSION['PMA_single_signon_password'] = (string) $data['password'];
$_SESSION['PMA_single_signon_host'] = '127.0.0.1';
$_SESSION['PMA_single_signon_port'] = '3306';
$_SESSION['PMA_single_signon_cfgupdate'] = [
    'Servers' => [
        1 => [
            'hide_db' => '^(information_schema|performance_schema|mysql|sys)$',
        ],
    ],
];

session_write_close();

$redirectTarget = 'index.php';
if (! empty($data['database']) && is_string($data['database'])) {
    $redirectTarget .= '?db='.rawurlencode($data['database']);
}

header('Cache-Control: no-store, private');
header('Location: '.$redirectTarget, true, 302);
exit;
