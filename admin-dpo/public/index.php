<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!in_array($path, ['/', '/index.php'], true)) {
    http_response_code(404);
    exit('Страница не найдена.');
}

try {
    require __DIR__ . '/../private/bootstrap.php';
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $local = $config['local_http'] && PHP_SAPI === 'cli-server';
    if (!$https && !$local) {
        http_response_code(403);
        exit('Для входа нужен HTTPS.');
    }
    $sessionPath = __DIR__ . '/../private/sessions';
    if (!is_dir($sessionPath) || !is_writable($sessionPath)) {
        throw new RuntimeException('Каталог сессий недоступен.');
    }
    session_save_path($sessionPath);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name($https ? '__Host-bridge_dpo' : 'bridge_dpo_local');
    session_set_cookie_params(['path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
    if (!session_start()) {
        throw new RuntimeException('Сессия недоступна.');
    }
    if (isset($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] > 1800) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_seen'] = time();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    require __DIR__ . '/../private/application.php';
} catch (Throwable $error) {
    error_log('Bridge DPO request failed: ' . get_class($error) . ' (' . $error->getCode() . ')');
    http_response_code(503);
    echo 'Система временно недоступна.';
}
