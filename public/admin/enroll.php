<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

// Permission check FIRST, before any query or output.
requireRole(['admin']);

$db     = getDB();
$errors = [];

$sections = $db->query(
    'SELECT s.id, s.name, s.semester_id, m.name AS semester
     FROM sections s
     JOIN semesters m ON m.id = s.semester_id
     ORDER BY m.start_date DESC, s.name'
)->fetchAll();
$sectionsById = [];
foreach ($sections as $s) {
    $sectionsById[(int)$s['id']] = $s;
}

// Helper: insert missing enrollments for valid students in a semester's courses (checks first, never relies on UNIQUE).
function insertMissingEnrollments(PDO $db, int $sectionId, array $courseIds, array $studentIds): array {
    if (!$courseIds || !$studentIds) {
        return ['created' => 0, 'existed' => 0];
    }
    $cMarks = implode(',', array_fill(0, count($courseIds), '?'));
    $sMarks = implode(',', array_fill(0, count($studentIds), '?'));
    $st = $db->prepare(
        "SELECT student_id, course_id FROM enrollments
         WHERE course_id IN ($cMarks) AND student_id IN ($sMarks)"
    );
    $st->execute(array_merge($courseIds, $studentIds));
    $exists = [];
    foreach ($st->fetchAll() as $row) {
        $exists[(int)$row['student_id']][(int)$row['course_id']] = true;
    }

    $ins = $db->prepare('INSERT INTO enrollments (student_id, course_id, section_id) VALUES (?, ?, ?)');
    $created = 0;
    $existed = 0;
    foreach ($studentIds as $sid) {
        foreach ($courseIds as $cid) {
            if (!empty($exists[$sid][$cid])) {
                $existed++;
            } else {
                $ins->execute([$sid, $cid, $sectionId]);
                $created++;
            }
        }
    }
    return ['created' => $created, 'existed' => $existed];
}

// Helper: derive each student's section(s) in a semester from existing enrollments.
function semesterStudentSections(PDO $db, int $semesterId): array {
    $st = $db->prepare(
        'SELECT DISTINCT e.student_id, e.section_id, s.name AS section_name
         FROM enrollments e
         JOIN courses c ON c.id = e.course_id
         JOIN sections s ON s.id = e.section_id
         WHERE c.semester_id = ?'
    );
    $st->execute([$semesterId]);
    $out = [];
    foreach ($st->fetchAll() as $row) {
        $out[(int)$row['student_id']][] = [
            'section_id'   => (int)$row['section_id'],
            'section_name' => $row['section_name'],
        ];
    }
    return $out;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfCheck();
    $action    = $_POST['action'] ?? '';
    $postSecId = (int)($_POST['section_id'] ?? 0);
    $sec       = $sectionsById[$postSecId] ?? null;

    if (!$sec) {
        $errors[] = 'Choose a valid section.';
    } elseif ($action === 'enroll') {
        $selectedIds = array_values(array_unique(array_filter(
            array_map('intval', (array)($_POST['student_ids'] ?? [])),
            function ($id) { return $id > 0; }
        )));

        if (!$selectedIds) {
            $errors[] = 'Select at least one student.';
        } else {
            try {
                $db->beginTransaction();
                $semId = (int)$sec['semester_id'];

                $stC = $db->prepare('SELECT id FROM courses WHERE semester_id = ? ORDER BY id');
                $stC->execute([$semId]);
                $courseIds = array_map('intval', $stC->fetchAll(PDO::FETCH_COLUMN));

                if (!$courseIds) {
                    $db->rollBack();
                    $errors[] = 'Add courses to this semester first.';
                } else {
                    $sMarks = implode(',', array_fill(0, count($selectedIds), '?'));
                    $stS = $db->prepare(
                        "SELECT id, full_name FROM users
                         WHERE role = 'student' AND is_active = 1 AND id IN ($sMarks)"
                    );
                    $stS->execute($selectedIds);
                    $studentsMap = [];
                    foreach ($stS->fetchAll() as $row) {
                        $studentsMap[(int)$row['id']] = $row['full_name'];
                    }

                    if (count($studentsMap) !== count($selectedIds)) {
                        $db->rollBack();
                        $errors[] = 'One or more selected students were not found or are inactive.';
                    } else {
                        $semMap  = semesterStudentSections($db, $semId);
                        $valid   = [];
                        $refused = [];
                        foreach ($selectedIds as $sid) {
                            $other = [];
                            foreach ($semMap[$sid] ?? [] as $entry) {
                                if ($entry['section_id'] !== $postSecId) {
                                    $other[] = $entry['section_name'];
                                }
                            }
                            if ($other) {
                                $refused[] = $studentsMap[$sid] . ' (already in section ' . implode(', ', $other) . ')';
                            } else {
                                $valid[] = $sid;
                            }
                        }

                        $counts = insertMissingEnrollments($db, $postSecId, $courseIds, $valid);
                        $db->commit();

                        if ($valid) {
                            setFlash(
                                count($valid) . ' student(s) enrolled in ' . count($courseIds) . ' course(s): '
                                . $counts['created'] . ' new enrollments, ' . $counts['existed'] . ' already existed.'
                            );
                        }
                        if ($refused) {
                            $_SESSION['flash_err'] = 'Refused (already in a different section of this semester): '
                                                   . implode('; ', $refused) . '.';
                        }
                        header('Location: ' . $_SERVER['SCRIPT_NAME'] . '?section=' . $postSecId);
                        exit;
                    }
                }
            } catch (PDOException $ex) {
                if ($db->inTransaction()) $db->rollBack();
                error_log($ex->getMessage());
                $errors[] = 'Something went wrong. Please try again.';
            }
        }

    } elseif ($action === 'unenroll') {
        $studentId = (int)($_POST['student_id'] ?? 0);
        if ($studentId <= 0) {
            $errors[] = 'Choose a valid student.';
        } else {
            try {
                $db->beginTransaction();
                $semId = (int)$sec['semester_id'];
                // Delete ONLY this student's enrollments for courses of THIS semester AND THIS section.
                $del = $db->prepare(
                    'DELETE FROM enrollments
                     WHERE student_id = ? AND section_id = ?
                       AND course_id IN (SELECT id FROM courses WHERE semester_id = ?)'
                );
                $del->execute([$studentId, $postSecId, $semId]);
                $removed = $del->rowCount();
                $db->commit();
                setFlash($removed > 0
                    ? 'Student removed from section ' . $sec['name'] . ' (' . $removed . ' enrollment(s) deleted).'
                    : 'No matching enrollments found for this student in section ' . $sec['name'] . '.');
                header('Location: ' . $_SERVER['SCRIPT_NAME'] . '?section=' . $postSecId);
                exit;
            } catch (PDOException $ex) {
                if ($db->inTransaction()) $db->rollBack();
                error_log($ex->getMessage());
                $errors[] = 'Something went wrong. Please try again.';
            }
        }

    } elseif ($action === 'repair') {
        try {
            $db->beginTransaction();
            $semId = (int)$sec['semester_id'];

            $stC = $db->prepare('SELECT id FROM courses WHERE semester_id = ? ORDER BY id');
            $stC->execute([$semId]);
            $courseIds = array_map('intval', $stC->fetchAll(PDO::FETCH_COLUMN));

            if (!$courseIds) {
                $db->rollBack();
                $errors[] = 'Add courses to this semester first.';
            } else {
                $semMap     = semesterStudentSections($db, $semId);
                $repairIds  = [];
                $multiCount = 0;
                foreach ($semMap as $sid => $entries) {
                    $inThisSection = false;
                    foreach ($entries as $entry) {
                        if ($entry['section_id'] === $postSecId) {
                            $inThisSection = true;
                        }
                    }
                    if (!$inThisSection) {
                        continue;
                    }
                    if (count($entries) > 1) {
                        $multiCount++;
                        continue;
                    }
                    $repairIds[] = (int)$sid;
                }

                $counts = insertMissingEnrollments($db, $postSecId, $courseIds, $repairIds);
                $db->commit();

                $msg = 'Repair complete for section ' . $sec['name'] . ': '
                     . $counts['created'] . ' missing enrollment(s) added across ' . count($repairIds) . ' student(s).';
                if ($multiCount > 0) {
                    $msg .= ' ' . $multiCount . ' student(s) in multiple sections skipped.';
                }
                setFlash($msg);
                header('Location: ' . $_SERVER['SCRIPT_NAME'] . '?section=' . $postSecId);
                exit;
            }
        } catch (PDOException $ex) {
            if ($db->inTransaction()) $db->rollBack();
            error_log($ex->getMessage());
            $errors[] = 'Something went wrong. Please try again.';
        }
    }
}

$secId = (int)($_GET['section'] ?? 0);
if (!isset($sectionsById[$secId])) {
    $secId = $sections ? (int)$sections[0]['id'] : 0;
}
$selectedSec = $sectionsById[$secId] ?? null;

$students = $db->query(
    "SELECT id, full_name, email
     FROM users
     WHERE role = 'student' AND is_active = 1
     ORDER BY full_name
     LIMIT 500"
)->fetchAll();

// Map student_id => list of semester IDs they already have any enrollment in (for the JS convenience button).
$enrolledSemMap = [];
foreach ($db->query('SELECT DISTINCT e.student_id, c.semester_id FROM enrollments e JOIN courses c ON c.id = e.course_id')->fetchAll() as $row) {
    $enrolledSemMap[(int)$row['student_id']][] = (int)$row['semester_id'];
}

$semCourseCount = 0;
$roster         = [];
$missingTotal   = 0;
if ($selectedSec) {
    $semId = (int)$selectedSec['semester_id'];
    $stCnt = $db->prepare('SELECT COUNT(*) FROM courses WHERE semester_id = ?');
    $stCnt->execute([$semId]);
    $semCourseCount = (int)$stCnt->fetchColumn();

    $stR = $db->prepare(
        'SELECT u.id, u.full_name, u.email, COUNT(DISTINCT e.course_id) AS course_cnt
         FROM enrollments e
         JOIN courses c ON c.id = e.course_id
         JOIN users u ON u.id = e.student_id
         WHERE c.semester_id = ? AND e.section_id = ?
         GROUP BY u.id, u.full_name, u.email
         ORDER BY u.full_name'
    );
    $stR->execute([$semId, $secId]);
    $roster = $stR->fetchAll();
    foreach ($roster as $r) {
        if ((int)$r['course_cnt'] < $semCourseCount) {
            $missingTotal += ($semCourseCount - (int)$r['course_cnt']);
        }
    }
}

$flash    = takeFlash();
$flashErr = $_SESSION['flash_err'] ?? '';
unset($_SESSION['flash_err']);

$pageTitle = 'Enroll students';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-head">
  <h1>Enroll students</h1>
  <p class="date">Enrol students into a section once to enrol them in every course of that semester.</p>
</div>

<?php if ($flash): ?><div class="success mt" role="status"><?= e($flash) ?></div><?php endif; ?>
<?php if ($flashErr): ?><div class="error mt" role="alert"><?= e($flashErr) ?></div><?php endif; ?>
<?php if ($errors): ?>
  <div class="error mt" role="alert"><ul>
    <?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?>
  </ul></div>
<?php endif; ?>

<?php if (!$sections): ?>
  <section class="card mt"><div class="empty">No sections yet. Add a semester and sections on <a href="<?= BASE_URL ?>/admin/setup.php">Courses &amp; enrollments</a> first.</div></section>
<?php else: ?>

<div class="form-grid">
  <section class="card form-card">
    <h2>Enrol students into a section</h2>
    <p class="hint">Students are enrolled into every course of the chosen section's semester. Existing enrollments are kept.</p>
    <?php if (!$students): ?>
      <div class="empty mt">No active student accounts found. Create students on User management first.</div>
    <?php else: ?>
      <form method="post" id="enroll-form" data-confirm="Enrol the selected students into every course of this section's semester?">
        <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
        <input type="hidden" name="action" value="enroll">

        <label for="en_section">Section</label>
        <select id="en_section" name="section_id" required>
          <?php foreach ($sections as $s): ?>
            <option value="<?= (int)$s['id'] ?>" data-semester="<?= (int)$s['semester_id'] ?>"<?= (int)$s['id'] === $secId ? ' selected' : '' ?>>
              <?= e($s['name'] . ' (' . $s['semester'] . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>

        <div class="toolbar" style="margin:12px 0 6px">
          <label style="margin:0">Active students (<?= count($students) ?><?= count($students) === 500 ? ', showing first 500' : '' ?>)</label>
          <button type="button" class="btn btn-outline btn-xs" id="select-unassigned">Select all students who are not yet in this semester</button>
        </div>

        <div class="check-list" id="student-list">
          <?php foreach ($students as $st):
            $sems = $enrolledSemMap[(int)$st['id']] ?? [];
            $semAttr = $sems ? ',' . implode(',', $sems) . ',' : '';
          ?>
            <label class="check-item">
              <input type="checkbox" name="student_ids[]" value="<?= (int)$st['id'] ?>" data-semesters="<?= e($semAttr) ?>">
              <span><?= e($st['full_name']) ?> <span class="meta">(<?= e($st['email']) ?>)</span></span>
            </label>
          <?php endforeach; ?>
        </div>

        <button type="submit" class="btn btn-sm">Enrol selected students</button>
      </form>
    <?php endif; ?>
  </section>

  <section class="card form-card">
    <h2>Repair</h2>
    <p class="hint">If a student in this section is missing any course of the semester, add only the missing enrollments.</p>
    <form method="get" class="inline-form" style="margin-top:12px">
      <label for="view_sec" style="margin:0">Viewing section</label>
      <select id="view_sec" name="section" onchange="this.form.submit()">
        <?php foreach ($sections as $s): ?>
          <option value="<?= (int)$s['id'] ?>"<?= (int)$s['id'] === $secId ? ' selected' : '' ?>><?= e($s['name'] . ' (' . $s['semester'] . ')') ?></option>
        <?php endforeach; ?>
      </select>
    </form>

    <div class="mt">
      <p class="meta">
        Section <strong><?= e($selectedSec['name']) ?></strong> (<?= e($selectedSec['semester']) ?>):
        <?= count($roster) ?> student(s), <?= $semCourseCount ?> course(s) in semester.
        <?php if ($missingTotal > 0): ?>
          <span class="badge warn"><?= $missingTotal ?> missing enrollment(s)</span>
        <?php elseif ($roster && $semCourseCount > 0): ?>
          <span class="badge ok">&#10003; All complete</span>
        <?php endif; ?>
      </p>
      <form method="post" class="mt" data-confirm="Add all missing course enrollments for every student currently in section <?= e($selectedSec['name']) ?>?">
        <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
        <input type="hidden" name="action" value="repair">
        <input type="hidden" name="section_id" value="<?= (int)$secId ?>">
        <button type="submit" class="btn btn-outline btn-sm"<?= (!$roster || $semCourseCount === 0) ? ' disabled' : '' ?>>Add missing course enrolments for this section</button>
      </form>
    </div>
  </section>
</div>

<section class="card mt">
  <div class="toolbar">
    <h2>Roster: Section <?= e($selectedSec['name']) ?> (<?= e($selectedSec['semester']) ?>)</h2>
    <span class="meta"><?= count($roster) ?> student(s)</span>
  </div>
  <?php if (!$roster): ?>
    <div class="empty">No students are enrolled in this section yet.</div>
  <?php else: ?>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Student</th><th>Email</th><th>Courses enrolled</th><th>Action</th></tr></thead>
        <tbody>
          <?php foreach ($roster as $r):
            $cnt = (int)$r['course_cnt'];
            $complete = $semCourseCount > 0 && $cnt >= $semCourseCount;
          ?>
            <tr>
              <td><?= e($r['full_name']) ?></td>
              <td><?= e($r['email']) ?></td>
              <td>
                <span class="badge <?= $complete ? 'ok' : 'warn' ?>"><?= $cnt ?> of <?= $semCourseCount ?> courses</span>
              </td>
              <td>
                <form method="post" class="inline-form" data-confirm="Remove <?= e($r['full_name']) ?> from section <?= e($selectedSec['name']) ?>? Only their enrollments in this section and semester will be deleted.">
                  <input type="hidden" name="csrf" value="<?= e(csrfToken()) ?>">
                  <input type="hidden" name="action" value="unenroll">
                  <input type="hidden" name="section_id" value="<?= (int)$secId ?>">
                  <input type="hidden" name="student_id" value="<?= (int)$r['id'] ?>">
                  <button type="submit" class="btn btn-danger btn-xs">Remove from section</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<script>
(function () {
  var btn = document.getElementById('select-unassigned');
  var sec = document.getElementById('en_section');
  if (btn && sec) {
    btn.addEventListener('click', function () {
      var opt = sec.options[sec.selectedIndex];
      var semId = opt ? opt.getAttribute('data-semester') : '';
      if (!semId) return;
      var needle = ',' + semId + ',';
      document.querySelectorAll('#student-list input[type="checkbox"]').forEach(function (cb) {
        var sems = cb.getAttribute('data-semesters') || '';
        cb.checked = sems.indexOf(needle) === -1;
      });
    });
  }

  document.querySelectorAll('form[data-confirm]').forEach(function (f) {
    f.addEventListener('submit', function (e) {
      if (!confirm(f.getAttribute('data-confirm'))) e.preventDefault();
    });
  });
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
