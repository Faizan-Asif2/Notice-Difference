<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

requireRole(['admin']);

$db = getDB();
$errors = [];
$utc = new DateTimeZone('UTC');
$tz  = new DateTimeZone(APP_TIMEZONE);
$weekdayNames = [
    '1' => 'Mon', '2' => 'Tue', '3' => 'Wed', '4' => 'Thu',
    '5' => 'Fri', '6' => 'Sat', '7' => 'Sun',
];

function fetchCourseSectionInfo(PDO $db, $courseId, $sectionId) {
    $q = $db->prepare(
        'SELECT c.instructor_id, c.code, c.name AS course_name, c.semester_id AS course_sem,
                s.name AS section_name, s.semester_id AS section_sem,
                m.start_date, m.end_date
         FROM courses c
         JOIN sections s ON s.id = ?
         JOIN semesters m ON m.id = c.semester_id
         WHERE c.id = ?'
    );
    $q->execute([(int)$sectionId, (int)$courseId]);
    return $q->fetch();
}

function validateModeAndRoom($mode, $room, array &$errors) {
    if (!in_array($mode, ['on_campus', 'online'], true)) {
        $errors[] = 'Choose a mode.';
        return $room;
    }
    if ($mode === 'online') {
        return 'Online';
    }
    if ($room === '' || strlen($room) > 50) {
        $errors[] = 'Enter a room (up to 50 characters).';
    }
    return $room;
}

$batch = [
    'course_id'  => 0,
    'section_id' => 0,
    'weekdays'   => [],
    'start_time' => '',
    'end_time'   => '',
    'mode'       => 'on_campus',
    'room'       => '',
    'from_date'  => '',
    'to_date'    => '',
    'skip_dates' => '',
    'late_ok'    => false,
];
$batchPreview = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfCheck();
    $action = $_POST['action'] ?? 'single';

    if ($action === 'single') {
        $courseId  = (int)($_POST['course_id'] ?? 0);
        $sectionId = (int)($_POST['section_id'] ?? 0);
        $date      = $_POST['lecture_date'] ?? '';
        $start     = $_POST['start_time'] ?? '';
        $end       = $_POST['end_time'] ?? '';
        $mode      = $_POST['mode'] ?? 'on_campus';
        $room      = validateModeAndRoom($mode, trim($_POST['room'] ?? ''), $errors);

        if (!isValidDate($date)) $errors[] = 'Enter a valid date.';
        if (!isValidTime($start) || !isValidTime($end) || $end <= $start) {
            $errors[] = 'Enter valid times. The end must be after the start.';
        }

        $info = null;
        $lateAdd = false;
        if (!$errors) {
            $info = fetchCourseSectionInfo($db, $courseId, $sectionId);
            if (!$info) {
                $errors[] = 'Choose a course and a section.';
            } elseif ($info['course_sem'] !== $info['section_sem']) {
                $errors[] = 'That section belongs to a different semester than the course.';
            } elseif ($date < $info['start_date'] || $date > $info['end_date']) {
                $errors[] = 'The date is outside the semester (' . $info['start_date'] . ' to ' . $info['end_date'] . ').';
            } else {
                $startUtc = new DateTime(localToUtc($date, $start), $utc);
                $nowUtc   = new DateTime('now', $utc);
                if ($startUtc <= $nowUtc) {
                    $errors[] = 'That start time is in the past.';
                } else {
                    $lateAdd = $startUtc < (clone $nowUtc)->modify('+24 hours');
                    if ($lateAdd && ($_POST['late_ok'] ?? '') !== '1') {
                        $errors[] = 'This lecture starts in under 24 hours, so students get less than 24 hours notice. Tick the late addition box to confirm.';
                    }
                }
                foreach (slotConflicts($db, $sectionId, $date, $start, $end) as $c) {
                    $errors[] = 'This section already has ' . $c['code'] . ' from ' . fmtTime($c['start']) . ' to ' . fmtTime($c['end']) . ' on ' . fmtDate($c['date']) . '.';
                }
                foreach (instructorConflicts($db, (int)$info['instructor_id'], $date, $start, $end) as $c) {
                    $errors[] = 'This instructor already has ' . $c['code'] . ' (section ' . $c['section'] . ') from '
                              . fmtTime($c['start']) . ' to ' . fmtTime($c['end']) . ' on ' . fmtDate($c['date']) . '.';
                }
            }
        }

        if (!$errors) {
            try {
                $db->beginTransaction();
                $db->prepare(
                    'INSERT INTO lectures
                       (course_id, instructor_id, section_id, original_date, original_start, original_end,
                        original_room, original_mode, original_start_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $courseId, (int)$info['instructor_id'], $sectionId, $date, $start, $end,
                    $room, $mode, localToUtc($date, $start),
                ]);
                $lectureId = (int)$db->lastInsertId();
                $db->prepare(
                    "INSERT INTO change_history (lecture_id, action, performed_by, details) VALUES (?, 'created', ?, ?)"
                )->execute([$lectureId, (int)$_SESSION['user_id'], $lateAdd ? 'Late addition to the timetable (under 24 hours notice)' : 'Lecture added to the official timetable']);
                $db->commit();
                setFlash('Lecture added to the timetable.');
                header('Location: ' . $_SERVER['SCRIPT_NAME']);
                exit;
            } catch (PDOException $ex) {
                if ($db->inTransaction()) $db->rollBack();
                error_log($ex->getMessage());
                $errors[] = 'Something went wrong. Please try again.';
            }
        }
    } elseif ($action === 'batch_preview' || $action === 'batch_confirm') {
        $batch['course_id']  = (int)($_POST['course_id'] ?? 0);
        $batch['section_id'] = (int)($_POST['section_id'] ?? 0);
        $batch['weekdays']   = array_values(array_unique(array_filter(
            array_map('strval', (array)($_POST['weekdays'] ?? [])),
            function ($w) use ($weekdayNames) { return isset($weekdayNames[$w]); }
        )));
        $batch['start_time'] = $_POST['start_time'] ?? '';
        $batch['end_time']   = $_POST['end_time'] ?? '';
        $batch['mode']       = $_POST['mode'] ?? 'on_campus';
        $batch['room']       = trim($_POST['room'] ?? '');
        $batch['from_date']  = trim($_POST['from_date'] ?? '');
        $batch['to_date']    = trim($_POST['to_date'] ?? '');
        $batch['skip_dates'] = trim($_POST['skip_dates'] ?? '');
        $batch['late_ok']    = ($_POST['late_ok'] ?? '') === '1';

        $room = validateModeAndRoom($batch['mode'], $batch['room'], $errors);
        if (!$batch['weekdays']) {
            $errors[] = 'Choose at least one weekday.';
        }
        if (!isValidTime($batch['start_time']) || !isValidTime($batch['end_time']) || $batch['end_time'] <= $batch['start_time']) {
            $errors[] = 'Enter valid times. The end must be after the start.';
        }

        $skipSet = [];
        if ($batch['skip_dates'] !== '') {
            $tokens = preg_split('/[\s,]+/', $batch['skip_dates'], -1, PREG_SPLIT_NO_EMPTY);
            foreach ($tokens as $tok) {
                if (!isValidDate($tok)) {
                    $errors[] = 'Invalid skip date "' . $tok . '". Use YYYY-MM-DD separated by commas or new lines.';
                    break;
                }
                $skipSet[$tok] = true;
            }
        }

        $info = fetchCourseSectionInfo($db, $batch['course_id'], $batch['section_id']);
        if (!$info) {
            $errors[] = 'Choose a course and a section.';
        } elseif ($info['course_sem'] !== $info['section_sem']) {
            $errors[] = 'That section belongs to a different semester than the course.';
        } else {
            if ($batch['from_date'] === '') $batch['from_date'] = $info['start_date'];
            if ($batch['to_date'] === '')   $batch['to_date']   = $info['end_date'];

            if (!isValidDate($batch['from_date']) || !isValidDate($batch['to_date']) || $batch['from_date'] > $batch['to_date']) {
                $errors[] = 'Enter a valid date range (end date on or after start date).';
            } elseif ($batch['from_date'] < $info['start_date'] || $batch['to_date'] > $info['end_date']) {
                $errors[] = 'The date range must stay inside the semester (' . $info['start_date'] . ' to ' . $info['end_date'] . ').';
            }
        }

        if (!$errors) {
            $nowUtc      = new DateTime('now', $utc);
            $limit24     = (clone $nowUtc)->modify('+24 hours');
            $cur         = new DateTime($batch['from_date'], $tz);
            $endDt       = new DateTime($batch['to_date'], $tz);
            $dates       = [];
            $skippedPast = 0;

            while ($cur <= $endDt) {
                $dayNum = $cur->format('N');
                $dStr   = $cur->format('Y-m-d');
                if (in_array($dayNum, $batch['weekdays'], true) && !isset($skipSet[$dStr])) {
                    $startUtc = new DateTime(localToUtc($dStr, $batch['start_time']), $utc);
                    if ($startUtc <= $nowUtc) {
                        $skippedPast++;
                    } else {
                        $dates[] = $dStr;
                        if (count($dates) > 120) {
                            $errors[] = 'At most 120 lectures can be added per run. Narrow the date range or weekdays.';
                            break;
                        }
                    }
                }
                $cur->modify('+1 day');
            }

            if (!$errors && !$dates) {
                $errors[] = 'No upcoming lectures fall on the chosen weekdays and date range.';
            }

            if (!$errors) {
                $rows = [];
                $conflictDates = [];
                $anyLate = false;
                foreach ($dates as $dStr) {
                    $startUtc = new DateTime(localToUtc($dStr, $batch['start_time']), $utc);
                    $isLate   = $startUtc < $limit24;
                    if ($isLate) $anyLate = true;
                    $secConf  = slotConflicts($db, $batch['section_id'], $dStr, $batch['start_time'], $batch['end_time']);
                    $instConf = instructorConflicts($db, (int)$info['instructor_id'], $dStr, $batch['start_time'], $batch['end_time']);
                    $confById = [];
                    foreach (array_merge($secConf, $instConf) as $c) {
                        $confById[$c['lecture_id']] = $c;
                    }
                    $conf = array_values($confById);
                    if ($conf) $conflictDates[] = fmtDate($dStr);
                    $rows[] = [
                        'date'      => $dStr,
                        'weekday'   => (new DateTime($dStr, $tz))->format('l'),
                        'late'      => $isLate,
                        'conflicts' => $conf,
                    ];
                }

                $batchPreview = [
                    'info'          => $info,
                    'room'          => $room,
                    'rows'          => $rows,
                    'skipped_past'  => $skippedPast,
                    'any_late'      => $anyLate,
                    'conflict_cnt'  => count($conflictDates),
                ];

                if ($action === 'batch_confirm') {
                    if ($conflictDates) {
                        $errors[] = 'Nothing was saved because ' . count($conflictDates)
                                  . ' date(s) conflict with existing lectures: ' . implode(', ', $conflictDates) . '.';
                    } elseif ($anyLate && !$batch['late_ok']) {
                        $errors[] = 'One or more generated lectures start in under 24 hours, so students get less than 24 hours notice. Tick the late addition box to confirm.';
                    } else {
                        try {
                            $db->beginTransaction();
                            $ins = $db->prepare(
                                'INSERT INTO lectures
                                   (course_id, instructor_id, section_id, original_date, original_start, original_end,
                                    original_room, original_mode, original_start_at)
                                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                            );
                            foreach ($dates as $dStr) {
                                $ins->execute([
                                    $batch['course_id'], (int)$info['instructor_id'], $batch['section_id'],
                                    $dStr, $batch['start_time'], $batch['end_time'],
                                    $room, $batch['mode'], localToUtc($dStr, $batch['start_time']),
                                ]);
                            }
                            $db->commit();
                            setFlash(count($dates) . ' weekly lecture(s) added to the timetable.');
                            header('Location: ' . $_SERVER['SCRIPT_NAME']);
                            exit;
                        } catch (PDOException $ex) {
                            if ($db->inTransaction()) $db->rollBack();
                            error_log($ex->getMessage());
                            $errors[] = 'Something went wrong. Please try again.';
                        }
                    }
                }
            }
        }
    }
}

$courses = $db->query(
    'SELECT c.id, c.code, c.name, m.name AS semester, m.start_date, m.end_date, u.full_name AS instructor
     FROM courses c
     JOIN semesters m ON m.id = c.semester_id
     JOIN users u ON u.id = c.instructor_id
     ORDER BY c.code'
)->fetchAll();
$sections = $db->query(
    'SELECT s.id, s.name, m.name AS semester
     FROM sections s JOIN semesters m ON m.id = s.semester_id
     ORDER BY m.start_date DESC, s.name'
)->fetchAll();
$lectures = $db->query(
    "SELECT l.original_date, l.original_start, l.original_end, l.original_room, l.original_mode, l.status,
            c.code, c.name, s.name AS section,
            COALESCE((SELECT x.proposed_room FROM change_requests x
                      WHERE x.lecture_id = l.id AND x.status = 'approved' AND x.proposed_room IS NOT NULL
                      ORDER BY x.reviewed_at DESC, x.id DESC LIMIT 1), l.original_room) AS eff_room,
            COALESCE((SELECT x.proposed_mode FROM change_requests x
                      WHERE x.lecture_id = l.id AND x.status = 'approved' AND x.proposed_mode IS NOT NULL
                      ORDER BY x.reviewed_at DESC, x.id DESC LIMIT 1), l.original_mode) AS eff_mode
     FROM lectures l
     JOIN courses c ON c.id = l.course_id
     JOIN sections s ON s.id = l.section_id
     ORDER BY l.original_date DESC, l.original_start DESC
     LIMIT 30"
)->fetchAll();
$flash = takeFlash();

$pageTitle = 'Timetable management';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head">
  <h1>Timetable management</h1>
  <p class="date">The official semester timetable. Original details are never overwritten.</p>
</div>

<?php if ($flash): ?><div class="success mt" role="status"><?= e($flash) ?></div><?php endif; ?>
<?php if ($errors): ?>
  <div class="error mt" role="alert"><ul>
    <?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
  </ul></div>
<?php endif; ?>

<div class="form-grid">
<section class="card form-card">
  <h2>Add a lecture</h2>
  <p class="hint">Times are in Pakistan time. The instructor comes from the course.</p>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
    <input type="hidden" name="action" value="single">
    <label for="l_course">Course</label>
    <select id="l_course" name="course_id" required>
      <option value="">Choose...</option>
      <?php foreach ($courses as $c): ?>
        <option value="<?= (int)$c['id'] ?>"><?= e($c['code'] . ' ' . $c['name'] . ', ' . $c['instructor'] . ' (' . $c['semester'] . ')') ?></option>
      <?php endforeach; ?>
    </select>
    <label for="l_section">Section</label>
    <select id="l_section" name="section_id" required>
      <option value="">Choose...</option>
      <?php foreach ($sections as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['name'] . ' (' . $s['semester'] . ')') ?></option><?php endforeach; ?>
    </select>
    <label for="l_date">Date</label>
    <input type="date" id="l_date" name="lecture_date" required>
    <div class="row2">
      <div><label for="l_start">Starts</label><input type="time" id="l_start" name="start_time" required></div>
      <div><label for="l_end">Ends</label><input type="time" id="l_end" name="end_time" required></div>
    </div>
    <div class="row2">
      <div>
        <label for="l_mode">Mode</label>
        <select id="l_mode" name="mode"><option value="on_campus">On campus</option><option value="online">Online</option></select>
      </div>
      <div id="l_room_wrap"><label for="l_room">Room</label><input type="text" id="l_room" name="room" placeholder="Room 12" required></div>
    </div>
    <label style="display:flex;gap:10px;align-items:center;font-weight:500">
      <input type="checkbox" name="late_ok" value="1"> This is a late addition (starts in under 24 hours)
    </label>
    <button type="submit" class="btn btn-sm">Add lecture</button>
  </form>
</section>

<section class="card form-card">
  <h2>Add weekly lectures for a semester</h2>
  <p class="hint">Preview all dates first, check for section clashes, then confirm to save at most 120 lectures.</p>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
    <input type="hidden" name="action" value="batch_preview">
    <label for="b_course">Course</label>
    <select id="b_course" name="course_id" required>
      <option value="">Choose...</option>
      <?php foreach ($courses as $c): ?>
        <option value="<?= (int)$c['id'] ?>" data-start="<?= e($c['start_date']) ?>" data-end="<?= e($c['end_date']) ?>"<?= $batch['course_id'] === (int)$c['id'] ? ' selected' : '' ?>><?= e($c['code'] . ' ' . $c['name'] . ', ' . $c['instructor'] . ' (' . $c['semester'] . ')') ?></option>
      <?php endforeach; ?>
    </select>
    <label for="b_section">Section</label>
    <select id="b_section" name="section_id" required>
      <option value="">Choose...</option>
      <?php foreach ($sections as $s): ?>
        <option value="<?= (int)$s['id'] ?>"<?= $batch['section_id'] === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name'] . ' (' . $s['semester'] . ')') ?></option>
      <?php endforeach; ?>
    </select>
    <label>Weekdays</label>
    <div style="display:flex;flex-wrap:wrap;gap:12px;margin:4px 0 12px">
      <?php foreach ($weekdayNames as $num => $wLabel): ?>
        <label style="display:flex;gap:6px;align-items:center;font-weight:500;margin:0">
          <input type="checkbox" name="weekdays[]" value="<?= e($num) ?>"<?= in_array($num, $batch['weekdays'], true) ? ' checked' : '' ?>> <?= e($wLabel) ?>
        </label>
      <?php endforeach; ?>
    </div>
    <div class="row2">
      <div><label for="b_start">Starts</label><input type="time" id="b_start" name="start_time" value="<?= e($batch['start_time']) ?>" required></div>
      <div><label for="b_end">Ends</label><input type="time" id="b_end" name="end_time" value="<?= e($batch['end_time']) ?>" required></div>
    </div>
    <div class="row2">
      <div>
        <label for="b_mode">Mode</label>
        <select id="b_mode" name="mode">
          <option value="on_campus"<?= $batch['mode'] === 'on_campus' ? ' selected' : '' ?>>On campus</option>
          <option value="online"<?= $batch['mode'] === 'online' ? ' selected' : '' ?>>Online</option>
        </select>
      </div>
      <div id="b_room_wrap"><label for="b_room">Room</label><input type="text" id="b_room" name="room" value="<?= e($batch['room']) ?>" placeholder="Room 12" required></div>
    </div>
    <div class="row2">
      <div><label for="b_from">From date</label><input type="date" id="b_from" name="from_date" value="<?= e($batch['from_date']) ?>" required></div>
      <div><label for="b_to">To date</label><input type="date" id="b_to" name="to_date" value="<?= e($batch['to_date']) ?>" required></div>
    </div>
    <label for="b_skip">Dates to skip (optional)</label>
    <textarea id="b_skip" name="skip_dates" placeholder="YYYY-MM-DD, separated by commas or new lines"><?= e($batch['skip_dates']) ?></textarea>
    <label style="display:flex;gap:10px;align-items:center;font-weight:500">
      <input type="checkbox" name="late_ok" value="1"<?= $batch['late_ok'] ? ' checked' : '' ?>> This is a late addition (starts in under 24 hours)
    </label>
    <button type="submit" class="btn btn-sm">Preview</button>
  </form>
</section>
</div>

<?php if ($batchPreview): ?>
  <section class="card mt" aria-live="polite">
    <h2>Preview: <?= count($batchPreview['rows']) ?> lecture(s) for <?= e($batchPreview['info']['code']) ?> (section <?= e($batchPreview['info']['section_name']) ?>)</h2>
    <p class="hint">
      <?= e(fmtTime($batch['start_time']) . ' to ' . fmtTime($batch['end_time']) . ', ' . placeText($batchPreview['room'], $batch['mode'])) ?>.
      <?php if ($batchPreview['skipped_past'] > 0): ?><?= (int)$batchPreview['skipped_past'] ?> past date(s) skipped.<?php endif; ?>
      Nothing has been saved yet.
    </p>
    <?php if ($batchPreview['conflict_cnt'] > 0): ?>
      <div class="error mt"><?= (int)$batchPreview['conflict_cnt'] ?> date(s) conflict with existing lectures for this section. Add them to "Dates to skip" or pick another time before confirming.</div>
    <?php endif; ?>
    <?php if ($batchPreview['any_late']): ?>
      <div class="error mt">One or more dates start in under 24 hours. Tick the late addition box below if you intend to publish with under 24 hours notice.</div>
    <?php endif; ?>
    <div class="table-wrap mt">
      <table class="table">
        <thead><tr><th>Date</th><th>Weekday</th><th>Status</th></tr></thead>
        <tbody>
          <?php foreach ($batchPreview['rows'] as $row): ?>
            <tr>
              <td><?= e($row['date']) ?></td>
              <td><?= e($row['weekday']) ?></td>
              <td>
                <?php if ($row['conflicts']): ?>
                  <span class="badge bad">Conflict</span>
                  <span class="meta"><?= e(implode('; ', conflictLines($row['conflicts']))) ?></span>
                <?php elseif ($row['late']): ?>
                  <span class="badge warn">Under 24h notice</span>
                <?php else: ?>
                  <span class="badge ok">&#10003; Free</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <form method="post" class="mt">
      <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
      <input type="hidden" name="action" value="batch_confirm">
      <input type="hidden" name="course_id" value="<?= (int)$batch['course_id'] ?>">
      <input type="hidden" name="section_id" value="<?= (int)$batch['section_id'] ?>">
      <?php foreach ($batch['weekdays'] as $w): ?>
        <input type="hidden" name="weekdays[]" value="<?= e($w) ?>">
      <?php endforeach; ?>
      <input type="hidden" name="start_time" value="<?= e($batch['start_time']) ?>">
      <input type="hidden" name="end_time" value="<?= e($batch['end_time']) ?>">
      <input type="hidden" name="mode" value="<?= e($batch['mode']) ?>">
      <input type="hidden" name="room" value="<?= e($batch['room']) ?>">
      <input type="hidden" name="from_date" value="<?= e($batch['from_date']) ?>">
      <input type="hidden" name="to_date" value="<?= e($batch['to_date']) ?>">
      <input type="hidden" name="skip_dates" value="<?= e($batch['skip_dates']) ?>">
      <?php if ($batchPreview['any_late']): ?>
        <label style="display:flex;gap:10px;align-items:center;font-weight:500;margin-bottom:12px">
          <input type="checkbox" name="late_ok" value="1"<?= $batch['late_ok'] ? ' checked' : '' ?>> Confirm late addition (starts in under 24 hours)
        </label>
      <?php endif; ?>
      <button type="submit" class="btn btn-sm"<?= $batchPreview['conflict_cnt'] > 0 ? ' disabled' : '' ?>>Confirm and add <?= count($batchPreview['rows']) ?> lecture(s)</button>
    </form>
  </section>
<?php endif; ?>

<section class="card mt">
  <h2>Latest lectures</h2>
  <?php if (!$lectures): ?>
    <div class="empty">No lectures yet. Add a course first, then add lectures here.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Date</th><th>Time</th><th>Course</th><th>Section</th><th>Room</th><th>Status</th></tr></thead>
        <tbody>
          <?php foreach ($lectures as $l):
            $origPlace = placeText($l['original_room'], $l['original_mode']);
            $effPlace  = placeText($l['eff_room'], $l['eff_mode']);
          ?>
            <tr>
              <td><?= e(fmtDate($l['original_date'])) ?></td>
              <td><?= e(fmtTime($l['original_start']) . ' to ' . fmtTime($l['original_end'])) ?></td>
              <td><?= e($l['code'] . ' ' . $l['name']) ?></td>
              <td><?= e($l['section']) ?></td>
              <td>
                <?= e($effPlace) ?>
                <?php if ($effPlace !== $origPlace): ?><div class="meta">Original: <?= e($origPlace) ?></div><?php endif; ?>
              </td>
              <td><span class="badge neutral"><?= e(ucfirst($l['status'])) ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
<script>
(function () {
  function bindModeToggle(modeId, wrapId, roomId) {
    var mode = document.getElementById(modeId);
    var wrap = document.getElementById(wrapId);
    var room = document.getElementById(roomId);
    if (!mode || !wrap || !room) return;
    function syncMode() {
      var online = mode.value === 'online';
      wrap.style.display = online ? 'none' : '';
      room.required = !online;
    }
    mode.addEventListener('change', syncMode);
    syncMode();
  }
  bindModeToggle('l_mode', 'l_room_wrap', 'l_room');
  bindModeToggle('b_mode', 'b_room_wrap', 'b_room');

  var bCourse = document.getElementById('b_course');
  var bFrom = document.getElementById('b_from');
  var bTo = document.getElementById('b_to');
  if (bCourse && bFrom && bTo) {
    bCourse.addEventListener('change', function () {
      var opt = bCourse.options[bCourse.selectedIndex];
      if (!opt) return;
      if (opt.getAttribute('data-start')) bFrom.value = opt.getAttribute('data-start');
      if (opt.getAttribute('data-end')) bTo.value = opt.getAttribute('data-end');
    });
  }
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>