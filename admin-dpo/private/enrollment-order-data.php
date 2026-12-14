<?php
declare(strict_types=1);

function enrollmentOrderNumber(int $sequence): string
{
    return sprintf('%03d-ДПО', $sequence);
}

function activeEnrollmentOrder(int $enrollmentId): array|false
{
    return query('SELECT o.id, o.sequence_number, o.order_on, o.status
        FROM enrollment_order_members m JOIN enrollment_orders o ON o.id = m.order_id
        WHERE m.active_enrollment_id = ?', [$enrollmentId])->fetch();
}

function enrollmentOrderCandidates(int $groupId, bool $lock = false): array
{
    return query("SELECT e.id, s.full_name
        FROM enrollments e
        JOIN students s ON s.id = e.student_id
        JOIN education_records r ON r.id = e.education_record_id AND r.student_id = e.student_id
        LEFT JOIN enrollment_order_members m ON m.active_enrollment_id = e.id
        WHERE e.group_id = ? AND e.status = 'review' AND r.verified_at IS NOT NULL AND m.order_id IS NULL
        ORDER BY s.full_name, s.id" . ($lock ? ' FOR UPDATE' : ''), [$groupId])->fetchAll(PDO::FETCH_UNIQUE);
}

function enrollmentOrderSelection(array $candidates): array
{
    $ids = $_POST['enrollments'] ?? null;
    if (!is_array($ids) || !$ids) {
        throw new DomainException('Отметьте хотя бы одного слушателя.');
    }
    $selected = [];
    foreach ($ids as $id) {
        if (!is_string($id) || !isset($candidates[$id])) {
            throw new DomainException('Состав изменился. Проверьте список и отметьте слушателей заново.');
        }
        $selected[$id] = true;
    }
    return array_intersect_key($candidates, $selected);
}

function registerEnrollmentOrder(int $actor, int $groupId, array $group, string $date, string $key): int
{
    global $db;
    $known = query('SELECT id FROM enrollment_orders WHERE group_id = ? AND request_key = ?', [$groupId, $key])->fetchColumn();
    if ($known !== false) {
        return (int) $known;
    }
    $selected = enrollmentOrderSelection(enrollmentOrderCandidates($groupId, true));
    $year = (int) substr($date, 0, 4);
    query('INSERT INTO enrollment_order_sequences (order_year, last_number) VALUES (?, 1)
        ON DUPLICATE KEY UPDATE last_number = last_number + 1', [$year]);
    $sequence = (int) query('SELECT last_number FROM enrollment_order_sequences WHERE order_year = ?', [$year])->fetchColumn();
    $snapshot = ['group' => $group, 'names' => array_column($selected, 'full_name')];
    query('INSERT INTO enrollment_orders (group_id, order_year, sequence_number, order_on, snapshot, request_key, created_by, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())',
        [$groupId, $year, $sequence, $date, json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $key, $actor]);
    $id = (int) $db->lastInsertId();
    foreach (array_keys($selected) as $enrollmentId) {
        query('INSERT INTO enrollment_order_members (order_id, enrollment_id, active_enrollment_id) VALUES (?, ?, ?)',
            [$id, $enrollmentId, $enrollmentId]);
    }
    audit($actor, 'enrollment-order.register', $id);
    return $id;
}

function readEnrollmentOrder(int $groupId, int $orderId, bool $lock = false): array|false
{
    return query('SELECT id, sequence_number, order_on, status, snapshot, signed_pdf IS NOT NULL AS has_signed_pdf
        FROM enrollment_orders
        WHERE id = ? AND group_id = ?' . ($lock ? ' FOR UPDATE' : ''), [$orderId, $groupId])->fetch();
}

const ENROLLMENT_ORDER_STATUSES = [
    'registered' => 'Ожидает подписи',
    'signed' => 'Подписанный PDF загружен',
    'cancelled' => 'Отменён',
];
