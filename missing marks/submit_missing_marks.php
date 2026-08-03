<?php
session_start();
require_once '../session_timeout.php';
enforce_session_timeout('../login.php');
require '../db.php';

function redirect_student_missing_marks($query) {
    header('Location: student_missing_marks.php?' . ltrim($query, '?'));
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    die("Invalid request method.");
}

if (!isset($_SESSION['admission_no'])) {
    die("Please login first.");
}

$embedded_suffix = !empty($_GET['embedded']) ? '&embedded=1' : '';
$admission_no = $_SESSION['admission_no'];
$unit_code = trim($_POST['unit_code'] ?? '');
$unit_name = trim($_POST['unit_name'] ?? '');
$semester = trim($_POST['semester'] ?? '');
$academic_year = trim($_POST['academic_year'] ?? '');
$reason = trim($_POST['reason'] ?? '');

if ($unit_code === '' || $semester === '' || $academic_year === '') {
    redirect_student_missing_marks('error=missing_fields' . $embedded_suffix);
}

$duplicate_stmt = $conn->prepare("
    SELECT id
    FROM missing_marks_requests
    WHERE admission_no = ?
      AND REPLACE(unit_code, ' ', '') = REPLACE(?, ' ', '')
    LIMIT 1
");
$duplicate_stmt->bind_param("ss", $admission_no, $unit_code);
$duplicate_stmt->execute();
if ($duplicate_stmt->get_result()->fetch_assoc()) {
    redirect_student_missing_marks('error=duplicate' . $embedded_suffix);
}

$dept_id = null;
$dept_stmt = $conn->prepare("
    SELECT dept_id
    FROM programme_module
    WHERE REPLACE(code, ' ', '') = REPLACE(?, ' ', '')
      AND dept_id IS NOT NULL
    LIMIT 1
");
if ($dept_stmt) {
    $dept_stmt->bind_param("s", $unit_code);
    $dept_stmt->execute();
    $dept_row = $dept_stmt->get_result()->fetch_assoc();
    if ($dept_row) {
        $dept_id = intval($dept_row['dept_id']);
    }
}

$stmt = $conn->prepare("INSERT INTO missing_marks_requests (admission_no, unit_code, unit_name, semester, dept_id, academic_year, reason, status) VALUES (?,?,?,?,?,?,?,'pending')");
if (!$stmt) {
    redirect_student_missing_marks('error=prepare' . $embedded_suffix);
}

$stmt->bind_param("ssssiss", $admission_no, $unit_code, $unit_name, $semester, $dept_id, $academic_year, $reason);

if ($stmt->execute()) {
    redirect_student_missing_marks('success=1' . $embedded_suffix);
}

redirect_student_missing_marks('error=insert' . $embedded_suffix);
?>
