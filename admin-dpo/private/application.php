<?php
declare(strict_types=1);

function query(string $sql, array $values = []): PDOStatement
{
    global $db;
    $statement = $db->prepare($sql);
    $statement->execute($values);
    return $statement;
}

function h(string|int $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function field(string $name, int $max = 180): string
{
    $value = $_POST[$name] ?? '';
    if (!is_string($value) || strlen($value) > $max * 4 || !preg_match('/\A.{1,' . $max . '}\z/us', trim($value))) {
        throw new DomainException('Проверьте заполнение полей.');
    }
    return trim($value);
}

function choice(string $name, array $options): string
{
    $value = field($name, 40);
    if (!array_key_exists($value, $options)) {
        throw new DomainException('Выберите допустимое значение.');
    }
    return $value;
}

function number(string $name, int $max = PHP_INT_MAX): int
{
    $value = filter_var(field($name, 19), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
    if ($value === false) {
        throw new DomainException('Введите допустимое число.');
    }
    return $value;
}

function dateField(string $name): string
{
    $value = field($name, 10);
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value || $value < '1900-01-01') {
        throw new DomainException('Введите корректную дату.');
    }
    return $value;
}

function go(string $path = '/'): never
{
    header('Location: ' . $path, true, 303);
    exit;
}

function csrf(): string
{
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

function form(string $action, string $label, string $fields = '', string $target = '/'): string
{
    return '<form method="post" action="' . h($target) . '">' . csrf() . '<input type="hidden" name="action" value="' . h($action) .
        '">' . $fields . '<button>' . h($label) . '</button></form>';
}

function input(string $name, string $label, string $type = 'text', int $max = 180, string $value = ''): string
{
    $limit = in_array($type, ['text', 'password'], true) ? ' maxlength="' . $max . '"' : '';
    return '<label>' . h($label) . '<input name="' . h($name) . '" type="' . h($type) . '" value="' . h($value) . '"' . $limit . ' required></label>';
}

function select(string $name, string $label, array $options, int|string|null $selected = null): string
{
    $required = array_key_exists('', $options) ? '>' : ' required><option value="">Выберите</option>';
    $markup = '<label>' . h($label) . '<select name="' . h($name) . '"' . $required;
    foreach ($options as $key => $value) {
        $active = (string) $key === (string) $selected ? ' selected' : '';
        $markup .= '<option value="' . h($key) . '"' . $active . '>' . h($value) . '</option>';
    }
    return $markup . '</select></label>';
}

function studentDetails(?int $except = null): array
{
    $name = field('full_name');
    $birth = dateField('birth_date');
    $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Yekaterinburg'));
    if ($birth > $today->format('Y-m-d')) {
        throw new DomainException('Дата рождения не может быть в будущем.');
    }
    $duplicate = query('SELECT id FROM students WHERE full_name = ? AND birth_date = ? AND id <> ? LIMIT 1',
        [$name, $birth, $except ?? 0])->fetchColumn();
    if ($duplicate !== false && ($_POST['confirm_duplicate'] ?? '') !== 'yes') {
        throw new DomainException('Найдена похожая карточка. Проверьте данные или подтвердите, что это разные слушатели.');
    }
    return [$name, $birth];
}

function mascot(string $variant): string
{
    return '<span class="mascot mascot--' . h($variant) . '" aria-hidden="true">' .
        '<span class="mascot-body"><span class="mascot-face"></span></span></span>';
}

function timeField(string $name): string
{
    $value = field($name, 5);
    if (!preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $value)) {
        throw new DomainException('Укажите время в формате ЧЧ:ММ.');
    }
    return $value . ':00';
}

function scheduleDates(string $first, string $last, array $weekdays, array $period): array
{
    if ($first < $period['starts_on'] || $last > $period['ends_on'] || $first > $last) {
        throw new DomainException('Укажите диапазон дат внутри периода группы.');
    }
    $start = new DateTimeImmutable($first);
    $end = new DateTimeImmutable($last);
    if ($start->diff($end)->days > 365) {
        throw new DomainException('За один раз можно составить расписание на диапазон до 366 дней.');
    }
    $dates = [];
    for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) {
        if (in_array($day->format('N'), $weekdays, true)) {
            $dates[] = $day->format('Y-m-d');
        }
    }
    if (!$dates) {
        throw new DomainException('В выбранном диапазоне нет занятий для указанных дней недели.');
    }
    return $dates;
}

function scheduleConflicts(int $groupId, array $dates, string $start, string $end, int $except = 0): array
{
    $hits = query('SELECT DISTINCT l.lesson_on FROM group_lessons l
        LEFT JOIN lesson_cancellations c ON c.lesson_id = l.id
        WHERE l.group_id = ? AND l.lesson_on BETWEEN ? AND ?
        AND l.starts_at < ? AND l.ends_at > ? AND l.id <> ? AND c.lesson_id IS NULL',
        [$groupId, $dates[0], $dates[count($dates) - 1], $end, $start, $except])->fetchAll(PDO::FETCH_COLUMN);
    return array_fill_keys(array_intersect($dates, $hits), true);
}

function scheduleLessons(int $groupId): array
{
    return query('SELECT l.id, l.lesson_on, l.starts_at, l.ends_at, l.topic, l.academic_hours, c.lesson_id AS cancelled
        FROM group_lessons l LEFT JOIN lesson_cancellations c ON c.lesson_id = l.id
        WHERE l.group_id = ? ORDER BY l.lesson_on, l.starts_at, l.id', [$groupId])->fetchAll();
}

function scheduleDocument(int $groupId, bool $lock = false): array|false
{
    return query('SELECT g.code, g.starts_on, g.ends_on, r.title, r.revision, r.hours
        FROM training_groups g JOIN program_revisions r ON r.id = g.revision_id WHERE g.id = ?'
        . ($lock ? ' FOR UPDATE' : ''), [$groupId])->fetch();
}

function scheduleVersionTime(string $date): string
{
    return (new DateTimeImmutable($date, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Asia/Yekaterinburg'))->format('d.m.Y H:i');
}

function activeLessons(array $rows): array
{
    return array_filter($rows, static fn(array $lesson): bool => $lesson['cancelled'] === null);
}

function prettyDate(string $date): string
{
    return (new DateTimeImmutable($date))->format('d.m.Y');
}

function audit(int $actor, string $action, int $id): void
{
    query('INSERT INTO audit_events (actor_id, action, entity_id, occurred_at) VALUES (?, ?, ?, UTC_TIMESTAMP())',
        [$actor, $action, $id]);
}

function authenticate(): void
{
    global $db;
    $login = strtolower(field('login', 60));
    $password = $_POST['password'] ?? '';
    if (!is_string($password) || strlen($password) > 72) {
        throw new DomainException('Проверьте логин и пароль.');
    }

    $now = time();
    $window = intdiv($now, 900);
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $keys = [
        hash('sha256', 'ip:' . $ip . ':' . $window, true),
        hash('sha256', 'login:' . $login . ':' . $window, true),
    ];
    query('DELETE FROM login_attempts WHERE expires_at < UTC_TIMESTAMP()');
    $db->beginTransaction();
    $limited = false;
    foreach ($keys as $key) {
        query('INSERT INTO login_attempts (bucket, attempts, expires_at) VALUES (?, 1, UTC_TIMESTAMP() + INTERVAL 15 MINUTE)
            ON DUPLICATE KEY UPDATE attempts = attempts + 1', [$key]);
        $limited = (int) query('SELECT attempts FROM login_attempts WHERE bucket = ?', [$key])->fetchColumn() > 10 || $limited;
    }
    $db->commit();
    if ($limited) {
        http_response_code(429);
        throw new DomainException('Слишком много попыток. Попробуйте через 15 минут.');
    }

    $admin = query('SELECT id, password_hash FROM administrators WHERE login = ?', [$login])->fetch();
    $hash = $admin['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    $valid = password_verify($password, $hash);
    if (!$valid || !$admin) {
        http_response_code(401);
        throw new DomainException('Проверьте логин и пароль.');
    }
    audit((int) $admin['id'], 'login', (int) $admin['id']);
    session_regenerate_id(true);
    $_SESSION = ['actor' => (int) $admin['id'], 'csrf' => bin2hex(random_bytes(32)), 'last_seen' => $now];
}

$levels = ['vocational' => 'Среднее профессиональное', 'higher' => 'Высшее'];
$educationStatuses = ['completed' => 'Получено', 'in_progress' => 'Обучение продолжается'];
$kinds = ['advanced' => 'Повышение квалификации', 'retraining' => 'Профессиональная переподготовка'];
$financing = ['student' => 'Слушатель', 'employer' => 'Работодатель', 'bridge' => 'ООО "БРИДЖ"'];
$enrollmentStatuses = [
    'draft' => 'Черновик',
    'review' => 'На проверке',
    'enrolled' => 'Зачислен',
    'studying' => 'Обучается',
    'completed' => 'Завершил обучение',
    'expelled' => 'Отчислен',
];
$reviewTransitions = [
    'enrollment.request_review' => ['from' => 'draft', 'to' => 'review', 'label' => 'На проверку'],
    'enrollment.return_to_draft' => ['from' => 'review', 'to' => 'draft', 'label' => 'Вернуть в черновики'],
];
$weekdays = ['1' => 'Пн', '2' => 'Вт', '3' => 'Ср', '4' => 'Чт', '5' => 'Пт', '6' => 'Сб', '7' => 'Вс'];
$actor = $_SESSION['actor'] ?? null;
$actor = $actor && query('SELECT id FROM administrators WHERE id = ?', [$actor])->fetchColumn() ? $actor : null;
if ($actor && ($_GET['tab'] ?? '') === 'attendance') {
    require __DIR__ . '/attendance.php';
    return;
}
if ($actor && ($_GET['tab'] ?? '') === 'assessment') {
    require __DIR__ . '/assessment.php';
    return;
}

require_once __DIR__ . '/enrollment-order-data.php';
if ($actor && ($_GET['tab'] ?? '') === 'enrollment-order-register') {
    require __DIR__ . '/enrollment-order-register.php';
    return;
}
if ($actor && ($_GET['tab'] ?? '') === 'enrollment-order') {
    require __DIR__ . '/enrollment-order.php';
    return;
}

$errorMessage = '';
$editId = filter_var($_GET['student'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$destination = '/';
$groupId = filter_var($_GET['group'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$scheduleTab = ($_GET['tab'] ?? '') === 'schedule';
$previewSubmitted = $scheduleTab && ($_POST['action'] ?? '') === 'lesson.batch_preview';
$generatorSubmitted = $previewSubmitted || ($scheduleTab && ($_POST['action'] ?? '') === 'lesson.batch_save');
if ($actor && array_key_exists('group', $_GET) &&
    (!$groupId || query('SELECT id FROM training_groups WHERE id = ?', [$groupId])->fetchColumn() === false)) {
    http_response_code(404);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $provided = $_POST['csrf'] ?? null;
    if (!is_string($provided) || !hash_equals($_SESSION['csrf'], $provided)) {
        http_response_code(403);
        exit('Запрос отклонён. Обновите страницу.');
    }
    try {
        $action = field('action', 30);
        if (!$actor) {
            if ($action !== 'login') {
                http_response_code(403);
                exit('Требуется вход.');
            }
            authenticate();
            go();
        }
        if ($action === 'logout') {
            $_SESSION = [];
            session_regenerate_id(true);
            go();
        }
        if (in_array($action, ['student.search', 'group.filter'], true)) {
            $search = $_POST['search'] ?? '';
            if (!is_string($search) || strlen($search) > 720 || !preg_match('/\A.{0,180}\z/us', $search)) {
                throw new DomainException('Введите до 180 символов для поиска.');
            }
            if ($action === 'student.search') {
                $_SESSION['student_search'] = trim($search);
                go('/#student-list');
            }
            $filterGroup = number('group_id');
            $filterStatus = $_POST['status'] ?? '';
            if ($filterStatus !== '' && (!is_string($filterStatus) || !isset($enrollmentStatuses[$filterStatus]))) {
                throw new DomainException('Выберите допустимый статус.');
            }
            $_SESSION['group_filter'] = ['group_id' => $filterGroup, 'search' => trim($search), 'status' => $filterStatus];
            go('/?group=' . $filterGroup . '#group-details');
        }
        if ($action === 'lesson.batch_preview') {
            $batchGroup = number('group_id');
            unset($_SESSION['schedule_preview']);
            $period = query('SELECT starts_on, ends_on FROM training_groups WHERE id = ?', [$batchGroup])->fetch();
            if (!$period) {
                throw new DomainException('Группа не найдена.');
            }
            $days = $_POST['weekdays'] ?? [];
            if (!is_array($days) || count($days) < 1 || count($days) > 7 ||
                array_filter($days, static fn($day): bool => !is_string($day) || !isset($weekdays[$day]))) {
                throw new DomainException('Отметьте хотя бы один день недели.');
            }
            $first = dateField('first_on');
            $last = dateField('last_on');
            $start = timeField('starts_at');
            $end = timeField('ends_at');
            if ($start >= $end) {
                throw new DomainException('Окончание занятия должно быть позже начала.');
            }
            $dates = scheduleDates($first, $last, $days, $period);
            $_SESSION['schedule_preview'] = [
                'token' => bin2hex(random_bytes(24)), 'group' => $batchGroup, 'dates' => $dates,
                'first' => $first, 'last' => $last, 'weekdays' => $days, 'start' => $start, 'end' => $end, 'topic' => field('topic'), 'hours' => number('academic_hours', 65535),
            ];
            go('/?group=' . $batchGroup . '&tab=schedule#schedule-preview');
        }
        $db->beginTransaction();
        $entityId = null;
        $changedGroupId = null;
        $savedBatch = false;
        $scheduleMessage = null;
        switch ($action) {
            case 'student.create':
                query('INSERT INTO students (full_name, birth_date) VALUES (?, ?)', studentDetails());
                unset($_SESSION['student_search']);
                $destination = '/#student-list';
                break;
            case 'student.update':
                $editId = number('student_id');
                $before = query('SELECT full_name, birth_date FROM students WHERE id = ? FOR UPDATE', [$editId])->fetch();
                if (!$before) {
                    throw new DomainException('Карточка слушателя не найдена.');
                }
                $version = hash('sha256', $before['full_name'] . "\0" . $before['birth_date']);
                if (!hash_equals($version, field('version', 64))) {
                    throw new DomainException('Карточка уже изменилась. Проверьте актуальные данные перед сохранением.');
                }
                [$name, $birth] = studentDetails($editId);
                query('UPDATE students SET full_name = ?, birth_date = ? WHERE id = ?', [$name, $birth, $editId]);
                $entityId = $editId;
                unset($_SESSION['student_search']);
                $destination = '/#student-' . $editId;
                break;
            case 'education.verify':
                query('INSERT INTO education_records (student_id, level, education_status, verified_at, verified_by)
                    VALUES (?, ?, ?, UTC_TIMESTAMP(), ?)',
                    [number('student_id'), choice('level', $levels), choice('education_status', $educationStatuses), $actor]);
                break;
            case 'revision.create':
                $code = field('code', 20);
                query('INSERT INTO programs (code) VALUES (?) ON DUPLICATE KEY UPDATE code = code', [$code]);
                $program = (int) query('SELECT id FROM programs WHERE code = ? FOR UPDATE', [$code])->fetchColumn();
                $revision = (int) query('SELECT MAX(revision) FROM program_revisions WHERE program_id = ?', [$program])->fetchColumn() + 1;
                query('INSERT INTO program_revisions (program_id, revision, title, kind, hours, approved_on) VALUES (?, ?, ?, ?, ?, ?)',
                    [$program, $revision, field('title'), choice('kind', $kinds), number('hours', 65535), dateField('approved_on')]);
                break;
            case 'group.create':
                $starts = dateField('starts_on');
                $ends = dateField('ends_on');
                if ($ends < $starts) {
                    throw new DomainException('Окончание группы должно быть не раньше начала.');
                }
                query('INSERT INTO training_groups (revision_id, code, starts_on, ends_on) VALUES (?, ?, ?, ?)',
                    [number('revision_id'), field('code', 40), $starts, $ends]);
                break;
            case 'enrollment.create':
                $education = number('education_id');
                $student = query('SELECT student_id FROM education_records WHERE id = ?', [$education])->fetchColumn();
                if ($student === false) {
                    throw new DomainException('Выберите проверенное основание для приёма.');
                }
                query('INSERT INTO enrollments (student_id, group_id, education_record_id, financing) VALUES (?, ?, ?, ?)',
                    [$student, number('group_id'), $education, choice('financing', $financing)]);
                break;
            case 'schedule.save_version':
                $versionGroupId = number('group_id');
                $document = scheduleDocument($versionGroupId, true);
                if (!$document) {
                    throw new DomainException('Группа не найдена.');
                }
                $versionLessons = array_values(activeLessons(scheduleLessons($versionGroupId)));
                if (!$versionLessons) {
                    throw new DomainException('Добавьте хотя бы одно занятие перед сохранением версии.');
                }
                $snapshot = json_encode(['group' => $document, 'lessons' => $versionLessons], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $hash = hash('sha256', $snapshot);
                $latest = query('SELECT version, snapshot_hash FROM schedule_versions WHERE group_id = ? ORDER BY version DESC LIMIT 1',
                    [$versionGroupId])->fetch();
                if ($latest && hash_equals($latest['snapshot_hash'], $hash)) {
                    $scheduleMessage = 'Эта версия уже сохранена.';
                } else {
                    $nextVersion = (int) ($latest['version'] ?? 0) + 1;
                    query('INSERT INTO schedule_versions (group_id, version, snapshot, snapshot_hash, created_by, created_at)
                        VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())',
                        [$versionGroupId, $nextVersion, $snapshot, $hash, $actor]);
                    $entityId = (int) $db->lastInsertId();
                    $scheduleMessage = 'Версия ' . $nextVersion . ' сохранена для согласования.';
                }
                $destination = '/?group=' . $versionGroupId . '&tab=schedule#schedule-status';
                break;
            case 'lesson.create':
            case 'lesson.update':
                $lessonGroupId = number('group_id');
                $groupPeriod = query('SELECT starts_on, ends_on FROM training_groups WHERE id = ? FOR UPDATE',
                    [$lessonGroupId])->fetch();
                if (!$groupPeriod) {
                    throw new DomainException('Группа не найдена.');
                }
                $day = dateField('lesson_on');
                if ($day < $groupPeriod['starts_on'] || $day > $groupPeriod['ends_on']) {
                    throw new DomainException('Дата занятия должна входить в период обучения группы.');
                }
                $start = timeField('starts_at');
                $end = timeField('ends_at');
                if ($start >= $end) {
                    throw new DomainException('Окончание занятия должно быть позже начала.');
                }
                $lessonId = $action === 'lesson.update' ? number('lesson_id') : 0;
                if ($lessonId) {
                    $existing = query('SELECT l.id FROM group_lessons l LEFT JOIN lesson_cancellations c ON c.lesson_id = l.id
                        WHERE l.id = ? AND l.group_id = ? AND c.lesson_id IS NULL',
                        [$lessonId, $lessonGroupId])->fetchColumn();
                    if ($existing === false) {
                        throw new DomainException('Занятие в этой группе не найдено.');
                    }
                }
                if (scheduleConflicts($lessonGroupId, [$day], $start, $end, $lessonId)) {
                    throw new DomainException('Это время пересекается с другим занятием группы.');
                }
                $values = [$day, $start, $end, field('topic'), number('academic_hours', 65535)];
                if ($lessonId) {
                    query('UPDATE group_lessons SET lesson_on = ?, starts_at = ?, ends_at = ?, topic = ?, academic_hours = ?
                        WHERE id = ? AND group_id = ?', [...$values, $lessonId, $lessonGroupId]);
                } else {
                    query('INSERT INTO group_lessons (lesson_on, starts_at, ends_at, topic, academic_hours, group_id)
                        VALUES (?, ?, ?, ?, ?, ?)', [...$values, $lessonGroupId]);
                    $lessonId = (int) $db->lastInsertId();
                }
                $entityId = $lessonId;
                $destination = '/?group=' . $lessonGroupId . '&tab=schedule#lesson-' . $lessonId;
                break;
            case 'lesson.remove':
            case 'lesson.restore':
                $lessonGroupId = number('group_id');
                $lessonId = number('lesson_id');
                $period = query('SELECT starts_on, ends_on FROM training_groups WHERE id = ? FOR UPDATE',
                    [$lessonGroupId])->fetch();
                $lesson = $period ? query('SELECT l.lesson_on, l.starts_at, l.ends_at, c.lesson_id AS cancelled
                    FROM group_lessons l LEFT JOIN lesson_cancellations c ON c.lesson_id = l.id
                    WHERE l.id = ? AND l.group_id = ?', [$lessonId, $lessonGroupId])->fetch() : false;
                if (!$lesson) {
                    throw new DomainException('Занятие в этой группе не найдено.');
                }
                if ($action === 'lesson.remove') {
                    if ($lesson['cancelled'] !== null) {
                        throw new DomainException('Занятие уже убрано из расписания.');
                    }
                    query('INSERT INTO lesson_cancellations (lesson_id, cancelled_by, cancelled_at) VALUES (?, ?, UTC_TIMESTAMP())',
                        [$lessonId, $actor]);
                    $scheduleMessage = 'Занятие убрано. Его можно восстановить из списка убранных занятий.';
                } else {
                    if ($lesson['cancelled'] === null) {
                        throw new DomainException('Занятие уже есть в расписании.');
                    }
                    $day = $lesson['lesson_on'];
                    if ($day < $period['starts_on'] || $day > $period['ends_on']) {
                        throw new DomainException('Дата убранного занятия больше не входит в период группы.');
                    }
                    if (scheduleConflicts($lessonGroupId, [$day], $lesson['starts_at'], $lesson['ends_at'], $lessonId)) {
                        throw new DomainException('Это время уже занято. Перенесите другое занятие, чтобы восстановить это.');
                    }
                    query('DELETE FROM lesson_cancellations WHERE lesson_id = ?', [$lessonId]);
                    $scheduleMessage = 'Занятие восстановлено в расписании.';
                }
                $entityId = $lessonId;
                $destination = '/?group=' . $lessonGroupId . '&tab=schedule#schedule-status';
                break;
            case 'lesson.batch_save':
                $batchGroup = number('group_id');
                $preview = $_SESSION['schedule_preview'] ?? null;
                if (!$preview || $preview['group'] !== $batchGroup || !hash_equals($preview['token'], field('preview_token', 48))) {
                    throw new DomainException('Предпросмотр устарел. Составьте расписание заново.');
                }
                $dates = $preview['dates'];
                $period = query('SELECT starts_on, ends_on FROM training_groups WHERE id = ? FOR UPDATE',
                    [$batchGroup])->fetch();
                if (!$period || $dates[0] < $period['starts_on'] || $dates[count($dates) - 1] > $period['ends_on']) {
                    throw new DomainException('Период группы изменился. Составьте расписание заново.');
                }
                if (scheduleConflicts($batchGroup, $dates, $preview['start'], $preview['end'])) {
                    throw new DomainException('Обнаружено пересечение. Ни одно занятие из списка не сохранено.');
                }
                $insert = $db->prepare('INSERT INTO group_lessons (group_id, lesson_on, starts_at, ends_at, topic, academic_hours)
                    VALUES (?, ?, ?, ?, ?, ?)');
                foreach ($dates as $date) {
                    $insert->execute([$batchGroup, $date, $preview['start'], $preview['end'], $preview['topic'], $preview['hours']]);
                    audit($actor, 'lesson.create', (int) $db->lastInsertId());
                }
                $entityId = $batchGroup;
                $savedBatch = true;
                $destination = '/?group=' . $batchGroup . '&tab=schedule#schedule-title';
                break;
            case 'enrollment.confirm':
                $enrollmentId = number('enrollment_id');
                $groupId = number('group_id');
                scheduleDocument($groupId, true);
                $entry = query("SELECT e.financing, r.verified_at FROM enrollments e
                    JOIN education_records r ON r.student_id = e.student_id AND r.id = e.education_record_id
                    WHERE e.id = ? AND e.group_id = ? AND e.status = 'review' FOR UPDATE",
                    [$enrollmentId, $groupId])->fetch();
                if (!$entry || !$entry['verified_at']) {
                    throw new DomainException('Для подтверждения запись должна быть на проверке и иметь проверенное образование.');
                }
                $basisType = $entry['financing'] === 'bridge' ? 'bridge_document' : 'contract';
                $basisOn = dateField('basis_on');
                $registeredOrder = activeEnrollmentOrder($enrollmentId);
                if ($registeredOrder && $registeredOrder['status'] !== 'signed') {
                    throw new DomainException('Сначала прикрепите подписанный PDF к приказу.');
                }
                $orderOn = $registeredOrder ? $registeredOrder['order_on'] : dateField('order_on');
                $orderNumber = $registeredOrder ? enrollmentOrderNumber((int) $registeredOrder['sequence_number']) : field('order_number', 80);
                if (!$registeredOrder && preg_match('/\A[0-9]+-ДПО\z/iu', $orderNumber)) {
                    throw new DomainException('Этот формат номера используется для приказов из реестра.');
                }
                $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Yekaterinburg'));
                if ($basisOn > $orderOn || $orderOn > $today->format('Y-m-d')) {
                    throw new DomainException('Дата приказа должна быть не раньше основания и не позже сегодняшнего дня.');
                }
                query('INSERT INTO enrollment_confirmations
                    (enrollment_id, basis_type, basis_number, basis_on, order_number, order_on, confirmed_by, confirmed_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
                    [$enrollmentId, $basisType, field('basis_number', 80), $basisOn, $orderNumber, $orderOn, $actor]);
                query("UPDATE enrollments SET status = 'enrolled' WHERE id = ?", [$enrollmentId]);
                $entityId = $enrollmentId;
                $changedGroupId = $groupId;
                $destination = '/?group=' . $groupId . '#enrollment-' . $enrollmentId;
                break;
            case 'enrollment.request_review':
            case 'enrollment.return_to_draft':
                $enrollmentId = number('enrollment_id');
                $groupId = number('group_id');
                scheduleDocument($groupId, true);
                if ($action === 'enrollment.return_to_draft' && activeEnrollmentOrder($enrollmentId)) {
                    throw new DomainException('Слушатель включён в действующий приказ.');
                }
                $transition = $reviewTransitions[$action];
                $changed = query('UPDATE enrollments SET status = ? WHERE id = ? AND group_id = ? AND status = ?',
                    [$transition['to'], $enrollmentId, $groupId, $transition['from']])->rowCount();
                if ($changed !== 1) {
                    throw new DomainException('Запись недоступна или её статус уже изменился. Откройте карточку группы заново.');
                }
                $entityId = $enrollmentId;
                $changedGroupId = $groupId;
                $destination = '/?group=' . $groupId . '#enrollment-' . $enrollmentId;
                break;
            default:
                throw new DomainException('Неизвестное действие.');
        }
        if ($action !== 'schedule.save_version' || $entityId !== null) {
            audit($actor, $action, $entityId ?? (int) $db->lastInsertId());
        }
        $db->commit();
        if ($scheduleMessage !== null) {
            $_SESSION['schedule_message'] = $scheduleMessage;
        }
        if ($savedBatch) {
            unset($_SESSION['schedule_preview']);
        }
        if ($changedGroupId !== null && ($_SESSION['group_filter']['group_id'] ?? null) === $changedGroupId) {
            $_SESSION['group_filter']['status'] = '';
        }
        go($destination);
    } catch (DomainException | PDOException $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($error instanceof PDOException && $error->getCode() !== '23000') {
            throw $error;
        }
        if (http_response_code() < 400) {
            http_response_code(422);
        }
        $errorMessage = $error instanceof DomainException ? $error->getMessage() :
            'Связанные сведения недоступны или запись с таким номером уже существует.';
    }
}

if ($actor && ($_GET['tab'] ?? '') === 'print' && $groupId && http_response_code() !== 404) {
    $printVersion = null;
    $printGroup = null;
    if (array_key_exists('version', $_GET)) {
        $versionNumber = filter_var($_GET['version'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $printVersion = $versionNumber ? query('SELECT version, created_at, snapshot FROM schedule_versions
            WHERE group_id = ? AND version = ?', [$groupId, $versionNumber])->fetch() : false;
        if ($printVersion) {
            $saved = json_decode($printVersion['snapshot'], true, 512, JSON_THROW_ON_ERROR);
            $printGroup = $saved['group'];
            $printLessons = $saved['lessons'];
        } else {
            http_response_code(404);
            $errorMessage = 'Версия расписания не найдена.';
        }
    } else {
        $printGroup = scheduleDocument($groupId);
        $printLessons = activeLessons(scheduleLessons($groupId));
    }
    if ($printGroup) {
        $printHours = array_sum(array_column($printLessons, 'academic_hours'));
        ?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Расписание группы <?= h($printGroup['code']) ?> · ООО "БРИДЖ"</title>
    <link rel="stylesheet" href="/schedule-sheet.css?v=2">
</head>
<body class="schedule-print-page">
<main class="schedule-sheet">
    <div class="schedule-print-tools">
        <a href="/?group=<?= h($groupId) ?>&amp;tab=schedule#schedule-title">← К расписанию</a>
        <p><kbd>Ctrl</kbd> + <kbd>P</kbd> или <kbd>⌘</kbd> + <kbd>P</kbd> · Печать или сохранение в PDF</p>
    </div>
    <article class="schedule-document">
    <div class="schedule-sheet-heading">
        <div class="document-title">
            <p class="document-brand">ООО "БРИДЖ"</p>
            <h1>Расписание занятий</h1>
        </div>
        <dl>
            <div><dt>Группа</dt><dd><?= h($printGroup['code']) ?></dd></div>
            <div><dt>Программа</dt><dd><?= h($printGroup['title']) ?> · ред. <?= h($printGroup['revision']) ?></dd></div>
            <div><dt>Период</dt><dd><?= h(prettyDate($printGroup['starts_on'])) ?> – <?= h(prettyDate($printGroup['ends_on'])) ?></dd></div>
            <div><dt>Время</dt><dd>Екатеринбург, UTC+5</dd></div>
            <?php if ($printVersion): ?>
                <div><dt>Версия</dt><dd>№ <?= h($printVersion['version']) ?> · <?= h(scheduleVersionTime($printVersion['created_at'])) ?></dd></div>
            <?php endif ?>
        </dl>
    </div>
    <?php if ($printLessons): ?>
    <table class="schedule-sheet-table" aria-label="Занятия группы">
        <thead><tr><th scope="col">Дата</th><th scope="col">Время</th><th scope="col">Тема занятия</th><th scope="col">Ак. ч.</th></tr></thead>
        <tbody>
        <?php foreach ($printLessons as $lesson): ?>
            <tr>
                <td><?= h(prettyDate($lesson['lesson_on'])) ?></td>
                <td><?= h(substr($lesson['starts_at'], 0, 5)) ?>–<?= h(substr($lesson['ends_at'], 0, 5)) ?></td>
                <td><?= h($lesson['topic']) ?></td>
                <td><?= h($lesson['academic_hours']) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
    <?php else: ?><p>В расписании пока нет занятий.</p><?php endif ?>
    <p class="schedule-sheet-total">Запланировано <strong><?= h($printHours) ?></strong> из <?= h($printGroup['hours']) ?> ак. ч.</p>
    <section class="schedule-approval" aria-labelledby="schedule-approval-heading">
        <h2 id="schedule-approval-heading">Утверждение расписания</h2>
        <div class="approval-lines">
            <span>Должность и ФИО</span>
            <span>Подпись</span>
            <span>Дата</span>
        </div>
    </section>
    </article>
</main>
</body>
</html>
        <?php
        return;
    }
}

?><!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>ДПО · ООО "БРИДЖ"</title><link rel="stylesheet" href="/workspace-bright.css?v=assessment"></head>
<body><main>
<header class="workspace-header">
    <div>
        <p class="workspace-brand"><span class="brand-mark" aria-hidden="true">✦</span> ООО "БРИДЖ"</p>
        <h1>Административная система ДПО</h1>
        <?php if ($actor): ?><p class="workspace-note">Один шаг — уже движение</p><?php endif ?>
    </div>
    <?php if ($actor) { echo mascot('bolt'); echo form('logout', 'Выйти'); } ?>
</header>
<p class="notice">Тестовый контур. Используйте вымышленные данные.</p>
<?php if ($errorMessage !== '' && !($generatorSubmitted && $actor && $groupId)) {
    echo '<p class="error" role="alert">' . h($errorMessage) . '</p>';
} ?>
<?php if (!$actor): ?>
<section class="login"><h2>Вход</h2><?= form('login', 'Войти', input('login', 'Логин', 'text', 60) . input('password', 'Пароль', 'password', 72)) ?></section>
<?php else:
    $students = [];
    $studentRows = [];
    $search = $_SESSION['student_search'] ?? '';
    foreach (query('SELECT id, full_name, birth_date FROM students ORDER BY full_name, id') as $row) {
        $students[$row['id']] = $row['full_name'] . ' · ' . prettyDate($row['birth_date']);
        $studentRows[$row['id']] = $row;
    }
    $edit = $studentRows[$editId] ?? null;
    $studentMatches = [];
    $searchPattern = '/' . preg_quote($search, '/') . '/iu';
    foreach ($studentRows as $id => $row) {
        if ($search === '' || preg_match($searchPattern, $row['full_name'])) {
            $studentMatches[$id] = $students[$id];
        }
    }
    $education = [];
    foreach (query('SELECT id, student_id, level, education_status FROM education_records ORDER BY id DESC') as $row) {
        $education[$row['id']] = $students[$row['student_id']] . ' · ' . $levels[$row['level']] . ' · ' .
            $educationStatuses[$row['education_status']];
    }
    $revisions = [];
    $revisionHours = [];
    foreach (query('SELECT r.id, p.code, r.title, r.revision, r.hours FROM program_revisions r
        JOIN programs p ON p.id = r.program_id ORDER BY p.code, r.revision DESC') as $row) {
        $revisionHours[$row['id']] = (int) $row['hours'];
        $revisions[$row['id']] = $row['code'] . ' · ' . $row['title'] . ' · ред. ' . $row['revision'] . ' · ' . $row['hours'] . ' ч.';
    }
    $groups = [];
    $groupRows = [];
    foreach (query('SELECT id, code, revision_id, starts_on, ends_on FROM training_groups ORDER BY starts_on DESC, id DESC') as $row) {
        $groups[$row['id']] = $row['code'] . ' · ' . $revisions[$row['revision_id']] . ' · ' .
            prettyDate($row['starts_on']) . ' – ' . prettyDate($row['ends_on']);
        $groupRows[$row['id']] = $row;
    }
    $selectedGroup = $groupRows[$groupId] ?? null;
    $roster = [];
    if ($selectedGroup && !$scheduleTab) {
        $roster = query('SELECT e.id, e.student_id, s.full_name, e.status, e.financing, r.level, r.education_status,
            c.basis_type, c.basis_number, c.basis_on, c.order_number, c.order_on,
            o.id AS registered_order, o.sequence_number, o.status AS registered_status
            FROM enrollments e
            JOIN students s ON s.id = e.student_id
            JOIN education_records r ON r.student_id = e.student_id AND r.id = e.education_record_id
            LEFT JOIN enrollment_confirmations c ON c.enrollment_id = e.id
            LEFT JOIN enrollment_order_members m ON m.active_enrollment_id = e.id
            LEFT JOIN enrollment_orders o ON o.id = m.order_id
            WHERE e.group_id = ? ORDER BY s.full_name, s.id', [$groupId])->fetchAll();
    }
?>
<?php if ($selectedGroup):
    $filter = $_SESSION['group_filter'] ?? [];
    $filter = ($filter['group_id'] ?? null) === $groupId ? $filter : [];
    $nameFilter = $filter['search'] ?? '';
    $statusFilter = $filter['status'] ?? '';
    $pattern = '/' . preg_quote($nameFilter, '/') . '/iu';
    $visibleRoster = array_values(array_filter($roster, static fn(array $member): bool =>
        ($statusFilter === '' || $member['status'] === $statusFilter) &&
        ($nameFilter === '' || preg_match($pattern, $member['full_name']) === 1)
    ));
    $groupInput = '<input type="hidden" name="group_id" value="' . h($groupId) . '">';
    $filterActive = $nameFilter !== '' || $statusFilter !== '';
?>
<p class="back-link"><a href="/#programs">← Все группы</a></p>
<section class="group-panel mascot-panel" id="group-details" aria-labelledby="group-name">
    <div class="section-sticker section-sticker--purple">Собираем команду <?= mascot('blob') ?></div>
    <div class="group-heading">
        <div>
            <h2 id="group-name">Группа <?= h($selectedGroup['code']) ?></h2>
            <p><?= h($revisions[$selectedGroup['revision_id']]) ?></p>
            <p><?= h(prettyDate($selectedGroup['starts_on'])) ?> – <?= h(prettyDate($selectedGroup['ends_on'])) ?></p>
        </div>
        <a class="action-link" href="/?enroll_group=<?= h($groupId) ?>#enrollments">Создать черновик зачисления</a>
    </div>

    <nav class="group-tabs" aria-label="Разделы группы">
        <a href="/?group=<?= h($groupId) ?>"<?= !$scheduleTab ? ' aria-current="page"' : '' ?>>Состав</a>
        <a href="/?group=<?= h($groupId) ?>&amp;tab=schedule"<?= $scheduleTab ? ' aria-current="page"' : '' ?>>Расписание</a>
        <a href="/?group=<?= h($groupId) ?>&amp;tab=assessment">Итоговая аттестация</a>
    </nav>
    <?php if ($scheduleTab):
        $lessonRows = scheduleLessons($groupId);
        $lessons = activeLessons($lessonRows);
        $cancelledLessons = array_filter($lessonRows, static fn(array $lesson): bool => $lesson['cancelled'] !== null);
        $scheduleVersions = query('SELECT version, created_at FROM schedule_versions WHERE group_id = ? ORDER BY version DESC',
            [$groupId])->fetchAll();
        $scheduleMessage = $_SESSION['schedule_message'] ?? '';
        unset($_SESSION['schedule_message']);
        $planned = array_sum(array_column($lessons, 'academic_hours'));
        $expected = $revisionHours[$selectedGroup['revision_id']];
        $difference = $expected - $planned;
        $schedulePath = '/?group=' . $groupId . '&tab=schedule';
        $lessonEdit = filter_var($_GET['lesson'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $lessonOptions = array_column($lessons, null, 'id');
        $editingLesson = $lessonOptions[$lessonEdit] ?? null;
        $lessonInput = $editingLesson ? '<input type="hidden" name="lesson_id" value="' . h($editingLesson['id']) . '">' : '';
        $preview = $_SESSION['schedule_preview'] ?? null;
        $preview = ($preview['group'] ?? null) === $groupId ? $preview : null;
        $conflicts = $preview ? scheduleConflicts($groupId, $preview['dates'], $preview['start'], $preview['end']) : [];
        $generatorError = $generatorSubmitted ? $errorMessage : '';
        $generatorTarget = $schedulePath . '#schedule-generator';
        $generatorValues = [
            'first_on' => $preview['first'] ?? $selectedGroup['starts_on'],
            'last_on' => $preview['last'] ?? $selectedGroup['ends_on'],
            'starts_at' => substr($preview['start'] ?? '', 0, 5),
            'ends_at' => substr($preview['end'] ?? '', 0, 5),
            'topic' => $preview['topic'] ?? '',
            'academic_hours' => (string) ($preview['hours'] ?? ''),
        ];
        $chosenDays = $preview['weekdays'] ?? [];
        if ($previewSubmitted && $generatorError !== '') {
            foreach ($generatorValues as $key => $default) {
                $value = $_POST[$key] ?? null;
                if (is_string($value) && strlen($value) <= 720) {
                    $generatorValues[$key] = $value;
                }
            }
            $chosenDays = is_array($_POST['weekdays'] ?? null) ? $_POST['weekdays'] : [];
        }
        $weekdayInputs = '<fieldset class="weekday-choices"' .
            ($generatorError !== '' ? ' aria-describedby="schedule-generator-error"' : '') .
            '><legend>Дни недели</legend>';
        foreach ($weekdays as $day => $name) {
            $checked = in_array((string) $day, $chosenDays, true) ? ' checked' : '';
            $weekdayInputs .= '<label><input type="checkbox" name="weekdays[]" value="' . h($day) . '"' .
                $checked . '> ' . h($name) . '</label>';
        }
        $weekdayInputs .= '</fieldset>';
    ?>
    <div class="section-banner"><h3 id="schedule-title">Расписание группы</h3>
        <div class="schedule-heading-actions">
            <a class="action-link" href="/?group=<?= h($groupId) ?>&amp;tab=print">Версия для печати</a>
            <div class="section-sticker section-sticker--lime">У хаоса появился календарь <?= mascot('blob') ?></div>
        </div>
    </div>
    <p>Время Екатеринбурга · академические часы</p>
    <?php if ($scheduleMessage !== ''): ?><p class="notice schedule-status" id="schedule-status" role="status"><?= h($scheduleMessage) ?></p><?php endif ?>
    <dl class="schedule-totals">
        <div><dt>По программе</dt><dd><?= h($expected) ?></dd></div>
        <div><dt>Запланировано</dt><dd><?= h($planned) ?></dd></div>
        <div><dt><?= $difference < 0 ? 'Сверх программы' : 'Осталось' ?></dt><dd><?= h(abs($difference)) ?></dd></div>
    </dl>
    <?php if ($difference < 0): ?><p class="error" role="status">В расписании больше часов, чем в редакции программы.</p><?php endif ?>
    <?php if ($lessons): ?>
        <div class="roster-scroll" role="region" aria-labelledby="schedule-title" tabindex="0">
        <table class="roster-table" aria-labelledby="schedule-title">
            <thead><tr><th scope="col">Дата</th><th scope="col">Время</th><th scope="col">Тема</th><th scope="col">Ак. ч.</th><th scope="col">Действие</th></tr></thead>
            <tbody><?php foreach ($lessons as $lesson): ?>
                <tr id="lesson-<?= h($lesson['id']) ?>">
                    <th scope="row"><?= h(prettyDate($lesson['lesson_on'])) ?></th>
                    <td><?= h(substr($lesson['starts_at'], 0, 5)) ?>–<?= h(substr($lesson['ends_at'], 0, 5)) ?></td>
                    <td><?= h($lesson['topic']) ?></td><td><?= h($lesson['academic_hours']) ?></td>
                    <td class="lesson-actions">
                        <a href="/?group=<?= h($groupId) ?>&amp;tab=attendance&amp;lesson=<?= h($lesson['id']) ?>">Посещаемость</a><br>
                        <a href="<?= h($schedulePath . '&lesson=' . $lesson['id'] . '#lesson-form') ?>">Редактировать</a>
                        <?= form('lesson.remove', 'Убрать из расписания', $groupInput .
                            '<input type="hidden" name="lesson_id" value="' . h($lesson['id']) . '">', $schedulePath) ?>
                    </td>
                </tr>
            <?php endforeach ?></tbody>
        </table>
        </div>
    <?php else: ?><p>В расписании пока нет занятий.</p><?php endif ?>
    <?php if ($cancelledLessons): ?>
        <details class="removed-lessons"<?= ($_POST['action'] ?? '') === 'lesson.restore' ? ' open' : '' ?>>
            <summary>Убранные занятия · <?= h(count($cancelledLessons)) ?></summary>
            <ul><?php foreach ($cancelledLessons as $lesson): ?>
                <li><?= h(prettyDate($lesson['lesson_on'])) ?> ·
                    <?= h(substr($lesson['starts_at'], 0, 5)) ?>–<?= h(substr($lesson['ends_at'], 0, 5)) ?> ·
                    <?= h($lesson['topic']) ?>
                    <?= form('lesson.restore', 'Восстановить', $groupInput .
                        '<input type="hidden" name="lesson_id" value="' . h($lesson['id']) . '">', $schedulePath) ?>
                </li>
            <?php endforeach ?></ul>
        </details>
    <?php endif ?>
    <section class="schedule-versions" aria-labelledby="schedule-versions-title">
        <h4 id="schedule-versions-title">Версии для согласования</h4>
        <p>Сохранённая версия останется доступна после изменений расписания.</p>
        <?php if ($lessons) echo form('schedule.save_version', 'Сохранить текущую версию', $groupInput, $schedulePath); ?>
        <?php if ($scheduleVersions): ?>
        <ul><?php foreach ($scheduleVersions as $version): ?>
            <li><a href="/?group=<?= h($groupId) ?>&amp;tab=print&amp;version=<?= h($version['version']) ?>">Версия <?= h($version['version']) ?></a>
                · <?= h(scheduleVersionTime($version['created_at'])) ?></li>
        <?php endforeach ?></ul>
        <?php endif ?>
    </section>
    <details class="schedule-generator" id="schedule-generator"<?= $preview || $generatorSubmitted ? ' open' : '' ?>>
        <summary>Составить расписание по дням недели</summary>
        <?= form('lesson.batch_preview', 'Показать даты',
            $groupInput . $weekdayInputs .
            ($generatorError !== '' ? '<p class="error generator-error" id="schedule-generator-error" role="alert">' .
                h($generatorError) . '</p>' : '') .
            input('first_on', 'Дата начала', 'date', 10, $generatorValues['first_on']) .
            input('last_on', 'Дата окончания', 'date', 10, $generatorValues['last_on']) .
            input('starts_at', 'Начало каждого занятия', 'time', 5, $generatorValues['starts_at']) .
            input('ends_at', 'Окончание каждого занятия', 'time', 5, $generatorValues['ends_at']) .
            input('topic', 'Тема для всех создаваемых занятий', 'text', 180, $generatorValues['topic']) .
            input('academic_hours', 'Академические часы на занятие', 'number', 5, $generatorValues['academic_hours']),
            $generatorTarget) ?>
        <?php if ($preview):
            $previewHours = count($preview['dates']) * $preview['hours']; ?>
            <div class="schedule-preview" id="schedule-preview">
                <h4>Предпросмотр занятий</h4>
                <p><?= h($preview['topic']) ?> · <?= h(substr($preview['start'], 0, 5)) ?>–<?= h(substr($preview['end'], 0, 5)) ?></p>
                <p>Занятий: <?= h(count($preview['dates'])) ?> · часов: <?= h($previewHours) ?></p>
                <?php if ($planned + $previewHours > $expected): ?>
                <p class="error" role="status">При сохранении расписание превысит программу на <?= h($planned + $previewHours - $expected) ?> ак. ч.</p>
                <?php endif ?>
                <ul><?php foreach ($preview['dates'] as $date): ?>
                    <li><?= h(prettyDate($date)) ?><?= isset($conflicts[$date]) ? ' · пересечение' : '' ?></li>
                <?php endforeach ?></ul>
                <?php if ($conflicts): ?>
                    <p class="error" role="status">Измените дни или время, чтобы убрать пересечения.</p>
                <?php else:
                    echo form('lesson.batch_save', 'Сохранить список занятий', $groupInput .
                        '<input type="hidden" name="preview_token" value="' . h($preview['token']) . '">', $generatorTarget);
                endif ?>
            </div>
        <?php endif ?>
    </details>
    <div class="lesson-form" id="lesson-form">
        <h4><?= $editingLesson ? 'Редактировать занятие' : 'Добавить занятие' ?></h4>
        <?= form($editingLesson ? 'lesson.update' : 'lesson.create', $editingLesson ? 'Сохранить занятие' : 'Добавить занятие',
            $groupInput . $lessonInput .
            input('lesson_on', 'Дата занятия', 'date', 10, $editingLesson['lesson_on'] ?? '') .
            input('starts_at', 'Начало', 'time', 5, substr($editingLesson['starts_at'] ?? '', 0, 5)) .
            input('ends_at', 'Окончание', 'time', 5, substr($editingLesson['ends_at'] ?? '', 0, 5)) .
            input('topic', 'Тема', 'text', 180, $editingLesson['topic'] ?? '') .
            input('academic_hours', 'Академические часы', 'number', 5, (string) ($editingLesson['academic_hours'] ?? '')),
            $schedulePath . ($editingLesson ? '&lesson=' . $editingLesson['id'] : '')) ?>
        <?php if ($editingLesson): ?><p><a href="<?= h($schedulePath) ?>">Отмена</a></p><?php endif ?>
    </div>
    <?php else: ?>
    <h3 id="roster-title" class="roster-title"><span aria-hidden="true">✦</span> Состав группы</h3>
    <p><a class="action-link" href="/?group=<?= h($groupId) ?>&amp;tab=enrollment-order">Черновик приказа о зачислении</a> ·
        <a href="/?tab=enrollment-order-register&amp;group=<?= h($groupId) ?>">Приказы группы</a></p>
    <div class="roster-filters">
        <?= form('group.filter', 'Найти', $groupInput .
            '<label>ФИО слушателя<input name="search" maxlength="180" value="' . h($nameFilter) . '"></label>' .
            select('status', 'Статус', ['' => 'Все статусы'] + $enrollmentStatuses, $statusFilter)) ?>
        <?php if ($filterActive) echo form('group.filter', 'Сбросить', $groupInput); ?>
    </div>

    <p class="roster-count">Показано <?= h(count($visibleRoster)) ?> из <?= h(count($roster)) ?></p>
    <?php if ($visibleRoster): ?>
    <div class="roster-scroll" role="region" aria-labelledby="roster-title" tabindex="0">
        <table class="roster-table" aria-labelledby="roster-title">
            <thead><tr>
                <th scope="col">Слушатель</th><th scope="col">Статус</th><th scope="col">Образование</th><th scope="col">Финансирование</th><th scope="col">Действие</th>
            </tr></thead>
            <tbody><?php foreach ($visibleRoster as $member): ?>
                <tr id="enrollment-<?= h($member['id']) ?>">
                    <th scope="row"><a href="/?student=<?= h($member['student_id']) ?>#student-edit"><?= h($member['full_name']) ?></a></th>
                    <td><span class="enrollment-status status-<?= h($member['status']) ?>"><?= h($enrollmentStatuses[$member['status']]) ?></span></td>
                    <td><?= h($levels[$member['level']]) ?><br><span class="muted"><?= h($educationStatuses[$member['education_status']]) ?></span></td>
                    <td><?= h($financing[$member['financing']]) ?></td>
                    <td>
                    <?php
                    $entryInput = $groupInput . '<input type="hidden" name="enrollment_id" value="' . h($member['id']) . '">';
                    foreach ($reviewTransitions as $reviewAction => $transition) {
                        if ($member['status'] === $transition['from'] && !$member['registered_order']) {
                            echo form($reviewAction, $transition['label'], $entryInput);
                        }
                    }
                    ?>
                    <?php if ($member['registered_order']): ?>
                        <p><a href="/?group=<?= h($groupId) ?>&amp;tab=enrollment-order&amp;order=<?= h($member['registered_order']) ?>">
                            Приказ № <?= h(enrollmentOrderNumber((int) $member['sequence_number'])) ?></a></p>
                    <?php endif ?>
                    <?php if ($member['status'] === 'review' && $member['registered_status'] === 'registered'): ?>
                        <p>Ожидает подписанного PDF</p>
                    <?php elseif ($member['status'] === 'review'): ?>
                        <details class="entry-documents">
                            <summary>Подтвердить зачисление</summary>
                            <p>Укажите реквизиты уже оформленных документов.</p>
                            <?php $basisLabel = $member['financing'] === 'bridge' ? 'основания приёма' : 'договора'; ?>
                            <?= form('enrollment.confirm', 'Сохранить зачисление', $entryInput .
                                input('basis_number', 'Номер ' . $basisLabel, 'text', 80) .
                                input('basis_on', 'Дата ' . $basisLabel, 'date') .
                                ($member['registered_order'] ? '' : input('order_number', 'Номер приказа', 'text', 80) .
                                    input('order_on', 'Дата приказа', 'date'))) ?>
                        </details>
                    <?php elseif ($member['order_number'] !== null): ?>
                        <details class="entry-documents">
                            <summary>Реквизиты</summary>
                            <p><?= $member['basis_type'] === 'contract' ? 'Договор' : 'Основание приёма' ?>
                            № <?= h($member['basis_number']) ?> от <?= h(prettyDate($member['basis_on'])) ?></p>
                            <p>Приказ № <?= h($member['order_number']) ?> от <?= h(prettyDate($member['order_on'])) ?></p>
                        </details>
                    <?php endif ?>
                    </td>
                </tr>
            <?php endforeach ?></tbody>
        </table>
    </div>
    <?php elseif ($roster): ?><p>По выбранным условиям слушателей нет.</p>
    <?php else: ?><p>В этой группе пока нет записей о зачислении.</p><?php endif ?>
    <?php endif ?>
</section>
<?php else:
    $enrollGroup = filter_var($_GET['enroll_group'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
?>
<nav aria-label="Разделы"><a href="#students">Слушатели</a><a href="#programs">Программы и группы</a><a href="#enrollments">Зачисление</a><a href="/?tab=enrollment-order-register">Реестр приказов</a></nav>
<section id="students" class="mascot-panel">
<div class="section-banner"><h2>Слушатели</h2><div class="section-sticker section-sticker--pink">У каждой строки есть человек <?= mascot('eye') ?></div></div>
<div class="columns"><div><h3>Новая карточка</h3><?= form('student.create', 'Создать карточку',
    input('full_name', 'ФИО') . input('birth_date', 'Дата рождения', 'date') .
    '<label class="checkbox"><input type="checkbox" name="confirm_duplicate" value="yes">Создать отдельную карточку при совпадении</label>') ?></div>
<div><h3>Проверенное образование</h3><?= form('education.verify', 'Зафиксировать проверку',
    select('student_id', 'Слушатель', $students) . select('level', 'Уровень', $levels) .
    select('education_status', 'Статус образования', $educationStatuses)) ?></div></div>
<h3 id="student-list">Карточки слушателей</h3>
<?= form('student.search', 'Найти', '<label>ФИО или его часть<input name="search" maxlength="180" value="' . h($search) . '"></label>') ?>
<?php if ($search !== '') echo form('student.search', 'Сбросить поиск'); ?>
<?php if ($studentMatches): ?>
<ul><?php foreach ($studentMatches as $id => $student): ?>
<li id="student-<?= h($id) ?>"><?= h($student) ?> · <a href="/?student=<?= h($id) ?>#student-edit">Редактировать</a></li>
<?php endforeach ?></ul>
<?php elseif ($search !== ''): ?><p>По этому запросу карточек нет.</p><?php endif ?>
<?php if ($edit): ?>
<h3 id="student-edit">Редактирование карточки</h3>
<?= form('student.update', 'Сохранить изменения',
    '<input type="hidden" name="student_id" value="' . h($edit['id']) . '">' .
    '<input type="hidden" name="version" value="' . h(hash('sha256', $edit['full_name'] . "\0" . $edit['birth_date'])) . '">' .
    input('full_name', 'ФИО', 'text', 180, $edit['full_name']) .
    input('birth_date', 'Дата рождения', 'date', 10, $edit['birth_date']) .
    '<label class="checkbox"><input type="checkbox" name="confirm_duplicate" value="yes">Подтвердить изменение при совпадении с другой карточкой</label>') ?>
<p><a href="/#student-list">Отмена</a></p>
<?php endif ?>
</section>
<section id="programs" class="mascot-panel">
<div class="section-banner"><h2>Программы и группы</h2><div class="section-sticker section-sticker--purple">Даже хаосу можно выдать расписание <?= mascot('blob') ?></div></div>
<div class="columns"><div><h3>Редакция программы</h3><?= form('revision.create', 'Создать редакцию',
    input('code', 'Код программы', 'text', 20) . input('title', 'Название') . select('kind', 'Вид ДПО', $kinds) .
    input('hours', 'Академические часы', 'number') . input('approved_on', 'Дата утверждения', 'date')) ?></div>
<div><h3>Новая группа</h3><?= form('group.create', 'Создать группу', select('revision_id', 'Редакция программы', $revisions) .
    input('code', 'Номер группы', 'text', 40) . input('starts_on', 'Начало', 'date') . input('ends_on', 'Окончание', 'date')) ?></div></div>
<?php if ($groups): ?>
<h3>Список групп</h3>
<ul><?php foreach ($groups as $id => $group): ?>
<li><a href="/?group=<?= h($id) ?>#group-details"><?= h($groupRows[$id]['code']) ?></a>
 · <?= h($revisions[$groupRows[$id]['revision_id']]) ?>
 · <?= h(prettyDate($groupRows[$id]['starts_on'])) ?> – <?= h(prettyDate($groupRows[$id]['ends_on'])) ?></li>
<?php endforeach ?></ul>
<?php endif ?>
<?php if (array_key_exists('group', $_GET)): ?>
<p id="group-details" role="status">Группа не найдена. Выберите группу в списке.</p>
<?php endif ?>
</section>
<section id="enrollments" class="mascot-panel">
<div class="section-banner"><h2>Зачисление</h2><div class="section-sticker section-sticker--lime">Начать можно с черновика <?= mascot('bolt') ?></div></div>
<?= form('enrollment.create', 'Создать черновик', select('education_id', 'Проверенное основание приёма', $education) .
    select('group_id', 'Группа', $groups, $enrollGroup ?: null) . select('financing', 'Финансирование', $financing)) ?>
<?php $rows = query("SELECT student_id, group_id, financing FROM enrollments WHERE status = 'draft' ORDER BY id DESC")->fetchAll(); ?>
<?php if ($rows): ?><h3>Черновики</h3><ul><?php foreach ($rows as $row): ?>
<li><?= h($students[$row['student_id']]) ?><br>
<a href="/?group=<?= h($row['group_id']) ?>#group-details"><?= h($groups[$row['group_id']]) ?></a>
<br><?= h($financing[$row['financing']]) ?></li>
<?php endforeach ?></ul><?php endif ?>
</section>
<?php endif ?>
<?php endif ?>
</main></body></html>
