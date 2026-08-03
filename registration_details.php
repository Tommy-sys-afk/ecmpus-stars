<?php
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();
require 'db.php';

if(!isset($_GET['id'])){
    die("Registration not found.");
}

$id = (int)$_GET['id'];

$stmt = $conn->prepare("
SELECT
    sm.*,
    sn.name,
    p.name AS programme_name
FROM student_module sm
INNER JOIN student_new sn
    ON sm.admission_no = sn.admission_no
INNER JOIN programme p
    ON sn.programme_id = p.id
WHERE sm.id = ?
");

$stmt->bind_param("i",$id);
$stmt->execute();

$result = $stmt->get_result();

if($result->num_rows == 0){
    die("Registration not found.");
}

$row = $result->fetch_assoc();

$units = array_filter(
    explode('|', $row['module_registered'])
);
?>

<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Registration Details</title>

<style>

body{
    margin:0;
    background:#f5f7fa;
    font-family:Arial,sans-serif;
}

.header{
    background:#08a4d8;
    color:white;
    padding:15px 20px;
    font-size:22px;
}

.container{
    padding:20px;
}

.card{
    background:white;
    padding:20px;
    border-radius:8px;
    box-shadow:0 2px 8px rgba(0,0,0,.1);
    margin-bottom:20px;
}

.info-row{
    margin-bottom:12px;
}

.label{
    font-weight:bold;
    color:#444;
}

table{
    width:100%;
    border-collapse:collapse;
}

th{
    background:#0ea5d9;
    color:white;
    padding:12px;
    text-align:left;
}

td{
    padding:12px;
    border-bottom:1px solid #eee;
}

.btn{
    display:inline-block;
    padding:10px 18px;
    background:#0ea5d9;
    color:white;
    text-decoration:none;
    border-radius:5px;
}

.btn:hover{
    background:#004d40;
}

</style>
</head>
<body>

<div class="header">
    Registration Details
</div>

<div class="container">

<div class="card">

<div class="info-row">
    <span class="label">Student Name:</span>
    <?= htmlspecialchars($row['name']) ?>
</div>

<div class="info-row">
    <span class="label">Admission Number:</span>
    <?= htmlspecialchars($row['admission_no']) ?>
</div>

<div class="info-row">
    <span class="label">Programme:</span>
    <?= htmlspecialchars($row['programme_name']) ?>
</div>

<div class="info-row">
    <span class="label">Semester:</span>
    <?= htmlspecialchars($row['semester']) ?>
</div>

<div class="info-row">
    <span class="label">Date Registered:</span>
    <?= date(
        'd M Y H:i',
        strtotime($row['date_registered'])
    ) ?>
</div>

</div>

<div class="card">

<h3>Registered Units</h3>

<table>

<tr>
    <th>#</th>
    <th>Unit Code</th>
</tr>

<?php
$count = 1;

foreach($units as $unit){
?>

<tr>
    <td><?= $count++ ?></td>
    <td><?= htmlspecialchars($unit) ?></td>
</tr>

<?php } ?>

</table>

</div>

<a href="registration_dashboard.php" class="btn">
    Back to Dashboard
</a>

</div>

</body>
</html>
