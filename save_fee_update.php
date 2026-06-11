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