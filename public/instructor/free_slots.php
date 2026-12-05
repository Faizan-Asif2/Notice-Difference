<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

requireRole(['instructor']);

header('Content-Type: application/json; charset=utf-8');

$db        = getDB();
$uid       = (int)$_SESSION['user_id'];
$lectureId = (int)($_GET['lecture_id'] ?? 0);
$date      = trim($_GET['date'] ?? '');

if ($lectureId <= 0 || !isValidDate($date)) {
    http_response_code(400);
    echo json_encode(['error' => 'Choose a lecture and a valid date.']);
    exit;
}

// Only return slots for one of THIS instructor's scheduled lectures.
$st = $db->prepare(
    "SELECT l.id, l.section_id, s.name AS section
     FROM lectures l
     JOIN sections s ON s.id = l.section_id
     WHERE l.id = ? AND l.instructor_id = ? AND l.status = 'scheduled'"
);
$st->execute([$lectureId, $uid]);
$lec = $st->fetch();

if (!$lec) {
    http_response_code(403);
    echo json_encode(['error' => 'You can only check slots for your own scheduled lectures.']);
    exit;
}

$busy = [];
foreach (effectiveSlots($db, $date, $date, (int)$lec['section_id']) as $s) {
    if ($s['lecture_id'] === $lectureId) {
        continue;
    }
    $busy[] = [
        'code'  => $s['code'],
        'start' => $s['start'],
        'end'   => $s['end'],
        'text'  => $s['code'] . ' (' . fmtTime($s['start']) . ' to ' . fmtTime($s['end']) . ')',
    ];
}
usort($busy, function ($a, $b) {
    return strcmp($a['start'], $b['start']);
});

$free = [];
foreach (freeWindows($busy, DAY_START, DAY_END, 30) as $w) {
    $free[] = [
        'start' => $w['start'],
        'end'   => $w['end'],
        'text'  => fmtTime($w['start']) . ' to ' . fmtTime($w['end']),
    ];
}

echo json_encode([
    'date'       => $date,
    'date_label' => fmtDate($date),
    'section'    => $lec['section'],
    'busy'       => $busy,
    'free'       => $free,
]);
