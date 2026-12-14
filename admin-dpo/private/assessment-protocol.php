<?php
declare(strict_types=1);
?><!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Черновик протокола · <?= h($assessmentGroup['code']) ?></title>
    <link rel="stylesheet" href="/schedule-sheet.css?v=2">
</head>
<body>
<main class="schedule-sheet">
    <div class="schedule-print-tools">
        <a href="<?= h($path) ?>">← К итоговой аттестации</a>
        <p><kbd>Ctrl</kbd> + <kbd>P</kbd> или <kbd>⌘</kbd> + <kbd>P</kbd> — печать или сохранение в PDF</p>
    </div>
    <article class="schedule-document">
        <header class="schedule-sheet-heading document-title">
            <p class="document-brand">ООО «БРИДЖ» · ТЕСТОВЫЙ КОНТУР · ЧЕРНОВИК</p>
            <h1>Протокол итоговой аттестации</h1>
            <dl>
                <div><dt>Протокол №</dt><dd>________________</dd></div>
                <div><dt>Дата аттестации</dt><dd><?= h(prettyDate($protocolDate)) ?></dd></div>
                <div><dt>Группа</dt><dd><?= h($assessmentGroup['code']) ?></dd></div>
                <div><dt>Программа</dt><dd><?= h($assessmentGroup['title']) ?> · ред. <?= h($assessmentGroup['revision']) ?></dd></div>
            </dl>
        </header>
        <table class="schedule-sheet-table" aria-label="Результаты итоговой аттестации">
            <thead><tr><th scope="col">№</th><th scope="col">ФИО слушателя</th><th scope="col">Результат</th><th scope="col">Попытка</th></tr></thead>
            <tbody>
            <?php $rowNumber = 0; ?>
            <?php foreach ($students as $id => $student): ?>
                <?php if (!isset($protocolRows[$id])) { continue; } ?>
                <?php $attempt = $protocolRows[$id]; ?>
                <tr>
                    <td><?= ++$rowNumber ?></td>
                    <td><?= h($student['full_name']) ?></td>
                    <td><?= h($results[$attempt['result']]) ?></td>
                    <td><?= h($attempt['attempt_no']) ?></td>
                </tr>
            <?php endforeach ?>
            </tbody>
        </table>
        <p class="schedule-sheet-total">Слушателей в протоколе: <?= h($rowNumber) ?></p>
        <div class="schedule-approval">
            <h2>Председатель комиссии</h2>
            <div class="approval-lines"><span>ФИО</span><span>Подпись</span><span>Дата</span></div>
        </div>
        <div class="schedule-approval">
            <h2>Члены комиссии</h2>
            <div class="approval-lines"><span>ФИО</span><span>Подпись</span><span>Дата</span></div>
            <div class="approval-lines"><span>ФИО</span><span>Подпись</span><span>Дата</span></div>
        </div>
    </article>
</main>
</body></html>
