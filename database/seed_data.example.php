<?php
// Copy this file to database/seed_data.local.php and fill in real names and emails.
// database/seed_data.local.php is ignored by Git and must never be committed.
return [
    'semester' => 'Fall 2026', // name of an EXISTING semester in the database
    'instructors' => [
        ['name' => 'Sample Instructor', 'email' => 'sample.instructor@example.com'],
    ],
    'courses' => [
        ['code' => 'CS-101', 'name' => 'Sample Course', 'instructor_email' => 'sample.instructor@example.com'],
    ],
];
