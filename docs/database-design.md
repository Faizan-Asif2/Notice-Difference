# Database design

## Entity relationship diagram

```mermaid
erDiagram
  users ||--o{ courses : teaches
  semesters ||--o{ courses : contains
  semesters ||--o{ sections : has
  users ||--o{ enrollments : student
  courses ||--o{ enrollments : has
  sections ||--o{ enrollments : groups
  courses ||--o{ lectures : schedules
  sections ||--o{ lectures : attends
  users ||--o{ lectures : delivers
  lectures ||--o{ change_requests : target
  users ||--o{ change_requests : submits
  users |o--o{ change_requests : reviews
  change_requests ||--o{ notifications : triggers
  users ||--o{ notifications : receives
  lectures ||--o{ change_history : logs
  change_requests |o--o{ change_history : records
  users ||--o| transport_settings : sets
```

## Tables

| Table | Purpose |
|---|---|
| users | All accounts. `role` is student, instructor or admin. Passwords are stored as hashes. |
| semesters | A teaching term with start and end dates. |
| sections | A student group within a semester. |
| courses | A course with a code, a semester and one instructor. |
| enrollments | Links a student to a course and a section. Unique per student and course. |

A student's section in a semester is derived from `enrollments` (`SELECT DISTINCT e.student_id, e.section_id FROM enrollments e JOIN courses c ON c.id = e.course_id WHERE c.semester_id = ?`); there is no `section_members` table.
| lectures | The official timetable. The `original_*` columns are never edited. |
| change_requests | A proposed change. Stays separate from the lecture until approved. |
| notifications | One in-app message per student, created on approval, with read status. |
| change_history | Append-only audit trail of what happened and who did it. |
| transport_settings | Optional student commute data used by commute warnings and the admin transport check. |

## Key decisions

1. **Original timetable is preserved.** Approval only changes `lectures.status`. The `original_*` columns are never updated.
2. **Proposed and approved are separate.** A request is a row in `change_requests` with status pending, approved or rejected. Students see only approved ones.
3. **24-hour rule (submission-time only).** At submission, the server sets `change_requests.deadline_at` to `original_start_at` minus 24 hours (or the earlier of original start and proposed start minus 24 hours for `reschedule` and `time_change`), and writes `is_late` (`submitted_at > deadline_at`). Approval never modifies `deadline_at` or `is_late`.
4. **Late requests.** Requests under 24 hours notice (`is_late = 1`) are allowed only as cancellations with an emergency explanation in `late_justification`, and they are flagged everywhere they appear.
5. **Accountability.** `requested_by`, `reviewed_by`, `submitted_at` and `reviewed_at` record who did what and when.
6. **Audit trail.** Triggers reject any UPDATE or DELETE on `change_history`.
7. **Time.** All times are stored in UTC and converted to Pakistan time for display.
8. **Integrity.** Foreign keys connect every table. Approval runs in a transaction so the status change, notifications and history are saved together or not at all.