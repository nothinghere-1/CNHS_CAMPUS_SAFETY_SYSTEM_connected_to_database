<?php

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

require_once __DIR__ . '/db.php';

function firstMatchingColumn(array $available, array $candidates)
{
    foreach ($candidates as $candidate) {
        if (in_array($candidate, $available, true)) {
            return $candidate;
        }
    }
    return null;
}

try {
    $pdo = getDbConnection();

    $userColumnsStmt = $pdo->query("SHOW COLUMNS FROM `user`");
    $userColumnsRows = $userColumnsStmt->fetchAll(PDO::FETCH_ASSOC);
    $userColumns = array_map(function ($row) {
        return (string) $row['Field'];
    }, $userColumnsRows);

    $usernameCol = firstMatchingColumn($userColumns, ['username', 'user_name']);
    if ($usernameCol === null) {
        throw new RuntimeException('`user` table must contain username or user_name column.');
    }

    $students = [];
    $faculty = [];
    $admins = [];
    $security = [];

    // Students: from student table + user (for username)
    $studentStmt = $pdo->query("
        SELECT s.student_id, s.user_id, s.first_name, s.last_name, s.middle_initial,
               s.grade_level, s.section, s.batch, s.gender, u.`{$usernameCol}` AS username
        FROM student s
        JOIN `user` u ON u.user_id = s.user_id
        ORDER BY s.student_id
    ");
    while ($row = $studentStmt->fetch(PDO::FETCH_ASSOC)) {
        $students[] = [
            'id' => str_pad((string) $row['user_id'], 3, '0', STR_PAD_LEFT),
            'role' => 'Student',
            'firstName' => $row['first_name'] ?? '',
            'lastName' => $row['last_name'] ?? '',
            'initial' => $row['middle_initial'] ?? '',
            'section' => $row['section'] ?? '',
            'grade' => $row['grade_level'] ?? '',
            'batchYear' => $row['batch'] ?? '',
            'gender' => $row['gender'] ?? '',
            'username' => $row['username'] ?? '',
            'password' => '',
        ];
    }

    // Faculty, admin, security: from campus_personnel + user
    $personnelStmt = $pdo->query("
        SELECT p.user_id, p.first_name, p.last_name, p.middle_initial, p.gender, p.role, u.`{$usernameCol}` AS username
        FROM campus_personnel p
        JOIN `user` u ON u.user_id = p.user_id
        ORDER BY p.user_id
    ");
    while ($row = $personnelStmt->fetch(PDO::FETCH_ASSOC)) {
        $item = [
            'firstName' => $row['first_name'] ?? '',
            'lastName' => $row['last_name'] ?? '',
            'initial' => $row['middle_initial'] ?? '',
            'gender' => $row['gender'] ?? '',
            'username' => $row['username'] ?? '',
            'password' => '',
        ];
        $role = $row['role'] ?? '';
        if ($role === 'Teacher') {
            $item['role'] = 'Teacher';
            $faculty[] = $item;
        } elseif ($role === 'Administrator') {
            $item['role'] = 'Administrator';
            $admins[] = $item;
        } elseif ($role === 'Security') {
            $item['id'] = 'SEC' . str_pad((string) $row['user_id'], 3, '0', STR_PAD_LEFT);
            $item['role'] = 'Security';
            $security[] = $item;
        }
    }

    echo json_encode([
        'success' => true,
        'students' => $students,
        'faculty' => $faculty,
        'admins' => $admins,
        'security' => $security,
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Failed to load users.',
        'error' => $e->getMessage(),
    ]);
}
