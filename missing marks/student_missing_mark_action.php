<?php
session_start();
require_once '../session_timeout.php';
enforce_session_timeout('../login.php');
require '../db.php';

if (!isset($_SESSION['admission_no'])) {
    die("Please login first.");
}

$admission_no = $_SESSION['admission_no'];
$request_id = intval($_POST['request_id'] ?? 0);
$action_type = $_POST['action_type'] ?? '';
$embedded_suffix = isset($_GET['embedded']) ? '&embedded=1' : '';

if ($request_id <= 0) {
    header("Location: student_missing_marks.php?error=invalid_request" . $embedded_suffix);
    exit();
}

if ($action_type === 'attended_notice') {
    $stmt = $conn->prepare("
        UPDATE missing_marks_requests
        SET student_attended_notice_at = COALESCE(student_attended_notice_at, NOW())
        WHERE id = ? AND admission_no = ? AND status IN ('pending', 'escalated')
    ");
    $stmt->bind_param("is", $request_id, $admission_no);
    $stmt->execute();
    header("Location: student_missing_marks.php?notice_sent=1" . $embedded_suffix);
    exit();
}

if ($action_type === 'escalate') {
    $stmt = $conn->prepare("
        UPDATE missing_marks_requests
        SET status = 'escalated', escalated_at = COALESCE(escalated_at, NOW())
        WHERE id = ?
          AND admission_no = ?
          AND status = 'pending'
          AND created_at <= DATE_SUB(NOW(), INTERVAL 72 HOUR)
    ");
    $stmt->bind_param("is", $request_id, $admission_no);
    $stmt->execute();
    header("Location: student_missing_marks.php?escalated=1" . $embedded_suffix);
    exit();
}

if ($action_type === 'delete_request') {
    $stmt = $conn->prepare("
        DELETE FROM missing_marks_requests
        WHERE id = ? AND admission_no = ? AND status <> 'approved'
    ");
    $stmt->bind_param("is", $request_id, $admission_no);
    $stmt->execute();
    header("Location: student_missing_marks.php?deleted=1" . $embedded_suffix);
    exit();
}

header("Location: student_missing_marks.php?error=unknown_action" . $embedded_suffix);
exit();
?>
