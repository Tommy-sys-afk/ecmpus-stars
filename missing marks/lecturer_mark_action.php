<?php
session_start();
require_once '../session_timeout.php';
enforce_session_timeout('../login.php');
require '../db.php';

if (
    !isset($_SESSION['user_type']) ||
    !in_array($_SESSION['user_type'], ['admin', 'lecturer'], true) ||
    ($_SESSION['user_type'] === 'admin' && !isset($_SESSION['admin_logged_in'])) ||
    ($_SESSION['user_type'] === 'lecturer' && !isset($_SESSION['lecturer_logged_in']))
) {
    die("Unauthorized");
}

$designation = strtolower(trim($_SESSION['designation'] ?? ''));
if (($_SESSION['user_type'] ?? '') !== 'lecturer' && strpos($designation, 'lecturer') === false && strpos($designation, 'facilitator') === false) {
    die("Unauthorized");
}

$request_id = intval($_POST['request_id'] ?? 0);
$action_type = $_POST['action_type'] ?? '';
$return_page = $_POST['return_page'] ?? 'dashboard';
$allowed_pages = ['dashboard', 'queue', 'notifications', 'settings'];
if (!in_array($return_page, $allowed_pages, true)) {
    $return_page = 'dashboard';
}

function redirect_back($message, $return_page) {
    $_SESSION['lecturer_dashboard_flash'] = $message;
    $suffix = $return_page === 'dashboard' ? '' : '?page=' . urlencode($return_page);
    header("Location: ../lecturer_dashboard.php" . $suffix);
    exit();
}

if ($request_id <= 0) {
    redirect_back("Invalid request selected.", $return_page);
}

$conn->query("
    CREATE TABLE IF NOT EXISTS lecturer_missing_mark_remarks (
        id INT AUTO_INCREMENT PRIMARY KEY,
        request_id INT NOT NULL,
        lecturer_id INT NULL,
        author VARCHAR(150) NOT NULL,
        remark TEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_request_id (request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

if ($action_type === 'under_review') {
    $stmt = $conn->prepare("UPDATE missing_marks_requests SET status = 'under review' WHERE id = ? AND status IN ('pending', 'escalated')");
    $stmt->bind_param("i", $request_id);
    $stmt->execute();
    redirect_back("Request moved to under review.", $return_page);
}

if ($action_type === 'mark_resolved') {
    $stmt = $conn->prepare("UPDATE missing_marks_requests SET status = 'approved', resolved_at = NOW() WHERE id = ?");
    $stmt->bind_param("i", $request_id);
    $stmt->execute();
    redirect_back("Request marked as resolved. Student can now see the resolved status.", $return_page);
}

if ($action_type === 'escalate') {
    $stmt = $conn->prepare("UPDATE missing_marks_requests SET status = 'escalated', escalated_at = COALESCE(escalated_at, NOW()) WHERE id = ? AND status <> 'approved'");
    $stmt->bind_param("i", $request_id);
    $stmt->execute();
    redirect_back("Request escalated for follow-up.", $return_page);
}

if ($action_type === 'add_remark') {
    $remark = trim($_POST['remark'] ?? '');
    if ($remark === '') {
        redirect_back("Remark cannot be empty.", $return_page);
    }
    $lecturer_id = intval(($_SESSION['user_type'] ?? '') === 'lecturer' ? ($_SESSION['lecturer_id'] ?? 0) : ($_SESSION['admin_id'] ?? 0));
    $author = ($_SESSION['user_type'] ?? '') === 'lecturer' ? ($_SESSION['lecturer_name'] ?? 'Lecturer') : ($_SESSION['admin_name'] ?? 'Lecturer');
    $stmt = $conn->prepare("INSERT INTO lecturer_missing_mark_remarks (request_id, lecturer_id, author, remark) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("iiss", $request_id, $lecturer_id, $author, $remark);
    $stmt->execute();

    $update = $conn->prepare("UPDATE missing_marks_requests SET status = 'under review' WHERE id = ? AND status = 'pending'");
    $update->bind_param("i", $request_id);
    $update->execute();

    redirect_back("Remark submitted successfully.", $return_page);
}

redirect_back("Unknown lecturer action.", $return_page);
?>
