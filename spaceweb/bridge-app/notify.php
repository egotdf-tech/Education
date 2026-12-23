<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__.'/bootstrap.php';
require __DIR__.'/max.php';

$settings = max_settings();
if (!$settings['connected']) { fwrite(STDERR, "MAX is not configured\n"); exit(1); }
$dir = __DIR__.'/storage';
if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) exit(1);
$lock = fopen($dir.'/notify.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;

$prefix = BRIDGE_MAX_PREFIX.'%';
$jobs = rows('SELECT id,body,attempts FROM bridge_outbox WHERE sent_at IS NULL AND body LIKE ? AND available_at<=? ORDER BY id LIMIT 20', [$prefix, clock_ms()]);
foreach ($jobs as $job) {
    try {
        max_send($settings, substr($job['body'], strlen(BRIDGE_MAX_PREFIX)));
    } catch (BridgeMaxError $error) {
        q('UPDATE bridge_outbox SET attempts=attempts+1,available_at=? WHERE id=?',
            [clock_ms()+min(3600000, 300000*(1+$job['attempts'])), $job['id']]);
        fwrite(STDERR, "MAX delivery failed for job ".$job['id']."\n");
        continue;
    }
    q('UPDATE bridge_outbox SET sent_at=?,attempts=attempts+1 WHERE id=?', [clock_ms(), $job['id']]);
}
q('DELETE FROM bridge_outbox WHERE body LIKE ? AND sent_at<?', [$prefix, clock_ms()-30*86400000]);
q('DELETE FROM bridge_limits WHERE expires_at<?', [time()-86400]);
