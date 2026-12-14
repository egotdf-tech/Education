<?php
declare(strict_types=1);

$year = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1900, 'max_range' => 9999]]);
$year = $year ?: (int) (new DateTimeImmutable('today', new DateTimeZone('Asia/Yekaterinburg')))->format('Y');
$groupId = filter_var($_GET['group'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$group = $groupId ? scheduleDocument($groupId) : false;
if (array_key_exists('group', $_GET) && !$group) {
    http_response_code(404);
    exit('Группа не найдена.');
}
$path = '/?tab=enrollment-order-register&year=' . $year . ($groupId ? '&group=' . $groupId : '');
$orders = query('SELECT id, group_id, sequence_number, order_on, status, snapshot FROM enrollment_orders
    WHERE order_year = ?' . ($groupId ? ' AND group_id = ?' : '') . ' ORDER BY sequence_number DESC',
    $groupId ? [$year, $groupId] : [$year])->fetchAll();
foreach ($orders as &$order) {
    $snapshot = json_decode($order['snapshot'], true, 512, JSON_THROW_ON_ERROR);
    $order['group'] = $snapshot['group']['code'];
    $order['program'] = $snapshot['group']['title'];
    $order['count'] = count($snapshot['names']);
    $order['number'] = enrollmentOrderNumber((int) $order['sequence_number']);
}
unset($order);

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="enrollment-orders-' . $year . '.csv"');
    $stream = fopen('php://output', 'w');
    fwrite($stream, "\xEF\xBB\xBF");
    fputcsv($stream, ['Номер', 'Дата', 'Группа', 'Программа', 'Слушателей', 'Статус'], ';', '"', '');
    foreach ($orders as $order) {
        $cells = [$order['number'], prettyDate($order['order_on']), $order['group'], $order['program'],
            (string) $order['count'], ENROLLMENT_ORDER_STATUSES[$order['status']]];
        $cells = array_map(static fn(string $cell): string => preg_match('/\A[\s\x00-\x1f]*[=+@-]|\A[\t\r\n]/u', $cell)
            ? "'" . $cell : $cell, $cells);
        fputcsv($stream, $cells, ';', '"', '');
    }
    fclose($stream);
    return;
}
?><!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Реестр приказов о зачислении</title><link rel="stylesheet" href="/workspace-bright.css?v=assessment"></head>
<body><main>
<p><a href="<?= h($groupId ? '/?group=' . $groupId . '#group-details' : '/') ?>">← <?= $groupId ? 'К составу группы' : 'На главную' ?></a>
<?php if ($groupId): ?> · <a href="/?tab=enrollment-order-register">Реестр всех групп</a><?php endif ?></p>
<section>
    <h1>Реестр приказов о зачислении</h1>
    <?php if ($group): ?><p>Группа <?= h($group['code']) ?></p><?php endif ?>
    <form method="get" action="/">
        <input type="hidden" name="tab" value="enrollment-order-register">
        <?php if ($groupId): ?><input type="hidden" name="group" value="<?= h($groupId) ?>"><?php endif ?>
        <label>Год<input type="number" name="year" min="1900" max="9999" value="<?= h($year) ?>" required></label>
        <button>Показать</button>
    </form>
    <?php if ($orders): ?>
        <p><a class="action-link" href="<?= h($path . '&export=csv') ?>">Скачать CSV для Excel</a></p>
        <div class="roster-scroll" role="region" aria-label="Реестр приказов" tabindex="0">
        <table class="roster-table" aria-label="Приказы о зачислении">
            <thead><tr><th scope="col">Номер</th><th scope="col">Дата</th><th scope="col">Группа</th>
                <th scope="col">Программа</th><th scope="col">Слушателей</th><th scope="col">Статус</th></tr></thead>
            <tbody><?php foreach ($orders as $order): ?>
                <tr>
                    <th scope="row"><a href="/?group=<?= h($order['group_id']) ?>&amp;tab=enrollment-order&amp;order=<?= h($order['id']) ?>"><?= h($order['number']) ?></a></th>
                    <td><?= h(prettyDate($order['order_on'])) ?></td><td><?= h($order['group']) ?></td>
                    <td><?= h($order['program']) ?></td><td><?= h($order['count']) ?></td><td><?= h(ENROLLMENT_ORDER_STATUSES[$order['status']]) ?></td>
                </tr>
            <?php endforeach ?></tbody>
        </table></div>
    <?php else: ?><p>За выбранный год приказов пока нет.</p><?php endif ?>
</section>
</main></body></html>
