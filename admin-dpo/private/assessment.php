<?php
declare(strict_types=1);

$groupId = filter_var($_GET['group'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$assessmentGroup = $groupId ? scheduleDocument($groupId) : false;
if (!$assessmentGroup) {
    http_response_code(404);
    exit('Группа не найдена.');
}

$path = '/?group=' . $groupId . '&tab=assessment';
$results = ['passed' => 'Пройдено', 'failed' => 'Не пройдено', 'absent' => 'Не явился'];
$today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Yekaterinburg')))->format('Y-m-d');
$notice = $_SESSION['assessment_notice'] ?? '';
unset($_SESSION['assessment_notice']);
$errorMessage = '';
$formValues = ['assessed_on' => '', 'basis' => '', 'result' => ''];
$editingEnrollment = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $provided = $_POST['csrf'] ?? null;
    if (!is_string($provided) || !hash_equals($_SESSION['csrf'], $provided)) {
        http_response_code(403);
        exit('Запрос отклонён. Обновите страницу.');
    }
    try {
        if (($_POST['action'] ?? '') !== 'assessment.record') {
            throw new DomainException('Неизвестное действие.');
        }
        $editingEnrollment = number('enrollment_id');
        foreach ($formValues as $key => $unused) {
            $value = $_POST[$key] ?? null;
            if (is_string($value) && strlen($value) <= 720) {
                $formValues[$key] = $value;
            }
        }
        $assessedOn = dateField('assessed_on');
        $result = choice('result', $results);
        $basis = field('basis');
        $requestKey = field('request_key', 48);
        if (!preg_match('/\A[a-f0-9]{48}\z/', $requestKey)) {
            throw new DomainException('Форма устарела. Откройте её заново.');
        }
        if ($assessedOn < $assessmentGroup['starts_on'] || $assessedOn > $today) {
            throw new DomainException('Дата попытки должна быть не раньше начала обучения и не позже сегодняшнего дня.');
        }

        $db->beginTransaction();
        $available = query("SELECT id FROM enrollments WHERE id = ? AND group_id = ?
            AND status IN ('enrolled', 'studying', 'completed') FOR UPDATE", [$editingEnrollment, $groupId])->fetchColumn();
        if ($available === false) {
            throw new DomainException('Запись недоступна для аттестации в этой группе.');
        }
        $known = query('SELECT enrollment_id FROM final_assessments WHERE request_key = ?', [$requestKey])->fetchColumn();
        if ($known !== false) {
            if ((int) $known !== $editingEnrollment) {
                throw new DomainException('Форма устарела. Откройте её заново.');
            }
            $db->commit();
            $_SESSION['assessment_notice'] = 'Эта попытка уже сохранена.';
            go($path . '#assessment-' . $editingEnrollment);
        }
        $last = query('SELECT attempt_no, assessed_on, result, basis FROM final_assessments WHERE enrollment_id = ?
            ORDER BY attempt_no DESC LIMIT 1', [$editingEnrollment])->fetch();
        if ($last && $last['assessed_on'] > $assessedOn) {
            throw new DomainException('Дата новой попытки не может быть раньше даты предыдущей.');
        }
        if ($last && $last['assessed_on'] === $assessedOn && $last['result'] === $result && $last['basis'] === $basis) {
            throw new DomainException('Такая попытка уже есть в истории.');
        }
        $number = (int) ($last['attempt_no'] ?? 0) + 1;
        query('INSERT INTO final_assessments (enrollment_id, attempt_no, assessed_on, result, basis,
            recorded_by, recorded_at, request_key) VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?)',
            [$editingEnrollment, $number, $assessedOn, $result, $basis, $actor, $requestKey]);
        audit($actor, 'assessment.record', (int) $db->lastInsertId());
        $db->commit();
        $_SESSION['assessment_notice'] = 'Попытка №' . $number . ' сохранена.';
        go($path . '#assessment-' . $editingEnrollment);
    } catch (DomainException | PDOException $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($error instanceof PDOException && $error->getCode() !== '23000') {
            throw $error;
        }
        $errorMessage = $error instanceof DomainException ? $error->getMessage() : 'Попытку не удалось сохранить. Обновите страницу.';
        http_response_code(422);
    }
}

$students = query("SELECT e.id, s.full_name, e.status FROM enrollments e
    JOIN students s ON s.id = e.student_id
    WHERE e.group_id = ? AND (e.status IN ('enrolled', 'studying', 'completed') OR EXISTS (
        SELECT 1 FROM final_assessments a WHERE a.enrollment_id = e.id))
    ORDER BY s.full_name, e.id", [$groupId])->fetchAll(PDO::FETCH_UNIQUE);
$history = [];
foreach (query('SELECT a.enrollment_id, a.attempt_no, a.assessed_on, a.result, a.basis
    FROM final_assessments a JOIN enrollments e ON e.id = a.enrollment_id
    WHERE e.group_id = ? ORDER BY a.enrollment_id, a.attempt_no DESC', [$groupId]) as $attempt) {
    $history[$attempt['enrollment_id']][] = $attempt;
}


$protocolAttempts = [];
foreach ($history as $id => $attempts) {
    foreach ($attempts as $attempt) {
        $date = $attempt['assessed_on'];
        $protocolAttempts[$date][$id] ??= $attempt;
    }
}
krsort($protocolAttempts);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && array_key_exists('protocol_date', $_GET)) {
    $protocolDate = $_GET['protocol_date'];
    if (!is_string($protocolDate) || !isset($protocolAttempts[$protocolDate])) {
        http_response_code(404);
        exit('На выбранную дату результатов нет.');
    }
    $protocolRows = $protocolAttempts[$protocolDate];
    require __DIR__ . '/assessment-protocol.php';
    return;
}

?><!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Итоговая аттестация · ООО "БРИДЖ"</title><link rel="stylesheet" href="/workspace-bright.css?v=assessment"></head>
<body><main>
<p><a href="/?group=<?= h($groupId) ?>#group-details">← К карточке группы</a></p>
<header class="workspace-header">
    <div><p class="workspace-brand">ООО "БРИДЖ"</p><h1>Итоговая аттестация</h1>
    <p>Группа <?= h($assessmentGroup['code']) ?> · <?= h($assessmentGroup['title']) ?></p>
    <p class="workspace-note">Пересдача — тоже шаг вперёд</p></div><?= mascot('blob') ?>
</header>
<p class="notice">Тестовый контур. Используйте вымышленные данные.</p>
<?php if ($notice !== ''): ?><p class="notice" role="status"><?= h($notice) ?></p><?php endif ?>
<?php if ($errorMessage !== '' && !isset($students[$editingEnrollment])): ?><p class="error" role="alert"><?= h($errorMessage) ?></p><?php endif ?>
<section>
    <h2>Протокол аттестации</h2>
    <?php if ($protocolAttempts): ?>
        <form method="get" action="/">
            <input type="hidden" name="group" value="<?= h($groupId) ?>">
            <input type="hidden" name="tab" value="assessment">
            <label for="protocol-date">Дата аттестации</label>
            <select id="protocol-date" name="protocol_date">
                <?php foreach (array_keys($protocolAttempts) as $date): ?>
                    <option value="<?= h($date) ?>"><?= h(prettyDate($date)) ?></option>
                <?php endforeach ?>
            </select>
            <button type="submit">Открыть черновик протокола</button>
        </form>
        <p>В черновик попадёт последняя попытка каждого слушателя за выбранный день.</p>
    <?php else: ?>
        <p>Черновик можно открыть после сохранения первой попытки аттестации.</p>
    <?php endif ?>
</section>
<section>
    <h2>Результаты по слушателям</h2>
    <?php if (!$students): ?><p>В группе пока нет зачисленных слушателей.</p><?php endif ?>
    <?php foreach ($students as $id => $student):
        $attempts = $history[$id] ?? [];
        $latest = $attempts[0]['result'] ?? null;
        $canRecord = in_array($student['status'], ['enrolled', 'studying', 'completed'], true);
        $edit = $editingEnrollment === (int) $id;
        $values = $edit ? $formValues : ['assessed_on' => '', 'basis' => '', 'result' => ''];
    ?>
    <article class="assessment-card" id="assessment-<?= h($id) ?>">
        <div class="assessment-heading">
            <h3><?= h($student['full_name']) ?></h3>
            <span class="enrollment-status assessment-result-<?= h($latest ?? 'pending') ?>"><?= h($results[$latest] ?? 'Нет результата') ?></span>
        </div>
        <?php if ($edit && $errorMessage !== ''): ?><p class="error" role="alert"><?= h($errorMessage) ?></p><?php endif ?>
        <?php if ($attempts): ?>
            <details><summary>История попыток · <?= h(count($attempts)) ?></summary>
            <ul><?php foreach ($attempts as $attempt): ?>
                <li>№ <?= h($attempt['attempt_no']) ?> · <?= h(prettyDate($attempt['assessed_on'])) ?> ·
                    <?= h($results[$attempt['result']]) ?><br>Основание: <?= h($attempt['basis']) ?></li>
            <?php endforeach ?></ul></details>
        <?php endif ?>
        <?php if ($canRecord): ?>
            <details<?= $edit ? ' open' : '' ?>><summary>Добавить попытку</summary>
            <?= form('assessment.record', 'Сохранить попытку',
                '<input type="hidden" name="enrollment_id" value="' . h($id) . '">' .
                '<input type="hidden" name="request_key" value="' . bin2hex(random_bytes(24)) . '">' .
                input('assessed_on', 'Дата аттестации', 'date', 10, $values['assessed_on']) .
                select('result', 'Результат', $results, $values['result']) .
                input('basis', 'Основание результата, например номер протокола', 'text', 180, $values['basis']),
                $path . '#assessment-' . $id) ?>
            </details>
        <?php endif ?>
    </article>
    <?php endforeach ?>
</section>
</main></body></html>
