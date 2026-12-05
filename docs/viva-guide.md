# NoticeDiff — Comprehensive Viva Study Guide

**Tagline:** Every Change. Clearly Communicated.  
**Date Generated:** 2026-12-05 | **Git Commit:** `ebc6a78`  
**Technology Stack:** Ubuntu Linux, Apache (`http://new.dev.local`), PHP 8.5 (PDO), MySQL 8.4, HTML, CSS, vanilla JavaScript (zero Composer/npm frameworks).

NoticeDiff is a university lecture change and notification management system. Instructors submit lecture change requests (cancellation, reschedule, time change, room change, or mode change), and an administrator approves or rejects them. Students see only approved changes for their enrolled courses and sections, with the original timetable preserved side by side. The system measures at submission whether 24-hour advance notice was met, keeps an append-only audit log protected by database triggers, and provides advisory commute clash checks.

---

## Table of Contents

1. Cover & Overview
2. Project Structure & Folder Rules
3. How One Request Flows & Dependency Map
4. Roles and Access Control
5. Database Schema, Triggers & Table Access Map
6. Function Reference
7. Page-by-Page Reference (All 30 PHP Files Under `public/`)
8. Business Rules Enforcement Map
9. Security Summary & Known Gaps
10. Testing Guide (`docs/testing-checklist.md`)
11. Known Limits, Future Work & Development History (`git log`)
12. Appendix: 30 Viva Questions & Technical Glossary

---

## 2. Project Structure & Folder Rules

### Five Folder Placement Rules
1. **Only `public/` is served by Apache:** The virtual host document root points strictly to `/var/www/noticediff-new/public`, so files outside `public/` cannot be requested over HTTP.
2. **`config/` and `database/` stay outside `public/`:** Database connection code (`config/database.php`), environment secret loader, SQL schema, and CLI utilities (`create_admin.php`, `reset_password.php`, `seed_instructors_courses.php`) cannot be executed by web visitors.
3. **One folder per user role:** Role-specific pages live in `public/admin/`, `public/instructor/`, and `public/student/`, while authentication pages live in `public/auth/`.
4. **Shared PHP in `public/includes/`:** Session/RBAC/CSRF (`auth.php`), shared business/formatting helpers (`helpers.php`), layout wrappers (`header.php`, `footer.php`), and reusable partials sit in `public/includes/`.
5. **Browser assets in `public/assets/`:** Static CSS (`style.css`, `layout.css`) and vanilla JS (`nav.js`, `validation.js`) live together for clean browser caching.

### Annotated Repository Tree

| Path | Role / Purpose | Scope |
|---|---|---|
| `.env` | Database credentials & optional base URL (never committed) | `[OUTSIDE public/]` |
| `config/database.php` | Loads secrets file and creates UTC PDO singleton (`getDB()`) | `[OUTSIDE public/]` |
| `database/schema.sql` | 10 InnoDB tables and 2 read-only triggers on `change_history` | `[OUTSIDE public/]` |
| `database/create_admin.php` | CLI tool to create initial admin account | `[OUTSIDE public/]` |
| `database/reset_password.php` | CLI emergency password reset tool | `[OUTSIDE public/]` |
| `database/seed_data.example.php` | Sample seed data structure for instructors & courses | `[OUTSIDE public/]` |
| `database/seed_instructors_courses.php` | CLI dry-run / `--apply` seeder for instructors & courses | `[OUTSIDE public/]` |
| `database/reset_test_data.sql` | Truncates test data while keeping admin users | `[OUTSIDE public/]` |
| `docs/database-design.md`, `testing-checklist.md`, `viva-guide.md/.pdf` | Project documentation | `[OUTSIDE public/]` |
| `public/index.php`, `public/home.php` | Public landing page & authenticated role dashboard | Web root (`public/`) |
| `public/auth/` | `login.php`, `logout.php`, `change_password.php` | Web root (`public/auth/`) |
| `public/admin/` | `users.php`, `setup.php`, `enroll.php`, `lectures.php`, `approvals.php`, `sections.php`, `audit.php`, `notifications.php` | Web root (`public/admin/`) |
| `public/instructor/` | `courses.php`, `lectures.php`, `request.php`, `free_slots.php`, `requests.php`, `notifications.php` | Web root (`public/instructor/`) |
| `public/student/` | `timetable.php`, `notifications.php`, `history.php`, `commute.php` | Web root (`public/student/`) |
| `public/includes/` | `auth.php`, `helpers.php`, `header.php`, `footer.php`, `auth_panel.php`, `dashboard_staff.php`, `commute_warning.php` | Web root (`public/includes/`) |
| `public/assets/` | `css/style.css`, `css/layout.css`, `js/nav.js`, `js/validation.js` | Web root (`public/assets/`) |

---

## 3. How One Request Flows & Dependency Map

### Request Lifecycle (`public/instructor/request.php` example)
1. **Apache VirtualHost** receives `GET` or `POST /instructor/request.php` and executes `/var/www/noticediff-new/public/instructor/request.php`.
2. **Bootstrap (`request.php:2-3`)** loads `public/includes/auth.php` and `public/includes/helpers.php`.
3. **Database & Session Init (`auth.php:3-33`)**: `auth.php` requires `config/database.php` (sets UTC timezone, `APP_TIMEZONE = 'Asia/Karachi'`, `SECRETS_FILE`), defines `BASE_URL` via `loadEnv()`, configures `HttpOnly` + `SameSite=Lax` + `use_strict_mode=1` cookie params, and starts the PHP session.
4. **Access Control (`request.php:5` -> `auth.php:58-64`)**: `requireRole(['instructor'])` calls `requireLogin()` (redirects guests to `/auth/login.php` and forces temporary-password users to `/auth/change_password.php`) and aborts with HTTP `403` if `$_SESSION['role'] !== 'instructor'`.
5. **POST Handling (`request.php:22-360`)**: Calls `csrfCheck()` (`hash_equals` against `$_SESSION['csrf']`), connects to MySQL via `getDB()` (which reads credentials from `SECRETS_FILE`, never printed), validates inputs & 24-hour rules, runs `beginTransaction()`, inserts into `change_requests`, `change_history`, and admin `notifications`, commits, calls `setFlash()`, and redirects (`PRG`).
6. **GET Rendering (`request.php:363-704`)**: Queries instructor's upcoming lectures and recent requests, sets `$pageTitle`, includes `header.php` (prints sidebar + unread bell), outputs HTML with every dynamic value wrapped in `e()`, and includes `footer.php`.

### `require` / `require_once` Dependency Map
- **All 23 page endpoints** -> `public/includes/auth.php` (`login.php` & `logout.php` omit `helpers.php`; `free_slots.php` & `logout.php` omit `header.php`/`footer.php`).
- **`public/includes/auth.php`** -> `config/database.php` (reads `.env` secrets file via `loadEnv()` and provides `getDB()`).
- **`public/includes/header.php`** -> `public/includes/auth.php`, `public/includes/helpers.php`.
- **`public/home.php`** -> `public/includes/commute_warning.php` (for `student`), `public/includes/dashboard_staff.php` (for `admin`/`instructor`).
- **`public/auth/login.php`** -> `public/includes/auth_panel.php`.
- **`database/create_admin.php`, `reset_password.php`, `seed_instructors_courses.php`** -> `config/database.php` (`seed_instructors_courses.php` also requires `database/seed_data.local.php`).

---

## 4. Roles and Access Control

Every protected page calls `requireRole([...])` or `requireLogin()` at the very top **before any database query or HTML output**, preventing unauthorized data leakage or mutations.
- **Unauthenticated user (`!isLoggedIn()`):** `requireLogin()` sends HTTP `302` redirect to `/auth/login.php` and exits (`auth.php:45-48`).
- **Temporary password (`$_SESSION['must_change']` truthy):** `requireLogin()` forces redirect to `/auth/change_password.php` until changed (`auth.php:50-54`).
- **Wrong role:** `requireRole()` returns HTTP `403` and dies with `'Access denied.'` (`auth.php:60-63`).

| File | URL | Allowed Roles | Guard Call |
|---|---|---|---|
| `public/index.php` | `/` | Public (guests; logged-in -> `/home.php`) | `isLoggedIn()` |
| `public/auth/login.php` | `/auth/login.php` | Public (logged-in -> `/home.php`) | `isLoggedIn()` |
| `public/auth/logout.php` | `/auth/logout.php` | Logged-in POST (`csrfCheck`) | `POST` + `csrfCheck()` |
| `public/auth/change_password.php` | `/auth/change_password.php` | Any logged-in user | `requireLogin()` |
| `public/home.php` | `/home.php` | `student`, `instructor`, `admin` | `requireLogin()` |
| `public/admin/users.php` | `/admin/users.php` | `admin` | `requireRole(['admin'])` |
| `public/admin/setup.php` | `/admin/setup.php` | `admin` | `requireRole(['admin'])` |
| `public/admin/enroll.php` | `/admin/enroll.php` | `admin` | `requireRole(['admin'])` |
| `public/admin/lectures.php` | `/admin/lectures.php` | `admin` | `requireRole(['admin'])` |
| `public/admin/approvals.php` | `/admin/approvals.php` | `admin` | `requireRole(['admin'])` |
| `public/admin/sections.php` | `/admin/sections.php` | `admin` | `requireRole(['admin'])` |
| `public/admin/audit.php` | `/admin/audit.php` | `admin` | `requireRole(['admin'])` |
| `public/admin/notifications.php` | `/admin/notifications.php` | `admin` | `requireRole(['admin'])` |
| `public/instructor/courses.php` | `/instructor/courses.php` | `instructor` | `requireRole(['instructor'])` |
| `public/instructor/lectures.php` | `/instructor/lectures.php` | `instructor` | `requireRole(['instructor'])` |
| `public/instructor/request.php` | `/instructor/request.php` | `instructor` | `requireRole(['instructor'])` |
| `public/instructor/free_slots.php` | `/instructor/free_slots.php` | `instructor` (JSON) | `requireRole(['instructor'])` |
| `public/instructor/requests.php` | `/instructor/requests.php` | `instructor` | `requireRole(['instructor'])` |
| `public/instructor/notifications.php` | `/instructor/notifications.php` | `instructor` | `requireRole(['instructor'])` |
| `public/student/timetable.php` | `/student/timetable.php` | `student` | `requireRole(['student'])` |
| `public/student/notifications.php` | `/student/notifications.php` | `student` | `requireRole(['student'])` |
| `public/student/history.php` | `/student/history.php` | `student` | `requireRole(['student'])` |
| `public/student/commute.php` | `/student/commute.php` | `student` | `requireRole(['student'])` |
| `public/includes/*.php` | `/includes/*.php` | Partial / library includes | No standalone `requireRole()` on partials |

---

## 5. Database Schema, Triggers & Table Access Map

Source: `database/schema.sql` (`141` lines). *Note: Live MySQL tables were not queried during documentation generation; whether the live database has manual differences from `schema.sql` is **NOT VERIFIED**.*

| Table | Purpose & Key Columns | Foreign Keys / Uniques | Read By | Written By |
|---|---|---|---|---|
| `users` | Accounts: `id`, `full_name`, `email`, `password_hash`, `role` (`student`/`instructor`/`admin`), `is_active`, `must_change_password`, `created_at` | `UNIQUE(email)` | `login.php`, `change_password.php`, `users.php`, `setup.php`, `enroll.php`, `lectures.php`, `approvals.php`, `audit.php`, `home.php`, `dashboard_staff.php`, `helpers.php`, `request.php`, `requests.php`, `history.php`, `timetable.php`, `seed_instructors_courses.php` | `users.php`, `change_password.php`, `create_admin.php`, `reset_password.php`, `seed_instructors_courses.php` |
| `semesters` | Terms: `id`, `name`, `start_date`, `end_date` | PK `id` | `setup.php`, `enroll.php`, `lectures.php`, `sections.php`, `helpers.php`, `instructor/courses.php`, `instructor/lectures.php`, `seed_instructors_courses.php` | `setup.php` |
| `sections` | Class sections: `id`, `semester_id`, `name` | `UNIQUE(semester_id, name)`, FK `semester_id -> semesters(id)` | `setup.php`, `enroll.php`, `lectures.php`, `sections.php`, `approvals.php`, `helpers.php`, `instructor/courses.php`, `instructor/lectures.php`, `instructor/request.php`, `free_slots.php`, `timetable.php` | `setup.php` |
| `courses` | Courses: `id`, `code`, `name`, `semester_id`, `instructor_id` | `UNIQUE(code)`, FKs `semester_id -> semesters(id)`, `instructor_id -> users(id)` | `setup.php`, `enroll.php`, `lectures.php`, `approvals.php`, `audit.php`, `users.php`, `home.php`, `dashboard_staff.php`, `commute_warning.php`, `helpers.php`, `courses.php`, `lectures.php`, `request.php`, `requests.php`, `history.php`, `timetable.php`, `seed_instructors_courses.php` | `setup.php`, `seed_instructors_courses.php` |
| `enrollments` | Student course-section link: `id`, `student_id`, `course_id`, `section_id`, `enrolled_at` | `UNIQUE(student_id, course_id)`, FKs `student_id -> users(id)`, `course_id -> courses(id)`, `section_id -> sections(id)` | `enroll.php`, `setup.php`, `approvals.php`, `home.php`, `commute_warning.php`, `helpers.php`, `courses.php`, `lectures.php`, `history.php`, `timetable.php` | `enroll.php` (`INSERT`, `DELETE` on unenroll), `setup.php` (`INSERT`) |
| `lectures` | Official timetable (`original_*` immutable): `id`, `course_id`, `instructor_id`, `section_id`, `original_date`, `original_start`, `original_end`, `original_room`, `original_mode`, `original_start_at` (UTC), `status`, `created_at` | FKs `course_id`, `instructor_id`, `section_id` | `lectures.php`, `approvals.php`, `audit.php`, `home.php`, `dashboard_staff.php`, `commute_warning.php`, `helpers.php`, `courses.php`, `free_slots.php`, `instructor/lectures.php`, `request.php`, `requests.php`, `history.php`, `timetable.php` | `lectures.php` (`INSERT`), `approvals.php` (`UPDATE status` only for `cancellation`/`reschedule`) |
| `change_requests` | Proposed edits: `id`, `lecture_id`, `requested_by`, `change_type`, `proposed_date/start/end/room/mode`, `reason`, `submitted_at`, `deadline_at`, `is_late`, `late_justification`, `status`, `reviewed_by`, `reviewed_at`, `review_note` | FKs `lecture_id -> lectures(id)`, `requested_by -> users(id)`, `reviewed_by -> users(id)` | `approvals.php`, `audit.php`, `admin/notifications.php`, `admin/lectures.php`, `home.php`, `dashboard_staff.php`, `commute_warning.php`, `helpers.php`, `courses.php`, `instructor/lectures.php`, `instructor/notifications.php`, `request.php`, `requests.php`, `history.php`, `student/notifications.php`, `timetable.php` | `request.php` (`INSERT`), `approvals.php` (`UPDATE status, reviewed_by, reviewed_at, review_note`) |
| `notifications` | In-app alerts: `id`, `user_id`, `change_request_id`, `message`, `created_at`, `is_read`, `read_at` | FKs `user_id -> users(id)`, `change_request_id -> change_requests(id)` | `header.php`, `home.php`, `audit.php`, `admin/notifications.php`, `instructor/notifications.php`, `student/notifications.php`, `history.php` | `request.php` (`INSERT` admin), `approvals.php` (`INSERT` student + instructor), all 3 `notifications.php` (`UPDATE is_read, read_at`) |
| `change_history` | Append-only audit log: `id`, `lecture_id`, `change_request_id`, `action`, `performed_by`, `details`, `created_at` | FKs `lecture_id`, `change_request_id`, `performed_by` | `audit.php` | `lectures.php` (single `created`), `request.php` (`requested`), `approvals.php` (`approved`, `rejected`, `notified`) |
| `transport_settings` | Student commute prefs: `user_id` (PK), `transport_type`, `bus_departure`, `bus_return` | FK `user_id -> users(id)` | `commute.php`, `commute_warning.php`, `helpers.php` | `commute.php` (`INSERT ... ON DUPLICATE KEY UPDATE`) |

### `change_history` Read-Only Triggers & Schema Notes
- `schema.sql:133-140` defines `BEFORE UPDATE` (`change_history_no_update`) and `BEFORE DELETE` (`change_history_no_delete`), both executing `SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'change_history is read-only'`. Because `change_history.lecture_id` references `lectures(id)` without cascade, any lecture that has a history row cannot be deleted.
- **Schema vs. Code Notes:** `change_requests.change_type` ENUM includes `'additional'` and `lectures.status` ENUM includes `'completed'`, neither of which is exposed in current forms. There is no `section_members` table; a student's section in a semester is derived from `enrollments`. Notice `database/reset_test_data.sql` disables `FOREIGN_KEY_CHECKS` to `TRUNCATE` tables (only when run manually by the DB admin).

---

## 6. Function Reference

| Function | File & Line | Parameters | Returns | Called By |
|---|---|---|---|---|
| `loadEnv` | `config/database.php:15` | `$path` | Associative array of env vars | `config/database.php`, `public/includes/auth.php` |
| `getDB` | `config/database.php:45` | none | Singleton `PDO` (UTC, exceptions, no emulated prepares) | All DB-using pages and CLI scripts |
| `e` | `public/includes/auth.php:36` | `$value` | HTML-escaped UTF-8 string (`htmlspecialchars`) | Every HTML-rendering page (`23` files) |
| `isLoggedIn` | `public/includes/auth.php:40` | none | `bool` (`!empty($_SESSION['user_id'])`) | `index.php`, `login.php`, `header.php`, `auth.php` |
| `requireLogin` | `public/includes/auth.php:44` | none | `void` (redirects to login or `change_password.php`) | `home.php`, `change_password.php`, `auth.php` |
| `requireRole` | `public/includes/auth.php:58` | `array $roles` | `void` (403 exit if role not allowed) | All `18` role-restricted pages |
| `csrfToken` | `public/includes/auth.php:66` | none | 64-char hex CSRF token in session | `header.php`, `login.php`, `change_password.php`, all POST forms |
| `csrfCheck` | `public/includes/auth.php:73` | none | `void` (400 exit on token mismatch) | All `13` POST-handling pages |
| `appNow` | `public/includes/helpers.php:4` | none | `DateTime` in `Asia/Karachi` | `public/home.php` |
| `toLocalTime` | `public/includes/helpers.php:9` | `$utc, $format` | Formatted Pakistan time string | `approvals.php`, `audit.php`, `users.php`, `home.php`, `dashboard_staff.php`, `request.php`, `requests.php`, `history.php`, all 3 `notifications.php` |
| `fmtDate` | `public/includes/helpers.php:19` | `$date` | `'D j M'` formatted date | `approvals.php`, `audit.php`, `lectures.php`, `sections.php`, `home.php`, `commute_warning.php`, `dashboard_staff.php`, `helpers.php`, `courses.php`, `free_slots.php`, `instructor/lectures.php`, `request.php`, `requests.php`, `history.php`, `timetable.php` |
| `fmtTime` | `public/includes/helpers.php:23` | `$time` | `'g:i A'` formatted time | Same 15 files as `fmtDate` |
| `noticeHours` | `public/includes/helpers.php:28` | `$submittedUtc, $startUtc` | Float hours ahead | `approvals.php`, `audit.php`, `home.php`, `history.php` |
| `icon` | `public/includes/helpers.php:32` | `$name` | Inline SVG icon string | `index.php`, `home.php`, `header.php`, `dashboard_staff.php`, `audit.php` |
| `logoMark` | `public/includes/helpers.php:59` | none | Inline SVG brand logo | `header.php`, `footer.php`, `auth_panel.php` |
| `isValidDate` | `public/includes/helpers.php:75` | `$d` | `bool` strict `Y-m-d` check | `lectures.php`, `sections.php`, `setup.php`, `free_slots.php`, `request.php` |
| `isValidTime` | `public/includes/helpers.php:80` | `$t` | `bool` 24h `H:i` regex check | `lectures.php`, `sections.php`, `request.php`, `commute.php` |
| `setFlash` | `public/includes/helpers.php:84` | `$msg` | `void` (stores `$_SESSION['flash_ok']`) | `approvals.php`, `enroll.php`, `lectures.php`, `setup.php`, `users.php`, `request.php`, `commute.php` |
| `takeFlash` | `public/includes/helpers.php:88` | none | Flash string (reads & clears once) | Same 7 pages as `setFlash` |
| `localToUtc` | `public/includes/helpers.php:95` | `$date, $time` | `'Y-m-d H:i:s'` UTC string | `admin/lectures.php`, `instructor/request.php` |
| `placeText` | `public/includes/helpers.php:103` | `$room, $mode` | `'Online'` if online, else `$room` | `approvals.php`, `lectures.php`, `sections.php`, `home.php`, `courses.php`, `instructor/lectures.php`, `history.php`, `timetable.php` |
| `effectiveSlots` | `public/includes/helpers.php:109` | `PDO $db, $from, $to, $sectionId = null` | Array of active effective slot arrays | `sections.php`, `helpers.php`, `free_slots.php` |
| `slotConflicts` | `public/includes/helpers.php:159` | `PDO $db, $sectionId, $date, $start, $end, $excludeLectureId = 0` | Array of overlapping slots | `approvals.php`, `lectures.php`, `sections.php`, `request.php` |
| `conflictLines` | `public/includes/helpers.php:174` | `array $conflicts` | Array of human-readable conflict lines | `approvals.php`, `lectures.php`, `sections.php`, `request.php` |
| `proposedSlot` | `public/includes/helpers.php:184` | `array $r` | `[date, start, end]` or `null` | `approvals.php` |
| `freeWindows` | `public/includes/helpers.php:197` | `array $busy, $dayStart, $dayEnd, $minMinutes` | Array of `['start','end']` free gaps | `instructor/free_slots.php` |
| `studentCourses` | `public/includes/helpers.php:237` | `PDO $db, $studentId, $utcNow` | Array of enrolled courses + counts | `home.php`, `student/timetable.php` |
| `busImpact` | `public/includes/helpers.php:257` | `PDO $db, $courseId, $sectionId, $start = null, $end = null` | Summary array (`total`, `bus`, `with_times`, `early`, `late`) | `admin/approvals.php` |
| `describeSlot` | `public/admin/approvals.php:20` | `$date, $start, $end, $room, $mode` | Formatted slot description via `placeText` | `public/admin/approvals.php` |
| `validateRequestForApproval` | `public/admin/approvals.php:24` | `PDO $db, array $r, DateTime $nowDt, DateTimeZone $utc` | Error message or `''` | `public/admin/approvals.php` |
| `insertMissingEnrollments` | `public/admin/enroll.php:23` | `PDO $db, int $sectionId, array $courseIds, array $studentIds` | `['created', 'existed']` | `public/admin/enroll.php` |
| `semesterStudentSections` | `public/admin/enroll.php:56` | `PDO $db, int $semesterId` | Map `student_id => section list` | `public/admin/enroll.php` |
| `fetchCourseSectionInfo` | `public/admin/lectures.php:16` | `PDO $db, $courseId, $sectionId` | Course+section+semester row or false | `public/admin/lectures.php` |
| `validateModeAndRoom` | `public/admin/lectures.php:30` | `$mode, $room, array &$errors` | Normalized room (`'Online'` if online) | `public/admin/lectures.php` |
| `slotText` | `public/home.php:22` | `$date, $start, $end, $room, $mode` | Formatted slot string via `placeText` | `public/home.php` |
| `slotText` | `public/student/timetable.php:28` | `$date, $start, $end, $room, $mode` | Formatted slot string via `placeText` | `public/student/timetable.php` |
| `slotLine` | `public/student/history.php:15` | `$date, $start, $end, $room, $mode` | Formatted slot string via `placeText` | `public/student/history.php` |
| `ask` | `database/create_admin.php:6`, `reset_password.php:7` | `$label` | Trimmed STDIN input | CLI scripts only |
| `generateTempPassword` | `database/seed_instructors_courses.php:10` | `$length = 12` | Alphanumeric temp password via `random_bytes` | `database/seed_instructors_courses.php` |

---

## 7. Page-by-Page Reference (All 30 PHP Files Under `public/`)

#### 7.1 Public & Authentication Pages

### Landing Page (`public/index.php`)
- **URL:** `/` | **File:** `public/index.php` | **Role Allowed:** `Public (guests; logged-in users redirect to /home.php)`
- **Purpose:** Public marketing landing page introducing NoticeDiff features, workflow, 24-hour policy, and Log in calls to action. Redirects already-logged-in users straight to their dashboard.
- **What the user can do:** Navigate anchor sections (`#features`, `#how-it-works`, `#about`), click **Log in** to open `/auth/login.php`.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `isLoggedIn()` (redirects logged-in users), `icon()` (feature card SVGs).
- **Data:** Tables read: None. Tables written: None.
- **Request handling:** GET only; no GET/POST inputs read.
- **Security measures:** Redirects authenticated users via `isLoggedIn()`; no DB queries or user input.
- **Connections:** Requires `includes/auth.php`, `includes/helpers.php`, `includes/header.php`, `includes/footer.php`; links to `/auth/login.php`.

**Code (`public/index.php:1-12`):**

```php
<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/helpers.php';

if (isLoggedIn()) {
    header('Location: ' . BASE_URL . '/home.php');
    exit;
}

$pageTitle = 'Never miss a lecture change';
$bodyClass = 'public-page';
require __DIR__ . '/includes/header.php';
```

Lines 2–3 load auth and helpers; lines 5–8 redirect logged-in users to `/home.php`; lines 10–12 set `$pageTitle`/`$bodyClass` and load the public header.

**Code (`public/index.php:19-22`):**

```php
    <div class="cta-row">
      <a class="btn btn-lg" href="<?= BASE_URL ?>/auth/login.php">Log in</a>
    </div>
  </div>
```

Lines 19–22 render the primary hero Log in CTA pointing to `/auth/login.php` (public signup was removed in Task A).

- **If this file were deleted:** Visiting the root URL `/` would return HTTP 404 instead of the landing page.
- **Viva questions:**
  1. *Q:* Agar user already logged in ho aur `/` khole to kya hota hai?  
     *A:* `isLoggedIn()` true hota hai aur line 6 par PHP `header('Location: .../home.php')` bhej kar seedha dashboard par redirect kar deti hai.
  2. *Q:* Is page par signup button kyun nahi hai?  
     *A:* University system mein sirf admin hi accounts bana sakta hai, is liye public signup hata kar sirf Log in button rakha gaya hai.
  3. *Q:* Kya landing page par database connection open hota hai?  
     *A:* Nahi, `index.php` koi SQL query run nahi karti aur sirf `auth.php` aur `helpers.php` ke UI helpers use karti hai.
- **Limits / NOT VERIFIED:** Static preview card uses hardcoded example text (`Database Systems`, `Automata Theory`).


### Role Dashboard (`public/home.php`)
- **URL:** `/home.php` | **File:** `public/home.php` | **Role Allowed:** `requireLogin() (student, instructor, admin)`
- **Purpose:** Central dashboard after login. For students, shows today's lectures, approved change announcements, enrolled courses, commute impact warnings, and recent notifications; for staff, delegates to `includes/dashboard_staff.php`.
- **What the user can do:** View summary stats, read announcements and enrolled course counts, inspect today's lectures, or jump to staff dashboard tools.
- **Functions:** *(a) Defined:* `slotText($date, $start, $end, $room, $mode)` (formats slot with `placeText()`). *(b) Helpers called:* `requireLogin()`, `appNow()`, `e()`, `icon()`, `noticeHours()`, `placeText()`, `toLocalTime()`, `studentCourses()`, `getDB()`.
- **Data:** Read: `enrollments`, `lectures`, `courses`, `users`, `change_requests`, `notifications` (plus `transport_settings` via `commute_warning.php` or staff tables via `dashboard_staff.php`). Written: None.
- **Request handling:** GET only; uses `$_SESSION['user_id']` and `$_SESSION['role']`.
- **Security measures:** `requireLogin()` enforces login & forced password change; prepared statements with `$uid`; every output escaped with `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `commute_warning.php` (student), `dashboard_staff.php` (staff), `footer.php`. Redirect target from `index.php`, `login.php`, `change_password.php`.

**Code (`public/home.php:22-26`):**

```php
function slotText($date, $start, $end, $room, $mode) {
    return fmtDate($date) . ', ' . fmtTime($start) . ' to ' . fmtTime($end) . ', ' . placeText($room, $mode);
}

$todayLectures = [];
```

Lines 22–25 format a lecture's date, start/end time, and location via `placeText()` so online lectures print `Online`.

**Code (`public/home.php:39-50`):**

```php
    $stmt = $db->prepare(
        "SELECT l.original_start, l.original_end, l.status, c.code, c.name, u.full_name AS instructor,
                COALESCE((SELECT x.proposed_room FROM change_requests x
                          WHERE x.lecture_id = l.id AND x.status = 'approved' AND x.proposed_room IS NOT NULL
                          ORDER BY x.reviewed_at DESC, x.id DESC LIMIT 1), l.original_room) AS eff_room,
                COALESCE((SELECT x.proposed_mode FROM change_requests x
                          WHERE x.lecture_id = l.id AND x.status = 'approved' AND x.proposed_mode IS NOT NULL
                          ORDER BY x.reviewed_at DESC, x.id DESC LIMIT 1), l.original_mode) AS eff_mode
         FROM enrollments en
         JOIN lectures l ON l.course_id = en.course_id AND l.section_id = en.section_id
         JOIN courses c ON c.id = l.course_id
         JOIN users u ON u.id = l.instructor_id
```

Lines 38–48 query today's lectures for the logged-in student's enrolled course+section and derive effective `eff_room`/`eff_mode` from latest approved requests.

- **If this file were deleted:** Every user role would hit 404 immediately after logging in.
- **Viva questions:**
  1. *Q:* Student ko `home.php` par pending ya rejected requests kyun nahi dikhte?  
     *A:* Line 67 par `WHERE cr.status = 'approved'` aur `JOIN enrollments` laga hai, is liye sirf approved changes aur apne courses dikhte hain.
  2. *Q:* Notice hours student dashboard par kis timestamp se calculate hote hain?  
     *A:* Line 124 par `noticeHours($n['submitted_at'], $n['original_start_at'])` submission time se calculate hota hai, approval time se nahi.
  3. *Q:* Agar student ke courses enroll hon lekin aaj koi lecture na ho to kya dikhta hai?  
     *A:* `studentCourses()` se **My enrolled courses** card phir bhi saare enrolled courses aur unke upcoming counts dikha deta hai.
- **Limits / NOT VERIFIED:** Today's timetable query filters on `l.original_date = $today`; a lecture originally on another date and rescheduled *to* today appears in Important announcements & Weekly timetable rather than Today's timetable (`NOT VERIFIED` in browser).


### Login Page (`public/auth/login.php`)
- **URL:** `/auth/login.php` | **File:** `public/auth/login.php` | **Role Allowed:** `Public (guests; logged-in -> /home.php)`
- **Purpose:** Authenticates users by email and password, sets session state (`user_id`, `full_name`, `role`, `must_change`), regenerates the session ID, and redirects to `/home.php`.
- **What the user can do:** Enter email and password, toggle password visibility, and submit Log in.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `isLoggedIn()`, `csrfCheck()`, `csrfToken()`, `getDB()`, `e()`.
- **Data:** Read: `users` (`id, full_name, password_hash, role, is_active, must_change_password`). Written: None.
- **Request handling:** POST: reads `email` (lowercased/trimmed) and `password`. Returns generic `'Invalid email or password.'` if user missing, inactive, or hash mismatch.
- **Security measures:** `csrfCheck()`, prepared statement by `email`, `password_verify()`, `is_active` check, `session_regenerate_id(true)`, generic error message preventing email enumeration, `e()`.
- **Connections:** Requires `auth.php`, `header.php`, `auth_panel.php`, `footer.php`. Redirects to `/home.php`.

**Code (`public/auth/login.php:20-34`):**

```php
        $stmt = getDB()->prepare(
            'SELECT id, full_name, password_hash, role, is_active, must_change_password FROM users WHERE email = ?'
        );
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && $user['is_active'] && password_verify($pw, $user['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user_id']   = (int)$user['id'];
            $_SESSION['full_name'] = $user['full_name'];
            $_SESSION['role']      = $user['role']; 
            $_SESSION['must_change'] = (int)$user['must_change_password'];
            header('Location: ' . BASE_URL . '/home.php');
            exit;
        }
```

Lines 20–24 fetch active status and hash; line 26 verifies active account and bcrypt/argon hash; lines 27–33 regenerate session ID, populate session, and redirect.

**Code (`public/auth/login.php:64-67`):**

```php
        </div>
        <p class="hint">Accounts are created by the administrator. Forgot your password? Ask the administrator.</p>
        <button type="submit" class="btn btn-block">Log in</button>
      </form>
```

Line 65 reminds visitors that accounts are created by the administrator and password resets require asking the admin.

- **If this file were deleted:** No user could sign into the application.
- **Viva questions:**
  1. *Q:* Login kamyab hone par `session_regenerate_id(true)` kyun call karte hain?  
     *A:* Session fixation attack rokne ke liye purana session ID destroy karke naya session ID banaya jata hai.
  2. *Q:* Ghalat email aur ghalat password par ek hi error message kyun aata hai?  
     *A:* Taake attacker yeh pata na laga sake ke database mein kaun sa email registered hai (user enumeration prevention).
  3. *Q:* Disabled user login karne ki koshish kare to kya hota hai?  
     *A:* `$user['is_active']` false hone ki wajah se login fail hota hai aur wahi generic error milta hai.
- **Limits / NOT VERIFIED:** No rate limiting or account lockout on repeated failed login attempts.


### Logout Handler (`public/auth/logout.php`)
- **URL:** `/auth/logout.php` | **File:** `public/auth/logout.php` | **Role Allowed:** `POST with valid CSRF (GET redirects to /home.php)`
- **Purpose:** Safely terminates the PHP session on POST, clears the session cookie, destroys server session data, and redirects to `/auth/login.php`.
- **What the user can do:** Triggered by **Log out** buttons in the sidebar and top-right user menu.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `csrfCheck()`.
- **Data:** Tables read: None. Tables written: None.
- **Request handling:** POST only (`csrfCheck()`); GET requests redirect to `/home.php` without logging out.
- **Security measures:** CSRF check prevents third-party sites from forcing logout via `<img src>` GET requests; clears `$_SESSION` and expires cookie.
- **Connections:** Requires `auth.php`; called by forms in `header.php`; redirects to `/auth/login.php` or `/home.php`.

**Code (`public/auth/logout.php:4-15`):**

```php
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrfCheck();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
    header('Location: ' . BASE_URL . '/auth/login.php');
    exit;
}
header('Location: ' . BASE_URL . '/home.php');
```

Lines 4–13 verify POST and CSRF token, wipe `$_SESSION`, expire the session cookie, call `session_destroy()`, and redirect to login; line 15 safely ignores GET.

- **If this file were deleted:** Users could not log out from any role.
- **Viva questions:**
  1. *Q:* Logout GET link ki bajaye POST form se kyun hota hai?  
     *A:* Taake koi external website CSRF ke zariye user ko zabardasti log out na kar sake.
  2. *Q:* `$_SESSION = []` ke baad cookie expire karna kyun zaroori hai?  
     *A:* Server data destroy hone ke saath browser ke paas rakhi session cookie bhi immediately expire ho jaye.
  3. *Q:* Kya logout par database update hota hai?  
     *A:* Nahi, PHP file-based sessions use ho rahe hain, koi DB row touch nahi hoti.
- **Limits / NOT VERIFIED:** No known limitations.


### Change Password (`public/auth/change_password.php`)
- **URL:** `/auth/change_password.php` | **File:** `public/auth/change_password.php` | **Role Allowed:** `requireLogin() (all roles, including forced temporary-password users)`
- **Purpose:** Allows any active logged-in user to replace their current or temporary password, clears `must_change_password = 0`, and regenerates the session ID.
- **What the user can do:** Enter current/temporary password, new password (min 8 chars), confirmation, and submit.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `requireLogin()`, `csrfCheck()`, `csrfToken()`, `getDB()`, `e()`.
- **Data:** Read: `users` (`password_hash`). Written: `users` (`password_hash, must_change_password = 0`).
- **Request handling:** GET: `done=1` shows success banner. POST: verifies `current_password` via `password_verify()`, `strlen($new) >= 8`, `$new === $new2`, `$new !== $cur`.
- **Security measures:** `requireLogin()`, `csrfCheck()`, prepared statements scoped to `$uid = (int)$_SESSION['user_id']`, `password_hash()`, `session_regenerate_id(true)`, `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from topbar menu in `header.php` and enforced by `requireLogin()` when `must_change` is set.

**Code (`public/auth/change_password.php:23-35`):**

```php
    if (!$row || !password_verify($cur, $row['password_hash'])) {
        $errors[] = 'Your current password is incorrect.';
    }
    if (strlen($new) < 8) {
        $errors[] = 'The new password must be at least 8 characters.';
    }
    if ($new !== $new2) {
        $errors[] = 'The new passwords do not match.';
    }
    if ($cur !== '' && $cur === $new) {
        $errors[] = 'The new password must be different from the current one.';
    }

```

Lines 23–34 verify current password against hash, enforce minimum 8 characters, confirm match, and forbid reusing the same password.

**Code (`public/auth/change_password.php:36-43`):**

```php
    if (!$errors) {
        $db->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?')
           ->execute([password_hash($new, PASSWORD_DEFAULT), $uid]);
        unset($_SESSION['must_change']);
        session_regenerate_id(true);
        header('Location: ' . $_SERVER['SCRIPT_NAME'] . '?done=1');
        exit;
    }
```

Lines 37–42 update hash, reset `must_change_password = 0`, clear `$_SESSION['must_change']`, regenerate session ID, and PRG-redirect with `?done=1`.

- **If this file were deleted:** New users created with temporary passwords would be permanently trapped unable to reach `/home.php`.
- **Viva questions:**
  1. *Q:* Naya user pehli dafa login kare to wo isi page par kyun aata hai?  
     *A:* `auth.php` mein `requireLogin()` check karta hai ke `$_SESSION['must_change']` empty na ho to user ko `change_password.php` par force kar deta hai.
  2. *Q:* Temporary password ko dobara verify karna kyun zaroori hai?  
     *A:* Taake session hijack ya unlocked screen par koi bina purana password jaane account ka password na badal sake.
  3. *Q:* Password change ke baad `must_change_password` kahan clear hota hai?  
     *A:* Database `UPDATE` mein `must_change_password = 0` hota hai aur session se `unset($_SESSION['must_change'])` kar diya jata hai.
- **Limits / NOT VERIFIED:** No complexity rules beyond minimum length 8.


#### 7.2 Administrator Pages

### User Management (`public/admin/users.php`)
- **URL:** `/admin/users.php` | **File:** `public/admin/users.php` | **Role Allowed:** `requireRole(['admin'])`
- **Purpose:** Creates user accounts with temporary passwords (`must_change_password = 1`), changes roles, enables/disables accounts, and resets forgotten passwords.
- **What the user can do:** Create user (`student`/`instructor`/`admin`), update role, toggle active/disabled, reset password with a temporary password.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `requireRole(['admin'])`, `csrfCheck()`, `csrfToken()`, `getDB()`, `setFlash()`, `takeFlash()`, `toLocalTime()`, `e()`.
- **Data:** Read: `users`, `courses` (blocks demoting an instructor who still has courses). Written: `users`.
- **Request handling:** POST actions: `create` (name 2–100, valid email, pw >= 8, role whitelist), `role` (prevents demoting instructors with courses), `active` (`1`/`0`), `reset` (min 8-char temp pw, sets `must_change_password = 1`). Cannot modify own admin row.
- **Security measures:** `requireRole(['admin'])`, `csrfCheck()`, self-modification guard (`$targetId === $adminId`), role whitelist, prepared statements, `password_hash()`, `e()`, JS confirm.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from admin sidebar and staff dashboard quick links.

**Code (`public/admin/users.php:30-37`):**

```php
            try {
                $db->prepare('INSERT INTO users (full_name, email, password_hash, role, must_change_password) VALUES (?, ?, ?, ?, 1)')
                   ->execute([$new['full_name'], $new['email'], password_hash($pw, PASSWORD_DEFAULT), $new['role']]);
                setFlash('Account created for ' . $new['full_name'] . ' as ' . $new['role'] . '. Give them the temporary password privately; they must change it at their next login.');
                header('Location: ' . $_SERVER['SCRIPT_NAME']);
                exit;
            } catch (PDOException $ex) {
                if ($ex->getCode() === '23000') {
```

Lines 30–35 insert new users with `must_change_password = 1` and flash a reminder to share the temporary password privately.

**Code (`public/admin/users.php:46-54`):**

```php
    } elseif ($action === 'role' || $action === 'active' || $action === 'reset') {
        $targetId = (int)($_POST['user_id'] ?? 0);
        $st = $db->prepare('SELECT id, role FROM users WHERE id = ?');
        $st->execute([$targetId]);
        $target = $st->fetch();

        if (!$target) {
            $errors[] = 'User not found.';
        } elseif ($targetId === $adminId) {
```

Lines 56–65 handle password resets by hashing the temporary password and setting `must_change_password = 1`.

- **If this file were deleted:** Admin could not create accounts, reset forgotten passwords, or disable users.
- **Viva questions:**
  1. *Q:* Account create karte waqt `must_change_password = 1` kyun set hota hai?  
     *A:* Kyunki admin temporary password banata hai, is liye security ke liye user ko first login par apna password khud set karna hota hai.
  2. *Q:* Admin apna role ya status khud kyun change nahi kar sakta?  
     *A:* Line 54 par `$targetId === $adminId` check hai taake akela admin ghalati se khud ko lock ya demote na kar de.
  3. *Q:* Instructor ka role student mein kyun nahi badal sakte jab uske courses hon?  
     *A:* Line 72–76 `courses` count check karti hai; jab tak uske courses reassign na hon, role change refuse ho jata hai.
- **Limits / NOT VERIFIED:** Disabling an active user takes effect on their next login; an already-open session stays valid until expiry (`NOT VERIFIED` in multi-browser test).


### Courses & Enrollments (`public/admin/setup.php`)
- **URL:** `/admin/setup.php` | **File:** `public/admin/setup.php` | **Role Allowed:** `requireRole(['admin'])`
- **Purpose:** Creates semesters, sections, courses (auto-enrolling existing semester students into the new course in their own section), and single-course student enrollments.
- **What the user can do:** Add semester, add section, add course (auto-enrolling existing semester students), or enrol one student in one course+section.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `requireRole(['admin'])`, `csrfCheck()`, `csrfToken()`, `getDB()`, `isValidDate()`, `setFlash()`, `takeFlash()`, `e()`.
- **Data:** Read: `semesters`, `sections`, `users`, `courses`, `enrollments`. Written: `semesters`, `sections`, `courses`, `enrollments`.
- **Request handling:** POST actions: `semester` (name <= 50, end >= start), `section` (name <= 50, valid semester), `course` (uppercased code <= 20, name <= 150, active instructor, auto-enrol tx), `enroll` (active student, course+section same semester).
- **Security measures:** `requireRole(['admin'])`, `csrfCheck()`, transaction + `rollBack()` on `course` auto-enrol, same-semester check, prepared statements, duplicate-key `23000` catch, `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Links to `/admin/enroll.php`. Linked from sidebar and staff dashboard.

**Code (`public/admin/setup.php:70-84`):**

```php
                $db->beginTransaction();
                $db->prepare('INSERT INTO courses (code, name, semester_id, instructor_id) VALUES (?, ?, ?, ?)')
                   ->execute([$code, $name, $semId, $instId]);
                $courseId = (int)$db->lastInsertId();

                // Derive each student's section in this semester from existing enrollments.
                $stSec = $db->prepare(
                    'SELECT DISTINCT e.student_id, e.section_id
                     FROM enrollments e
                     JOIN courses c ON c.id = e.course_id
                     WHERE c.semester_id = ?'
                );
                $stSec->execute([$semId]);
                $byStudent = [];
                foreach ($stSec->fetchAll() as $row) {
```

Lines 70–84 insert the new course inside a transaction and query `enrollments` joined with `courses` to derive each student's section in that semester.

**Code (`public/admin/setup.php:90-102`):**

```php
                $skippedCount  = 0;
                foreach ($byStudent as $sid => $secIds) {
                    if (count($secIds) !== 1) {
                        $skippedCount++;
                        continue;
                    }
                    $insEn->execute([$sid, $courseId, $secIds[0]]);
                    $enrolledCount++;
                }
                $db->commit();

                $msg = 'Course added. ' . $enrolledCount . ' student(s) were enrolled automatically.';
                if ($skippedCount > 0) {
```

Lines 89–100 automatically enrol every single-section student into the new course and skip/count any multi-section anomaly.

- **If this file were deleted:** Admin could not create semesters, sections, or courses in the UI.
- **Viva questions:**
  1. *Q:* Naya course add karne par students automatically kaise enroll hote hain?  
     *A:* Same transaction mein `SELECT DISTINCT e.student_id, e.section_id` se semester ke students ka section nikaal kar unhein naye course mein insert kiya jata hai.
  2. *Q:* Section aur course ka semester match check karna kyun zaroori hai?  
     *A:* Taake kisi Fall semester ka student ghalati se Spring semester ke course section mein enroll na ho jaye.
  3. *Q:* Duplicate course code dene par kya hota hai?  
     *A:* `courses.code` UNIQUE constraint `PDOException 23000` throw karta hai, transaction rollback hoti hai aur friendly duplicate error show hota hai.
- **Limits / NOT VERIFIED:** Manual bulk/multi-student enrollment is handled on `admin/enroll.php` rather than here.


### Bulk Section Enrollment (`public/admin/enroll.php`)
- **URL:** `/admin/enroll.php` | **File:** `public/admin/enroll.php` | **Role Allowed:** `requireRole(['admin'])`
- **Purpose:** Enrols up to 500 students into a section across all courses of that semester at once, shows each student's course completeness in the section roster, repairs missing course enrollments, and removes a student from a section.
- **What the user can do:** Select section, tick students (or use unassigned convenience button), submit bulk enrol, switch viewed section, repair missing enrollments, or remove a student from the section.
- **Functions:** *(a) Defined:* `insertMissingEnrollments(...)` (`enroll.php:23`), `semesterStudentSections(...)` (`enroll.php:56`). *(b) Helpers called:* `requireRole(['admin'])`, `csrfCheck()`, `csrfToken()`, `getDB()`, `setFlash()`, `takeFlash()`, `e()`.
- **Data:** Read: `sections`, `semesters`, `courses`, `users`, `enrollments`. Written: `enrollments` (`INSERT` in `enroll`/`repair`, `DELETE` in `unenroll`).
- **Request handling:** GET: `section` (validated against `$sectionsById`). POST actions: `enroll` (refuses semester with 0 courses, refuses students already in another section of that semester), `unenroll`, `repair`.
- **Security measures:** `requireRole(['admin'])`, `csrfCheck()`, transaction per mutation, pre-checks existing `(student_id, course_id)` before insert instead of swallowing `UNIQUE`, whitelist section validation, `e()`, JS confirm.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from admin sidebar and `admin/setup.php`.

**Code (`public/admin/enroll.php:23-37`):**

```php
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
```

Lines 23–37 pre-query existing `(student_id, course_id)` pairs inside the semester so inserts never rely on catching `UNIQUE` constraint errors.

**Code (`public/admin/enroll.php:167-177`):**

```php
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
```

Lines 172–181 execute `unenroll`, deleting only that student's enrollments belonging to the chosen section and semester.

- **If this file were deleted:** Admin would lose bulk semester enrollment, roster course-completeness inspection, Repair, and safe Remove-from-section.
- **Viva questions:**
  1. *Q:* Student ka section kis table se pata chalta hai?  
     *A:* Koi alag `section_members` table nahi hai; `semesterStudentSections()` `enrollments JOIN courses` se distinct `(student_id, section_id)` derive karta hai.
  2. *Q:* Agar student pehle se isi semester ke kisi doosre section mein ho to kya hota hai?  
     *A:* Use refuse karke uska naam error banner mein dikhaya jata hai, lekin baaki valid students ko enroll kar diya jata hai.
  3. *Q:* Remove from section button doosre semester ke enrollments delete kyun nahi karta?  
     *A:* `DELETE` query mein `e.section_id = ?` aur `course_id IN (SELECT id FROM courses WHERE semester_id = ?)` dono conditions lagi hain.
- **Limits / NOT VERIFIED:** Student checkbox list loads up to 500 active students (`LIMIT 500`).


### Timetable Management (`public/admin/lectures.php`)
- **URL:** `/admin/lectures.php` | **File:** `public/admin/lectures.php` | **Role Allowed:** `requireRole(['admin'])`
- **Purpose:** Adds single official lectures (writing a `created` row in `change_history`) or generates recurring weekly semester batches up to 120 lectures with Preview and all-or-nothing Confirm, handling online lectures without rooms.
- **What the user can do:** Add single lecture, fill weekly semester form -> Preview dates & conflicts -> Confirm batch, inspect Latest 30 lectures (showing effective room/mode).
- **Functions:** *(a) Defined:* `fetchCourseSectionInfo(...)` (`lectures.php:16`), `validateModeAndRoom(...)` (`lectures.php:30`). *(b) Helpers called:* `requireRole(['admin'])`, `csrfCheck()`, `csrfToken()`, `getDB()`, `isValidDate()`, `isValidTime()`, `localToUtc()`, `slotConflicts()`, `conflictLines()`, `placeText()`, `fmtDate()`, `fmtTime()`, `setFlash()`, `takeFlash()`, `e()`.
- **Data:** Read: `courses`, `sections`, `semesters`, `users`, `lectures`, `change_requests`. Written: `lectures` (`INSERT`), `change_history` (single form only).
- **Request handling:** POST actions: `single` (checks semester bounds, future time, 24h `late_ok`, conflicts), `batch_preview` (generates <=120 future dates, skips past dates & skip dates, marks conflicts), `batch_confirm` (re-validates all-or-nothing, 1 tx).
- **Security measures:** `requireRole(['admin'])`, `csrfCheck()`, server validation of dates/times/semester/mode/room, `slotConflicts()`, transaction, `localToUtc()`, `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from admin sidebar and `dashboard_staff.php`.

**Code (`public/admin/lectures.php:30-42`):**

```php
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
```

Lines 30–42 validate mode (`on_campus`/`online`), return `'Online'` when online without requiring a room, and enforce 1–50 chars when on campus.

**Code (`public/admin/lectures.php:192-205`):**

```php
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
```

Lines 193–204 loop through the date range, skip excluded and past dates, and stop if more than 120 lectures match.

- **If this file were deleted:** Admin could not publish single or recurring weekly lectures to the official timetable.
- **Viva questions:**
  1. *Q:* Weekly batch lectures ke liye `change_history` rows kyun nahi insert hotin?  
     *A:* Kyunki `change_history` read-only triggers ki wajah se agar history row ban jaye to ghalat batch kabhi delete/undo nahi ho sakta.
  2. *Q:* Batch Preview aur Confirm do steps mein kyun hai?  
     *A:* Step 1 bina database mein kuch likhe saare clashes dikha deta hai, aur Step 2 server par dobara validate karke all-or-nothing transaction mein save karta hai.
  3. *Q:* Online lecture add karte waqt `original_room` mein kya store hota hai?  
     *A:* `validateModeAndRoom()` string `'Online'` return karta hai jo `original_room` mein save hota hai.
- **Limits / NOT VERIFIED:** No UI button to delete mistaken batch lectures even when history rows are absent (`NOT VERIFIED` delete workflow).


### Change Approvals (`public/admin/approvals.php`)
- **URL:** `/admin/approvals.php` | **File:** `public/admin/approvals.php` | **Role Allowed:** `requireRole(['admin'])`
- **Purpose:** Displays pending instructor requests (plus grouped whole-semester `mode_change` batches), enforces start-time and section-conflict checks, shows advisory transport impact, and executes single or bulk approvals/rejections.
- **What the user can do:** Approve or reject individual requests, approve/reject a whole-semester `mode_change` batch at once, expand bus-clash names, jump to section schedule.
- **Functions:** *(a) Defined:* `describeSlot(...)` (`approvals.php:20`), `validateRequestForApproval(...)` (`approvals.php:24`). *(b) Helpers called:* `requireRole(['admin'])`, `csrfCheck()`, `csrfToken()`, `getDB()`, `proposedSlot()`, `slotConflicts()`, `conflictLines()`, `busImpact()`, `placeText()`, `noticeHours()`, `toLocalTime()`, `fmtDate()`, `fmtTime()`, `setFlash()`, `takeFlash()`, `e()`.
- **Data:** Read: `change_requests`, `lectures`, `courses`, `sections`, `users`, `enrollments`, `transport_settings` (via `busImpact`). Written: `change_requests`, `lectures` (status on cancellation/reschedule), `notifications`, `change_history`.
- **Request handling:** GET: `req` (highlights `#req-<id>`). POST actions: `single` (`approve`/`reject`), `bulk` (`approve`/`reject` for matching course+section `mode_change` batches).
- **Security measures:** `requireRole(['admin'])`, `csrfCheck()`, `beginTransaction()` + `SELECT ... FOR UPDATE`, server re-check of start time & `slotConflicts()`, preserves submission-time `is_late` & `deadline_at`, `e()`, JS confirm.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Target of `admin/notifications.php` for pending requests; links to `admin/sections.php`.

**Code (`public/admin/approvals.php:24-35`):**

```php
function validateRequestForApproval(PDO $db, array $r, DateTime $nowDt, DateTimeZone $utc) {
    if (new DateTime($r['original_start_at'], $utc) <= $nowDt) {
        return 'Lecture on ' . fmtDate($r['original_date']) . ' has already started, so it cannot be approved.';
    }
    if ($slot = proposedSlot($r)) {
        $conf = slotConflicts($db, (int)$r['section_id'], $slot[0], $slot[1], $slot[2], (int)$r['lecture_id']);
        if ($conf) {
            return 'The section is not free at the proposed time: ' . implode('; ', conflictLines($conf)) . '.';
        }
    }
    return '';
}
```

Lines 24–35 verify the lecture has not started yet and check `slotConflicts()` for rescheduled or time-changed slots.

**Code (`public/admin/approvals.php:258-266`):**

```php
                        // 24-hour notice is measured at submission only; approval does not change is_late.
                        $db->prepare(
                            "UPDATE change_requests SET status = 'approved', reviewed_by = ?, reviewed_at = ?, review_note = ? WHERE id = ?"
                        )->execute([$adminId, $now, $note !== '' ? $note : null, $reqId]);

                        $newStatus = ['cancellation' => 'cancelled', 'reschedule' => 'rescheduled'][$r['change_type']] ?? null;
                        if ($newStatus) {
                            $db->prepare('UPDATE lectures SET status = ? WHERE id = ?')->execute([$newStatus, $r['lecture_id']]);
                        }
```

Lines 258–266 update `status`, `reviewed_by`, `reviewed_at`, and `review_note` without altering `is_late` or `deadline_at`, and update `lectures.status` only for cancellation/reschedule.

- **If this file were deleted:** Pending requests could never be approved or rejected, so students would never be notified.
- **Viva questions:**
  1. *Q:* Approval ke waqt `SELECT ... FOR UPDATE` kyun use kiya gaya hai?  
     *A:* Taake do admins ek hi request ko same time par approve/reject na kar sakein (race condition rokne ke liye row lock hoti hai).
  2. *Q:* Kya deadline guzarne ke baad on-time request approve ho sakti hai?  
     *A:* Haan, 24-hour rule sirf submission time par check hota hai; jab tak lecture start na hua ho aur section free ho, admin approve kar sakta hai.
  3. *Q:* Bulk approval mein students ko kitne notifications milte hain?  
     *A:* Har enrolled student ko ek hi summary notification milta hai, jabke `change_history` har lecture ke liye log hota hai.
- **Limits / NOT VERIFIED:** Consecutive `mode_change` + `time_change` notifications use the single request's `proposed_*` columns rather than cumulative `effectiveSlots()`.


### Section Schedules (`public/admin/sections.php`)
- **URL:** `/admin/sections.php` | **File:** `public/admin/sections.php` | **Role Allowed:** `requireRole(['admin'])`
- **Purpose:** Shows a weekly matrix of lecture counts across all sections, detailed daily effective schedules for a selected section (showing `Online` via `placeText()`), and a free/busy slot checker.
- **What the user can do:** Check whether a section is free at a date/time, switch weeks (`Previous`, `This`, `Next`), and select any section to inspect its daily schedule.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `requireRole(['admin'])`, `getDB()`, `isValidDate()`, `isValidTime()`, `effectiveSlots()`, `slotConflicts()`, `conflictLines()`, `placeText()`, `fmtDate()`, `fmtTime()`, `e()`.
- **Data:** Read: `sections`, `semesters`, plus `lectures`/`courses`/`users`/`change_requests` via `effectiveSlots()` and `slotConflicts()`. Written: None.
- **Request handling:** GET: `section` (whitelisted against existing section IDs), `d` (validated date), `csection`, `cdate`, `cstart`, `cend` (free/busy checker).
- **Security measures:** `requireRole(['admin'])`, section ID whitelist (`in_array(..., true)`), date/time validation, prepared statements inside helpers, `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from `admin/approvals.php` and admin sidebar.

**Code (`public/admin/sections.php:22-30`):**

```php
$secId = (int)($_GET['section'] ?? 0);
if (!in_array($secId, $sectionIds, true)) {
    $secId = $sectionIds[0] ?? 0;
}
$baseDate = isValidDate($_GET['d'] ?? '') ? $_GET['d'] : (new DateTime('now', $tz))->format('Y-m-d');
$monday = (new DateTime($baseDate, $tz))->modify('monday this week');
$sunday = (clone $monday)->modify('+6 days');
$from = $monday->format('Y-m-d');
$to   = $sunday->format('Y-m-d');
```

Lines 22–30 whitelist the GET `section` ID, validate base date `d`, and compute Monday–Sunday week boundaries in `Asia/Karachi`.

**Code (`public/admin/sections.php:53-59`):**

```php
    if (!in_array($cs, $sectionIds, true) || !isValidDate($cd) || !isValidTime($cst) || !isValidTime($cen) || $cen <= $cst) {
        $check = ['error' => 'Choose a section, a date, and a start and end time (end after start).'];
    } else {
        $check = ['section' => $cs, 'date' => $cd, 'start' => $cst, 'end' => $cen,
                  'conflicts' => slotConflicts($db, $cs, $cd, $cst, $cen)];
    }
}
```

Lines 53–59 validate the free/busy checker form parameters and invoke `slotConflicts()` on the chosen section, date, and time.

- **If this file were deleted:** Admins would lose the weekly section matrix and manual free/busy checker.
- **Viva questions:**
  1. *Q:* `effectiveSlots()` aur direct `lectures` query mein kya farq hai?  
     *A:* `effectiveSlots()` cancelled lectures hata deta hai aur approved reschedule, time, room aur mode changes apply karke real slot dikhata hai.
  2. *Q:* GET `section` parameter ko whitelist se kyun check kiya jata hai?  
     *A:* Taake invalid ya non-existent section ID pass hone par page safely pehle section par fall back kare.
  3. *Q:* Approved mode change ke baad yahan `Online` kaise dikhta hai?  
     *A:* `effectiveSlots()` effective `mode` return karta hai aur line 166 par `placeText($en['room'], $en['mode'])` `'Online'` print karta hai.
- **Limits / NOT VERIFIED:** Read-only page; no mutations.


### Audit History (`public/admin/audit.php`)
- **URL:** `/admin/audit.php` | **File:** `public/admin/audit.php` | **Role Allowed:** `requireRole(['admin'])`
- **Purpose:** Provides summary KPIs, a filterable table of up to 100 change requests (with submission-time notice hours, reviewer, and student notification count), and the latest 30 immutable `change_history` log entries.
- **What the user can do:** Filter requests (`All`, `Late`, `Pending`, `Approved`, `Rejected`), inspect notice hours and review notes, view highlighted `#req-<id>` rows from notifications.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `requireRole(['admin'])`, `getDB()`, `icon()`, `noticeHours()`, `toLocalTime()`, `fmtDate()`, `fmtTime()`, `e()`.
- **Data:** Read: `change_requests`, `lectures`, `courses`, `users`, `notifications`, `change_history`. Written: None.
- **Request handling:** GET: `f` (whitelisted against fixed `$filters` SQL map), `req` (row ID highlighted via `.focus`).
- **Security measures:** `requireRole(['admin'])`, SQL condition whitelist (`$filters[$f]`), `e()` escaping on every printed column including `late_justification` and `review_note`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Target of `admin/notifications.php` for approved/rejected requests; linked from admin sidebar.

**Code (`public/admin/audit.php:10-20`):**

```php
$filters = [
    'all'      => '1 = 1',
    'late'     => 'cr.is_late = 1',
    'pending'  => "cr.status = 'pending'",
    'approved' => "cr.status = 'approved'",
    'rejected' => "cr.status = 'rejected'",
];
$f = $_GET['f'] ?? 'all';
if (!isset($filters[$f])) {
    $f = 'all';
}
```

Lines 10–20 map `?f=` via a strict whitelist array so user input never enters SQL directly.

**Code (`public/admin/audit.php:102-116`):**

```php
          <?php foreach ($rows as $r):
            $hours = (int)floor(noticeHours($r['submitted_at'], $r['original_start_at']));
          ?>
            <tr id="req-<?= (int)$r['id'] ?>"<?= $focusReq === (int)$r['id'] ? ' class="focus"' : '' ?>>
              <td><?= (int)$r['id'] ?></td>
              <td><?= e($r['code'] . ', ' . fmtDate($r['original_date']) . ' ' . fmtTime($r['original_start'])) ?></td>
              <td><?= e($types[$r['change_type']] ?? 'Change') ?></td>
              <td><?= e($r['requester']) ?></td>
              <td><?= e(toLocalTime($r['submitted_at'], 'D j M, g:i A')) ?></td>
              <td>
                <?php if ((int)$r['is_late'] === 1): ?>
                  <span class="badge bad">! Late</span>
                  <div class="meta"><?= e($r['late_justification'] ?? '') ?></div>
                <?php else: ?>
                  <span class="badge ok">&#10003; <?= $hours ?> h ahead</span>
```

Lines 102–116 compute notice hours from `submitted_at` to `original_start_at` and display `is_late` and `late_justification` safely.

- **If this file were deleted:** Administrators would lose the consolidated compliance report and permanent log viewer.
- **Viva questions:**
  1. *Q:* `?f=` filter SQL injection se kaise mehfooz hai?  
     *A:* User ka GET parameter sirf `$filters` associative array ki key check karne ke liye use hota hai; query mein sirf fixed hard-coded SQL string jati hai.
  2. *Q:* Audit report mein notice hours kis column se nikalti hai?  
     *A:* Line 103 par `noticeHours($r['submitted_at'], $r['original_start_at'])` submission timestamp use karti hai.
  3. *Q:* Permanent history log table ke rows edit kyun nahi ho sakte?  
     *A:* Database triggers `change_history_no_update` aur `change_history_no_delete` kisi bhi UPDATE/DELETE ko error se rok dete hain.
- **Limits / NOT VERIFIED:** Displays `LIMIT 100` requests and `LIMIT 30` history rows.


### Admin Notifications (`public/admin/notifications.php`)
- **URL:** `/admin/notifications.php` | **File:** `public/admin/notifications.php` | **Role Allowed:** `requireRole(['admin'])`
- **Purpose:** Lists notifications sent to the logged-in administrator when instructors submit requests, supporting All/Unread tabs, Mark as read, Mark all as read, and click-to-open.
- **What the user can do:** Switch All/Unread filter, click **Open request** or anywhere on the notification card to mark read and jump to the request, or mark individual/all notifications as read.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `requireRole(['admin'])`, `csrfCheck()`, `csrfToken()`, `getDB()`, `toLocalTime()`, `e()`.
- **Data:** Read: `notifications`, `change_requests`. Written: `notifications` (`UPDATE is_read = 1, read_at`).
- **Request handling:** GET: `filter` (`all`/`unread`). POST actions: `read_one`, `read_all`, `open` (marks read and redirects to `approvals.php` if pending else `audit.php`).
- **Security measures:** `requireRole(['admin'])`, `csrfCheck()`, `user_id = $uid` ownership guard on every `SELECT`/`UPDATE`, prepared statements, `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from topbar bell and admin sidebar; redirects to `approvals.php` or `audit.php`.

**Code (`public/admin/notifications.php:20-34`):**

```php
    } elseif (($_POST['action'] ?? '') === 'open') {
        $nid = (int)($_POST['id'] ?? 0);
        $st = $db->prepare(
            'SELECT n.change_request_id, cr.status
             FROM notifications n
             JOIN change_requests cr ON cr.id = n.change_request_id
             WHERE n.id = ? AND n.user_id = ?'
        );
        $st->execute([$nid, $uid]);
        $row = $st->fetch();
        if ($row) {
            $db->prepare('UPDATE notifications SET is_read = 1, read_at = ? WHERE id = ? AND user_id = ? AND is_read = 0')
               ->execute([$now, $nid, $uid]);
            $reqId = (int)$row['change_request_id'];
            $dest = $row['status'] === 'pending'
```

Lines 21–35 fetch the linked request status for an owned notification, mark it read, and route `pending` to `approvals.php` or decided ones to `audit.php`.

- **If this file were deleted:** Admins could still review requests via Change approvals, but would lose their notification inbox and click-to-open workflow.
- **Viva questions:**
  1. *Q:* Notification par click karne se pending aur rejected request alag pages par kyun jati hain?  
     *A:* Pending request `approvals.php` par decision ke liye hoti hai, jabke approved/rejected request wahan se hatt kar `audit.php` mein chali jati hai.
  2. *Q:* Kya ek admin doosre admin ki notification read mark kar sakta hai?  
     *A:* Nahi, har `SELECT` aur `UPDATE` mein `WHERE user_id = ?` session ke `$uid` se bound hota hai.
  3. *Q:* Notification click par unread badge kaise update hota hai?  
     *A:* `open` action `POST` par `is_read = 1` aur `read_at` set karke redirect karta hai, is liye next page load par `header.php` mein unread count kam ho jata hai.
- **Limits / NOT VERIFIED:** Shows latest 50 notifications (`LIMIT 50`).


#### 7.3 Instructor Pages

### Instructor My Courses (`public/instructor/courses.php`)
- **URL:** `/instructor/courses.php` | **File:** `public/instructor/courses.php` | **Role Allowed:** `requireRole(['instructor'])`
- **Purpose:** Displays cards for all courses assigned to the logged-in instructor, showing enrolled student counts per section, upcoming lecture count, pending requests, and next lecture (with effective room/mode).
- **What the user can do:** Review assigned courses and click **Request a change** to open `/instructor/request.php`.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `requireRole(['instructor'])`, `getDB()`, `fmtDate()`, `fmtTime()`, `placeText()`, `e()`.
- **Data:** Read: `courses`, `semesters`, `enrollments`, `lectures`, `change_requests`, `sections`. Written: None.
- **Request handling:** GET only; scoped by `instructor_id = $uid`.
- **Security measures:** `requireRole(['instructor'])`, instructor ID taken strictly from `$_SESSION['user_id']`, prepared statements, `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from instructor sidebar; links to `/instructor/request.php`.

**Code (`public/instructor/courses.php:44-57`):**

```php
$next = $db->prepare(
    "SELECT l.original_date, l.original_start,
            COALESCE((SELECT x.proposed_room FROM change_requests x
                      WHERE x.lecture_id = l.id AND x.status = 'approved' AND x.proposed_room IS NOT NULL
                      ORDER BY x.reviewed_at DESC, x.id DESC LIMIT 1), l.original_room) AS eff_room,
            COALESCE((SELECT x.proposed_mode FROM change_requests x
                      WHERE x.lecture_id = l.id AND x.status = 'approved' AND x.proposed_mode IS NOT NULL
                      ORDER BY x.reviewed_at DESC, x.id DESC LIMIT 1), l.original_mode) AS eff_mode
     FROM lectures l
     WHERE l.course_id = ? AND l.instructor_id = ? AND l.status = 'scheduled' AND l.original_start_at > ?
     ORDER BY l.original_start_at LIMIT 1"
);

$pageTitle = 'My courses';
```

Lines 44–57 prepare a query that finds each course's next upcoming scheduled lecture and derives effective room/mode from approved `change_requests`.

- **If this file were deleted:** Instructors would lose their per-course card overview.
- **Viva questions:**
  1. *Q:* Yahan `Next:` lecture mein online change ke baad `Online` kaise show hota hai?  
     *A:* Query `COALESCE` se latest approved `proposed_room`/`proposed_mode` nikaalti hai aur line 90 `placeText()` se `'Online'` print karti hai.
  2. *Q:* Kya instructor kisi aur instructor ke courses dekh sakta hai?  
     *A:* Nahi, har query mein `c.instructor_id = ?` aur `l.instructor_id = ?` session ke `$uid` se filtered hai.
  3. *Q:* Section counts kis table se aate hain?  
     *A:* `enrollments` table ko `sections` aur `courses` se join karke `GROUP BY` se har section ke enrolled students count hote hain.
- **Limits / NOT VERIFIED:** `Next:` orders by `original_start_at`, so a rescheduled lecture's `Next:` label still prints `original_date`/`original_start` (`NOT VERIFIED` edge case).


### Instructor My Lectures (`public/instructor/lectures.php`)
- **URL:** `/instructor/lectures.php` | **File:** `public/instructor/lectures.php` | **Role Allowed:** `requireRole(['instructor'])`
- **Purpose:** Lists the instructor's assigned courses and up to 60 lectures with effective location (`Online` or room, plus `Original:` note when changed), lecture status, and latest change-request badge.
- **What the user can do:** View lecture list and click **Request a change**.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `requireRole(['instructor'])`, `getDB()`, `fmtDate()`, `fmtTime()`, `placeText()`, `e()`.
- **Data:** Read: `courses`, `semesters`, `enrollments`, `lectures`, `sections`, `change_requests`. Written: None.
- **Request handling:** GET only; scoped to `$uid`.
- **Security measures:** `requireRole(['instructor'])`, session `$uid` filter, prepared statements, `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from instructor sidebar; links to `/instructor/request.php`.

**Code (`public/instructor/lectures.php:20-34`):**

```php
$st = $db->prepare(
    "SELECT l.original_date, l.original_start, l.original_end, l.original_room, l.original_mode, l.status,
            c.code, s.name AS section,
            (SELECT cr.status FROM change_requests cr WHERE cr.lecture_id = l.id ORDER BY cr.id DESC LIMIT 1) AS last_request,
            COALESCE((SELECT x.proposed_room FROM change_requests x
                      WHERE x.lecture_id = l.id AND x.status = 'approved' AND x.proposed_room IS NOT NULL
                      ORDER BY x.reviewed_at DESC, x.id DESC LIMIT 1), l.original_room) AS eff_room,
            COALESCE((SELECT x.proposed_mode FROM change_requests x
                      WHERE x.lecture_id = l.id AND x.status = 'approved' AND x.proposed_mode IS NOT NULL
                      ORDER BY x.reviewed_at DESC, x.id DESC LIMIT 1), l.original_mode) AS eff_mode
     FROM lectures l
     JOIN courses c ON c.id = l.course_id
     JOIN sections s ON s.id = l.section_id
     WHERE l.instructor_id = ?
     ORDER BY l.original_date DESC, l.original_start DESC
```

Lines 20–34 fetch the instructor's latest 60 lectures along with effective room/mode and latest request status.

**Code (`public/instructor/lectures.php:83-95`):**

```php
            $effPlace  = placeText($l['eff_room'], $l['eff_mode']);
          ?>
            <tr>
              <td><?= e(fmtDate($l['original_date'])) ?></td>
              <td><?= e(fmtTime($l['original_start']) . ' to ' . fmtTime($l['original_end'])) ?></td>
              <td><?= e($l['code']) ?></td>
              <td><?= e($l['section']) ?></td>
              <td>
                <?= e($effPlace) ?>
                <?php if ($effPlace !== $origPlace): ?><div class="meta">Original: <?= e($origPlace) ?></div><?php endif; ?>
              </td>
              <td><span class="badge <?= e($statusClass[$l['status']] ?? 'neutral') ?>"><?= e(ucfirst($l['status'])) ?></span></td>
              <td><?= $l['last_request'] ? '<span class="badge ' . e($reqClass[$l['last_request']] ?? 'neutral') . '">' . e(ucfirst($l['last_request'])) . '</span>' : '<span class="meta">None</span>' ?></td>
```

Lines 83–95 render `placeText($eff_room, $eff_mode)` and append `Original:` underneath whenever an approved change altered the location.

- **If this file were deleted:** Instructors could not inspect their full lecture timetable table.
- **Viva questions:**
  1. *Q:* Jab mode change approve hota hai to `lectures.status` phir bhi `Scheduled` kyun rehta hai?  
     *A:* Design ke mutabiq `lectures.status` sirf `cancellation` ya `reschedule` par badalta hai; `mode_change` aur `room_change` `change_requests` se derive hote hain.
  2. *Q:* Room column mein `Original: Room 12` kyun dikhta hai?  
     *A:* Taake current effective location (`Online`) saaf nazar aaye aur original timetable record bhi trace ho sake.
  3. *Q:* Agar instructor ka koi lecture na ho to kya hota hai?  
     *A:* `if (!$lectures)` empty message dikhata hai ke administrator timetable mein lectures add karta hai.
- **Limits / NOT VERIFIED:** Shows latest 60 lectures (`LIMIT 60`).


### Submit Change Request (`public/instructor/request.php`)
- **URL:** `/instructor/request.php` | **File:** `public/instructor/request.php` | **Role Allowed:** `requireRole(['instructor'])`
- **Purpose:** Allows an instructor to submit a single lecture change request (enforcing submission-time 24h rule, emergency cancel-only rule, effective mode/room rules, duplicate pending check, and `slotConflicts`) OR a whole-semester `mode_change` batch, plus shows free/busy section slots via AJAX.
- **What the user can do:** Select single lecture + change type (`cancellation`, `reschedule`, `time_change`, `room_change`, `mode_change`), inspect busy/free windows, submit; or submit whole-semester mode change.
- **Functions:** *(a) Defined:* None (PHP). *(b) Helpers called:* `requireRole(['instructor'])`, `csrfCheck()`, `csrfToken()`, `getDB()`, `isValidDate()`, `isValidTime()`, `localToUtc()`, `slotConflicts()`, `conflictLines()`, `toLocalTime()`, `fmtDate()`, `fmtTime()`, `setFlash()`, `takeFlash()`, `e()`.
- **Data:** Read: `lectures`, `courses`, `sections`, `change_requests`, `users`. Written: `change_requests`, `change_history` (`requested`), `notifications` (active admins).
- **Request handling:** POST actions: `single` (default) and `bulk_mode` (creates one `mode_change` row per eligible upcoming lecture >= 24h away).
- **Security measures:** `requireRole(['instructor'])`, `csrfCheck()`, ownership check (`l.instructor_id = ? AND l.status = 'scheduled'`), duplicate pending check, submission-time 24h rule, `slotConflicts()`, transaction, `e()`, DOM built via `textContent`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. JS fetches `/instructor/free_slots.php`. Linked from sidebar, `dashboard_staff.php`, `courses.php`, `lectures.php`, `requests.php`.

**Code (`public/instructor/request.php:54-67`):**

```php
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
```

Lines 154–166 verify lecture ownership and derive `effective_mode` and `effective_room` from previously approved requests.

**Code (`public/instructor/request.php:216-227`):**

```php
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
```

Lines 210–219 refuse `room_change` when effective mode is `online`, and require a room when `mode_change` targets `on_campus`.

- **If this file were deleted:** Instructors could not submit any lecture change requests.
- **Viva questions:**
  1. *Q:* 24-hour rule reschedule aur time_change par kaise calculate hota hai?  
     *A:* Original start aur new proposed start mein se jo pehle aa raha ho, usse 24 ghante pehle deadline set hoti hai.
  2. *Q:* Late request par sirf cancellation hi kyun allow hoti hai?  
     *A:* Policy ke mutabiq 24 ghante se kam notice par students ka naya time fix nahi kiya ja sakta, sirf emergency cancellation allow hai aur 10+ char justification lazmi hai.
  3. *Q:* Free/busy slots fetch karne par `innerHTML` ki bajaye `textContent` kyun use hua hai?  
     *A:* XSS se bachne ke liye server JSON data hamesha `document.createElement` aur `textContent` se render kiya jata hai.
- **Limits / NOT VERIFIED:** Single form enforces `'additional'` is absent; `bulk_mode` intentionally skips any lecture under 24h notice or already pending.


### Free Slots JSON Endpoint (`public/instructor/free_slots.php`)
- **URL:** `/instructor/free_slots.php` | **File:** `public/instructor/free_slots.php` | **Role Allowed:** `requireRole(['instructor'])`
- **Purpose:** Read-only JSON API endpoint called by `request.php` to return a section's busy slots (course code & times only, no other instructor names) and >=30-minute free windows between 08:00 and 18:00 on a date.
- **What the user can do:** Called automatically via `fetch()` when instructor picks `reschedule` + new date or `time_change`.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `requireRole(['instructor'])`, `getDB()`, `isValidDate()`, `effectiveSlots()`, `fmtTime()`, `fmtDate()`, `freeWindows()`.
- **Data:** Read: `lectures`, `sections` (plus `effectiveSlots()` tables). Written: None.
- **Request handling:** GET: `lecture_id` (int > 0), `date` (`YYYY-MM-DD`). Returns HTTP 400 on bad params, HTTP 403 if lecture is not owned by instructor or not `scheduled`.
- **Security measures:** `requireRole(['instructor'])`, strict ownership check (`l.instructor_id = ?`), strips instructor names from JSON output, `Content-Type: application/json`.
- **Connections:** Requires `auth.php`, `helpers.php`. Fetched exclusively by `public/instructor/request.php`.

**Code (`public/instructor/free_slots.php:20-34`):**

```php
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
```

Lines 20–34 verify that the requested `lecture_id` belongs to the logged-in instructor and is still `scheduled`, returning HTTP 403 JSON error otherwise.

**Code (`public/instructor/free_slots.php:36-48`):**

```php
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
```

Lines 36–48 call `effectiveSlots()` for the section on that day, skip the lecture being moved, and return only course code and times.

- **If this file were deleted:** The reschedule/time-change free-window preview box on `request.php` would fail to load, though server-side conflict checks on submit would still work.
- **Viva questions:**
  1. *Q:* Kya instructor kisi doosre instructor ke lecture ki ID bhej kar section schedule dekh sakta hai?  
     *A:* Nahi, line 25 mein `WHERE l.id = ? AND l.instructor_id = ?` check fail hone par HTTP 403 JSON error return hota hai.
  2. *Q:* Busy slots JSON mein doosre instructors ke naam kyun nahi bheje jate?  
     *A:* Privacy aur minimal-data rule ki wajah se sirf course code aur start/end time return hota hai.
  3. *Q:* Free windows kin hours ke beech aur kitne minimum duration ki nikalti hain?  
     *A:* `helpers.php` ke `DAY_START` (`08:00`) aur `DAY_END` (`18:00`) ke beech kam az kam 30 minutes ke gaps return hote hain.
- **Limits / NOT VERIFIED:** Returns `busy` and `free` arrays using `fmtTime()`; does not replace server-side `slotConflicts()` on form submission.


### Instructor Request History (`public/instructor/requests.php`)
- **URL:** `/instructor/requests.php` | **File:** `public/instructor/requests.php` | **Role Allowed:** `requireRole(['instructor'])`
- **Purpose:** Lists up to 100 change requests submitted by the logged-in instructor, filterable by `All`, `Pending`, `Approved`, or `Rejected`, with reviewer notes and `#req-<id>` highlight.
- **What the user can do:** Filter tabs (`All`, `Pending`, `Approved`, `Rejected`), click **Request a change**, view decision and review notes.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `requireRole(['instructor'])`, `getDB()`, `fmtDate()`, `fmtTime()`, `toLocalTime()`, `e()`.
- **Data:** Read: `change_requests`, `lectures`, `courses`, `users`. Written: None.
- **Request handling:** GET: `f` (whitelisted filter key), `req` (highlights matching `<tr>` row).
- **Security measures:** `requireRole(['instructor'])`, `cr.requested_by = $uid`, filter whitelist `$filters[$f]`, prepared statements, `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from instructor sidebar (`Pending requests` & `Request history`); target of `instructor/notifications.php`.

**Code (`public/instructor/requests.php:11-20`):**

```php
$filters = [
    'all'      => '1 = 1',
    'pending'  => "cr.status = 'pending'",
    'approved' => "cr.status = 'approved'",
    'rejected' => "cr.status = 'rejected'",
];
$f = $_GET['f'] ?? 'all';
if (!isset($filters[$f])) {
    $f = 'all';
}
```

Lines 11–20 restrict `?f=` to four fixed SQL predicates before building the query.

**Code (`public/instructor/requests.php:28-41`):**

```php

$st = $db->prepare(
    'SELECT cr.id, cr.change_type, cr.status, cr.is_late, cr.reason, cr.submitted_at, cr.deadline_at,
            cr.reviewed_at, cr.review_note, c.code, l.original_date, l.original_start, rv.full_name AS reviewer
     FROM change_requests cr
     JOIN lectures l ON l.id = cr.lecture_id
     JOIN courses c ON c.id = l.course_id
     LEFT JOIN users rv ON rv.id = cr.reviewed_by
     WHERE cr.requested_by = ? AND ' . $filters[$f] . '
     ORDER BY cr.submitted_at DESC
     LIMIT 100'
);
$st->execute([$uid]);
$rows = $st->fetchAll();
```

Lines 28–41 select only requests submitted by `$uid` using a prepared statement.

- **If this file were deleted:** Sidebar links **Pending requests** and **Request history** would return 404.
- **Viva questions:**
  1. *Q:* Sidebar mein **Pending requests** aur **Request history** ek hi file par kaise jate hain?  
     *A:* Pending link `?f=pending` pass karta hai aur Request history default `?f=all` kholta hai.
  2. *Q:* Notification click karne par yahan specific row kaise highlight hoti hai?  
     *A:* `?req=<id>#req-<id>` URL par row ko `id="req-..."` aur `class="focus"` milti hai.
  3. *Q:* Kya instructor yahan se request delete ya cancel kar sakta hai?  
     *A:* Nahi, yeh read-only history page hai.
- **Limits / NOT VERIFIED:** Shows latest 100 requests (`LIMIT 100`).


### Instructor Notifications (`public/instructor/notifications.php`)
- **URL:** `/instructor/notifications.php` | **File:** `public/instructor/notifications.php` | **Role Allowed:** `requireRole(['instructor'])`
- **Purpose:** Shows admin approval/rejection notifications for the logged-in instructor, allowing All/Unread filtering, Mark as read, Mark all as read, and click-to-open into `requests.php`.
- **What the user can do:** Filter All/Unread, click **Open request** or notification card, mark one or all as read.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `requireRole(['instructor'])`, `csrfCheck()`, `csrfToken()`, `getDB()`, `toLocalTime()`, `e()`.
- **Data:** Read: `notifications`, `change_requests`. Written: `notifications` (`UPDATE is_read, read_at`).
- **Request handling:** GET: `filter` (`all`/`unread`). POST actions: `read_one`, `read_all`, `open` (marks read & redirects to `instructor/requests.php?req=<id>#req-<id>`).
- **Security measures:** `requireRole(['instructor'])`, `csrfCheck()`, `user_id = $uid` guard on all queries/updates, `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from topbar bell and instructor sidebar; redirects to `instructor/requests.php`.

**Code (`public/instructor/notifications.php:21-31`):**

```php
        $nid = (int)($_POST['id'] ?? 0);
        $st = $db->prepare('SELECT change_request_id FROM notifications WHERE id = ? AND user_id = ?');
        $st->execute([$nid, $uid]);
        $reqId = (int)$st->fetchColumn();
        if ($reqId > 0) {
            $db->prepare('UPDATE notifications SET is_read = 1, read_at = ? WHERE id = ? AND user_id = ? AND is_read = 0')
               ->execute([$now, $nid, $uid]);
            header('Location: ' . BASE_URL . '/instructor/requests.php?req=' . $reqId . '#req-' . $reqId);
            exit;
        }
    }
```

Lines 21–31 handle `open` by verifying the notification belongs to `$uid`, marking it read, and redirecting to `requests.php#req-<id>`.

- **If this file were deleted:** Instructors would lose their decision notification inbox.
- **Viva questions:**
  1. *Q:* Instructor ko notification kab milti hai?  
     *A:* Sirf tab jab admin uski request approve ya reject karta hai (`approvals.php` mein).
  2. *Q:* Kya student wali notifications instructor ko dikh sakti hain?  
     *A:* Nahi, `WHERE n.user_id = ?` sirf logged-in instructor ki ID par filter karta hai.
  3. *Q:* `Mark all as read` button har waqt kyun nahi dikhta?  
     *A:* Line 69 par `if ($unread > 0)` condition hai, is liye 0 unread hone par button hide rehta hai.
- **Limits / NOT VERIFIED:** Shows latest 50 notifications (`LIMIT 50`).


#### 7.4 Student Pages

### Student Weekly Timetable (`public/student/timetable.php`)
- **URL:** `/student/timetable.php` | **File:** `public/student/timetable.php` | **Role Allowed:** `requireRole(['student'])`
- **Purpose:** Displays the student's Monday–Sunday schedule showing original slots struck through alongside approved changes (including reschedules onto new days), plus an **Enrolled courses** summary table.
- **What the user can do:** Navigate weeks (`Previous week`, `This week`, `Next week`), view original vs approved schedule and enrolled courses.
- **Functions:** *(a) Defined:* `slotText($date, $start, $end, $room, $mode)` (`timetable.php:28`). *(b) Helpers called:* `requireRole(['student'])`, `getDB()`, `fmtDate()`, `fmtTime()`, `placeText()`, `studentCourses()`, `e()`.
- **Data:** Read: `lectures`, `enrollments`, `courses`, `users`, `sections`, `change_requests`, `semesters`. Written: None.
- **Request handling:** GET: `w` (week offset clamped between `-52` and `52`).
- **Security measures:** `requireRole(['student'])`, `en.student_id = $uid`, only `cr.status = 'approved'` joined, week offset clamped, `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from student sidebar.

**Code (`public/student/timetable.php:33-47`):**

```php
$st = $db->prepare(
    "SELECT l.original_date, l.original_start, l.original_end, l.original_room, l.original_mode,
            c.code, c.name, u.full_name AS instructor, s.name AS section,
            cr.change_type, cr.proposed_date, cr.proposed_start, cr.proposed_end, cr.proposed_room,
            cr.proposed_mode, cr.is_late
     FROM lectures l
     JOIN enrollments en ON en.course_id = l.course_id AND en.section_id = l.section_id AND en.student_id = ?
     JOIN courses c ON c.id = l.course_id
     JOIN users u ON u.id = l.instructor_id
     JOIN sections s ON s.id = l.section_id
     LEFT JOIN change_requests cr ON cr.id = (
         SELECT x.id FROM change_requests x
         WHERE x.lecture_id = l.id AND x.status = 'approved'
         ORDER BY x.reviewed_at DESC, x.id DESC LIMIT 1)
     WHERE (l.original_date BETWEEN ? AND ?)
```

Lines 33–47 join `lectures` with `enrollments` for `$uid` and attach only the latest `approved` change request within the selected week.

**Code (`public/student/timetable.php:81-90`):**

```php
        if ($type === 'reschedule' && $newDate !== $r['original_date']) {
        $entries[] = array_merge($base, ['date' => $r['original_date'], 'sort' => $r['original_start'],
                                         'now' => 'Moved to ' . $now, 'badge' => $badge]);
        $entries[] = array_merge($base, ['date' => $newDate, 'sort' => $newStart,
                                         'now' => $now, 'badge' => $badge]);
    } else {
        $entries[] = array_merge($base, ['date' => $newDate, 'sort' => $newStart, 'now' => $now, 'badge' => $badge]);
    }
}

```

Lines 81–90 show both the original day (`Moved to ...`) and the new day when a lecture is rescheduled to a different date.

- **If this file were deleted:** Students could not browse their weekly schedule or enrolled courses table.
- **Viva questions:**
  1. *Q:* Kya held/past lectures `My timetable` se gayab ho jate hain?  
     *A:* Nahi, query `original_date BETWEEN ? AND ?` check karti hai; past weeks dekhne par purane lectures bhi dikhte hain.
  2. *Q:* Agar lecture kisi doosre din par reschedule ho to kitni entries banti hain?  
     *A:* Do entries: original din par `Moved to ...` aur naye din par updated slot.
  3. *Q:* Student ko pending changes yahan kyun nahi dikhte?  
     *A:* Subquery mein `WHERE x.lecture_id = l.id AND x.status = 'approved'` laga hai.
- **Limits / NOT VERIFIED:** If a lecture has multiple sequential approved changes (e.g. `mode_change` then `time_change`), `timetable.php` joins only the single latest `change_requests` row.


### Student Notifications (`public/student/notifications.php`)
- **URL:** `/student/notifications.php` | **File:** `public/student/notifications.php` | **Role Allowed:** `requireRole(['student'])`
- **Purpose:** Lists approved lecture change notifications for the logged-in student with change type and late-notice badges, supporting read tracking and click-to-open into `student/history.php`.
- **What the user can do:** Filter All/Unread, click **Open change** or card to jump to change history, mark one or all notifications as read.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `requireRole(['student'])`, `csrfCheck()`, `csrfToken()`, `getDB()`, `toLocalTime()`, `e()`.
- **Data:** Read: `notifications`, `change_requests`. Written: `notifications` (`UPDATE is_read, read_at`).
- **Request handling:** GET: `filter` (`all`/`unread`). POST actions: `read_one`, `read_all`, `open` (marks read & redirects to `student/history.php?req=<id>#req-<id>`).
- **Security measures:** `requireRole(['student'])`, `csrfCheck()`, `user_id = $uid` ownership guard, `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from topbar bell and student sidebar; redirects to `student/history.php`.

**Code (`public/student/notifications.php:21-31`):**

```php
        $nid = (int)($_POST['id'] ?? 0);
        $st = $db->prepare('SELECT change_request_id FROM notifications WHERE id = ? AND user_id = ?');
        $st->execute([$nid, $uid]);
        $reqId = (int)$st->fetchColumn();
        if ($reqId > 0) {
            $db->prepare('UPDATE notifications SET is_read = 1, read_at = ? WHERE id = ? AND user_id = ? AND is_read = 0')
               ->execute([$now, $nid, $uid]);
            header('Location: ' . BASE_URL . '/student/history.php?req=' . $reqId . '#req-' . $reqId);
            exit;
        }
    }
```

Lines 21–31 handle `open` by verifying ownership, marking the notification read, and redirecting to `history.php#req-<id>`.

- **If this file were deleted:** Students would lose their dedicated notification inbox (dashboard Recent activity still shows 5 items).
- **Viva questions:**
  1. *Q:* Student ko sirf approved changes ki notification kyun aati hai?  
     *A:* `notifications` mein student rows sirf `approvals.php` mein approval commit hone par insert hoti hain.
  2. *Q:* `! Late notice` badge kab dikhta hai?  
     *A:* Line 94 par jab `cr.is_late === 1` ho (submission time par 24-hour rule miss hua ho).
  3. *Q:* Kya purani stored notification text badalti hai agar code baad mein update ho?  
     *A:* Nahi, message string approval ke waqt `notifications.message` column mein save ho chuki hoti hai.
- **Limits / NOT VERIFIED:** Shows latest 50 notifications (`LIMIT 50`).


### Student Change History (`public/student/history.php`)
- **URL:** `/student/history.php` | **File:** `public/student/history.php` | **Role Allowed:** `requireRole(['student'])`
- **Purpose:** Displays a vertical diff + audit timeline (Requested -> Approved -> You were notified) for up to 50 approved changes in the student's enrolled courses and sections.
- **What the user can do:** Review change timeline, original vs updated slot, reason, and submission-time notice badge.
- **Functions:** *(a) Defined:* `slotLine($date, $start, $end, $room, $mode)` (`history.php:15`). *(b) Helpers called:* `requireRole(['student'])`, `getDB()`, `noticeHours()`, `placeText()`, `fmtDate()`, `fmtTime()`, `toLocalTime()`, `e()`.
- **Data:** Read: `change_requests`, `lectures`, `enrollments`, `courses`, `users`, `notifications`. Written: None.
- **Request handling:** GET: `req` (highlights matching `<section id="req-<id>" class="card mt focus">`).
- **Security measures:** `requireRole(['student'])`, `en.student_id = $uid`, `cr.status = 'approved'`, prepared statements, `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from student sidebar; target of `student/notifications.php`.

**Code (`public/student/history.php:20-34`):**

```php
$st = $db->prepare(
    "SELECT cr.id, cr.change_type, cr.proposed_date, cr.proposed_start, cr.proposed_end, cr.proposed_room,
            cr.proposed_mode, cr.reason, cr.submitted_at, cr.reviewed_at, cr.is_late,
            l.original_date, l.original_start, l.original_end, l.original_room, l.original_mode, l.original_start_at,
            c.code, c.name, u.full_name AS instructor, rv.full_name AS reviewer,
            (SELECT n.created_at FROM notifications n WHERE n.change_request_id = cr.id AND n.user_id = ? LIMIT 1) AS notified_at
     FROM change_requests cr
     JOIN lectures l ON l.id = cr.lecture_id
     JOIN enrollments en ON en.course_id = l.course_id AND en.section_id = l.section_id AND en.student_id = ?
     JOIN courses c ON c.id = l.course_id
     JOIN users u ON u.id = l.instructor_id
     LEFT JOIN users rv ON rv.id = cr.reviewed_by
     WHERE cr.status = 'approved'
     ORDER BY cr.reviewed_at DESC
     LIMIT 50"
```

Lines 20–34 select only `approved` requests matching the student's enrolled course and section.

- **If this file were deleted:** Students would lose the chronological request/approval/notification timeline view.
- **Viva questions:**
  1. *Q:* History page par `Notice provided X hours in advance` kaise calculate hota hai?  
     *A:* Line 55 par `noticeHours($c['submitted_at'], $c['original_start_at'])` submission time se hours calculate karti hai.
  2. *Q:* Kya kisi aur section ke student ko yeh change nazar aata hai?  
     *A:* Nahi, `JOIN enrollments en ON en.course_id = l.course_id AND en.section_id = l.section_id AND en.student_id = ?` section match karta hai.
  3. *Q:* `You were notified` timestamp kahan se aata hai?  
     *A:* Line 26 ki subquery `notifications.created_at` se us student ki notification ka time laati hai.
- **Limits / NOT VERIFIED:** Shows latest 50 approved changes (`LIMIT 50`).


### Student Commute Preferences (`public/student/commute.php`)
- **URL:** `/student/commute.php` | **File:** `public/student/commute.php` | **Role Allowed:** `requireRole(['student'])`
- **Purpose:** Lets students save their transport type and optional morning/return university bus times so `commute_warning.php` and `approvals.php` (`busImpact()`) can flag time clashes.
- **What the user can do:** Select transport option, optionally enter morning/return bus times (when `University bus` is chosen), and Save preferences.
- **Functions:** *(a) Defined:* None (PHP). *(b) Helpers called:* `requireRole(['student'])`, `csrfCheck()`, `csrfToken()`, `getDB()`, `isValidTime()`, `setFlash()`, `takeFlash()`, `e()`.
- **Data:** Read: `transport_settings`. Written: `transport_settings` (`INSERT ... ON DUPLICATE KEY UPDATE`).
- **Request handling:** POST: validates `transport_type` against `$types` whitelist, clears bus times if not `university_bus`, checks `isValidTime()`, enforces `bus_return > bus_departure`.
- **Security measures:** `requireRole(['student'])`, `csrfCheck()`, whitelist validation, server-side clearing of non-bus times, prepared upsert scoped to `$uid`, `e()`.
- **Connections:** Requires `auth.php`, `helpers.php`, `header.php`, `footer.php`. Linked from student sidebar and `commute_warning.php`.

**Code (`public/student/commute.php:28-37`):**

```php
    if ($type !== 'university_bus') {
        $dep = '';
        $ret = '';                       // bus times only make sense for the university bus
    }
    if ($dep !== '' && !isValidTime($dep)) $errors[] = 'Enter a valid morning bus time.';
    if ($ret !== '' && !isValidTime($ret)) $errors[] = 'Enter a valid return bus time.';
    if (!$errors && $dep !== '' && $ret !== '' && $ret <= $dep) {
        $errors[] = 'The return bus must leave after the morning bus.';
    }

```

Lines 28–36 clear bus times whenever transport is not `university_bus` and enforce that return bus is after morning bus.

**Code (`public/student/commute.php:39-46`):**

```php
        $db->prepare(
            'INSERT INTO transport_settings (user_id, transport_type, bus_departure, bus_return)
             VALUES (?, ?, ?, ?) AS new
             ON DUPLICATE KEY UPDATE transport_type = new.transport_type,
                                     bus_departure = new.bus_departure,
                                     bus_return = new.bus_return'
        )->execute([$uid, $type, $dep !== '' ? $dep : null, $ret !== '' ? $ret : null]);
        setFlash('Commute preferences saved.');
```

Lines 39–45 upsert `transport_settings` for `$uid` using MySQL 8 `AS new ON DUPLICATE KEY UPDATE`.

- **If this file were deleted:** Students could not enter or update their bus timings for commute clash warnings.
- **Viva questions:**
  1. *Q:* Agar student `University bus` se `Public transport` par switch kare to purane bus times ka kya hota hai?  
     *A:* Lines 28–31 server par `$dep` aur `$ret` ko empty/null kar deti hain taake purane bus times database mein na rahein.
  2. *Q:* Return bus time morning bus se pehle dene par kya hota hai?  
     *A:* Line 34 `$ret <= $dep` error return karta hai aur purana record safe rehta hai.
  3. *Q:* Kya NoticeDiff bus timings control karta hai?  
     *A:* Nahi, yeh sirf student ki apni entered timings ke saath advisory clash warning dikhata hai.
- **Limits / NOT VERIFIED:** MySQL `AS new` alias syntax requires MySQL 8.0.19+ (compatible with MySQL 8.4).


#### 7.5 Shared Includes (`public/includes/`)

### Auth & CSRF Library (`public/includes/auth.php`)
- **URL:** `Included by all pages` | **File:** `public/includes/auth.php` | **Role Allowed:** `Library include`
- **Purpose:** Loads `config/database.php`, defines `BASE_URL`, starts hardened PHP sessions (`HttpOnly`, `SameSite=Lax`, `use_strict_mode=1`), and exports escaping (`e`), auth (`isLoggedIn`, `requireLogin`, `requireRole`), and CSRF (`csrfToken`, `csrfCheck`) helpers.
- **What the user can do:** Not a user-facing page; provides security primitives to every page.
- **Functions:** *(a) Defined:* `e`, `isLoggedIn`, `requireLogin`, `requireRole`, `csrfToken`, `csrfCheck` (`auth.php:36-79`). *(b) Helpers called:* `loadEnv()` (from `config/database.php`).
- **Data:** Tables read: None. Tables written: None.
- **Request handling:** Reads `$_POST['csrf']` inside `csrfCheck()`; inspects `$_SERVER['SCRIPT_NAME']` for `BASE_URL` and forced password-change exemption.
- **Security measures:** Session cookie flags (`httponly`, `samesite=Lax`), `hash_equals` CSRF verification, strict role array check, `htmlspecialchars` with `ENT_QUOTES`.
- **Connections:** Requires `config/database.php`. Required by every page in `public/`.

**Code (`public/includes/auth.php:24-33`):**

```php
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,   // JavaScript cannot read the cookie
        'samesite' => 'Lax',  // limits cross-site request abuse
    ]);
    session_start();
}
```

Lines 24–33 enable strict session IDs and set `httponly` + `samesite=Lax` cookie parameters before calling `session_start()`.

**Code (`public/includes/auth.php:44-55`):**

```php
function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: ' . BASE_URL . '/auth/login.php');
        exit;
    }
    // A user with a temporary password must choose a new one before using anything else.
    $script = basename($_SERVER['SCRIPT_NAME']);
    if (!empty($_SESSION['must_change']) && $script !== 'change_password.php' && $script !== 'logout.php') {
        header('Location: ' . BASE_URL . '/auth/change_password.php');
        exit;
    }
}
```

Lines 44–55 redirect guests to login and force users with `must_change` onto `change_password.php`.

- **If this file were deleted:** The entire application would crash with fatal missing-require / undefined-function errors.
- **Viva questions:**
  1. *Q:* `session_set_cookie_params` mein `httponly` aur `samesite=Lax` ka kya faida hai?  
     *A:* `httponly` JavaScript ko session cookie padhne se rokta hai (XSS risk kam), aur `SameSite=Lax` cross-site POST requests par cookie bhejne se rokta hai.
  2. *Q:* `csrfCheck()` mein `==` ki bajaye `hash_equals()` kyun use hota hai?  
     *A:* Timing attacks se bachne ke liye `hash_equals()` constant-time string comparison karta hai.
  3. *Q:* `e()` function har output par kyun lagate hain?  
     *A:* `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` HTML special characters ko escape karke XSS execution rokta hai.
- **Limits / NOT VERIFIED:** Directly requesting `/includes/auth.php` over HTTP executes its top-level session setup silently with empty output.


### Shared Helpers (`public/includes/helpers.php`)
- **URL:** `Included by pages` | **File:** `public/includes/helpers.php` | **Role Allowed:** `Library include`
- **Purpose:** Provides Pakistan-timezone date/time conversion (`appNow`, `toLocalTime`, `localToUtc`), formatting, validation, flash messages, SVG icons/logo, `placeText()`, effective timetable conflict logic, `freeWindows()`, `studentCourses()`, and `busImpact()`.
- **What the user can do:** Not a user-facing page; supplies shared functions to pages.
- **Functions:** *(a) Defined:* 20 helpers (`appNow` through `busImpact`, lines 4–288) plus constants `DAY_START='08:00'`, `DAY_END='18:00'`. *(b) Helpers called:* Calls `fmtDate`, `fmtTime`, `effectiveSlots` internally.
- **Data:** Read: `lectures`, `courses`, `sections`, `users`, `change_requests`, `enrollments`, `semesters`, `transport_settings`. Written: None.
- **Request handling:** No direct HTTP request handling.
- **Security measures:** Prepared statements in `effectiveSlots`, `studentCourses`, `busImpact`; strict regex/DateTime validation in `isValidDate`/`isValidTime`.
- **Connections:** Required by almost every page under `public/` (except `login.php`, `logout.php`, `auth_panel.php`, `footer.php`).

**Code (`public/includes/helpers.php:95-106`):**

```php
function localToUtc($date, $time) {
    $d = new DateTime($date . ' ' . $time, new DateTimeZone(APP_TIMEZONE));
    $d->setTimezone(new DateTimeZone('UTC'));
    return $d->format('Y-m-d H:i:s');
}


// Display text for where a lecture is held (online lectures never show a room).
function placeText($room, $mode) {
    return $mode === 'online' ? 'Online' : (string)$room;
}

```

Lines 95–106 convert Pakistan wall-clock dates/times to UTC for DB storage (`localToUtc`) and ensure online lectures always display `'Online'` (`placeText`).

**Code (`public/includes/helpers.php:159-172`):**

```php
function slotConflicts(PDO $db, $sectionId, $date, $start, $end, $excludeLectureId = 0) {
    $start = substr($start, 0, 5);
    $end   = substr($end, 0, 5);
    $out = [];
    foreach (effectiveSlots($db, $date, $date, (int)$sectionId) as $s) {
        if ($s['lecture_id'] === (int)$excludeLectureId) {
            continue;
        }
        if ($start < $s['end'] && $end > $s['start']) {
            $out[] = $s;
        }
    }
    return $out;
}
```

Lines 159–172 check interval overlap (`$start < $s['end'] && $end > $s['start']`) against `effectiveSlots()` while excluding the lecture being edited.

- **If this file were deleted:** Almost every page in `public/` would fail with fatal undefined-function errors.
- **Viva questions:**
  1. *Q:* Database mein UTC aur UI mein Pakistan time kyun use karte hain?  
     *A:* UTC timezone DST/server-offset bugs se bachata hai aur `toLocalTime()` display par `Asia/Karachi` mein convert karta hai.
  2. *Q:* `slotConflicts()` overlap kaise detect karta hai?  
     *A:* Do intervals tab overlap karte hain jab `newStart < existingEnd` aur `newEnd > existingStart` dono true hon.
  3. *Q:* Is file mein function ka naam `localTime` kyun nahi rakha gaya?  
     *A:* PHP mein function names case-insensitive hote hain aur `localtime()` PHP ka built-in function hai, is liye clash hota.
- **Limits / NOT VERIFIED:** Contains no standalone output or auth check if hit directly.


### Layout Header (`public/includes/header.php`)
- **URL:** `Included by UI pages` | **File:** `public/includes/header.php` | **Role Allowed:** `Partial include`
- **Purpose:** Selects layout mode (`public`, `auth`, or `app`), builds role-specific sidebar menus, queries unread notification count for the topbar bell, and outputs HTML `<head>` + navigation shell.
- **What the user can do:** Provides sidebar links, topbar notification bell, user menu (Change password / Log out), and mobile menu toggle.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `isLoggedIn()`, `getDB()`, `csrfToken()`, `logoMark()`, `icon()`, `e()`.
- **Data:** Read: `notifications` (unread count for `app` layout). Written: None.
- **Request handling:** Inspects `$_SERVER['SCRIPT_NAME']` to highlight active sidebar links and cache-bust CSS via `filemtime()`.
- **Security measures:** Role-filtered `$menus[$_SESSION['role']]`, CSRF token inside logout forms, `e()` escaping.
- **Connections:** Requires `auth.php`, `helpers.php`. Required by all HTML UI pages.

**Code (`public/includes/header.php:39-53`):**

```php
        'admin' => [
            ['Overview', 'home.php', 'home'],
            ['User management', 'admin/users.php', 'users'],
            ['Courses & enrollments', 'admin/setup.php', 'book'],
            ['Enroll students', 'admin/enroll.php', 'users'],
            ['Timetable management', 'admin/lectures.php', 'calendar'],
            ['Change approvals', 'admin/approvals.php', 'check'],
               ['Section schedules', 'admin/sections.php', 'file'],
               ['Audit history', 'admin/audit.php', 'shield'],
               ['Notifications', 'admin/notifications.php', 'bell'],
        ],
    ];
    
    $sidebar = $menus[$_SESSION['role']] ?? [];
    $s = getDB()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
```

Lines 39–53 define the admin sidebar array (including `Enroll students` at line 43) and query the unread notification badge count.

- **If this file were deleted:** Every page's `<head>`, CSS, sidebar, and topbar would break.
- **Viva questions:**
  1. *Q:* CSS URLs mein `?v=<?= @filemtime(...) ?>` kyun laga hai?  
     *A:* Cache-busting ke liye taake CSS edit hone par browser purana cached CSS use na kare.
  2. *Q:* Sidebar links role ke hisaab se kaise change hote hain?  
     *A:* `$menus[$_SESSION['role']]` array session role ke mutabiq sirf us role ke links render karta hai.
  3. *Q:* Kya sidebar se link hide karne se security complete ho jati hai?  
     *A:* Nahi, real security har page ke top par `requireRole([...])` enforce karta hai.
- **Limits / NOT VERIFIED:** If `header.php` itself were requested directly over HTTP, `$_SESSION['role']` would be undefined when logged out (`$layout = 'public'`).


### Layout Footer (`public/includes/footer.php`)
- **URL:** `Included by UI pages` | **File:** `public/includes/footer.php` | **Role Allowed:** `Partial include`
- **Purpose:** Closes `<main>` / `.app-shell`, prints either the public or app footer, and loads `assets/js/validation.js` and `assets/js/nav.js` with `filemtime` cache-busting.
- **What the user can do:** Provides public Explore/Account footer links (`Log in` only) and closing layout markup.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `logoMark()`, `e()` (Wait: `footer.php` uses `BASE_URL` and `date('Y')`, no `e()` needed on constants).
- **Data:** Tables read: None. Tables written: None.
- **Request handling:** Uses `$layout` variable set by `header.php`.
- **Security measures:** No user input printed.
- **Connections:** Included by all HTML UI pages; loads `validation.js` and `nav.js`.

**Code (`public/includes/footer.php:25-39`):**

```php
    </div>
  </div>
  <div class="pf-bottom">&copy; <?= date('Y') ?> NoticeDiff. A university project.</div>
</footer>
<?php elseif ($layout === 'app'): ?>
    <footer class="app-footer">
      <span>&copy; <?= date('Y') ?> NoticeDiff</span>
      <span>Every Change. Clearly Communicated.</span>
    </footer>
  </div>
</div>
<?php endif; ?>
<script src="<?= BASE_URL ?>/assets/js/validation.js?v=<?= @filemtime(__DIR__ . '/../assets/js/validation.js') ?: 1 ?>"></script>
<script src="<?= BASE_URL ?>/assets/js/nav.js?v=<?= @filemtime(__DIR__ . '/../assets/js/nav.js') ?: 1 ?>"></script>
</body>
```

Lines 20–27 render the public Account footer (`Log in` only), lines 30–36 close the app shell, and lines 38–39 load the two JS files.

- **If this file were deleted:** Every HTML page would miss closing tags, footers, and `nav.js` / `validation.js`.
- **Viva questions:**
  1. *Q:* Public footer mein Sign up link kyun nahi hai?  
     *A:* Task A mein public registration remove kar di gayi, is liye sirf `Log in` link rakha gaya hai.
  2. *Q:* `nav.js` aur `validation.js` har page ke footer mein kyun load hote hain?  
     *A:* Sidebar toggle, mobile drawer, clickable notifications, aur password show/hide toggle har layout par work karte hain.
  3. *Q:* App layout aur public layout mein footer kaise badalta hai?  
     *A:* `$layout === 'public'` par `pub-footer` aur `$layout === 'app'` par compact `app-footer` render hota hai.
- **Limits / NOT VERIFIED:** Static closing markup only.


### Auth Hero Panel (`public/includes/auth_panel.php`)
- **URL:** `Included by login.php` | **File:** `public/includes/auth_panel.php` | **Role Allowed:** `Partial include`
- **Purpose:** Renders the left-hand dark-green hero column on the login screen containing brand logo, tagline, back-to-website link, and a static example notice diff card.
- **What the user can do:** Click **NoticeDiff** or **Back to website** to return to `/`.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `logoMark()`.
- **Data:** Tables read: None. Tables written: None.
- **Request handling:** None.
- **Security measures:** Static HTML only; no DB queries or user input.
- **Connections:** Required by `public/auth/login.php`; links to `/`.

**Code (`public/includes/auth_panel.php:1-12`):**

```php
<aside class="auth-hero">
  <div class="hero-top">
    <a class="brand" href="<?= BASE_URL ?>/"><?= logoMark() ?><span>NoticeDiff</span></a>
    <a class="back-link" href="<?= BASE_URL ?>/">&larr; Back to website</a>
  </div>
  <div>
    <h2>Every Change. Clearly Communicated.</h2>
    <p>See every lecture change, the reason behind it, and whether you were told in time.</p>
  </div>
  <div class="diff" role="img" aria-label="Example notice: Tuesday lecture cancelled with 26 hours notice">
    <p class="diff-tag">Example notice (not real data)</p>
    <p class="diff-title">Automata Theory</p>
```

Lines 1–12 output the brand header, back link, tagline, and start the example notice card.

- **If this file were deleted:** `login.php` would fail with a fatal include error.
- **Viva questions:**
  1. *Q:* Left panel par dikhne wala notice real database data kyun nahi hai?  
     *A:* Login page public hota hai, is liye kisi real course ya teacher ka data dikhane ki bajaye ek static example notice dikhaya jata hai.
  2. *Q:* Yeh code seedha `login.php` mein kyun nahi likha?  
     *A:* Shared partial `auth_panel.php` mein rakhne se `login.php` clean aur readable rehta hai.
  3. *Q:* Is file ko alag karne se layout kaise control hota hai?  
     *A:* `login.php` `$bodyClass = 'auth-page'` set karta hai jo CSS `.auth` two-column grid activate karta hai.
- **Limits / NOT VERIFIED:** No access control needed because it contains only static example HTML.


### Staff Dashboard Partial (`public/includes/dashboard_staff.php`)
- **URL:** `Included by home.php` | **File:** `public/includes/dashboard_staff.php` | **Role Allowed:** `Included by home.php after requireLogin() (`admin` or `instructor`)`
- **Purpose:** Renders the Overview dashboard for administrators (6 KPI counts, top 5 pending requests, quick links) and instructors (3 KPI counts, next 5 upcoming lectures with 24-hour deadlines).
- **What the user can do:** Admin: open `approvals.php`, `users.php`, `setup.php`, `lectures.php`. Instructor: open `request.php` and check 24h deadlines.
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `getDB()`, `icon()`, `toLocalTime()`, `fmtDate()`, `fmtTime()`, `e()`.
- **Data:** Read: `users`, `courses`, `change_requests`, `lectures`. Written: None.
- **Request handling:** Uses `$role` and `$uid` from `public/home.php`.
- **Security measures:** Prepared statements for instructor queries; `e()` on all output.
- **Connections:** Included by `public/home.php`; links to admin and instructor pages.

**Code (`public/includes/dashboard_staff.php:17-31`):**

```php
  $students    = $count("SELECT COUNT(*) FROM users WHERE role = 'student' AND is_active = 1");
  $instructors = $count("SELECT COUNT(*) FROM users WHERE role = 'instructor' AND is_active = 1");
  $courses     = $count('SELECT COUNT(*) FROM courses');
  $pendingN    = $count("SELECT COUNT(*) FROM change_requests WHERE status = 'pending'");
  $approvedN   = $count("SELECT COUNT(*) FROM change_requests WHERE status = 'approved'");
  $lateN       = $count('SELECT COUNT(*) FROM change_requests WHERE is_late = 1');
  $pending = $db->query(
      "SELECT cr.change_type, cr.is_late, cr.submitted_at, c.code, u.full_name AS instructor
       FROM change_requests cr
       JOIN lectures l ON l.id = cr.lecture_id
       JOIN courses c ON c.id = l.course_id
       JOIN users u ON u.id = cr.requested_by
       WHERE cr.status = 'pending'
       ORDER BY cr.is_late DESC, cr.submitted_at LIMIT 5"
  )->fetchAll();
```

Lines 17–31 gather admin KPI counts (`users`, `courses`, `change_requests`) and the top 5 pending requests ordered by `is_late DESC, submitted_at`.

- **If this file were deleted:** Admins and instructors logging into `/home.php` would hit a fatal include error.
- **Viva questions:**
  1. *Q:* Instructor dashboard par har lecture ke saath 24-hour deadline kaise nikalte hain?  
     *A:* Line 107 par `original_start_at` (UTC) se `-24 hours` minus karke `toLocalTime()` se Pakistan time mein dikhaya jata hai.
  2. *Q:* Admin dashboard par `Waiting for review` mein late requests pehle kyun aati hain?  
     *A:* `ORDER BY cr.is_late DESC, cr.submitted_at` ki wajah se late/urgent requests top par aati hain.
  3. *Q:* Agar koi is file ko seedha `/includes/dashboard_staff.php` URL se khole to kya hoga?  
     *A:* Is file ke top par `requireLogin()` nahi hai, is liye PHP undefined `$role` warning ke saath else branch chalane ki koshish karegi — yeh ek known gap hai.
- **Limits / NOT VERIFIED:** Lacks a direct-access guard (`if (!defined(...)`) or `requireRole()` at top if requested directly at `/includes/dashboard_staff.php`.


### Student Commute Warning Partial (`public/includes/commute_warning.php`)
- **URL:** `Included by home.php` | **File:** `public/includes/commute_warning.php` | **Role Allowed:** `Included by home.php for `student``
- **Purpose:** Checks the student's latest approved upcoming lecture changes (`cancellation`, `reschedule`, `time_change`, `mode_change`) against their saved `transport_settings` and warns if a new time clashes with their morning or return bus.
- **What the user can do:** View schedule impact bullets and conflict alerts, or click **Add your bus times** (`student/commute.php`).
- **Functions:** *(a) Defined:* None. *(b) Helpers called:* `getDB()`, `fmtDate()`, `fmtTime()`, `e()`.
- **Data:** Read: `transport_settings`, `change_requests`, `lectures`, `enrollments`, `courses`. Written: None.
- **Request handling:** Uses `$uid` and `$today` from `public/home.php`.
- **Security measures:** Prepared statements scoped to `$uid`; `e()` escaping.
- **Connections:** Included by `public/home.php`; links to `/student/commute.php`.

**Code (`public/includes/commute_warning.php:41-50`):**

```php
        if ($tr['transport_type'] === 'university_bus') {
            if ($tr['bus_return'] && $end > $tr['bus_return']) {
                $conflicts[] = 'Possible conflict: the lecture ends at ' . fmtTime($end) . ', after your return bus at ' . fmtTime($tr['bus_return']) . '.';
            }
            if ($tr['bus_departure'] && $start < $tr['bus_departure']) {
                $conflicts[] = 'Possible conflict: the lecture starts at ' . fmtTime($start) . ', before your morning bus departs at ' . fmtTime($tr['bus_departure']) . '.';
            }
        }
    }
    $impacts[] = ['text' => $text, 'conflicts' => $conflicts];
```

Lines 41–50 compare `university_bus` departure/return times against the changed lecture's start/end times and build conflict warnings.

- **If this file were deleted:** Students would not see commute impact warnings on `/home.php`.
- **Viva questions:**
  1. *Q:* Sirf `cancellation`, `reschedule`, `time_change` aur `mode_change` kyun check hote hain?  
     *A:* Kyunki `room_change` se student ke campus aane ya jaane ke waqt par farq nahi padta.
  2. *Q:* Agar student ne bus times enter na kiye hon to kya hota hai?  
     *A:* Line 65–67 usay `/student/commute.php` par bus times add karne ka link dikha deti hai.
  3. *Q:* Kya pending request par commute warning dikhti hai?  
     *A:* Nahi, `WHERE cr.status = 'approved'` sirf approved changes par warning banata hai.
- **Limits / NOT VERIFIED:** Lacks a direct-access guard if requested directly at `/includes/commute_warning.php`.


---

## 8. Business Rules Enforcement Map

| Business Rule | Where Enforced (Exact File & Line) | Notes |
|---|---|---|
| **24-hour rule measured at submission only** (`deadline_at` = earlier of original start and new start minus 24h; `is_late` never overwritten later) | `public/instructor/request.php:59-60,126-129,165-166`; `public/admin/approvals.php:258-261` | Approval leaves `deadline_at` and `is_late` untouched and computes notice hours from `submitted_at`. |
| **Late request (< 24h) can only be a cancellation + >=10 char explanation** | `public/instructor/request.php:134-137,150-152` (plus bulk skips `<24h` at `L91-94`) | JS disables other types as convenience (`L638-643`); server always enforces. |
| **New start time must be in the future; original lecture not started** | `public/instructor/request.php:61,82,123`; `public/admin/approvals.php:26,75` | Enforced on both submission and approval. |
| **One pending request per lecture; instructor owns lecture** | `public/instructor/request.php:46,64-68` | Checked on server before insert. |
| **Section free-slot check (`slotConflicts`)** | `public/includes/helpers.php:159`; `public/instructor/request.php:142`; `public/admin/approvals.php:29`; `public/admin/lectures.php:98,220` | Excludes the lecture being modified (`$excludeLectureId`). |
| **Approval runs in one transaction with `SELECT ... FOR UPDATE`** | `public/admin/approvals.php:64-80,200-215` | Prevents double-approval race conditions. |
| **Students see ONLY approved changes for enrolled course+section** | `public/home.php:58-62`; `public/student/timetable.php:39,45`; `public/student/history.php:27-33`; `public/admin/approvals.php:142,287` | Pending/rejected never leak to students. |
| **Online lectures need no room (`'Online'` stored; `placeText()`)** | `public/admin/lectures.php:35-36`; `public/instructor/request.php:210-228`; `public/includes/helpers.php:103` | `room_change` refused for effectively online lectures. |
| **No public signup; admin creates accounts with `must_change_password = 1`** | `public/admin/users.php:31`; `public/includes/auth.php:51`; `public/auth/login.php:31` | `register.php` removed in Task A. |
| **Whole-semester section enrollment (1 section per semester per student)** | `public/admin/enroll.php:111-125`; `public/admin/setup.php:76-100` | Derived from `enrollments` (`DISTINCT student_id, section_id`). |
| **Advisory commute & bus impact checks** | `public/student/commute.php:34`; `public/includes/commute_warning.php:41`; `public/includes/helpers.php:257`; `public/admin/approvals.php` | Advisory only; never blocks approval. |
| **`additional` change type** | `database/schema.sql:75` | **NOT IMPLEMENTED** in UI request forms (`request.php` supports 5 types). |

---

## 9. Security Summary & Known Gaps

- **Password Hashing:** Uses PHP `password_hash(..., PASSWORD_DEFAULT)` (`users.php`, `change_password.php`, CLI tools) and `password_verify()` (`login.php:26`, `change_password.php:23`).
- **Session Hardening:** `ini_set('session.use_strict_mode', '1')`, `httponly => true`, `samesite => 'Lax'` (`auth.php:25-31`), plus `session_regenerate_id(true)` on login (`login.php:27`) and password change (`change_password.php:40`).
- **CSRF Protection:** 32-byte random hex token (`csrfToken()`) verified via `hash_equals()` (`csrfCheck()`) on all 13 POST endpoints (including `logout.php`).
- **XSS Prevention:** Every HTML output goes through `e()` (`htmlspecialchars(..., ENT_QUOTES, 'UTF-8')`), and `request.php` builds AJAX slot DOM with `textContent` instead of `innerHTML`.
- **SQL Injection Prevention:** All queries with dynamic inputs use PDO prepared statements (`ATTR_EMULATE_PREPARES => false`); filter tabs (`audit.php`, `requests.php`) and roles (`users.php`) use strict whitelists.
- **File Protection:** `.env` and `config/database.php` and `database/` sit outside `public/` (`SECRETS_FILE` is read only by `www-data`).
- **What is NOT protected (Honest Gaps):**
  1. **No brute-force rate limiting or lockout** on `public/auth/login.php`.
  2. **Direct HTTP requests to `public/includes/*.php`:** Partials (`dashboard_staff.php`, `commute_warning.php`) assume variables from `home.php` and have no standalone guard against direct HTTP access under `/includes/`.
  3. **No HTTPS (`secure => true` cookie flag not set):** Local dev runs over plain HTTP (`http://new.dev.local`).
  4. **Disabled accounts:** Disabling a user (`users.php`) blocks future logins; any active session in another browser persists until logout/expiry.

---

## 10. Testing Guide (`docs/testing-checklist.md`)

| Checklist IDs | Area | Page(s) Exercised | How to Verify |
|---|---|---|---|
| `1–6` | Access Control (RBAC) | `home.php`, `admin/users.php`, `instructor/request.php`, `admin/approvals.php`, `student/timetable.php` | Test logged-out redirects and cross-role HTTP 403 in separate browsers. |
| `7–12` | Authentication & Forced Password Change | `admin/users.php`, `auth/login.php`, `auth/change_password.php`, `auth/logout.php` | Create user, verify redirect to `change_password.php`, verify `/auth/register.php` returns 404. |
| `13–17` | 24-Hour Submission Rule | `instructor/request.php`, `admin/approvals.php` | Test >=24h (`is_late=0`), <24h non-cancellation refusal, <24h cancellation with justification (`is_late=1`), and approval after deadline keeps `is_late=0`. |
| `18–25` | Approval & Notifications | `admin/approvals.php`, `student/notifications.php`, `admin/notifications.php`, `home.php` | Verify pending hidden from students, single & bulk approvals, click-to-open notifications, two-tab `FOR UPDATE` conflict handling. |
| `26–29` | History & Trigger Integrity | `student/timetable.php`, `student/history.php`, MySQL CLI | Verify struck-through original slot, timeline, and MySQL trigger blocking `UPDATE`/`DELETE` on `change_history`. |
| `30–33` | Security | `auth/login.php`, `admin/users.php`, `config/database.php` | SQLi string fails, `<script>` escaped by `e()`, missing CSRF returns HTTP 400, `/config/database.php` unreachable. |
| `C1–C8` | Commute Preferences | `student/commute.php`, `home.php`, `admin/approvals.php` | Save bus times, validate return > departure, verify non-bus clears times, inspect conflict alerts. |
| `O1–O4, R1–R3, F1–F2` | Online, Weekly Batches, Free Slots | `admin/lectures.php`, `instructor/request.php`, `instructor/free_slots.php` | Test room optional when online, 16-week Mon/Wed batch Preview+Confirm+PRG, and 403 on another instructor's `lecture_id`. |
| `E1–E7` | Bulk Section Enrollment | `admin/enroll.php`, `admin/setup.php` | Test 3-course section bulk enrol, re-run idempotency, cross-section refusal, 4th-course auto-enrol, Repair, Remove. |

---

## 11. Known Limits, Future Work & Development History

### Known Limits & Unbuilt Items
- No email/SMS notifications (in-app notifications only).
- `additional` (extra lecture) change type exists in `schema.sql` ENUM but not in `instructor/request.php`.
- No profile/settings page, calendar `.ics` export, or automated lecture status transition to `completed`.
- Batch-created weekly lectures have no UI delete button yet (though safe to delete in DB before requests exist because they have no `change_history` rows).
- No login attempt throttling and no `public/includes/` direct-access block.

### What Changed During Development (`git log --oneline`)

- `ebc6a78 Fix login page brand/preview contrast and style login form as card matching home theme`
- `ec68e40 Allow admin to approve or reject whole-semester mode change batches at once`
- `6e83ee7 Show effective room and mode on instructor lectures, courses, and dashboards`
- `3f2fbf7 Allow instructor to request mode change for all upcoming lectures of a course`
- `50c9c51 Show enrolled courses on student dashboard and timetable`
- `c5182a9 Task G: add bulk semester section enrollment, roster repair, and course auto-enrol`
- `3f0d095 Task F: add CLI seed script and example file for instructors and courses`
- `bf27254 Add standard background-clip property for .brand span`
- `01bc97d Open linked request when clicking a notification`
- `307ddf0 Task E: measure 24-hour notice at submission only and update docs`
- `0cfb92c Task D: add free_slots endpoint and display section busy/free windows on request form`
- `206dc2e Task C: add recurring weekly semester lecture generator with preview and conflict check`
- `d031947 Task B: handle online lectures without room and unify display via placeText`
- `71001de Task A: remove public signup and require password change for new accounts`
- `a6ebb58 Readme.md is updated`
- `5c82016 Transport check for admin: bus users and clashes per request`
- `657e3c5 Add test data reset script`
- `ec9afa8 Password reset by admin with forced change, change password page, recovery script`
- `d8cf4cd Remove unused empty folders and old includes copy`
- `b99113d Section schedules, free-slot checks, admin notifications, emergency cancel-only rule, admin 24-hour rule`
- `a70b4a6 Stricter 24-hour rule: notice measured against the earlier of original and new start`
- `6361119 Remove unbuilt sidebar items, add instructor My courses page, update README`
- `d17d6df Instructor notifications, request history and lectures pages`
- `357a0b3 Update README`
- `2a4e327 docs updated`
- `6e10199 Audit report, create users, role and status management`
- `92b575f Remove unused empty config1 folder`
- `1e43025 Commute preferences and schedule-impact warnings`
- `3fce5c9 Docs, sidebar links, same-day reschedule fix`
- `0cad13d Docs, sidebar links, same-day reschedule fix`
- `fd26f80 Docs, sidebar links, same-day reschedule fix`
- `32f72a5 Student weekly timetable, live admin and instructor dashboards`
- `9f9ee67 Student notifications page and change history`
- `4381aae Admin approval workflow with student notifications and history`
- `b1e9d25 Admin timetable setup and instructor change requests with 24-hour rule`
- `49a3f19 database`
- `2642c13 Admin-only user management page (RBAC)`
- `4e50392 Add application pages, includes and assets`
- `5bc3687 Added includes folder`
- `5773506 Add database configuration and schema`
- `3bfa302 Initialize NoticeDiff repository`

---

## 12. Appendix: 30-Question Viva Sheet & Glossary

### 30 Viva Questions (Short Answers in Roman Urdu)
1. **NoticeDiff ka main objective kya hai?**  
   Lecture changes ko track karna, admin approval ke baad enrolled students ko in-app notify karna, aur original timetable ke saath 24-hour notice record rakhna.
2. **Database files aur `config/database.php` `public/` se bahar kyun hain?**  
   Apache sirf `public/` serve karta hai, is liye bahar rakhne se `.env` loader aur CLI scripts browser se directly access nahi ho saktay.
3. **Database mein time UTC mein aur UI mein Pakistan time mein kyun hai?**  
   UTC timezone consistent rehta hai aur `toLocalTime()` display par `Asia/Karachi` mein convert karke dikhata hai.
4. **Har page par `requireRole()` sabse pehle kyun call hota hai?**  
   Taake koi SQL query run hone ya HTML output hone se pehle unauthorized user ko `403 Access denied` ya login redirect mil jaye.
5. **Login par `session_regenerate_id(true)` kyun call hota hai?**  
   Session fixation attack se bachne ke liye login aur password change par purana session ID replace kar diya jata hai.
6. **CSRF attack kya hai aur app isay kaise rokti hai?**  
   External site se user ke browser ke zariye fake POST request bhejna; har POST form mein `csrfToken()` hota hai jo `csrfCheck()` mein `hash_equals()` se verify hota hai.
7. **XSS attack kya hai aur `e()` function kya karta hai?**  
   HTML/JS inject karna; `e()` `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` use karke har printed value ko plain text bana deta hai.
8. **SQL injection se kaise bachao kiya gaya hai?**  
   Har dynamic SQL query PDO prepared statements (`prepare()` + `execute()`) use karti hai aur emulated prepares off hain.
9. **Dynamic filter tabs (`audit.php`, `requests.php`) mein injection kaise rukti hai?**  
   `?f=` parameter ko fixed `$filters` whitelist array ki key se match kiya jata hai, user input kabhi SQL string mein nahi jata.
10. **Public signup kyun khatam kiya gaya?**  
    University setup mein accounts sirf admin `admin/users.php` se create karta hai aur `must_change_password = 1` set karta hai.
11. **`change_history` table update ya delete kyun nahi ho sakti?**  
    `schema.sql` mein `BEFORE UPDATE` aur `BEFORE DELETE` triggers `SIGNAL SQLSTATE '45000'` throw karke audit trail ko read-only rakhte hain.
12. **Original lecture details (`original_*`) kabhi update kyun nahi hoti?**  
    Official timetable ka record intact rakhne ke liye changes hamesha `change_requests` mein rehte hain aur student UI dono side-by-side dikhata hai.
13. **24-hour rule submission par check hota hai ya approval par?**  
    Sirf submission par: `deadline_at` aur `is_late` ek dafa submit ke waqt set hote hain aur admin approval unhein change nahi karta.
14. **Reschedule ya time change mein deadline kis waqt se nikalti hai?**  
    Original start aur proposed new start mein se jo waqt pehle aaye, usse 24 ghante pehle deadline hoti hai.
15. **24 ghante se kam notice par sirf cancellation kyun allow hai?**  
    Short notice par students ka naya time fix nahi ho sakta, is liye sirf emergency cancellation (10+ characters explanation ke saath) allow hai.
16. **Approval mein `SELECT ... FOR UPDATE` ka kya kaam hai?**  
    Do admins ke ek saath ek hi request decide karne par race condition rokne ke liye database row ko transaction ke andar lock karta hai.
17. **Online lectures ke liye room kyun zaroori nahi aur `placeText()` kya karta hai?**  
    Online class ka physical room nahi hota; `original_room` mein `'Online'` save hota hai aur `placeText()` mode `'online'` dekh kar hamesha `'Online'` print karta hai.
18. **`effectiveSlots()` function kya return karta hai?**  
    Cancelled lectures exclude karke har lecture ka real date, start, end, room aur mode return karta hai (approved changes apply karke).
19. **`instructor/request.php` mein `effective_mode` aur `effective_room` kyun query hote hain?**  
    Kyunki `mode_change` `lectures.status` nahi badalta, is liye naye request ki validation latest approved mode aur room par honi chahiye.
20. **Weekly batch lectures (`admin/lectures.php`) 2 steps mein kyun hain aur history rows kyun nahi daalte?**  
    Preview conflicts dikhata hai aur Confirm all-or-nothing save karta hai; batch ke liye `change_history` na daalne se ghalat batch ko undo karna possible rehta hai.
21. **Instructor `free_slots.php` mein doosre instructors ke naam kyun hide kiye gaye hain?**  
    Privacy ke liye section ke busy slots mein sirf course code aur time return hota hai, aur ownership check doosre instructor ka lecture access block karta hai.
22. **Student ka semester-section kis table mein store hota hai aur alag table kyun nahi hai?**  
    Alag `section_members` table nahi hai; student ka section `enrollments JOIN courses` se derive hota hai taake data mismatch na ho.
23. **`admin/enroll.php` mein ek hi student do sections mein kyun nahi ja sakta?**  
    Ek semester mein student sirf ek section ka part hota hai; doosre section mein maujood student ko refuse karke naam dikhaya jata hai.
24. **Naya course add karne par `setup.php` existing students ko kaise enroll karta hai?**  
    Same transaction mein `enrollments` se us semester ke students ka section nikaal kar unhein naye course mein automatically insert karta hai.
25. **Post/Redirect/Get (PRG) pattern kyun use kiya gaya hai?**  
    POST submit ke baad `header('Location: ...')` aur `exit` karne se browser refresh par form dobara submit (duplicate insert) nahi hota.
26. **Notification click karne par request kaise open hoti hai?**  
    POST `action=open` ownership verify karke notification read mark karta hai aur `change_request_id` ke mutabiq relevant page par `#req-<id>` highlight ke saath redirect karta hai.
27. **Whole-semester mode change mein admin ko har lecture alag approve kyun nahi karna padta?**  
    `approvals.php` matching pending `mode_change` requests ko group karke ek click mein bulk approve/reject aur ek summary notification bhejta hai.
28. **Student commute warnings (`busImpact` / `commute_warning.php`) kya karti hain?**  
    Student ki entered bus timings ko lecture ke naye start/end times se compare karke advisory clash warning dikhati hain.
29. **`seed_instructors_courses.php` default mein dry-run kyun chalta hai?**  
    Taake database mein likhne se pehle validation, semester existence aur course conflicts preview ho sakein; `--apply` par ek transaction mein insert hota hai.
30. **Project mein koi framework ya external library kyun nahi hai?**  
    Plain PHP 8.5, PDO, HTML, CSS aur vanilla JS use ki gayi hai taake viva mein har line bina framework magic ke samjhayi ja sake.

### Technical Glossary
- **Session:** Server-side state keyed by a random cookie (`PHPSESSID`) that keeps a user logged in across requests.
- **CSRF (Cross-Site Request Forgery):** Attack where a third-party site tricks a logged-in browser into submitting an unwanted POST; prevented via per-session random token + `hash_equals()`.
- **XSS (Cross-Site Scripting):** Injecting executable `<script>`/HTML into rendered pages; prevented by escaping every output with `e()` and using `textContent` in JS.
- **PDO (PHP Data Objects):** PHP database abstraction used here with native prepared statements (`ATTR_EMULATE_PREPARES => false`) to prevent SQL injection.
- **Transaction:** All-or-nothing DB unit (`beginTransaction()` / `commit()` / `rollBack()`) ensuring multi-table updates succeed together or revert completely.
- **`SELECT ... FOR UPDATE`:** InnoDB row-level write lock held inside a transaction until commit/rollback to stop concurrent edits on the same row.
- **Trigger:** Database-stored procedural rule firing automatically (`BEFORE UPDATE`/`DELETE`) to enforce append-only `change_history`.
- **UTC:** Coordinated Universal Time used for all DB timestamps (`SET time_zone = '+00:00'`), converted to `Asia/Karachi` only on display.
- **RBAC (Role-Based Access Control):** Server-enforced permissions (`requireRole(['admin'|'instructor'|'student'])`) checked before any query or output.
- **Foreign Key:** Referential integrity constraint linking child rows (e.g. `enrollments.course_id`) to parent primary keys (`courses.id`).
