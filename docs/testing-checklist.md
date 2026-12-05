# Testing checklist

Record Pass or Fail and the date for each row.

## Access control

| # | Scenario | Expected | Result |
|---|---|---|---|
| 1 | Logged out, open `/home.php` | Redirected to login | |
| 2 | Logged out, open `/admin/users.php` | Redirected to login | |
| 3 | Student opens `/admin/users.php` | 403 Access denied, no user data | |
| 4 | Student opens `/instructor/request.php` | 403 Access denied | |
| 5 | Instructor opens `/admin/approvals.php` | 403 Access denied | |
| 6 | Admin opens `/student/timetable.php` | 403 Access denied | |

## Authentication

| # | Scenario | Expected | Result |
|---|---|---|---|
| 7 | Admin creates a student account on User management | Account created (`must_change_password = 1`), reminder shown to give temporary password privately | |
| 8 | Admin creates an account with an existing email | "Already registered" message | |
| 9 | New user logs in with temporary password | Forced to `/auth/change_password.php` before accessing dashboard | |
| 9a | Open `/auth/register.php` in the browser | 404 Not Found (public signup disabled) | |
| 10 | Log in with a wrong password | One generic error message | |
| 11 | Log out, press Back | Protected page is not shown | |
| 12 | Password column in the database | Starts with `$2y$` | |

## 24-hour rule

| # | Scenario | Expected | Result |
|---|---|---|---|
| 13 | Request for a lecture more than 24 hours away | Saved, `is_late = 0` | |
| 14 | Request for a lecture under 24 hours away, no emergency text | Rejected with a message | |
| 15 | Late request (under 24h) as a non-cancellation | Rejected; only cancellations allowed when late | |
| 15a | Late cancellation with an emergency explanation (10+ chars) | Saved, `is_late = 1` | |
| 15b | On-time pending request approved after `deadline_at` passes | Approved; `is_late` stays `0` and `deadline_at` stays unchanged | |
| 16 | Second request for a lecture that already has a pending one | Rejected | |
| 17 | Instructor tries another instructor's lecture id | Rejected | |

## Approval and notifications

| # | Scenario | Expected | Result |
|---|---|---|---|
| 18 | Student dashboard while the request is pending | The change is not shown | |
| 19 | Admin approves | Request approved, lecture status changed, notification created | |
| 20 | Enrolled student after approval | Bell count, dashboard card and notification appear | |
| 21 | Student not enrolled in that course | Sees nothing | |
| 22 | Admin rejects without a reason | Rejected with a message | |
| 23 | Admin rejects with a reason | No notification created | |
| 24 | Approve the same request twice (two tabs) | Second attempt says already reviewed | |
| 25 | Student marks a notification as read | `is_read = 1` and `read_at` set | |

## History and integrity

| # | Scenario | Expected | Result |
|---|---|---|---|
| 26 | Student timetable for a changed lecture | Original struck through, new schedule shown | |
| 27 | Change history page | Timeline and notice message shown | |
| 28 | `UPDATE change_history ...` in MySQL | Error: read-only | |
| 29 | `DELETE FROM change_history ...` in MySQL | Error: read-only | |

## Security

| # | Scenario | Expected | Result |
|---|---|---|---|
| 30 | Log in with `' OR '1'='1` as the email | Login fails | |
| 31 | Admin creates an account with the name `<script>alert(1)</script>` | Shown as plain text, no popup | |
| 32 | Submit a form without the CSRF token | Rejected (HTTP 400) | |
| 33 | Open `/config/database.php` in the browser | Not reachable | |
## Commute preferences (student)
| # | Test | Expected | Result |
|---|------|----------|--------|
| C1 | Choose "Personal or family transport", Save | Green "Commute preferences saved."; reload keeps the choice | |
| C2 | Switch the dropdown between options | Bus time fields show only for "University bus" | |
| C3 | University bus, morning 07:30, return 15:00, Save | Saved; reload shows both times | |
| C4 | University bus, morning 15:00, return 07:30, Save | Error "return bus must leave after the morning bus"; old values stay in the database | |
| C5 | With bus times saved, choose "Public transport", Save, then switch back to University bus | Time fields are empty (server cleared them) | |
| C6 | Set return bus earlier than the changed lecture's end, open the dashboard | "Schedule impact" shows "Possible conflict ... after your return bus" | |
| C7 | Set return bus later than the lecture's end, open the dashboard | Change is listed, no conflict line | |
| C8 | Log in as admin in a different browser, open /student/commute.php | 403, not the page | |

## Online lectures, recurring batches, and free slots

| # | Test | Expected | Result |
|---|---|---|---|
| O1 | Admin adds an online lecture with no room | Saved with `original_room = 'Online'`, displays as `Online` | |
| O2 | Admin adds an on-campus lecture with no room | Rejected with room validation error | |
| O3 | Instructor requests `mode_change` from online to on-campus without room | Rejected; room required | |
| O4 | Instructor requests `room_change` on an online lecture | Rejected | |
| R1 | Admin previews Mon/Wed weekly lectures for a 16-week semester with a skipped date | Lists exact dates, skipped date absent, nothing saved yet | |
| R2 | Admin confirms a batch containing a conflicting date | Nothing saved; conflicting dates listed | |
| R3 | Admin confirms a clean batch and refreshes the page | Lectures inserted once (PRG prevents duplicate inserts) | |
| F1 | Instructor picks reschedule/time change on a day with 2 lectures | Shows both busy slots (no instructor names) and 30+ min free windows | |
| F2 | Instructor requests `free_slots.php` with another instructor's `lecture_id` | HTTP 403 JSON error | |

## Bulk section enrollment

| # | Test | Expected | Result |
|---|------|----------|--------|
| E1 | Enrol 2 students into a section whose semester has 3 courses | 6 new enrollments created; re-running reports 0 new and 6 already existed | |
| E2 | Enrol a student already in a different section of the same semester | That student is refused by name; other selected students still enrolled | |
| E3 | Enrol into a section whose semester has no courses | Refused with `"Add courses to this semester first."` | |
| E4 | Add a 4th course to that semester on `admin/setup.php` | Both students are enrolled automatically in their existing section | |
| E5 | Roster shows `"3 of 4 courses"` for a student missing one; click Repair | Missing enrollment added (`4 of 4 courses`) | |
| E6 | Click Remove from section on Roster | Deletes only that student's enrollments in that section and semester | |
| E7 | Non-admin requests `/admin/enroll.php` | HTTP 403 Access denied | |
