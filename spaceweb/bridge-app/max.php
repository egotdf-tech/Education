<?php
declare(strict_types=1);

const BRIDGE_MAX_PREFIX = 'bridge:max:';

class BridgeMaxError extends RuntimeException {}

function max_settings(): array {
    $settings = config();
    $token = trim((string)($settings['max_token'] ?? ''));
    $recipient = [];
    foreach (['chat_id', 'user_id'] as $key) {
        $value = trim((string)($settings['max_'.$key] ?? ''));
        if ($value !== '') $recipient[$key] = $value;
    }
    $connected = $token !== '' && !preg_match('/\s/', $token)
        && count($recipient) === 1 && preg_match('/^-?[0-9]+$/D', reset($recipient)) === 1;
    return ['token' => $token, 'recipient' => $recipient, 'connected' => $connected];
}

function queue_max(string $message): void {
    if (!max_settings()['connected']) return;
    q('INSERT INTO bridge_outbox(body,available_at) VALUES(?,?)', [BRIDGE_MAX_PREFIX.$message, clock_ms()]);
}

function max_send(array $settings, string $message): void {
    if (!$settings['connected']) throw new BridgeMaxError('Проверьте токен и идентификатор получателя MAX в закрытых настройках');

    $config = config();
    $base = 'https://platform-api.max.ru';
    if (($config['environment'] ?? 'production') === 'test' && !empty($config['max_test_endpoint'])) {
        $base = rtrim($config['max_test_endpoint'], '/');
    }
    $url = $base.'/messages?'.http_build_query($settings['recipient']);
    $context = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => ['Content-Type: application/json', 'Authorization: '.$settings['token']],
        'content' => json_encode(['text' => $message, 'notify' => true], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'timeout' => 6,
        'ignore_errors' => true,
        'follow_location' => 0,
    ], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);

    $raw = @file_get_contents($url, false, $context);
    preg_match('/^HTTP\/\S+ (\d{3})/', $http_response_header[0] ?? '', $matches);
    $status = (int)($matches[1] ?? 0);
    $data = $raw === false ? null : json_decode($raw, true);
    if ($status >= 200 && $status < 300 && isset($data['message']['body']['mid'])) return;

    throw new BridgeMaxError(match ($status) {
        401 => 'MAX не принял токен бота',
        403, 404 => 'MAX не смог доставить сообщение. Проверьте получателя и доступ бота к чату',
        429 => 'MAX ограничил частоту отправки. Повторите позже',
        0 => 'Хостинг не получил ответ от MAX',
        default => 'MAX не подтвердил отправку сообщения',
    });
}

function max_action(string $action, array $organizer): void {
    if (!in_array($action, ['max_status', 'max_test'], true)) return;
    $settings = max_settings();
    if ($action === 'max_test') {
        rate('max-test:'.$organizer['id'], 5, 900);
        try {
            max_send($settings, 'Тестовое уведомление из учебного кабинета БРИДЖ');
        } catch (BridgeMaxError $error) {
            fail($error->getMessage(), $settings['connected'] ? 502 : 422);
        }
        respond(['ok' => true]);
    }
    $pending = (int)q('SELECT COUNT(*) FROM bridge_outbox WHERE sent_at IS NULL AND body LIKE ?', [BRIDGE_MAX_PREFIX.'%'])->fetchColumn();
    respond(['connected' => $settings['connected'], 'pending' => $pending, 'worker_path' => __DIR__.'/notify.php']);
}
