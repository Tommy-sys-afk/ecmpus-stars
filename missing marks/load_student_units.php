<?php
session_start();
require_once '../session_timeout.php';
enforce_session_timeout('../login.php');
require '../db.php';
$adm = $_SESSION['admission_no'] ?? '';
$sem = $_GET['semester'] ?? '';

$stmt = $conn->prepare("SELECT module_registered FROM student_module WHERE admission_no = ? AND semester = ?");
$stmt->bind_param("ss", $adm, $sem);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();

if($row) {
    $codes = array_filter(array_map('trim', explode(',', str_replace('|', ',', $row['module_registered']))));

    $reported_codes = [];
    $reported_stmt = $conn->prepare("SELECT unit_code FROM missing_marks_requests WHERE admission_no = ?");
    $reported_stmt->bind_param("s", $adm);
    $reported_stmt->execute();
    $reported_res = $reported_stmt->get_result();
    while($reported = $reported_res->fetch_assoc()) {
        $reported_codes[] = strtoupper(str_replace(' ', '', trim($reported['unit_code'])));
    }

    $codes = array_values(array_filter($codes, function($code) use ($reported_codes) {
        return !in_array(strtoupper(str_replace(' ', '', $code)), $reported_codes);
    }));

    if (empty($codes)) {
        echo '<option value="">No unreported units available</option>';
        exit;
    }

    $placeholders = implode(',', array_fill(0, count($codes), '?'));
    $stmt2 = $conn->prepare("SELECT code, name FROM programme_module WHERE code IN ($placeholders)");
    $stmt2->bind_param(str_repeat('s', count($codes)), ...$codes);
    $stmt2->execute();
    $res = $stmt2->get_result();
    echo '<option value="">Select Unit</option>';
    while($u = $res->fetch_assoc()) {
        echo '<option value="'.htmlspecialchars($u['code'], ENT_QUOTES).'">'.htmlspecialchars($u['code'].' - '.$u['name']).'</option>';
    }
}
?>
