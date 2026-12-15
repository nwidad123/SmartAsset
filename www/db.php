<?php
$host = getenv('DB_HOST');
$db = getenv('DB_NAME');
$user = getenv('DB_USER');
$pass = getenv('DB_PASSWORD');

if (
    $host === false || $host === '' ||
    $db === false || $db === '' ||
    $user === false || $user === '' ||
    $pass === false || $pass === ''
) {
    error_log('Database configuration is missing.');
    http_response_code(503);
    exit('The service is temporarily unavailable. Please try again later.');
}

$dsn = "pgsql:host={$host};dbname={$db}";

try {
    $pdo = new PDO($dsn, $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} catch (\PDOException $e) {
    error_log('Database connection failed. SQLSTATE: ' . $e->getCode());
    http_response_code(503);
    exit('The service is temporarily unavailable. Please try again later.');
}
$cloud=getenv('ENV_MODE')==='CLOUD';
if ($cloud) {
    require_once __DIR__.'/cloud.php';
    session_set_save_handler(new DbSession($pdo),true);
    header('Referrer-Policy: no-referrer');
}
if (session_status() === PHP_SESSION_NONE) {
    session_name('smartasset');
    session_start(['use_strict_mode'=>1, 'cookie_httponly'=>1, 'cookie_samesite'=>'Lax', 'cookie_secure'=>getenv('ENV_MODE') === 'CLOUD']);
}

