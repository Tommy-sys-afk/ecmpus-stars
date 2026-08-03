<?php
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();

if (
    !isset($_SESSION['admin_logged_in']) ||
    !$_SESSION['can_edit_fees']
) {
    die("
    <div style='font-family:Arial;padding:40px;text-align:center;color:red;'>
        <h2>Access Denied</h2>
        <p>You are not authorized to edit fee records.</p>
    </div>");
}
?>


<?php

require 'db.php';

$adm_no = $_POST['adm_no'];
$amount = $_POST['amount'];
$description = $_POST['description'];

/* UPDATE BALANCE */

$stmt = $conn->prepare("
    UPDATE student_fee_bal
    SET fee_bal=?,
        last_updated=NOW()
    WHERE adm_no=?
");

$stmt->bind_param(
    "ds",
    $amount,
    $adm_no
);

$stmt->execute();

echo "Fee updated successfully";
