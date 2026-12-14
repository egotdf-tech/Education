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
$registerPath = '/?tab=enrollment-order-register&group=' . $groupId;
$orderId = filter_var($_GET['order'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$order = $orderId ? readEnrollmentOrder($groupId, $orderId) : false;
if (array_key_exists('order', $_GET) && !$order) {
    http_response_code(404);
    exit('Приказ не найден.');
}
$detailPath = $orderPath . '&order=' . $orderId;
$date = (new DateTimeImmutable('today', new DateTimeZone('Asia/Yekaterinburg')))->format('Y-m-d');
$number = '';
$names = [];
$selection = [];
$error = '';
$key = '';
$printOrder = false;

if ($order && ($_GET['file'] ?? '') === 'signed') {
    $file = query("SELECT signed_pdf FROM enrollment_orders WHERE id = ? AND group_id = ? AND status IN ('signed', 'cancelled')",
        [$orderId, $groupId])->fetchColumn();
    if (!is_string($file)) {
        http_response_code(404);
        exit('Подписанный файл отсутствует.');
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="enrollment-order-' . $orderId . '.pdf"');
    echo $file;
    return;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $provided = $_POST['csrf'] ?? null;
    if (!is_string($provided) || !hash_equals($_SESSION['csrf'], $provided)) {
        http_response_code(403);
        exit('Запрос отклонён. Обновите страницу.');
    }
    try {
        $action = $_POST['action'] ?? '';
        if (!$order && $action === 'preview') {
            $selection = enrollmentOrderSelection(enrollmentOrderCandidates($groupId));
            $names = array_column($selection, 'full_name');
            $key = bin2hex(random_bytes(24));
            $printOrder = true;
        } else {
            $db->beginTransaction();
            $lockedGroup = scheduleDocument($groupId, true);
            switch ($action) {
                case 'register':
                    if ($order || !preg_match('/\A[a-f0-9]{48}\z/', $key = field('request_key', 48))) {
                        throw new DomainException('Откройте черновик заново.');
                    }
                    $id = registerEnrollmentOrder($actor, $groupId, $lockedGroup, $date, $key);
                    $destination = $orderPath . '&order=' . $id;
                    break;
                case 'sign':
                    $current = $order ? readEnrollmentOrder($groupId, $orderId, true) : false;
                    if (!$current || $current['status'] !== 'registered') {
                        throw new DomainException('Этот приказ сейчас недоступен для загрузки файла.');
                    }
                    $upload = $_FILES['signed_pdf'] ?? null;
                    if (!is_array($upload) || $upload['error'] !== UPLOAD_ERR_OK || $upload['size'] > 5 * 1024 * 1024 ||
                        !is_uploaded_file($upload['tmp_name'])) {
                        throw new DomainException('Выберите PDF-файл размером до 5 МБ.');
                    }
                    $file = file_get_contents($upload['tmp_name']);
                    if ($file === false || !str_starts_with($file, '%PDF-')) {
                        throw new DomainException('Загрузите файл в формате PDF.');
                    }
                    query("UPDATE enrollment_orders SET status = 'signed', signed_pdf = ? WHERE id = ?", [$file, $orderId]);
                    audit($actor, 'enrollment-order.sign', $orderId);
                    $destination = $detailPath;
                    break;
                case 'cancel':
                    $current = $order ? readEnrollmentOrder($groupId, $orderId, true) : false;
                    if (!$current || $current['status'] === 'cancelled' || ($_POST['confirm_cancel'] ?? '') !== 'yes') {
                        throw new DomainException('Подтвердите отмену действующего приказа.');
                    }
                    if (query('SELECT 1 FROM enrollment_order_members m JOIN enrollment_confirmations c
                        ON c.enrollment_id = m.enrollment_id WHERE m.order_id = ? LIMIT 1', [$orderId])->fetchColumn()) {
                        throw new DomainException('По этому приказу уже подтверждено зачисление. Отмена через реестр недоступна.');
                    }
                    query("UPDATE enrollment_orders SET status = 'cancelled' WHERE id = ?", [$orderId]);
                    query('UPDATE enrollment_order_members SET active_enrollment_id = NULL WHERE order_id = ?', [$orderId]);
                    audit($actor, 'enrollment-order.cancel', $orderId);
                    $destination = $detailPath;
                    break;
                default:
                    throw new DomainException('Неизвестное действие.');
            }
            $db->commit();
            go($destination);
        }
    } catch (DomainException $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $error = $exception->getMessage();
        http_response_code(422);
    } catch (Throwable $exception) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $exception;
    }
}

if ($order) {
    $snapshot = json_decode($order['snapshot'], true, 512, JSON_THROW_ON_ERROR);
    $orderGroup = $snapshot['group'];
    $names = $snapshot['names'];
    $date = $order['order_on'];
    $number = enrollmentOrderNumber((int) $order['sequence_number']);
    $printOrder = $order['status'] !== 'cancelled' && ($_GET['print'] ?? '') === 'yes' && $error === '';
}
$candidates = $order || $printOrder ? [] : enrollmentOrderCandidates($groupId);
?><!doctype html>
<html lang="ru"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Приказ о зачислении · <?= h($orderGroup['code']) ?></title>
<link rel="stylesheet" href="<?= $printOrder ? '/schedule-sheet.css?v=3' : '/workspace-bright.css?v=assessment' ?>">
</head><body>
<?php if (!$printOrder): ?>
<main>
<p><a href="<?= h($groupPath) ?>">← К составу группы</a> · <a href="<?= h($registerPath) ?>">Приказы группы</a></p>
<section>
    <h1><?= $order ? 'Приказ № ' . h($number) : 'Черновик приказа о зачислении' ?></h1>
    <p>Группа <?= h($orderGroup['code']) ?> · <?= h($orderGroup['title']) ?></p>
    <p class="notice">Тестовый контур. Используйте вымышленные данные.</p>
    <?php if ($error !== ''): ?><p class="error" role="alert"><?= h($error) ?></p><?php endif ?>
    <?php if ($order): ?>
        <p><?= h(prettyDate($date)) ?> · <?= h(ENROLLMENT_ORDER_STATUSES[$order['status']]) ?></p>
        <ol><?php foreach ($names as $name): ?><li><?= h($name) ?></li><?php endforeach ?></ol>
        <?php if ($order['status'] === 'registered'): ?>
            <p><a class="action-link" href="<?= h($detailPath . '&print=yes') ?>">Открыть приказ для сохранения в PDF</a></p>
            <form method="post" enctype="multipart/form-data" action="<?= h($detailPath) ?>">
                <?= csrf() ?><input type="hidden" name="action" value="sign">
                <label>Подписанный PDF до 5 МБ<input type="file" name="signed_pdf" accept="application/pdf,.pdf" required></label>
                <p>Прикрепите PDF, который подписали на компьютере. Подпись проверяется в программе подписания.</p>
                <button>Прикрепить подписанный PDF</button>
            </form>
        <?php endif ?>
        <?php if ($order['has_signed_pdf']): ?>
            <p><a class="action-link" href="<?= h($detailPath . '&file=signed') ?>">Скачать подписанный PDF</a></p>
        <?php endif ?>
        <?php if ($order['status'] === 'signed'): ?>
            <p>Теперь зачисление можно подтвердить по каждому слушателю в составе группы.</p>
        <?php endif ?>
        <?php if ($order['status'] !== 'cancelled'): ?>
            <details><summary>Отменить приказ</summary>
            <?= form('cancel', 'Подтвердить отмену',
                '<label class="checkbox"><input type="checkbox" name="confirm_cancel" value="yes" required> Номер останется в реестре</label>', $detailPath) ?>
            </details>
        <?php endif ?>
    <?php elseif ($candidates): ?>
        <p>Выберите слушателей со статусом «На проверке». Записи из действующих приказов уже исключены.</p>
        <form method="post" action="<?= h($orderPath) ?>">
            <?= csrf() ?><input type="hidden" name="action" value="preview">
            <fieldset>
                <legend>Слушатели</legend>
                <?php foreach ($candidates as $id => $candidate): ?>
                    <label class="checkbox"><input type="checkbox" name="enrollments[]" value="<?= h($id) ?>">
                        <?= h($candidate['full_name']) ?></label>
                <?php endforeach ?>
            </fieldset>
            <button type="submit">Открыть черновик</button>
        </form>
    <?php else: ?>
        <p>Нет слушателей для нового приказа. Проверьте записи со статусом «На проверке» и действующие приказы группы.</p>
    <?php endif ?>
</section>
</main>
<?php else: ?>
<main class="schedule-sheet">
    <div class="schedule-print-tools">
        <a href="<?= h($order ? $detailPath : $orderPath) ?>">← <?= $order ? 'К приказу' : 'К выбору слушателей' ?></a>
        <?php if ($order): ?><p><kbd>Ctrl</kbd> + <kbd>P</kbd> или <kbd>⌘</kbd> + <kbd>P</kbd> — сохранить PDF для электронной подписи</p><?php endif ?>
        <?php if (!$order):
            $inputs = '<input type="hidden" name="request_key" value="' . h($key) . '">';
            foreach (array_keys($selection) as $id) {
                $inputs .= '<input type="hidden" name="enrollments[]" value="' . h($id) . '">';
            }
            echo form('register', 'Зарегистрировать приказ', $inputs, $orderPath);
        endif ?>
    </div>
    <article class="schedule-document">
        <header class="schedule-sheet-heading document-title">
            <p class="document-brand">ООО «БРИДЖ»<?= $order ? '' : ' · ЧЕРНОВИК' ?></p>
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
            <?php foreach ($names as $name): ?>
                <tr><td><?= ++$rowNumber ?></td><td><?= h($name) ?></td></tr>
            <?php endforeach ?>
            </tbody>
        </table>
    </article>
</main>
<?php endif ?>
</body></html>
