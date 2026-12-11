<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../private/bootstrap.php';

$login = $argv[1] ?? '';
$password = rtrim((string) fgets(STDIN), "\r\n");
if (!preg_match('/\A[a-z0-9._-]{3,60}\z/', $login) || strlen($password) < 14 || strlen($password) > 72) {
    fwrite(STDERR, "Укажите логин из 3–60 латинских символов и пароль из 14–72 байт.\n");
    exit(1);
}
try {
    $query = $db->prepare('INSERT INTO administrators (id, login, password_hash) VALUES (1, ?, ?)');
    $query->execute([$login, password_hash($password, PASSWORD_DEFAULT)]);
    echo "Администратор создан.\n";
} catch (PDOException $error) {
    if ($error->getCode() !== '23000') {
        throw $error;
    }
    fwrite(STDERR, "Администратор уже создан.\n");
    exit(1);
}
