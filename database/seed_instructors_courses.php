<?php
if (php_sapi_name() !== 'cli') { http_response_code(404); exit; }

// CLI-only script to seed instructor accounts and courses into an existing semester.
// Default mode is a DRY RUN (writes nothing). Pass --apply to write inside one transaction.

require __DIR__ . '/../config/database.php';

// Generate a random alphanumeric temporary password (letters and digits only).
function generateTempPassword($length = 12) {
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    $pw = '';
    while (strlen($pw) < $length) {
        $bytes = random_bytes($length);
        for ($i = 0; $i < $length && strlen($pw) < $length; $i++) {
            $byte = ord($bytes[$i]);
            // Discard >= 248 (4 * 62) so every character has an equal chance.
            if ($byte < 248) {
                $pw .= $chars[$byte % 62];
            }
        }
    }
    return $pw;
}

$apply = false;
if ($argc === 2 && $argv[1] === '--apply') {
    $apply = true;
} elseif ($argc > 1) {
    fwrite(STDERR, "Usage: php database/seed_instructors_courses.php [--apply]\n");
    exit(1);
}

$dataFile = __DIR__ . '/seed_data.local.php';
if (!is_file($dataFile)) {
    fwrite(STDERR, "Missing database/seed_data.local.php. Copy database/seed_data.example.php to database/seed_data.local.php first.\n");
    exit(1);
}

$data = require $dataFile;
if (!is_array($data) || !isset($data['semester'], $data['instructors'], $data['courses'])
    || !is_array($data['instructors']) || !is_array($data['courses'])) {
    fwrite(STDERR, "Invalid seed_data.local.php format. Expected keys: semester, instructors, courses.\n");
    exit(1);
}

// 1. Validate all input values before opening or changing anything in the database.
$validationErrors = [];
$semesterName = trim((string)$data['semester']);
if ($semesterName === '') {
    $validationErrors[] = 'Semester name cannot be empty.';
}

$instructors = [];
$seenEmails  = [];
foreach ($data['instructors'] as $idx => $row) {
    $name  = trim((string)($row['name'] ?? ''));
    $email = strtolower(trim((string)($row['email'] ?? '')));
    if (strlen($name) < 2 || strlen($name) > 100) {
        $validationErrors[] = "Instructor #" . ($idx + 1) . ": name must be 2 to 100 characters.";
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) {
        $validationErrors[] = "Instructor #" . ($idx + 1) . ": invalid email '{$email}'.";
    } elseif (isset($seenEmails[$email])) {
        $validationErrors[] = "Duplicate instructor email in seed file: '{$email}'.";
    } else {
        $seenEmails[$email] = true;
        $instructors[$email] = ['name' => $name, 'email' => $email];
    }
}

$courses   = [];
$seenCodes = [];
foreach ($data['courses'] as $idx => $row) {
    $code      = strtoupper(trim((string)($row['code'] ?? '')));
    $name      = trim((string)($row['name'] ?? ''));
    $instEmail = strtolower(trim((string)($row['instructor_email'] ?? '')));
    if ($code === '' || strlen($code) > 20) {
        $validationErrors[] = "Course #" . ($idx + 1) . ": code must be 1 to 20 characters.";
    } elseif (isset($seenCodes[$code])) {
        $validationErrors[] = "Duplicate course code in seed file: '{$code}'.";
    } else {
        $seenCodes[$code] = true;
    }
    if ($name === '' || strlen($name) > 150) {
        $validationErrors[] = "Course #" . ($idx + 1) . " ({$code}): name must be 1 to 150 characters.";
    }
    if (!filter_var($instEmail, FILTER_VALIDATE_EMAIL) || strlen($instEmail) > 150) {
        $validationErrors[] = "Course #" . ($idx + 1) . " ({$code}): invalid instructor_email '{$instEmail}'.";
    }
    $courses[] = ['code' => $code, 'name' => $name, 'instructor_email' => $instEmail];
}

if ($validationErrors) {
    fwrite(STDERR, "Validation failed. Nothing was written:\n");
    foreach ($validationErrors as $err) {
        fwrite(STDERR, "  - {$err}\n");
    }
    exit(1);
}

$db = getDB();

// 2. Verify the target semester exists.
$st = $db->prepare('SELECT id, name FROM semesters WHERE name = ? LIMIT 1');
$st->execute([$semesterName]);
$semester = $st->fetch();
if (!$semester) {
    fwrite(STDERR, "Create the semester in the admin panel first.\n");
    exit(1);
}
$semesterId = (int)$semester['id'];

// 3. Check existing instructors and plan creates vs skips vs role conflicts.
$findUser = $db->prepare('SELECT id, full_name, role, is_active FROM users WHERE email = ? LIMIT 1');
$instructorPlan = []; // email => ['action' => 'create'|'skip', 'id' => int|null, 'name' => string]
$instructorIds  = []; // email => int (for already-existing active instructors)
$fatalErrors    = [];

$stats = [
    'inst_created' => 0, 'inst_skipped' => 0, 'inst_conflicts' => 0,
    'course_created' => 0, 'course_skipped' => 0, 'course_conflicts' => 0,
];

foreach ($instructors as $email => $item) {
    $findUser->execute([$email]);
    $u = $findUser->fetch();
    if ($u) {
        if ($u['role'] !== 'instructor') {
            $stats['inst_conflicts']++;
            $fatalErrors[] = "User '{$email}' already exists with role '{$u['role']}' (cannot change role to instructor).";
        } else {
            $instructorPlan[$email] = ['action' => 'skip', 'id' => (int)$u['id'], 'name' => $u['full_name'], 'is_active' => (int)$u['is_active']];
            $instructorIds[$email]  = (int)$u['id'];
            $stats['inst_skipped']++;
        }
    } else {
        $instructorPlan[$email] = ['action' => 'create', 'id' => null, 'name' => $item['name'], 'is_active' => 1];
        $stats['inst_created']++;
    }
}

// 4. Verify every course's instructor_email is in the file list or already an active instructor.
foreach ($courses as $c) {
    $instEmail = $c['instructor_email'];
    if (isset($instructorPlan[$instEmail])) {
        if ($instructorPlan[$instEmail]['action'] === 'skip' && $instructorPlan[$instEmail]['is_active'] !== 1) {
            $fatalErrors[] = "Course {$c['code']}: instructor '{$instEmail}' exists but is disabled (is_active = 0).";
        }
        continue;
    }
    $findUser->execute([$instEmail]);
    $u = $findUser->fetch();
    if (!$u || $u['role'] !== 'instructor' || (int)$u['is_active'] !== 1) {
        $fatalErrors[] = "Course {$c['code']}: instructor_email '{$instEmail}' is not in the instructors list and is not an active instructor.";
    } else {
        $instructorIds[$instEmail] = (int)$u['id'];
    }
}

// 5. Check existing courses and plan creates vs skips vs conflicts.
$findCourse = $db->prepare(
    'SELECT c.id, c.code, c.name, c.semester_id, c.instructor_id, m.name AS semester_name, u.email AS instructor_email
     FROM courses c
     JOIN semesters m ON m.id = c.semester_id
     JOIN users u ON u.id = c.instructor_id
     WHERE c.code = ? LIMIT 1'
);
$coursePlan = [];
foreach ($courses as $c) {
    $findCourse->execute([$c['code']]);
    $existing = $findCourse->fetch();
    if ($existing) {
        $sameSem  = (int)$existing['semester_id'] === $semesterId;
        $sameInst = strtolower($existing['instructor_email']) === $c['instructor_email'];
        if (!$sameSem || !$sameInst) {
            $coursePlan[] = [
                'action'  => 'conflict',
                'course'  => $c,
                'reason'  => "exists in semester '{$existing['semester_name']}' with instructor '{$existing['instructor_email']}'",
            ];
            $stats['course_conflicts']++;
        } else {
            $coursePlan[] = ['action' => 'skip', 'course' => $c];
            $stats['course_skipped']++;
        }
    } else {
        $coursePlan[] = ['action' => 'create', 'course' => $c];
        $stats['course_created']++;
    }
}

echo ($apply ? "[APPLY]" : "[DRY RUN]") . " Target semester: {$semester['name']} (id={$semesterId})\n\n";

echo "Instructors:\n";
foreach ($instructorPlan as $email => $p) {
    if ($p['action'] === 'create') {
        echo "  + " . ($apply ? "CREATE" : "WOULD CREATE") . " {$p['name']} <{$email}>\n";
    } else {
        echo "  = SKIP (already exists) {$p['name']} <{$email}>\n";
    }
}
if (!$instructorPlan) {
    echo "  (none in seed file)\n";
}

echo "\nCourses:\n";
foreach ($coursePlan as $p) {
    $c = $p['course'];
    if ($p['action'] === 'create') {
        echo "  + " . ($apply ? "CREATE" : "WOULD CREATE") . " {$c['code']} - {$c['name']} ({$c['instructor_email']})\n";
    } elseif ($p['action'] === 'skip') {
        echo "  = SKIP (already exists) {$c['code']} - {$c['name']}\n";
    } else {
        echo "  ! CONFLICT {$c['code']}: {$p['reason']}\n";
    }
}
if (!$coursePlan) {
    echo "  (none in seed file)\n";
}

if ($fatalErrors || $stats['course_conflicts'] > 0) {
    fwrite(STDERR, "\nErrors / conflicts detected:\n");
    foreach ($fatalErrors as $err) {
        fwrite(STDERR, "  - {$err}\n");
    }
    if ($stats['course_conflicts'] > 0) {
        fwrite(STDERR, "  - {$stats['course_conflicts']} course conflict(s) found.\n");
    }
    echo "\nSummary: "
       . "instructors (would create={$stats['inst_created']}, skipped={$stats['inst_skipped']}, conflicts={$stats['inst_conflicts']}); "
       . "courses (would create={$stats['course_created']}, skipped={$stats['course_skipped']}, conflicts={$stats['course_conflicts']}).\n";
    echo "Nothing was written.\n";
    exit(1);
}

if (!$apply) {
    echo "\nDry run complete. Nothing was written.\n";
    echo "Summary: "
       . "instructors (would create={$stats['inst_created']}, skipped={$stats['inst_skipped']}, conflicts={$stats['inst_conflicts']}); "
       . "courses (would create={$stats['course_created']}, skipped={$stats['course_skipped']}, conflicts={$stats['course_conflicts']}).\n";
    echo "Run with --apply to commit these changes.\n";
    exit(0);
}

// 6. Write everything inside ONE transaction: if any row fails, roll back everything.
$createdPasswords = [];
try {
    $db->beginTransaction();

    $insUser = $db->prepare(
        "INSERT INTO users (full_name, email, password_hash, role, is_active, must_change_password)
         VALUES (?, ?, ?, 'instructor', 1, 1)"
    );
    foreach ($instructorPlan as $email => $p) {
        if ($p['action'] !== 'create') {
            continue;
        }
        $tempPw = generateTempPassword(12);
        $insUser->execute([$p['name'], $email, password_hash($tempPw, PASSWORD_DEFAULT)]);
        $instructorIds[$email] = (int)$db->lastInsertId();
        $createdPasswords[] = ['email' => $email, 'password' => $tempPw];
    }

    $insCourse = $db->prepare(
        'INSERT INTO courses (code, name, semester_id, instructor_id) VALUES (?, ?, ?, ?)'
    );
    foreach ($coursePlan as $p) {
        if ($p['action'] !== 'create') {
            continue;
        }
        $c = $p['course'];
        $insCourse->execute([$c['code'], $c['name'], $semesterId, $instructorIds[$c['instructor_email']]]);
    }

    $db->commit();
} catch (Throwable $ex) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, "\nTransaction failed and was rolled back. Nothing was written.\n");
    fwrite(STDERR, "Reason: " . $ex->getMessage() . "\n");
    exit(1);
}

if ($createdPasswords) {
    echo "\nTemporary passwords (printed ONCE, share privately; users must change them at first login):\n";
    echo str_pad('Email', 40) . "Temporary password\n";
    echo str_repeat('-', 62) . "\n";
    foreach ($createdPasswords as $cp) {
        echo str_pad($cp['email'], 40) . $cp['password'] . "\n";
    }
}

echo "\nSummary:\n";
echo "  Instructors: created={$stats['inst_created']}, skipped={$stats['inst_skipped']}, conflicts={$stats['inst_conflicts']}\n";
echo "  Courses:     created={$stats['course_created']}, skipped={$stats['course_skipped']}, conflicts={$stats['course_conflicts']}\n";
echo "\nVerify in MySQL with:\n";
echo "  sudo mysql noticediff -e \"SELECT id, full_name, email, role, is_active, must_change_password FROM users WHERE role = 'instructor' ORDER BY id;\"\n";
echo "  sudo mysql noticediff -e \"SELECT c.id, c.code, c.name, m.name AS semester, u.email AS instructor FROM courses c JOIN semesters m ON m.id = c.semester_id JOIN users u ON u.id = c.instructor_id ORDER BY c.code;\"\n";
