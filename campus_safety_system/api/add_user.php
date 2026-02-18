<?php

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

require_once __DIR__ . '/db.php';

function firstMatchingColumn(array $available, array $candidates): ?string
{
    foreach ($candidates as $candidate) {
        if (in_array($candidate, $available, true)) {
            return $candidate;
        }
    }

    return null;
}

$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true);

if (!is_array($input)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid JSON payload.']);
    exit;
}

$userType = strtolower(trim((string)($input['userType'] ?? '')));
$username = trim((string)($input['username'] ?? ''));
$password = (string)($input['password'] ?? '');
$firstName = trim((string)($input['firstName'] ?? ''));
$lastName = trim((string)($input['lastName'] ?? ''));
$initial = strtoupper(trim((string)($input['initial'] ?? '')));
$gender = trim((string)($input['gender'] ?? ''));
$section = trim((string)($input['section'] ?? ''));
$grade = trim((string)($input['grade'] ?? ''));

$allowedTypes = ['student', 'faculty', 'admin', 'security'];
$allowedGender = ['Male', 'Female'];

if (!in_array($userType, $allowedTypes, true)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Invalid user type.']);
    exit;
}

if ($username === '' || $password === '' || $firstName === '' || $lastName === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Username, password, first name, and last name are required.']);
    exit;
}

if (!in_array($gender, $allowedGender, true)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Invalid gender value.']);
    exit;
}

if ($initial !== '' && strlen($initial) > 1) {
    $initial = substr($initial, 0, 1);
}

$roleByType = [
    'student' => 'Student',
    'faculty' => 'Teacher',
    'admin' => 'Administrator',
    'security' => 'Security',
];

try {
    $pdo = getDbConnection();

    $userColumnsStmt = $pdo->query("SHOW COLUMNS FROM `user`");
    $userColumnsRows = $userColumnsStmt->fetchAll(PDO::FETCH_ASSOC);
    $userColumns = array_map(static fn(array $row): string => (string)$row['Field'], $userColumnsRows);

    if (!in_array('user_id', $userColumns, true)) {
        throw new RuntimeException('`user` table must contain `user_id` primary key.');
    }

    $usernameCol = firstMatchingColumn($userColumns, ['username', 'user_name']);
    $passwordCol = firstMatchingColumn($userColumns, ['password_hash', 'password', 'user_password']);
    $roleCol = firstMatchingColumn($userColumns, ['role', 'user_role', 'user_type', 'type']);

    if ($usernameCol === null || $passwordCol === null) {
        throw new RuntimeException('`user` table must contain username and password columns.');
    }

    $checkStmt = $pdo->prepare(sprintf('SELECT user_id FROM `user` WHERE `%s` = :username LIMIT 1', $usernameCol));
    $checkStmt->execute(['username' => $username]);

    if ($checkStmt->fetch()) {
        http_response_code(409);
        echo json_encode(['success' => false, 'message' => 'Username already exists.']);
        exit;
    }

    $passwordValue = ($passwordCol === 'password_hash')
        ? password_hash($password, PASSWORD_DEFAULT)
        : $password;

    $insertColumns = [$usernameCol, $passwordCol];
    $insertValues = [':username', ':password'];
    $params = [
        'username' => $username,
        'password' => $passwordValue,
    ];

    if ($roleCol !== null) {
        $insertColumns[] = $roleCol;
        $insertValues[] = ':role';
        $params['role'] = $roleByType[$userType];
    }

    $userInsertSql = sprintf(
        'INSERT INTO `user` (`%s`) VALUES (%s)',
        implode('`, `', $insertColumns),
        implode(', ', $insertValues)
    );

    $pdo->beginTransaction();

    $insertUserStmt = $pdo->prepare($userInsertSql);
    $insertUserStmt->execute($params);

    $userId = (int)$pdo->lastInsertId();

    $personnelId = null;

    // For non-students, insert into shared campus_personnel table
    if ($userType !== 'student') {
        $insertPersonnelStmt = $pdo->prepare(
            'INSERT INTO campus_personnel (user_id, first_name, last_name, middle_initial, gender, role)
             VALUES (:user_id, :first_name, :last_name, :middle_initial, :gender, :role)'
        );

        $insertPersonnelStmt->execute([
            'user_id' => $userId,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'middle_initial' => $initial !== '' ? $initial : null,
            'gender' => $gender,
            'role' => $roleByType[$userType],
        ]);

        $personnelId = (int)$pdo->lastInsertId();
    }

    // If this is a student, insert into the student table instead
    $studentId = null;
    if ($userType === 'student') {
        $insertStudentStmt = $pdo->prepare(
            'INSERT INTO student (user_id, first_name, last_name, middle_initial, grade_level, section, batch, gender)
             VALUES (:user_id, :first_name, :last_name, :middle_initial, :grade_level, :section, :batch, :gender)'
        );

        $insertStudentStmt->execute([
            'user_id'       => $userId,
            'first_name'    => $firstName,
            'last_name'     => $lastName,
            'middle_initial'=> $initial !== '' ? $initial : null,
            'grade_level'   => $grade !== '' ? $grade : null,
            'section'       => $section !== '' ? $section : null,
            'batch'         => date('Y'),
            'gender'        => $gender,
        ]);

        $studentId = (int)$pdo->lastInsertId();
    }

    $pdo->commit();

    $displayId = (string)$userId;
    if ($userType === 'student') {
        $displayId = str_pad((string)$userId, 3, '0', STR_PAD_LEFT);
    } elseif ($userType === 'security') {
        $displayId = 'SEC' . str_pad((string)$userId, 3, '0', STR_PAD_LEFT);
    }

    echo json_encode([
        'success' => true,
        'message' => 'User added successfully.',
        'user' => [
            'databaseId' => $userId,
            'personnelId' => $personnelId,
            'studentId' => $userType === 'student' ? $studentId : null,
            'id' => $displayId,
            'userType' => $userType,
            'role' => $roleByType[$userType],
            'username' => $username,
            'firstName' => $firstName,
            'lastName' => $lastName,
            'initial' => $initial,
            'section' => $userType === 'student' ? $section : null,
            'grade' => $userType === 'student' ? $grade : null,
            'batchYear' => $userType === 'student' ? date('Y') : null,
            'gender' => $gender,
        ],
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    http_response_code(500);
    echo json_encode([
        'success' => false,
        'message' => 'Database error while creating user.',
        'error' => $e->getMessage(),
    ]);
}
