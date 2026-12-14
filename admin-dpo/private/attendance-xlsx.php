<?php
declare(strict_types=1);

function attendanceWorkbookXml(ZipArchive $archive, string $part, int $limit): SimpleXMLElement
{
    $file = $archive->statName($part);
    if (!$file || $file['size'] > $limit) {
        throw new DomainException('Не удалось прочитать лист посещаемости. Выгрузите исходный отчёт из кабинета.');
    }
    $content = $archive->getFromName($part, $limit + 1);
    if (!is_string($content) || strlen($content) > $limit || str_contains($content, "\0") ||
        preg_match('/<!\s*(?:DOCTYPE|ENTITY)/i', $content)) {
        throw new DomainException('Файл содержит неподдерживаемые данные.');
    }
    $document = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    if ($document === false) {
        throw new DomainException('В отчёте не удалось прочитать лист посещаемости.');
    }
    return $document;
}

function readAttendanceWorkbook(array $upload): array
{
    if (!class_exists(ZipArchive::class) || !function_exists('simplexml_load_string')) {
        throw new DomainException('На сервере недоступны расширения PHP ZIP и SimpleXML.');
    }
    if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || ($upload['size'] ?? 0) > 5 * 1024 * 1024 ||
        !is_string($upload['tmp_name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
        throw new DomainException('Выберите исходный XLSX-отчёт размером до 5 МБ.');
    }
    $archive = new ZipArchive();
    if ($archive->open($upload['tmp_name'], ZipArchive::RDONLY) !== true) {
        throw new DomainException('Файл не удалось открыть как XLSX.');
    }
    try {
        $workbook = attendanceWorkbookXml($archive, 'xl/workbook.xml', 16384);
        $sheetName = (string) ($workbook->sheets->sheet[0]['name'] ?? '');
        if ($sheetName !== 'Посещаемость') {
            throw new DomainException('На первом листе должен быть раздел «Посещаемость». Возьмите исходную выгрузку кабинета.');
        }
        $sheet = attendanceWorkbookXml($archive, 'xl/worksheets/sheet1.xml', 5 * 1024 * 1024);
        $table = $sheet->sheetData->row;
        $expected = ['Студент', 'Логин', 'Курс', 'Занятие', 'Дата (Екатеринбург)', 'Посещение'];
        $marks = ['Онлайн' => 'online', 'Очно' => 'offline'];
        if (!isset($table[0]) || count($table) > 5001) {
            throw new DomainException('В отчёте должно быть не больше 5000 строк посещаемости.');
        }
        $lessons = [];
        $headerSeen = false;
        foreach ($table as $row) {
            $cells = [];
            foreach ($row->c as $cell) {
                if ((string) $cell['t'] !== 'inlineStr' || !isset($cell->is->t) || isset($cell->f)) {
                    throw new DomainException('Загрузите файл сразу из кабинета, без пересохранения в Excel.');
                }
                $value = trim((string) $cell->is->t);
                if (strlen($value) > 1024) {
                    throw new DomainException('В отчёте есть слишком длинное значение.');
                }
                $cells[] = $value;
            }
            if (!$headerSeen) {
                if ($cells !== $expected) {
                    throw new DomainException('Столбцы отчёта не похожи на выгрузку кабинета.');
                }
                $headerSeen = true;
                continue;
            }
            if (count($cells) !== 6) {
                throw new DomainException('В строке отчёта должно быть шесть столбцов.');
            }
            [$name, $login, $course, $title, $date, $status] = $cells;
            if ($status === 'Отменено' || $name === '' || $course === '' || $title === '' || $date === '') {
                continue;
            }
            $lesson = hash('sha256', serialize([$course, $title, $date]));
            $student = hash('sha256', serialize($login !== '' ? ['login', $login] : ['name', $name]));
            $lessons[$lesson]['label'] = $course . ' · ' . $date . ' · ' . $title;
            if (isset($lessons[$lesson]['members'][$student])) {
                $lessons[$lesson]['ambiguous'] = true;
                continue;
            }
            $lessons[$lesson]['members'][$student] = [
                'name' => $name, 'login' => $login, 'format' => $marks[$status] ?? null,
            ];
        }
        if (!$lessons) {
            throw new DomainException('В отчёте нет действующих занятий для импорта.');
        }
        return $lessons;
    } finally {
        $archive->close();
    }
}
