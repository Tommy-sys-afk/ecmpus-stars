<?php
session_start();
require_once '../session_timeout.php';
enforce_session_timeout('../login.php');
require '../db.php';

if (
    !isset($_SESSION['user_type']) ||
    $_SESSION['user_type'] !== 'hod' ||
    !isset($_SESSION['hod_logged_in'])
) {
    die("Unauthorized");
}

function redirect_back($message, $return_page = 'dashboard') {
    $allowed_pages = ['dashboard', 'requests', 'notifications', 'lecturers', 'profile'];
    if (!in_array($return_page, $allowed_pages, true)) {
        $return_page = 'dashboard';
    }
    $_SESSION['hod_dashboard_flash'] = $message;
    $suffix = $return_page === 'dashboard' ? '' : '?page=' . urlencode($return_page);
    header("Location: ../hod_dashboard.php" . $suffix);
    exit();
}

function ensure_hod_missing_mark_tables($conn) {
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

    $conn->query("
        CREATE TABLE IF NOT EXISTS status_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            request_id INT NOT NULL,
            actor_type VARCHAR(30) NOT NULL,
            actor_id INT NULL,
            actor_name VARCHAR(150) NOT NULL,
            old_status VARCHAR(50) NULL,
            new_status VARCHAR(50) NOT NULL,
            notes TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_request_id (request_id),
            INDEX idx_actor (actor_type, actor_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $conn->query("
        ALTER TABLE missing_marks_requests
        MODIFY status ENUM('pending','under review','approved','rejected','escalated') DEFAULT 'pending'
    ");
}

function log_status_change($conn, $request_id, $old_status, $new_status, $notes = '') {
    $actor_id = intval($_SESSION['hod_id'] ?? 0);
    $actor_name = $_SESSION['hod_name'] ?? 'HoD';
    $actor_type = 'hod';
    $stmt = $conn->prepare("
        INSERT INTO status_logs (request_id, actor_type, actor_id, actor_name, old_status, new_status, notes)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->bind_param("isissss", $request_id, $actor_type, $actor_id, $actor_name, $old_status, $new_status, $notes);
    $stmt->execute();
}

ensure_hod_missing_mark_tables($conn);

$request_id = intval($_POST['request_id'] ?? 0);
$action_type = $_POST['action_type'] ?? '';
$return_page = $_POST['return_page'] ?? 'dashboard';
$hod_dept_id = intval($_SESSION['hod_dept_id'] ?? 0);

if ($request_id <= 0 || $hod_dept_id <= 0) {
    redirect_back("Invalid HoD request selected.", $return_page);
}

$request_stmt = $conn->prepare("
    SELECT mmr.*
    FROM missing_marks_requests mmr
    WHERE mmr.id = ?
      AND (
          mmr.dept_id = ?
          OR EXISTS (
              SELECT 1
              FROM programme_module pm
              WHERE REPLACE(pm.code, ' ', '') = REPLACE(mmr.unit_code, ' ', '')
                AND pm.dept_id = ?
          )
      )
    LIMIT 1
");
$request_stmt->bind_param("iii", $request_id, $hod_dept_id, $hod_dept_id);
$request_stmt->execute();
$request = $request_stmt->get_result()->fetch_assoc();

if (!$request) {
    redirect_back("This request is outside your HoD department scope.", $return_page);
}

$old_status = strtolower(trim($request['status'] ?? 'pending'));
$status_map = [
    'under_review' => 'under review',
    'mark_resolved' => 'approved',
    'escalate' => 'escalated',
    'reject' => 'rejected'
];

if (isset($status_map[$action_type])) {
    $new_status = $status_map[$action_type];
    $sql = "UPDATE missing_marks_requests SET status = ?";
    if ($new_status === 'approved') {
        $sql .= ", resolved_at = NOW()";
    }
    if ($new_status === 'escalated') {
        $sql .= ", escalated_at = COALESCE(escalated_at, NOW())";
    }
    $sql .= " WHERE id = ?";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("si", $new_status, $request_id);
    $stmt->execute();

    if ($old_status !== $new_status) {
        log_status_change($conn, $request_id, $old_status, $new_status, "HoD dashboard action: " . $action_type);
    }

    $labels = [
        'under review' => 'Request moved to under review.',
        'approved' => 'Request marked as resolved.',
        'escalated' => 'Request escalated for follow-up.',
        'rejected' => 'Request rejected.'
    ];
    redirect_back($labels[$new_status] ?? 'Request status updated.', $return_page);
}

if ($action_type === 'add_remark') {
    $remark = trim($_POST['remark'] ?? '');
    if ($remark === '') {
        redirect_back("Remark cannot be empty.", $return_page);
    }
    $hod_id = intval($_SESSION['hod_id'] ?? 0);
    $author = $_SESSION['hod_name'] ?? 'HoD';
    $stmt = $conn->prepare("INSERT INTO lecturer_missing_mark_remarks (request_id, lecturer_id, author, remark) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("iiss", $request_id, $hod_id, $author, $remark);
    $stmt->execute();
    redirect_back("HoD remark submitted successfully.", $return_page);
}

redirect_back("Unknown HoD action.", $return_page);
?>
