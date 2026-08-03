<?php
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();
require 'db.php';

if(!isset($_SESSION['admission_no'])){
    header("Location: login.php");
    exit();
}

$admission_no = $_SESSION['admission_no'];

$stmt = $conn->prepare("
SELECT semester,module_registered,date_registered
FROM student_module
WHERE admission_no=?
ORDER BY id DESC
");

$stmt->bind_param("s",$admission_no);
$stmt->execute();

$result = $stmt->get_result();
?>

<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Registered Units</title>

<style>

body{
    margin:0;
    font-family:Arial, Helvetica, sans-serif;
    background:#f4f6f9;
}

.topbar{
    background:#00695c;
    color:white;
    padding:15px 20px;
    font-size:20px;
    font-weight:bold;
}

.container{
    width:90%;
    max-width:1100px;
    margin:30px auto;
}

.card{
    background:white;
    padding:25px;
    border-radius:10px;
    box-shadow:0 2px 10px rgba(0,0,0,.1);
}

h2{
    margin-top:0;
    color:#00695c;
}

table{
    width:100%;
    border-collapse:collapse;
    margin-top:15px;
}

th{
    background:#00695c;
    color:white;
    padding:12px;
    text-align:left;
}

td{
    padding:12px;
    border-bottom:1px solid #ddd;
    vertical-align:top;
}

.unit{
    background:#e8f5e9;
    color:#00695c;
    display:inline-block;
    padding:4px 10px;
    margin:2px;
    border-radius:15px;
    font-size:13px;
    font-weight:bold;
}

.back{
    display:inline-block;
    margin-top:20px;
    background:#00695c;
    color:white;
    text-decoration:none;
    padding:10px 18px;
    border-radius:5px;
}

.back:hover{
    background:#004d40;
}

.empty{
    text-align:center;
    color:#777;
    padding:20px;
}

</style>
</head>
<body>

<div class="topbar">
    Maseno eLearning | Registered Units
</div>

<div class="container">

<div class="card">

<h2>My Registered Units</h2>

<table>

<tr>
    <th>Semester</th>
    <th>Units Registered</th>
    <th>Date Registered</th>
</tr>

<?php
if($result->num_rows > 0){

while($row = $result->fetch_assoc()){
?>

<tr>

<td>
    <?= $row['semester'] ?>
</td>

<td>

<?php

$units = explode("|", $row['module_registered']);

foreach($units as $unit){
    echo "<span class='unit'>$unit</span>";
}

?>

</td>

<td>
    <?= $row['date_registered'] ?>
</td>

</tr>

<?php
}

}else{
?>

<tr>
<td colspan="3" class="empty">
    No units registered yet.
</td>
</tr>

<?php } ?>

</table>

<a href="modules.php" class="back">
← Back to Dashboard
</a>

</div>

</div>

</body>
</html>
