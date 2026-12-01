<?php
declare(strict_types=1);

function enroll_student(int|string $id, string $course): void {
    q('INSERT INTO bridge_memberships(user_id,course_id) VALUES(?,?) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id)',
        [$id, $course]);
}

// Student account actions are dispatched after the organizer role check.
function student_admin_action(string $action, array $input): void {
    if (!in_array($action, ['student_create', 'student_enroll', 'student_remove', 'student_password', 'student_delete'], true)) return;

    $course = '';
    if (in_array($action, ['student_create', 'student_enroll', 'student_remove'], true)) {
        $course = field($input, 'course', 40, $action !== 'student_create');
        if ($course !== '' && !one('SELECT id FROM bridge_courses WHERE id=?', [$course])) fail('Курс не найден', 404);
    }
    if ($action === 'student_create') {
        $name = field($input, 'name', 100, true);
        $login = login_name($input);
        $passwordHash = password_hash(new_password($input), PASSWORD_DEFAULT);
        $code = recovery_code();
        try {
            $id = transaction(function () use ($login, $name, $passwordHash, $code, $course) {
                $id = create_student($login, $name, $passwordHash, recovery_hash($code));
                if ($course !== '') enroll_student($id, $course);
                return $id;
            });
        } catch (PDOException $error) {
            if ((int)($error->errorInfo[1] ?? 0) === 1062) fail('Этот логин недоступен — выберите другой', 409);
            throw $error;
        }
        respond(['id' => $id, 'recovery_code' => $code]);
    }

    $id = $input['student'] ?? null;
    if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,19}$/D', (string)$id)) fail('Выберите студента');
    $passwordHash = $action === 'student_password' ? password_hash(new_password($input), PASSWORD_DEFAULT) : null;

    $result = transaction(function () use ($action, $id, $course, $passwordHash) {
        $student = one('SELECT role FROM bridge_users WHERE id=? FOR UPDATE', [$id]);
        if ($action === 'student_delete' && ($student['role'] ?? '') === 'deleted') return true;
        if (($student['role'] ?? '') !== 'student') return false;

        switch ($action) {
            case 'student_enroll':
                enroll_student($id, $course);
                break;
            case 'student_remove':
                q('DELETE FROM bridge_memberships WHERE user_id=? AND course_id=?', [$id, $course]);
                break;
            case 'student_password':
                return q('UPDATE bridge_credentials SET password_hash=?, auth_version=auth_version+1, reset_hash=NULL, reset_expires_at=NULL WHERE user_id=?',
                    [$passwordHash, $id])->rowCount() === 1;
            case 'student_delete':
                // Keep the historical author ID for coursework and conversations.
                q('DELETE FROM bridge_credentials WHERE user_id=?', [$id]);
                q('DELETE FROM bridge_memberships WHERE user_id=?', [$id]);
                q("UPDATE bridge_users SET role='deleted', email=NULL WHERE id=?", [$id]);
                break;
        }
        return true;
    });

    if (!$result) fail('Аккаунт студента с доступом не найден', 404);
    respond(['ok' => true]);
}
