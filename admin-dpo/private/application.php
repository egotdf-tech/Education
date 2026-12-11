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

function go(): never
{
    header('Location: /', true, 303);
    exit;
}

function csrf(): string
{
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

function form(string $action, string $label, string $fields = ''): string
{
    return '<form method="post" action="/">' . csrf() . '<input type="hidden" name="action" value="' . h($action) .
        '">' . $fields . '<button>' . h($label) . '</button></form>';
}

function input(string $name, string $label, string $type = 'text', int $max = 180): string
{
    $limit = in_array($type, ['text', 'password'], true) ? ' maxlength="' . $max . '"' : '';
    return '<label>' . h($label) . '<input name="' . h($name) . '" type="' . h($type) . '"' . $limit . ' required></label>';
}

function select(string $name, string $label, array $options): string
{
    $markup = '<label>' . h($label) . '<select name="' . h($name) . '" required><option value="">Выберите</option>';
    foreach ($options as $key => $value) {
        $markup .= '<option value="' . h($key) . '">' . h($value) . '</option>';
    }
    return $markup . '</select></label>';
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
$actor = $_SESSION['actor'] ?? null;
$actor = $actor && query('SELECT id FROM administrators WHERE id = ?', [$actor])->fetchColumn() ? $actor : null;
$errorMessage = '';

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
        $db->beginTransaction();
        switch ($action) {
            case 'student.create':
                $name = field('full_name');
                $birth = dateField('birth_date');
                if ($birth > (new DateTimeImmutable('today', new DateTimeZone('Asia/Yekaterinburg')))->format('Y-m-d')) {
                    throw new DomainException('Дата рождения не может быть в будущем.');
                }
                if (query('SELECT id FROM students WHERE full_name = ? AND birth_date = ? LIMIT 1', [$name, $birth])->fetchColumn()
                    && ($_POST['confirm_duplicate'] ?? '') !== 'yes') {
                    throw new DomainException('Найдена похожая карточка. Выберите её из списка или подтвердите создание отдельной.');
                }
                query('INSERT INTO students (full_name, birth_date) VALUES (?, ?)', [$name, $birth]);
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
            default:
                throw new DomainException('Неизвестное действие.');
        }
        audit($actor, $action, (int) $db->lastInsertId());
        $db->commit();
        go();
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

?><!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>ДПО · ООО "БРИДЖ"</title><link rel="stylesheet" href="/site.css"></head>
<body><main><header><div><span>ООО "БРИДЖ"</span><h1>Административная система ДПО</h1></div>
<?php if ($actor) echo form('logout', 'Выйти'); ?></header>
<p class="notice">Тестовый контур. Используйте вымышленные данные.</p>
<?php if ($errorMessage !== '') echo '<p class="error" role="alert">' . h($errorMessage) . '</p>'; ?>
<?php if (!$actor): ?>
<section class="login"><h2>Вход</h2><?= form('login', 'Войти', input('login', 'Логин', 'text', 60) . input('password', 'Пароль', 'password', 72)) ?></section>
<?php else:
    $students = [];
    foreach (query('SELECT id, full_name, birth_date FROM students ORDER BY full_name, id') as $row) {
        $students[$row['id']] = $row['full_name'] . ' · ' . prettyDate($row['birth_date']);
    }
    $education = [];
    foreach (query('SELECT id, student_id, level, education_status FROM education_records ORDER BY id DESC') as $row) {
        $education[$row['id']] = $students[$row['student_id']] . ' · ' . $levels[$row['level']] . ' · ' .
            $educationStatuses[$row['education_status']];
    }
    $revisions = [];
    foreach (query('SELECT r.id, p.code, r.title, r.revision, r.hours FROM program_revisions r
        JOIN programs p ON p.id = r.program_id ORDER BY p.code, r.revision DESC') as $row) {
        $revisions[$row['id']] = $row['code'] . ' · ' . $row['title'] . ' · ред. ' . $row['revision'] . ' · ' . $row['hours'] . ' ч.';
    }
    $groups = [];
    foreach (query('SELECT id, code, revision_id, starts_on, ends_on FROM training_groups ORDER BY starts_on DESC, id DESC') as $row) {
        $groups[$row['id']] = $row['code'] . ' · ' . $revisions[$row['revision_id']] . ' · ' .
            prettyDate($row['starts_on']) . ' – ' . prettyDate($row['ends_on']);
    }
?>
<nav aria-label="Разделы"><a href="#students">Слушатели</a><a href="#programs">Программы и группы</a><a href="#enrollments">Зачисление</a></nav>
<section id="students"><h2>Слушатели</h2>
<div class="columns"><div><h3>Новая карточка</h3><?= form('student.create', 'Создать карточку',
    input('full_name', 'ФИО') . input('birth_date', 'Дата рождения', 'date') .
    '<label class="checkbox"><input type="checkbox" name="confirm_duplicate" value="yes">Создать отдельную карточку при совпадении</label>') ?></div>
<div><h3>Проверенное образование</h3><?= form('education.verify', 'Зафиксировать проверку',
    select('student_id', 'Слушатель', $students) . select('level', 'Уровень', $levels) .
    select('education_status', 'Статус образования', $educationStatuses)) ?></div></div>
<?php if ($students): ?><ul><?php foreach ($students as $student): ?><li><?= h($student) ?></li><?php endforeach ?></ul><?php endif ?>
</section>
<section id="programs"><h2>Программы и группы</h2>
<div class="columns"><div><h3>Редакция программы</h3><?= form('revision.create', 'Создать редакцию',
    input('code', 'Код программы', 'text', 20) . input('title', 'Название') . select('kind', 'Вид ДПО', $kinds) .
    input('hours', 'Академические часы', 'number') . input('approved_on', 'Дата утверждения', 'date')) ?></div>
<div><h3>Новая группа</h3><?= form('group.create', 'Создать группу', select('revision_id', 'Редакция программы', $revisions) .
    input('code', 'Номер группы', 'text', 40) . input('starts_on', 'Начало', 'date') . input('ends_on', 'Окончание', 'date')) ?></div></div>
<?php if ($groups): ?><ul><?php foreach ($groups as $group): ?><li><?= h($group) ?></li><?php endforeach ?></ul><?php endif ?>
</section>
<section id="enrollments"><h2>Зачисление</h2>
<?= form('enrollment.create', 'Создать черновик', select('education_id', 'Проверенное основание приёма', $education) .
    select('group_id', 'Группа', $groups) . select('financing', 'Финансирование', $financing)) ?>
<?php $rows = query('SELECT student_id, group_id, financing FROM enrollments ORDER BY id DESC')->fetchAll(); ?>
<?php if ($rows): ?><h3>Черновики</h3><ul><?php foreach ($rows as $row): ?>
<li><?= h($students[$row['student_id']]) ?><br><?= h($groups[$row['group_id']]) ?><br><?= h($financing[$row['financing']]) ?></li>
<?php endforeach ?></ul><?php endif ?>
</section>
<?php endif ?>
</main></body></html>
