<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

requireRole(['instructor']);

$db  = getDB();
$uid = (int)$_SESSION['user_id'];
$utc = new DateTimeZone('UTC');
$now = new DateTime('now', $utc);
$errors = [];
$old = [];

$types = [
    'cancellation' => 'Cancellation',
    'reschedule'   => 'Reschedule to another day',
    'time_change'  => 'Time change',
    'room_change'  => 'Room change',
    'mode_change'  => 'Mode change (on campus / online)',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfCheck();
    $old    = $_POST;
    $action = $_POST['action'] ?? 'single';

    if ($action === 'bulk_mode') {
        $parts     = explode(':', $_POST['target'] ?? '', 2);
        $courseId  = (int)($parts[0] ?? 0);
        $sectionId = (int)($parts[1] ?? 0);
        $pMode     = $_POST['bulk_mode'] ?? '';
        $pRoom     = trim($_POST['bulk_room'] ?? '');
        $reason    = trim($_POST['bulk_reason'] ?? '');

        if ($courseId <= 0 || $sectionId <= 0) {
            $errors[] = 'Choose a course and section.';
        }
        if (!in_array($pMode, ['online', 'on_campus'], true)) {
            $errors[] = 'Choose a mode.';
        } elseif ($pMode === 'on_campus') {
            if ($pRoom === '' || strlen($pRoom) > 50) {
                $errors[] = 'Enter a room for on-campus lectures (up to 50 characters).';
            }
        } else {
            $pRoom = null;
        }
        if (strlen($reason) < 5 || strlen($reason) > 2000) {
            $errors[] = 'Enter a reason (5 to 2000 characters).';
        }

        if (!$errors) {
            $st = $db->prepare(
                "SELECT l.id, l.original_start_at, c.code, s.name AS section_name,
                        COALESCE((SELECT x.proposed_mode FROM change_requests x
                                  WHERE x.lecture_id = l.id AND x.status = 'approved' AND x.proposed_mode IS NOT NULL
                                  ORDER BY x.reviewed_at DESC, x.id DESC LIMIT 1), l.original_mode) AS effective_mode,
                        EXISTS(SELECT 1 FROM change_requests p
                               WHERE p.lecture_id = l.id AND p.status = 'pending') AS has_pending
                 FROM lectures l
                 JOIN courses c ON c.id = l.course_id
                 JOIN sections s ON s.id = l.section_id
                 WHERE l.course_id = ? AND l.section_id = ? AND l.instructor_id = ?
                   AND l.status = 'scheduled' AND l.original_start_at > ?
                 ORDER BY l.original_start_at"
            );
            $st->execute([$courseId, $sectionId, $uid, $now->format('Y-m-d H:i:s')]);
            $rows = $st->fetchAll();

            if (!$rows) {
                $errors[] = 'No upcoming scheduled lectures found for that course and section.';
            } else {
                $eligible        = [];
                $skippedPending  = 0;
                $skippedSameMode = 0;
                $skippedLate     = 0;
                foreach ($rows as $row) {
                    if ((int)$row['has_pending'] === 1) {
                        $skippedPending++;
                        continue;
                    }
                    if ($row['effective_mode'] === $pMode) {
                        $skippedSameMode++;
                        continue;
                    }
                    $startAt = new DateTime($row['original_start_at'], $utc);
                    $dl      = (clone $startAt)->modify('-24 hours');
                    if ($now > $dl) {
                        $skippedLate++;
                        continue;
                    }
                    $eligible[] = ['id' => (int)$row['id'], 'deadline' => $dl->format('Y-m-d H:i:s')];
                }

                if (!$eligible) {
                    $errors[] = "No eligible lectures found (skipped: {$skippedPending} already pending, {$skippedSameMode} already in that mode, {$skippedLate} under 24 hours notice).";
                } else {
                    try {
                        $db->beginTransaction();
                        $insReq = $db->prepare(
                            "INSERT INTO change_requests
                               (lecture_id, requested_by, change_type, proposed_room, proposed_mode, reason, submitted_at, deadline_at, is_late, late_justification)
                             VALUES (?, ?, 'mode_change', ?, ?, ?, ?, ?, 0, NULL)"
                        );
                        $insHist = $db->prepare(
                            "INSERT INTO change_history (lecture_id, change_request_id, action, performed_by, details)
                             VALUES (?, ?, 'requested', ?, ?)"
                        );
                        $nowStr    = $now->format('Y-m-d H:i:s');
                        $modeLabel = $pMode === 'online' ? 'Online' : 'On campus';
                        $firstReq  = 0;
                        foreach ($eligible as $item) {
                            $insReq->execute([$item['id'], $uid, $pRoom, $pMode, $reason, $nowStr, $item['deadline']]);
                            $rid = (int)$db->lastInsertId();
                            if ($firstReq === 0) $firstReq = $rid;
                            $insHist->execute([$item['id'], $rid, $uid, "Mode change to {$modeLabel} requested (semester batch). Notice given on time."]);
                        }

                        $admins = $db->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
                        $code    = $rows[0]['code'];
                        $secName = $rows[0]['section_name'];
                        $msg     = $_SESSION['full_name'] . ' requested: mode change to ' . strtolower($modeLabel)
                                 . ' for ' . count($eligible) . ' upcoming lecture(s) of ' . $code
                                 . ' (section ' . $secName . '). Notice given on time.';
                        $insNotif = $db->prepare('INSERT INTO notifications (user_id, change_request_id, message) VALUES (?, ?, ?)');
                        foreach ($admins as $aid) {
                            $insNotif->execute([(int)$aid, $firstReq, $msg]);
                        }
                        $db->commit();

                        $flashMsg = 'Submitted ' . count($eligible) . ' mode change request(s) for ' . $code . ' (section ' . $secName . '). The administrator has been notified.';
                        $skipped  = [];
                        if ($skippedPending > 0)  $skipped[] = $skippedPending . ' already pending';
                        if ($skippedSameMode > 0) $skipped[] = $skippedSameMode . ' already ' . strtolower($modeLabel);
                        if ($skippedLate > 0)     $skipped[] = $skippedLate . ' under 24 hours notice';
                        if ($skipped) $flashMsg .= ' Skipped: ' . implode(', ', $skipped) . '.';
                        setFlash($flashMsg);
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
    } else {
    $lectureId = (int)($_POST['lecture_id'] ?? 0);
    $type      = $_POST['change_type'] ?? '';
    $reason    = trim($_POST['reason'] ?? '');
    $just      = trim($_POST['late_justification'] ?? '');
    $pDate     = $_POST['proposed_date'] ?? '';
    $pStart    = $_POST['proposed_start'] ?? '';
    $pEnd      = $_POST['proposed_end'] ?? '';
    $pRoom     = trim($_POST['proposed_room'] ?? '');
    $pMode     = $_POST['proposed_mode'] ?? '';

    // The lecture must belong to THIS instructor and still be scheduled.
    // Effective mode and room reflect any previously approved mode_change or room_change.
    $st = $db->prepare(
        "SELECT l.id, l.section_id, l.original_date, l.original_room, l.original_mode, l.original_start_at, c.code,
                COALESCE((SELECT x.proposed_mode FROM change_requests x
                          WHERE x.lecture_id = l.id AND x.status = 'approved' AND x.proposed_mode IS NOT NULL
                          ORDER BY x.reviewed_at DESC, x.id DESC LIMIT 1), l.original_mode) AS effective_mode,
                COALESCE((SELECT x.proposed_room FROM change_requests x
                          WHERE x.lecture_id = l.id AND x.status = 'approved' AND x.proposed_room IS NOT NULL
                          ORDER BY x.reviewed_at DESC, x.id DESC LIMIT 1), l.original_room) AS effective_room
         FROM lectures l JOIN courses c ON c.id = l.course_id
         WHERE l.id = ? AND l.instructor_id = ? AND l.status = 'scheduled'"
    );
    $st->execute([$lectureId, $uid]);
    $lec = $st->fetch();

    $isLate = false;
    $deadline = null;
    $prop = ['date' => null, 'start' => null, 'end' => null, 'room' => null, 'mode' => null];

    if (!$lec) {
        $errors[] = 'Choose one of your scheduled lectures.';
    } else {
        $startAt  = new DateTime($lec['original_start_at'], $utc);
        $deadline = (clone $startAt)->modify('-24 hours');     // the 24-hour rule
        $isLate   = $now > $deadline;
        if ($startAt <= $now) {
            $errors[] = 'That lecture has already started, so it cannot be changed here.';
        }
        $dup = $db->prepare("SELECT id FROM change_requests WHERE lecture_id = ? AND status = 'pending'");
        $dup->execute([$lectureId]);
        if ($dup->fetch()) {
            $errors[] = 'There is already a pending request for this lecture.';
        }
    }

    if (!isset($types[$type])) {
        $errors[] = 'Choose a change type.';
    }
    if (strlen($reason) < 5 || strlen($reason) > 2000) {
        $errors[] = 'Enter a reason (5 to 2000 characters).';
    }

    if ($lec && isset($types[$type])) {
        if ($type === 'reschedule') {
            if (!isValidDate($pDate) || !isValidTime($pStart) || !isValidTime($pEnd) || $pEnd <= $pStart) {
                $errors[] = 'For a reschedule, enter a valid new date and times (end after start).';
            } elseif (new DateTime(localToUtc($pDate, $pStart), $utc) <= $now) {
                $errors[] = 'The new time must be in the future.';
            } else {
                $prop['date'] = $pDate; $prop['start'] = $pStart; $prop['end'] = $pEnd;
            }
        } elseif ($type === 'time_change') {
            if (!isValidTime($pStart) || !isValidTime($pEnd) || $pEnd <= $pStart) {
                $errors[] = 'For a time change, enter valid new times (end after start).';
            } else {
                $prop['start'] = $pStart; $prop['end'] = $pEnd;
            }
        } elseif ($type === 'room_change') {
            if ($lec['effective_mode'] === 'online') {
                $errors[] = 'Online lectures have no room. Use Mode change to move the lecture on campus.';
            } elseif ($pRoom === '' || strlen($pRoom) > 50) {
                $errors[] = 'Enter the new room (up to 50 characters).';
            } elseif ($pRoom === $lec['effective_room']) {
                $errors[] = 'The new room is the same as the current room.';
            } else {
                $prop['room'] = $pRoom;
            }
        } elseif ($type === 'mode_change') {
            if (!in_array($pMode, ['on_campus', 'online'], true) || $pMode === $lec['effective_mode']) {
                $errors[] = 'Choose a mode different from the current one.';
            } elseif ($pMode === 'on_campus') {
                if ($pRoom === '' || strlen($pRoom) > 50) {
                    $errors[] = 'Enter a room for the on-campus lecture (up to 50 characters).';
                } else {
                    $prop['mode'] = $pMode;
                    $prop['room'] = $pRoom;
                }
            } else {
                $prop['mode'] = $pMode;
            }
        }
    }

    // Students come first (additional rule beyond the client document): for a reschedule or
    // time change, notice is measured against the EARLIER of the original start and the new start.
    if ($lec && !$errors && $prop['start'] !== null) {
        $newStartAt = new DateTime(localToUtc($prop['date'] ?: $lec['original_date'], $prop['start']), $utc);
        if ($newStartAt <= $now) {
            $errors[] = 'The new start time must be in the future.';
        } else {
            $earliest = ($newStartAt < $startAt) ? $newStartAt : $startAt;
            $deadline = (clone $earliest)->modify('-24 hours');
            $isLate   = $now > $deadline;
        }
    }

    // Emergency rule: a late request can only be a cancellation. Students are never given a new time
    // at short notice.
    if ($lec && $isLate && isset($types[$type]) && $type !== 'cancellation') {
        $errors[] = 'This request is under 24 hours notice. In an emergency the lecture can only be cancelled. '
                  . 'Choose Cancellation, or send a request at least 24 hours before the lecture (and before the new time).';
    }

    // Both the section and the instructor must be free at the proposed time.
    if ($lec && $prop['start'] !== null) {
        $cDate = $prop['date'] ?: $lec['original_date'];
        $conf  = slotConflicts($db, (int)$lec['section_id'], $cDate, $prop['start'], $prop['end'], $lectureId);
        if ($conf) {
            $errors[] = 'The section already has a lecture at that time: ' . implode('; ', conflictLines($conf))
                      . '. Choose a time when the section is free.';
        }
        $iConf = instructorConflicts($db, $uid, $cDate, $prop['start'], $prop['end'], $lectureId);
        if ($iConf) {
            $errors[] = 'You already have a lecture at that time: ' . implode('; ', conflictLines($iConf))
                      . '. Choose another time.';
        }
    }

    // A late request needs an emergency explanation.
    if ($lec && $isLate && strlen($just) < 10) {
        $errors[] = 'This request is late (under 24 hours notice). Describe the emergency (at least 10 characters).';
    }

    if (!$errors) {
        try {
            $db->beginTransaction();
            $db->prepare(
                'INSERT INTO change_requests
                   (lecture_id, requested_by, change_type, proposed_date, proposed_start, proposed_end,
                    proposed_room, proposed_mode, reason, submitted_at, deadline_at, is_late, late_justification)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $lectureId, $uid, $type, $prop['date'], $prop['start'], $prop['end'],
                $prop['room'], $prop['mode'], $reason,
                $now->format('Y-m-d H:i:s'), $deadline->format('Y-m-d H:i:s'),
                $isLate ? 1 : 0, $isLate ? $just : null,
            ]);
            $reqId = (int)$db->lastInsertId();
            $db->prepare(
                "INSERT INTO change_history (lecture_id, change_request_id, action, performed_by, details)
                 VALUES (?, ?, 'requested', ?, ?)"
            )->execute([
                $lectureId, $reqId, $uid,
                $types[$type] . ' requested. ' . ($isLate ? 'Late notice (under 24 hours).' : 'Notice given on time.'),
            ]);

            // Tell every active administrator, inside the same transaction.
            $admins = $db->query("SELECT id FROM users WHERE role = 'admin' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
            $msg = $_SESSION['full_name'] . ' requested: ' . strtolower($types[$type]) . ' for ' . $lec['code']
                 . ' on ' . fmtDate($lec['original_date']) . '. '
                 . ($isLate ? 'LATE notice (emergency cancellation). Decide as soon as possible.'
                            : 'Notice given on time.');
            $ins = $db->prepare('INSERT INTO notifications (user_id, change_request_id, message) VALUES (?, ?, ?)');
            foreach ($admins as $aid) {
                $ins->execute([(int)$aid, $reqId, $msg]);
            }
            $db->commit();
            setFlash($isLate
                ? 'Emergency cancellation submitted and flagged as LATE notice. The administrator has been notified.'
                : 'Request submitted. It meets the 24-hour notice rule. The administrator has been notified.');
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

// Future scheduled lectures of this instructor.
$st = $db->prepare(
    "SELECT l.id, l.course_id, l.section_id, l.original_date, l.original_start, l.original_end,
            l.original_room, l.original_mode, l.original_start_at,
            c.code, c.name, s.name AS section,
            COALESCE((SELECT x.proposed_mode FROM change_requests x
                      WHERE x.lecture_id = l.id AND x.status = 'approved' AND x.proposed_mode IS NOT NULL
                      ORDER BY x.reviewed_at DESC, x.id DESC LIMIT 1), l.original_mode) AS effective_mode
     FROM lectures l
     JOIN courses c ON c.id = l.course_id
     JOIN sections s ON s.id = l.section_id
     WHERE l.instructor_id = ? AND l.status = 'scheduled' AND l.original_start_at > ?
     ORDER BY l.original_start_at"
);
$st->execute([$uid, $now->format('Y-m-d H:i:s')]);
$lectures = $st->fetchAll();

$courseTargets = [];
foreach ($lectures as $l) {
    $k = (int)$l['course_id'] . ':' . (int)$l['section_id'];
    if (!isset($courseTargets[$k])) {
        $courseTargets[$k] = [
            'key'     => $k,
            'code'    => $l['code'],
            'name'    => $l['name'],
            'section' => $l['section'],
            'count'   => 0,
        ];
    }
    $courseTargets[$k]['count']++;
}

$st = $db->prepare(
    'SELECT cr.change_type, cr.status, cr.is_late, cr.submitted_at, c.code, l.original_date, l.original_start
     FROM change_requests cr
     JOIN lectures l ON l.id = cr.lecture_id
     JOIN courses c ON c.id = l.course_id
     WHERE cr.requested_by = ?
     ORDER BY cr.submitted_at DESC
     LIMIT 20'
);
$st->execute([$uid]);
$myRequests = $st->fetchAll();
$statusClass = ['pending' => 'warn', 'approved' => 'ok', 'rejected' => 'bad'];
$flash = takeFlash();

$pageTitle = 'Submit change request';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head">
  <h1>Submit a change request</h1>
  <p class="date">Send requests at least 24 hours before the lecture. In an emergency (under 24 hours) the lecture can only be cancelled.</p>
</div>

<?php if ($flash): ?><div class="success mt" role="status"><?= e($flash) ?></div><?php endif; ?>
<?php if ($errors): ?>
  <div class="error mt" role="alert"><ul>
    <?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
  </ul></div>
<?php endif; ?>

<div class="form-grid">
<section class="card form-card">
  <h2>Single lecture change</h2>
  <?php if (!$lectures): ?>
    <div class="empty">You have no upcoming scheduled lectures. The administrator adds lectures to the timetable.</div>
  <?php else: ?>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
    <input type="hidden" name="action" value="single">

    <label for="lecture_id">Lecture</label>
    <select id="lecture_id" name="lecture_id" required>
      <option value="">Choose...</option>
      <?php foreach ($lectures as $l):
        $dl = (new DateTime($l['original_start_at'], $utc))->modify('-24 hours');
        $late = $now > $dl;
        $dlText = $dl->setTimezone(new DateTimeZone(APP_TIMEZONE))->format('D j M, g:i A');
        $label = $l['code'] . ' ' . $l['name'] . ', ' . fmtDate($l['original_date']) . ' ' . fmtTime($l['original_start'])
               . ' (section ' . $l['section'] . ') - ' . ($late ? 'LATE, deadline passed' : 'deadline ' . $dlText);
      ?>
        <option value="<?= (int)$l['id'] ?>" data-date="<?= e($l['original_date']) ?>" data-mode="<?= e($l['effective_mode']) ?>" data-late="<?= $late ? '1' : '0' ?>"<?= (int)($old['lecture_id'] ?? 0) === (int)$l['id'] ? ' selected' : '' ?>><?= e($label) ?></option>
      <?php endforeach; ?>
    </select>

    <div id="late-box" class="error mt" style="display:none">
      The 24-hour deadline for this lecture has passed. Under the policy only an emergency cancellation can be submitted now.
      It will be flagged as late and you must explain the emergency below.
    </div>
    <div id="soon-box" class="error mt" style="display:none">
      The new start time is less than 24 hours away. Students must get at least 24 hours notice of a new time,
      so choose a later time, or cancel the lecture instead.
    </div>

    <label for="change_type">Type of change</label>
    <select id="change_type" name="change_type" required>
      <option value="">Choose...</option>
      <?php foreach ($types as $k => $v): ?>
        <option value="<?= e($k) ?>"<?= ($old['change_type'] ?? '') === $k ? ' selected' : '' ?>><?= e($v) ?></option>
      <?php endforeach; ?>
    </select>

    <div data-types="reschedule">
      <label for="proposed_date">New date</label>
      <input type="date" id="proposed_date" name="proposed_date" value="<?= e($old['proposed_date'] ?? '') ?>">
    </div>
    <div class="row2" data-types="reschedule time_change">
      <div><label for="proposed_start">New start time</label><input type="time" id="proposed_start" name="proposed_start" value="<?= e($old['proposed_start'] ?? '') ?>"></div>
      <div><label for="proposed_end">New end time</label><input type="time" id="proposed_end" name="proposed_end" value="<?= e($old['proposed_end'] ?? '') ?>"></div>
    </div>
    <div id="slots-box" class="notice" style="display:none;margin-bottom:14px" aria-live="polite"></div>
    <div data-types="mode_change">
      <label for="proposed_mode">New mode</label>
      <select id="proposed_mode" name="proposed_mode">
        <option value="on_campus"<?= ($old['proposed_mode'] ?? '') === 'on_campus' ? ' selected' : '' ?>>On campus</option>
        <option value="online"<?= ($old['proposed_mode'] ?? '') === 'online' ? ' selected' : '' ?>>Online</option>
      </select>
    </div>
    <div id="room-field">
      <label for="proposed_room">New room</label>
      <input type="text" id="proposed_room" name="proposed_room" value="<?= e($old['proposed_room'] ?? '') ?>">
    </div>

    <label for="reason">Reason</label>
    <textarea id="reason" name="reason" required><?= e($old['reason'] ?? '') ?></textarea>

    <div id="late-field" style="display:none">
      <label for="late_justification">Emergency explanation (required for late requests)</label>
      <textarea id="late_justification" name="late_justification"><?= e($old['late_justification'] ?? '') ?></textarea>
    </div>

    <button type="submit" class="btn btn-sm">Submit request</button>
  </form>
  <?php endif; ?>
</section>

<section class="card form-card">
  <h2>Mode change for whole semester</h2>
  <p class="hint">Request online or on-campus mode for all upcoming lectures of a course &amp; section (at least 24 hours ahead).</p>
  <?php if (!$courseTargets): ?>
    <div class="empty">You have no upcoming scheduled lectures.</div>
  <?php else: ?>
  <form method="post" id="bulk-mode-form">
    <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
    <input type="hidden" name="action" value="bulk_mode">

    <label for="bulk_target">Course &amp; section</label>
    <select id="bulk_target" name="target" required>
      <option value="">Choose...</option>
      <?php foreach ($courseTargets as $t): ?>
        <option value="<?= e($t['key']) ?>"<?= ($old['target'] ?? '') === $t['key'] ? ' selected' : '' ?>>
          <?= e($t['code'] . ' ' . $t['name'] . ' (Section ' . $t['section'] . ') — ' . $t['count'] . ' upcoming') ?>
        </option>
      <?php endforeach; ?>
    </select>

    <label for="bulk_mode">New mode</label>
    <select id="bulk_mode" name="bulk_mode">
      <option value="online"<?= ($old['bulk_mode'] ?? 'online') === 'online' ? ' selected' : '' ?>>Online</option>
      <option value="on_campus"<?= ($old['bulk_mode'] ?? '') === 'on_campus' ? ' selected' : '' ?>>On campus</option>
    </select>

    <div id="bulk_room_wrap">
      <label for="bulk_room">New room</label>
      <input type="text" id="bulk_room" name="bulk_room" value="<?= e($old['bulk_room'] ?? '') ?>" placeholder="Room 12">
    </div>

    <label for="bulk_reason">Reason</label>
    <textarea id="bulk_reason" name="bulk_reason" required><?= e($old['bulk_reason'] ?? '') ?></textarea>

    <button type="submit" class="btn btn-sm">Request mode change for semester</button>
  </form>
  <?php endif; ?>
</section>
</div>

<section class="card mt">
  <h2>My requests</h2>
  <?php if (!$myRequests): ?>
    <div class="empty">You have not submitted any requests yet.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Lecture</th><th>Change</th><th>Status</th><th>Notice</th><th>Submitted</th></tr></thead>
        <tbody>
          <?php foreach ($myRequests as $r): ?>
            <tr>
              <td><?= e($r['code'] . ', ' . fmtDate($r['original_date']) . ' ' . fmtTime($r['original_start'])) ?></td>
              <td><?= e($types[$r['change_type']] ?? ucfirst(str_replace('_', ' ', $r['change_type']))) ?></td>
              <td><span class="badge <?= e($statusClass[$r['status']] ?? 'neutral') ?>"><?= e(ucfirst($r['status'])) ?></span></td>
              <td><?= (int)$r['is_late'] === 1 ? '<span class="badge bad">! Late</span>' : '<span class="badge ok">&#10003; On time</span>' ?></td>
              <td><?= e(toLocalTime($r['submitted_at'], 'D j M, g:i A')) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<script>
(function () {
  var type = document.getElementById('change_type');
  var lecture = document.getElementById('lecture_id');
  var pMode = document.getElementById('proposed_mode');
  var roomField = document.getElementById('room-field');
  var roomInput = document.getElementById('proposed_room');
  var slotsBox = document.getElementById('slots-box');
  var slotsUrl = <?= json_encode(BASE_URL . '/instructor/free_slots.php') ?>;
  var lastSlotsKey = '';
  var fetchSeq = 0;
  if (!type || !lecture) return;

  function clearBox(el) {
    while (el.firstChild) el.removeChild(el.firstChild);
  }

  function appendGroup(parent, title, items, emptyText) {
    var p = document.createElement('p');
    p.className = 'meta';
    p.style.margin = '8px 0 4px';
    var strong = document.createElement('strong');
    strong.textContent = title;
    p.appendChild(strong);
    parent.appendChild(p);

    if (!items || items.length === 0) {
      var none = document.createElement('p');
      none.className = 'hint';
      none.style.margin = '0';
      none.textContent = emptyText;
      parent.appendChild(none);
      return;
    }
    var ul = document.createElement('ul');
    ul.style.margin = '4px 0 0 18px';
    items.forEach(function (item) {
      var li = document.createElement('li');
      li.textContent = item.text;
      ul.appendChild(li);
    });
    parent.appendChild(ul);
  }

  function renderSlots(data) {
    if (!slotsBox) return;
    clearBox(slotsBox);
    if (data.error) {
      var err = document.createElement('p');
      err.className = 'hint';
      err.style.margin = '0';
      err.textContent = data.error;
      slotsBox.appendChild(err);
      slotsBox.style.display = '';
      return;
    }
    var head = document.createElement('p');
    head.style.margin = '0';
    var strong = document.createElement('strong');
    strong.textContent = 'This section on ' + data.date_label + ' (' + data.date + ')';
    head.appendChild(strong);
    slotsBox.appendChild(head);

    appendGroup(slotsBox, 'Busy slots:', data.busy, 'No other lectures scheduled for this section.');
    appendGroup(slotsBox, 'Free windows (30+ min):', data.free, 'No free windows of 30 minutes or more between 8:00 AM and 6:00 PM.');
    slotsBox.style.display = '';
  }

  function refreshSlots(opt, lateOrig) {
    if (!slotsBox) return;
    if (!opt || !opt.value || lateOrig || (type.value !== 'reschedule' && type.value !== 'time_change')) {
      lastSlotsKey = '';
      slotsBox.style.display = 'none';
      clearBox(slotsBox);
      return;
    }
    var slotDate = type.value === 'reschedule'
      ? document.getElementById('proposed_date').value
      : opt.getAttribute('data-date');
    if (!slotDate) {
      lastSlotsKey = '';
      slotsBox.style.display = 'none';
      clearBox(slotsBox);
      return;
    }
    var key = opt.value + '|' + slotDate;
    if (key === lastSlotsKey) return;
    lastSlotsKey = key;
    var seq = ++fetchSeq;

    fetch(slotsUrl + '?lecture_id=' + encodeURIComponent(opt.value) + '&date=' + encodeURIComponent(slotDate), {
      credentials: 'same-origin'
    })
      .then(function (res) { return res.json(); })
      .then(function (data) {
        if (seq !== fetchSeq) return;
        renderSlots(data);
      })
      .catch(function () {
        if (seq !== fetchSeq) return;
        renderSlots({ error: 'Could not load section schedule.' });
      });
  }
  // Only a convenience. The server calculates the real result and enforces every rule.
  function sync() {
    var opt = lecture.options[lecture.selectedIndex];
    var lateOrig = !!opt && opt.getAttribute('data-late') === '1';
    var curMode = opt ? (opt.getAttribute('data-mode') || '') : '';

    // Original deadline passed: only a cancellation can be chosen.
    // Online lectures cannot have a room change.
    Array.prototype.forEach.call(type.options, function (o) {
      if (!o.value) return;
      if (lateOrig) {
        o.disabled = o.value !== 'cancellation';
      } else {
        o.disabled = (o.value === 'room_change' && curMode === 'online');
      }
    });
    if (lateOrig && type.value && type.value !== 'cancellation') type.value = 'cancellation';
    if (!lateOrig && curMode === 'online' && type.value === 'room_change') type.value = '';

    document.querySelectorAll('[data-types]').forEach(function (el) {
      el.style.display = el.getAttribute('data-types').split(' ').indexOf(type.value) > -1 ? '' : 'none';
    });

    if (pMode) {
      Array.prototype.forEach.call(pMode.options, function (o) {
        o.disabled = !!curMode && o.value === curMode;
      });
      if (curMode && pMode.value === curMode) {
        pMode.value = curMode === 'online' ? 'on_campus' : 'online';
      }
    }

    var showRoom = (type.value === 'room_change' && curMode !== 'online')
                || (type.value === 'mode_change' && !!pMode && pMode.value === 'on_campus');
    if (roomField && roomInput) {
      roomField.style.display = showRoom ? '' : 'none';
      roomInput.required = showRoom;
    }

    // New start less than 24 hours away.
    var soon = false;
    if (!lateOrig && opt && (type.value === 'reschedule' || type.value === 'time_change')) {
      var d = type.value === 'reschedule' ? document.getElementById('proposed_date').value : opt.getAttribute('data-date');
      var t = document.getElementById('proposed_start').value;
      if (d && t) {
        var nt = new Date(d + 'T' + t);
        if (!isNaN(nt) && nt.getTime() - Date.now() < 24 * 3600 * 1000) soon = true;
      }
    }
    document.getElementById('late-box').style.display = lateOrig ? '' : 'none';
    document.getElementById('late-field').style.display = lateOrig ? '' : 'none';
    document.getElementById('soon-box').style.display = soon ? '' : 'none';
    refreshSlots(opt, lateOrig);
  }
  type.addEventListener('change', sync);
  lecture.addEventListener('change', sync);
  if (pMode) pMode.addEventListener('change', sync);
  ['proposed_date', 'proposed_start'].forEach(function (id) {
    document.getElementById(id).addEventListener('input', sync);
  });
  sync();
})();
(function () {
  var bm = document.getElementById('bulk_mode');
  var bw = document.getElementById('bulk_room_wrap');
  var br = document.getElementById('bulk_room');
  if (!bm || !bw || !br) return;
  function syncBulk() {
    var onCampus = bm.value === 'on_campus';
    bw.style.display = onCampus ? '' : 'none';
    br.required = onCampus;
  }
  bm.addEventListener('change', syncBulk);
  syncBulk();
})();
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>