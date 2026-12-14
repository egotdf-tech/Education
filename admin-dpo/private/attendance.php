<?php
declare(strict_types=1);

function attendanceQuery(PDO $connection, string $sql, array $parameters = []): PDOStatement
{
    $statement = $connection->prepare($sql);
    $statement->execute($parameters);
    return $statement;
}

function attendanceRoster(int $groupId, int $lessonId): array
{
    return query("SELECT e.id, s.full_name, a.mark, a.source FROM enrollments e
        JOIN students s ON s.id = e.student_id
        LEFT JOIN lesson_attendance a ON a.enrollment_id = e.id AND a.lesson_id = ?
        WHERE e.group_id = ? AND (e.status IN ('enrolled', 'studying', 'completed') OR a.enrollment_id IS NOT NULL)
        ORDER BY s.full_name, e.id", [$lessonId, $groupId])->fetchAll(PDO::FETCH_UNIQUE);
}

function attendancePortal(): ?PDO
{
    if (!is_file(__DIR__ . '/portal.php')) {
        return null;
    }
    $portal = require __DIR__ . '/portal.php';
    return new PDO($portal['dsn'], $portal['user'], $portal['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function portalImport(PDO $portal, string $course, string $lesson, array $mapping, array $roster): array
{
    $sourceLesson = attendanceQuery($portal, 'SELECT id FROM bridge_lessons
        WHERE id = ? AND course_id = ? AND cancelled = 0', [$lesson, $course])->fetchColumn();
    if ($sourceLesson === false) {
        throw new DomainException('Выберите действующее занятие выбранного курса.');
    }
    $members = attendanceQuery($portal, "SELECT u.id, u.name, a.format FROM bridge_memberships m
        JOIN bridge_users u ON u.id = m.user_id AND u.role = 'student'
        LEFT JOIN bridge_attendance a ON a.user_id = u.id AND a.lesson_id = ?
        WHERE m.course_id = ?", [$lesson, $course])->fetchAll(PDO::FETCH_UNIQUE);
    return attendanceImportRows($members, $mapping, $roster);
}

function attendanceImportRows(array $members, array $mapping, array $roster): array
{
    if (count($mapping) !== count($roster)) {
        throw new DomainException('Обновите список слушателей перед импортом.');
    }
    $matched = [];
    foreach ($mapping as $id => $userId) {
        if (!isset($roster[$id]) || !is_string($userId)) {
            throw new DomainException('Состав группы изменился. Откройте страницу заново.');
        }
        if ($userId === '') {
            continue;
        }
        if (!isset($members[$userId]) || isset($matched[$userId])) {
            throw new DomainException('Каждому слушателю сопоставьте отдельного студента выбранного курса.');
        }
        $matched[$userId] = true;
    }
    if (!$matched) {
        throw new DomainException('Сопоставьте хотя бы одного слушателя с кабинетом.');
    }
    $rows = [];
    foreach ($roster as $id => $student) {
        $userId = $mapping[$id] ?? '';
        $source = $members[$userId] ?? null;
        $mark = $source['format'] ?? null;
        $result = match (true) {
            $source === null => 'Без сопоставления',
            !in_array($mark, ['online', 'offline'], true) => 'Нет отметки в кабинете',
            $student['mark'] === null => 'Будет добавлено',
            $student['mark'] === $mark => 'Уже совпадает',
            default => 'Расхождение — отметка ДПО сохранится',
        };
        $rows[$id] = [
            'student' => $student['full_name'], 'user' => $source['name'] ?? '', 'mark' => $mark,
            'current' => $student['mark'], 'result' => $result, 'add' => $result === 'Будет добавлено',
        ];
    }
    return $rows;
}

$group = filter_var($_GET['group'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$lesson = filter_var($_GET['lesson'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$entry = $group && $lesson ? query('SELECT g.code, l.topic, l.lesson_on, l.starts_at, l.ends_at FROM group_lessons l
    JOIN training_groups g ON g.id = l.group_id
    LEFT JOIN lesson_cancellations c ON c.lesson_id = l.id
    WHERE l.id = ? AND g.id = ? AND c.lesson_id IS NULL', [$lesson, $group])->fetch() : false;
if (!$entry) {
    http_response_code(404);
    exit('Действующее занятие этой группы не найдено.');
}
$path = '/?group=' . $group . '&tab=attendance&lesson=' . $lesson;
$back = '/?group=' . $group . '&tab=schedule#lesson-' . $lesson;
$marks = ['' => 'Не отмечено', 'present' => 'Присутствовал', 'online' => 'Онлайн', 'offline' => 'Очно', 'absent' => 'Отсутствовал'];
$notice = $_SESSION['attendance_notice'] ?? '';
unset($_SESSION['attendance_notice']);
$errorMessage = '';
$excelAction = in_array($_POST['action'] ?? '', ['attendance.workbook_upload', 'attendance.workbook_preview'], true);
$roster = attendanceRoster($group, $lesson);
$rosterVersion = hash('sha256', serialize($roster));
$link = query('SELECT portal_course, portal_lesson FROM attendance_portal_lessons WHERE lesson_id = ?', [$lesson])->fetch();
$course = $_POST['portal_course'] ?? $_GET['portal_course'] ?? ($link['portal_course'] ?? '');
$course = is_string($course) && strlen($course) <= 40 ? $course : '';
$sourceLesson = $_POST['portal_lesson'] ?? ($course === ($link['portal_course'] ?? '') ? ($link['portal_lesson'] ?? '') : '');
require __DIR__ . '/attendance-xlsx.php';
$preview = null;
$excelPreview = null;
$workbook = $_SESSION['attendance_workbook'] ?? null;
$workbook = ($workbook && $workbook['group'] === $group && $workbook['lesson'] === $lesson) ? $workbook : null;
$workbookKey = $_POST['workbook_lesson'] ?? $_GET['workbook_lesson'] ?? '';
$workbookKey = is_string($workbookKey) && preg_match('/\A[a-f0-9]{64}\z/', $workbookKey) ? $workbookKey : '';
$workbookLesson = $workbook['lessons'][$workbookKey] ?? null;
$portal = null;
$portalUnavailable = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !hash_equals($_SESSION['csrf'], is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : '')) {
    http_response_code(403);
    exit('Запрос отклонён. Обновите страницу.');
}
try {
    $portal = attendancePortal();
} catch (Throwable) {
    $portalUnavailable = true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'attendance.workbook_upload') {
            if (!$roster) {
                throw new DomainException('В группе пока нет зачисленных слушателей.');
            }
            unset($_SESSION['attendance_workbook'], $_SESSION['attendance_preview']);
            $workbook = $workbookLesson = null;
            $lessons = readAttendanceWorkbook($_FILES['attendance_file'] ?? []);
            $_SESSION['attendance_workbook'] = [
                'group' => $group, 'lesson' => $lesson, 'lessons' => $lessons,
            ];
            go($path . '#excel-import');
        } elseif ($action === 'attendance.workbook_preview') {
            if (!$workbookLesson || !empty($workbookLesson['ambiguous'])) {
                throw new DomainException('Выберите занятие без совпадающих строк слушателей в отчёте.');
            }
            $mapping = $_POST['workbook_student'] ?? null;
            if (!is_array($mapping)) {
                throw new DomainException('Сопоставьте слушателей перед импортом.');
            }
            $excelPreview = [
                'token' => bin2hex(random_bytes(24)), 'group' => $group, 'lesson' => $lesson,
                'workbook_lesson' => $workbookKey, 'mapping' => $mapping,
                'rows' => attendanceImportRows($workbookLesson['members'], $mapping, $roster),
            ];
            $_SESSION['attendance_preview'] = $excelPreview;
        } elseif ($action === 'attendance.preview') {
            if (!$portal) {
                throw new DomainException('Источник посещаемости пока недоступен.');
            }
            $mapping = $_POST['portal_student'] ?? null;
            if (!is_array($mapping) || count($mapping) !== count($roster)) {
                throw new DomainException('Обновите список слушателей перед импортом.');
            }
            $sourceLesson = field('portal_lesson', 40);
            $preview = [
                'token' => bin2hex(random_bytes(24)), 'group' => $group, 'lesson' => $lesson,
                'course' => $course, 'sourceLesson' => $sourceLesson, 'mapping' => $mapping,
                'rows' => portalImport($portal, $course, $sourceLesson, $mapping, $roster),
            ];
            $_SESSION['attendance_preview'] = $preview;
        } elseif (in_array($action, ['attendance.save', 'attendance.import'], true)) {
            $db->beginTransaction();
            query('SELECT id FROM training_groups WHERE id = ? FOR UPDATE', [$group]);
            $active = query('SELECT l.id FROM group_lessons l LEFT JOIN lesson_cancellations c ON c.lesson_id = l.id
                WHERE l.id = ? AND l.group_id = ? AND c.lesson_id IS NULL', [$lesson, $group])->fetchColumn();
            if ($active === false) {
                throw new DomainException('Занятие убрали из расписания. Отметки не сохранены.');
            }
            $current = attendanceRoster($group, $lesson);
            if ($action === 'attendance.save') {
                $requested = $_POST['mark'] ?? null;
                if (!hash_equals(hash('sha256', serialize($current)), field('version', 64)) ||
                    !is_array($requested) || count($requested) !== count($current)) {
                    throw new DomainException('Список или отметки изменились. Обновите страницу перед сохранением.');
                }
                foreach ($requested as $id => $mark) {
                    if (!isset($current[$id]) || !is_string($mark) || !array_key_exists($mark, $marks)) {
                        throw new DomainException('Строка или отметка недоступна.');
                    }
                    if ($mark === ($current[$id]['mark'] ?? '')) {
                        continue;
                    }
                    if ($mark === '') {
                        query('DELETE FROM lesson_attendance WHERE lesson_id = ? AND enrollment_id = ?', [$lesson, $id]);
                    } else {
                        query("INSERT INTO lesson_attendance (lesson_id, enrollment_id, mark, source, updated_by, updated_at)
                            VALUES (?, ?, ?, 'manual', ?, UTC_TIMESTAMP())
                            ON DUPLICATE KEY UPDATE mark = ?, source = 'manual', updated_by = ?, updated_at = UTC_TIMESTAMP()",
                            [$lesson, $id, $mark, $actor, $mark, $actor]);
                    }
                    audit($actor, 'attendance.manual', (int) $id);
                }
                $savedNotice = 'Отметки сохранены.';
            } else {
                $saved = $_SESSION['attendance_preview'] ?? null;
                $fromWorkbook = isset($saved['workbook_lesson']);
                if (!$saved || $saved['group'] !== $group || $saved['lesson'] !== $lesson ||
                    !hash_equals($saved['token'], field('preview_token', 48))) {
                    throw new DomainException('Предпросмотр устарел. Откройте его заново.');
                }
                if ($fromWorkbook) {
                    $savedLesson = $workbook['lessons'][$saved['workbook_lesson']] ?? null;
                    if (!$savedLesson || !empty($savedLesson['ambiguous'])) {
                        throw new DomainException('Файл отчёта нужно загрузить заново.');
                    }
                    $rows = attendanceImportRows($savedLesson['members'], $saved['mapping'], $current);
                } else {
                    if (!$portal) {
                        throw new DomainException('Источник посещаемости пока недоступен.');
                    }
                    $rows = portalImport($portal, $saved['course'], $saved['sourceLesson'], $saved['mapping'], $current);
                }
                if ($rows !== $saved['rows']) {
                    throw new DomainException('Отметки или состав изменились. Проверьте новый предпросмотр.');
                }
                if (!$fromWorkbook) {
                    query('INSERT INTO attendance_portal_lessons (lesson_id, portal_course, portal_lesson) VALUES (?, ?, ?)
                        ON DUPLICATE KEY UPDATE portal_course = ?, portal_lesson = ?',
                        [$lesson, $saved['course'], $saved['sourceLesson'], $saved['course'], $saved['sourceLesson']]);
                }
                $added = 0;
                foreach ($rows as $id => $row) {
                    if (!$fromWorkbook) {
                        $userId = $saved['mapping'][$id] ?? '';
                        if ($userId === '') {
                            query('DELETE FROM attendance_portal_students WHERE enrollment_id = ? AND portal_course = ?', [$id, $saved['course']]);
                        } else {
                            query('INSERT INTO attendance_portal_students (enrollment_id, portal_course, portal_user) VALUES (?, ?, ?)
                                ON DUPLICATE KEY UPDATE portal_user = ?', [$id, $saved['course'], $userId, $userId]);
                        }
                    }
                    if ($row['add']) {
                        query("INSERT INTO lesson_attendance (lesson_id, enrollment_id, mark, source, updated_by, updated_at)
                            VALUES (?, ?, ?, 'portal', ?, UTC_TIMESTAMP())", [$lesson, $id, $row['mark'], $actor]);
                        $added++;
                        audit($actor, 'attendance.portal', (int) $id);
                    }
                }
                audit($actor, 'attendance.import', $lesson);
                $savedNotice = 'Импорт завершён. Добавлено отметок: ' . $added . '.';
            }
            $db->commit();
            if ($action === 'attendance.import') {
                unset($_SESSION['attendance_preview']);
                if ($fromWorkbook) {
                    unset($_SESSION['attendance_workbook']);
                }
            }
            $_SESSION['attendance_notice'] = $savedNotice;
            go($path);
        } else {
            throw new DomainException('Неизвестное действие.');
        }
    } catch (DomainException | PDOException $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $errorMessage = $error instanceof DomainException ? $error->getMessage() : 'Не удалось сохранить данные. Повторите проверку.';
        http_response_code(422);
    }
}
$courses = $sourceLessons = $portalStudents = $mappings = [];
if ($portal) {
    try {
        $courses = attendanceQuery($portal, 'SELECT id, title FROM bridge_courses ORDER BY title, id')->fetchAll(PDO::FETCH_KEY_PAIR);
        if (isset($courses[$course])) {
            foreach (attendanceQuery($portal, 'SELECT id, title, start_at FROM bridge_lessons
                WHERE course_id = ? AND cancelled = 0 ORDER BY start_at, id', [$course]) as $item) {
                $date = (new DateTimeImmutable('@' . $item['start_at']))->setTimezone(new DateTimeZone('Asia/Yekaterinburg'));
                $sourceLessons[$item['id']] = $date->format('d.m.Y H:i') . ' · ' . $item['title'];
            }
            foreach (attendanceQuery($portal, "SELECT u.id, u.name FROM bridge_memberships m
                JOIN bridge_users u ON u.id = m.user_id AND u.role = 'student'
                WHERE m.course_id = ? ORDER BY u.name, u.id", [$course]) as $item) {
                $portalStudents[$item['id']] = $item['name'] . ' · ID ' . $item['id'];
            }
            $mappings = $preview['mapping'] ?? query('SELECT a.enrollment_id, a.portal_user FROM attendance_portal_students a
                JOIN enrollments e ON e.id = a.enrollment_id WHERE e.group_id = ? AND a.portal_course = ?',
                [$group, $course])->fetchAll(PDO::FETCH_KEY_PAIR);
        }
    } catch (PDOException) {
        $portalUnavailable = true;
        $courses = [];
    }
}

?><!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Посещаемость · ООО "БРИДЖ"</title><link rel="stylesheet" href="/workspace-bright.css?v=attendance"></head>
<body><main>
<p><a href="<?= h($back) ?>">← К расписанию группы</a></p>
<header class="workspace-header"><div><p class="workspace-brand">ООО "БРИДЖ"</p><h1>Посещаемость</h1>
<p>Группа <?= h($entry['code']) ?> · <?= h(prettyDate($entry['lesson_on'])) ?> · <?= h(substr($entry['starts_at'], 0, 5)) ?>–<?= h(substr($entry['ends_at'], 0, 5)) ?></p>
<p class="workspace-note">Даже одна отметка имеет значение</p></div><?= mascot('eye') ?></header>
<?php if ($errorMessage !== '' && !$excelAction): ?><p class="error" role="alert"><?= h($errorMessage) ?></p><?php endif ?>
<?php if ($notice !== ''): ?><p class="notice" role="status"><?= h($notice) ?></p><?php endif ?>
<section><h2><?= h($entry['topic']) ?></h2>
<?php if (!$roster): ?><p>В группе пока нет зачисленных слушателей.</p>
<?php else:
    $manualFields = '<input type="hidden" name="version" value="' . h($rosterVersion) . '">';
    foreach ($roster as $id => $student) {
        $manualFields .= select('mark[' . $id . ']', $student['full_name'], $marks, $student['mark']) .
            ($student['source'] === 'portal' ? '<small>Из учебного кабинета</small>' : '');
    }
    echo form('attendance.save', 'Сохранить отметки', $manualFields, $path);
endif ?>
</section>
<section id="excel-import"><h2>Импорт из Excel-отчёта кабинета</h2>
<?php if ($errorMessage !== '' && $excelAction): ?><p class="error" role="alert"><?= h($errorMessage) ?></p><?php endif ?>
<?php if (!$roster): ?><p>Импорт станет доступен после зачисления слушателей.</p>
<?php else: ?>
<p>Выгрузите отчёт из кабинета и загрузите исходный XLSX-файл.</p>
<form method="post" action="<?= h($path . '#excel-import') ?>" enctype="multipart/form-data">
    <?= csrf() ?><input type="hidden" name="action" value="attendance.workbook_upload">
    <label>Файл отчёта <input type="file" name="attendance_file" accept=".xlsx" required></label>
    <button>Загрузить отчёт</button>
</form>
<?php if ($workbook): ?>
<form method="get" action="/">
    <input type="hidden" name="group" value="<?= h($group) ?>"><input type="hidden" name="lesson" value="<?= h($lesson) ?>">
    <input type="hidden" name="tab" value="attendance">
    <?= select('workbook_lesson', 'Курс и занятие из Excel', array_map(static fn(array $item): string => $item['label'], $workbook['lessons']), $workbookKey) ?>
    <button>Показать слушателей из Excel</button>
</form>
<?php if ($workbookLesson):
    if (!empty($workbookLesson['ambiguous'])): ?>
    <p class="error" role="status">В отчёте есть совпадающие строки для этого занятия. Выберите другое занятие или сверьте отчёт.</p>
    <?php else:
    $labels = [];
    foreach ($workbookLesson['members'] as $id => $student) {
        $labels[$id] = $student['name'] . ($student['login'] === '' ? '' : ' · ' . $student['login']);
    }
    $fields = '<input type="hidden" name="workbook_lesson" value="' . h($workbookKey) . '">';
    foreach ($roster as $id => $student) {
        $fields .= select('workbook_student[' . $id . ']', $student['full_name'], ['' => 'Без сопоставления'] + $labels,
            $excelPreview['mapping'][$id] ?? '');
    }
    echo form('attendance.workbook_preview', 'Предпросмотр из Excel', $fields, $path . '#excel-import');
    endif;
endif;
if ($excelPreview): ?>
    <h3>Предпросмотр из Excel</h3>
    <ul><?php foreach ($excelPreview['rows'] as $row): ?>
        <li><strong><?= h($row['student']) ?></strong><?= $row['user'] === '' ? '' : ' · ' . h($row['user']) ?>
            <br>Кабинет: <?= h($marks[$row['mark'] ?? ''] ?? 'Не отмечено') ?>
            · ДПО: <?= h($marks[$row['current'] ?? '']) ?> · <?= h($row['result']) ?></li>
    <?php endforeach ?></ul>
    <?= form('attendance.import', 'Подтвердить импорт', '<input type="hidden" name="preview_token" value="' . h($excelPreview['token']) . '">', $path) ?>
<?php endif; endif; endif; ?>
</section>
<?php if ($portal || $portalUnavailable): ?>
<section><h2>Прямой импорт из учебного кабинета</h2>
<?php if ($portalUnavailable): ?><p>Подключение к кабинету пока недоступно.</p>
<?php elseif (!$portal): ?><p>Источник для чтения ещё не подключён.</p>
<?php elseif (!$courses): ?><p>В кабинете пока нет курсов.</p>
<?php elseif ($roster): ?>
<form method="get" action="/">
    <input type="hidden" name="group" value="<?= h($group) ?>"><input type="hidden" name="lesson" value="<?= h($lesson) ?>">
    <input type="hidden" name="tab" value="attendance">
    <?= select('portal_course', 'Курс кабинета', $courses, $course) ?>
    <button>Показать занятия курса</button>
</form>
<?php if ($sourceLessons && $portalStudents):
    $fields = '<input type="hidden" name="portal_course" value="' . h($course) . '">' .
        select('portal_lesson', 'Занятие кабинета', $sourceLessons, is_string($sourceLesson) ? $sourceLesson : '');
    foreach ($roster as $id => $student) {
        $fields .= select('portal_student[' . $id . ']', $student['full_name'], ['' => 'Без сопоставления'] + $portalStudents,
            $mappings[$id] ?? '');
    }
    echo form('attendance.preview', 'Предпросмотр импорта', $fields, $path);
elseif (isset($courses[$course])): ?><p>В этом курсе пока нет подходящих занятий или студентов.</p><?php endif ?>
<?php if ($preview): ?>
    <h3>Предпросмотр импорта</h3>
    <ul><?php foreach ($preview['rows'] as $row): ?>
        <li><strong><?= h($row['student']) ?></strong><?= $row['user'] === '' ? '' : ' · ' . h($row['user']) ?>
            <br>Кабинет: <?= h($marks[$row['mark'] ?? ''] ?? 'Не отмечено') ?>
            · ДПО: <?= h($marks[$row['current'] ?? '']) ?> · <?= h($row['result']) ?></li>
    <?php endforeach ?></ul>
    <?= form('attendance.import', 'Подтвердить импорт', '<input type="hidden" name="preview_token" value="' . h($preview['token']) . '">', $path) ?>
<?php endif ?>
<?php endif ?>
</section>
<?php endif ?>
</main></body></html>
