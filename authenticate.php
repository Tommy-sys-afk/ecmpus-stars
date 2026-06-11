<?php
session_start();
require 'db.php';

/* =========================
   LOGIN INPUTS
========================= */

$username = trim($_POST['username'] ?? '');
$password = trim($_POST['password'] ?? '');

if(empty($username) || empty($password)){
    $_SESSION['error'] = "Enter username and password.";
    header("Location: login.php");
    exit();
}

/* =========================
   ADMIN LOGIN (UPDATED SECURITY CONTEXT)
========================= */

// Kept your original 'allowed = 1' query clause to preserve pre-existing checks, 
// while pulling the 2 new column status configurations for dynamic evaluation.
$stmt = $conn->prepare("
    SELECT *, `is_master_admin`, `is_active_staff`
    FROM admin
    WHERE username = ?
    AND password = ?
    AND allowed = 1
    LIMIT 1
");

$stmt->bind_param(
    "ss",
    $username,
    $password
);

$stmt->execute();

$admin = $stmt->get_result()->fetch_assoc();

if($admin){

    // 1. ABSOLUTE CRITICAL BAN GATE: Instantly block and reject any inactive/fired workers
    if(intval($admin['is_active_staff']) !== 1){
        $_SESSION['error'] = "Access Denied: This account has been deactivated and cannot access any school portals.";
        header("Location: login.php");
        exit();
    }

    // 2. MASTER DASHBOARD GATE: Restrict workspace dashboard entry to the 2 specified master administrators
    if(intval($admin['is_master_admin']) !== 1){
        $_SESSION['error'] = "Access Denied: Your account profile does not possess master system privileges for this dashboard.";
        header("Location: login.php");
        exit();
    }

    // 3. SUCCESS PASSTHROUGH: Population of original session elements remains untouched
    $_SESSION['user_type'] = 'admin';

    $_SESSION['admin_id'] = $admin['id'];

    $_SESSION['admin_name'] = $admin['name'];

    $_SESSION['admin_username'] = $admin['username'];

    $_SESSION['designation'] = $admin['designation'];

    header("Location: admin_dashboard.php");
    exit();
}

/* =========================
   STUDENT LOGIN (UNTOUCHED FUNCTIONALITY)
========================= */

$stmt = $conn->prepare("
    SELECT *
    FROM student_new
    WHERE admission_no = ?
    AND id_passport = ?
    LIMIT 1
");

$stmt->bind_param(
    "ss",
    $username,
    $password
);

$stmt->execute();

$student = $stmt->get_result()->fetch_assoc();

if($student){

    $_SESSION['user_type'] = 'student';

    $_SESSION['admission_no'] =
        $student['admission_no'];

    $_SESSION['programme_id'] =
        $student['programme_id'];

    $_SESSION['student_name'] =
        $student['name'];

    header("Location: modules.php");
    exit();
}

/* =========================
   LOGIN FAILED
========================= */

$_SESSION['error'] =
"Invalid username or password.";

header("Location: login.php");
exit();
?>