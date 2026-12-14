<?php
declare(strict_types=1);

$groupId = filter_var($_GET['group'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$orderGroup = $groupId ? scheduleDocument($groupId) : false;
if (!$orderGroup) {
    http_response_code(404);
    exit('Группа не найдена.');
}

$groupPath = '/?group=' . $groupId . '#group-details';
$orderPath = '/?group=' . $groupId . '&tab=enrollment-order';
$candidates = query("SELECT e.id, s.full_name
    FROM enrollments e
    JOIN students s ON s.id = e.student_id
    JOIN education_records r ON r.id = e.education_record_id AND r.student_id = e.student_id
    WHERE e.group_id = ? AND e.status = 'review' AND r.verified_at IS NOT NULL
    ORDER BY s.full_name, s.id", [$groupId])->fetchAll(PDO::FETCH_UNIQUE);
$selected = [];
$error = '';
$number = '';
$date = '';
$basis = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $provided = $_POST['csrf'] ?? null;
    if (!is_string($provided) || !hash_equals($_SESSION['csrf'], $provided)) {
        http_response_code(403);
        exit('Запрос отклонён. Обновите страницу.');
    }
    $ids = $_POST['enrollments'] ?? [];
    if (!is_array($ids) || !$ids) {
        $error = 'Отметьте хотя бы одного слушателя.';
    } else {
        foreach ($ids as $id) {
            if (!is_string($id) || !isset($candidates[$id])) {
                $error = 'Список изменился. Проверьте состав и отметьте слушателей заново.';
                $selected = [];
                break;
            }
            $selected[$id] = true;
        }
    }
    try {
        $number = ($_POST['order_number'] ?? '') === '' ? '' : field('order_number', 80);
        $basis = ($_POST['order_basis'] ?? '') === '' ? '' : field('order_basis', 300);
        $date = ($_POST['order_on'] ?? '') === '' ? '' : dateField('order_on');
    } catch (DomainException $exception) {
        if ($error === '') {
            $error = $exception->getMessage();
        }
    }
    if ($error !== '') {
        http_response_code(422);
    }
}
$printOrder = $error === '' && $selected !== [];
?><!doctype html>
<html lang="ru"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Черновик приказа · <?= h($orderGroup['code']) ?></title>
<link rel="stylesheet" href="<?= $printOrder ? '/schedule-sheet.css?v=3' : '/workspace-bright.css?v=assessment' ?>">
</head><body>
<?php if (!$printOrder): ?>
<main>
<p><a href="<?= h($groupPath) ?>">← К составу группы</a></p>
<section>
    <h1>Черновик приказа о зачислении</h1>
    <p>Группа <?= h($orderGroup['code']) ?> · <?= h($orderGroup['title']) ?></p>
    <p class="notice">Тестовый контур. Используйте вымышленные данные.</p>
    <?php if ($error !== ''): ?><p class="error" role="alert"><?= h($error) ?></p><?php endif ?>
    <?php if ($candidates): ?>
        <p>Отметьте слушателей для этого приказа. В списке доступны записи со статусом «На проверке» и проверенным образованием.</p>
        <form method="post" action="<?= h($orderPath) ?>">
            <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
            <fieldset>
                <legend>Слушатели</legend>
                <?php foreach ($candidates as $id => $candidate): ?>
                    <label class="checkbox"><input type="checkbox" name="enrollments[]" value="<?= h($id) ?>"<?= isset($selected[$id]) ? ' checked' : '' ?>>
                        <?= h($candidate['full_name']) ?></label>
                <?php endforeach ?>
            </fieldset>
            <p>Реквизиты можно заполнить перед сохранением PDF или оставить пустыми для черновика.</p>
            <label>Номер приказа<input name="order_number" maxlength="80" value="<?= h($number) ?>"></label>
            <label>Дата приказа<input type="date" name="order_on" value="<?= h($date) ?>"></label>
            <label>Основание<input name="order_basis" maxlength="300" value="<?= h($basis) ?>"></label>
            <button type="submit">Открыть печатный черновик</button>
        </form>
    <?php else: ?>
        <p>В группе пока нет записей со статусом «На проверке» и проверенным образованием.</p>
    <?php endif ?>
</section>
</main>
<?php else: ?>
<main class="schedule-sheet">
    <div class="schedule-print-tools">
        <a href="<?= h($orderPath) ?>">← К выбору слушателей</a>
        <p><kbd>Ctrl</kbd> + <kbd>P</kbd> или <kbd>⌘</kbd> + <kbd>P</kbd> — сохранить PDF для электронной подписи</p>
    </div>
    <article class="schedule-document">
        <header class="schedule-sheet-heading document-title">
            <p class="document-brand">ООО «БРИДЖ»</p>
            <h1>Приказ о зачислении</h1>
            <dl>
                <div><dt>Приказ №</dt><dd><?= h($number === '' ? '________________' : $number) ?></dd></div>
                <div><dt>Дата приказа</dt><dd><?= h($date === '' ? '________________' : prettyDate($date)) ?></dd></div>
                <div><dt>Группа</dt><dd><?= h($orderGroup['code']) ?></dd></div>
                <div><dt>Программа</dt><dd><?= h($orderGroup['title']) ?> · ред. <?= h($orderGroup['revision']) ?> · <?= h($orderGroup['hours']) ?> ак. ч.</dd></div>
                <div><dt>Период обучения</dt><dd><?= h(prettyDate($orderGroup['starts_on'])) ?> – <?= h(prettyDate($orderGroup['ends_on'])) ?></dd></div>
            </dl>
        </header>
        <p>Зачислить в указанную группу следующих слушателей.</p>
        <table class="schedule-sheet-table enrollment-order-table" aria-label="Слушатели к зачислению">
            <thead><tr><th scope="col">№</th><th scope="col">ФИО слушателя</th></tr></thead>
            <tbody>
            <?php $rowNumber = 0; ?>
            <?php foreach (array_intersect_key($candidates, $selected) as $candidate): ?>
                <tr><td><?= ++$rowNumber ?></td><td><?= h($candidate['full_name']) ?></td></tr>
            <?php endforeach ?>
            </tbody>
        </table>
        <p class="enrollment-order-basis">Основание: <?= h($basis === '' ? '________________________________' : $basis) ?></p>
    </article>
</main>
<?php endif ?>
</body></html>
