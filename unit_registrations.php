<?php
session_start();
require 'db.php';

$selected_school   = $_GET['school'] ?? '';
$selected_semester = $_GET['semester'] ?? '';

/* SCHOOLS */
$school_list = $conn->query("
    SELECT code,name
    FROM faculty
    ORDER BY name
");

/* SEMESTERS */
$semester_list = $conn->query("
    SELECT start_date,description
    FROM semester
    ORDER BY start_date ASC
");

/* ALL UNITS CURRENTLY ON OFFER */
$units = $conn->query("
    SELECT DISTINCT code,name
    FROM programme_module
    WHERE on_offer = 1
    ORDER BY code
");
?>

<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Unit Registrations</title>

<style>

body{
    margin:0;
    padding:20px;
    background:#f4f6f9;
    font-family:Arial,sans-serif;
}

.page-title{
    text-align:center;
    color:#00695c;
    margin-bottom:20px;
}

.filter-box{
    background:#fff;
    padding:15px;
    margin-bottom:25px;
    border-radius:10px;
    box-shadow:0 2px 8px rgba(0,0,0,.1);
    text-align:center;
}

.filter-box select{
    padding:10px;
    min-width:250px;
    margin:5px;
    border:1px solid #ccc;
    border-radius:5px;
}

.filter-box button{
    padding:10px 20px;
    background:#00695c;
    color:#fff;
    border:none;
    border-radius:5px;
    cursor:pointer;
}

.filter-box button:hover{
    background:#004d40;
}

.unit-card{
    background:#fff;
    margin-bottom:20px;
    border-radius:10px;
    overflow:hidden;
    box-shadow:0 2px 8px rgba(0,0,0,.1);
}

.unit-header{
    background:#00695c;
    color:#fff;
    padding:15px;
    font-size:18px;
    font-weight:bold;
}

.count{
    float:right;
    background:#fff;
    color:#00695c;
    padding:4px 10px;
    border-radius:20px;
    font-size:13px;
}

table{
    width:100%;
    border-collapse:collapse;
}

th{
    background:#e0f2f1;
    padding:12px;
    text-align:left;
}

td{
    padding:12px;
    border-bottom:1px solid #ddd;
}

tr:nth-child(even){
    background:#fafafa;
}

.empty{
    padding:15px;
    color:#888;
}

</style>
</head>

<body>

<h1 class="page-title">Unit Registration Report</h1>

<div class="filter-box">

<form method="GET">

<select name="school">

<option value="">All Schools</option>

<?php while($school = $school_list->fetch_assoc()){ ?>

<option
value="<?= $school['code'] ?>"
<?= ($selected_school == $school['code']) ? 'selected' : '' ?>
>
<?= htmlspecialchars($school['name']) ?>
</option>

<?php } ?>

</select>

<select name="semester">

<option value="">All Semesters</option>

<?php while($sem = $semester_list->fetch_assoc()){ ?>

<option
value="<?= $sem['start_date'] ?>"
<?= ($selected_semester == $sem['start_date']) ? 'selected' : '' ?>
>
<?= htmlspecialchars($sem['description']) ?>
</option>

<?php } ?>

</select>

<button type="submit">
Filter
</button>

</form>

</div>

<?php

while($unit = $units->fetch_assoc()){

    $code = $unit['code'];

    $sql = "
    SELECT
        sm.admission_no,
        sn.name,
        p.name AS programme_name,
        p.faculty_code,
        sm.semester,
        sm.date_registered,
        sem.description
    FROM student_module sm
    INNER JOIN student_new sn
        ON sm.admission_no = sn.admission_no
    INNER JOIN programme p
        ON sn.programme_id = p.id
    LEFT JOIN semester sem
        ON sm.semester = sem.start_date
    WHERE sm.module_registered LIKE ?
    ";

    $types  = "s";
    $params = ["%".$code."%"];

    if(!empty($selected_school)){
        $sql .= " AND p.faculty_code = ? ";
        $types .= "s";
        $params[] = $selected_school;
    }

    if(!empty($selected_semester)){
        $sql .= " AND sm.semester = ? ";
        $types .= "s";
        $params[] = $selected_semester;
    }

    $sql .= " ORDER BY sn.name";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();

    $students = $stmt->get_result();

    if($students->num_rows == 0){
        continue;
    }

    $total = $students->num_rows;
?>

<div class="unit-card">

<div class="unit-header">

<?= htmlspecialchars($unit['code']) ?>
 -
<?= htmlspecialchars($unit['name']) ?>

<span class="count">
<?= $total ?> Student(s)
</span>

</div>

<table>

<tr>
    <th>Admission No</th>
    <th>Student Name</th>
    <th>Programme</th>
    <th>Semester</th>
    <th>Date Registered</th>
</tr>

<?php while($s = $students->fetch_assoc()){ ?>

<tr>

<td><?= htmlspecialchars($s['admission_no']) ?></td>

<td><?= htmlspecialchars($s['name']) ?></td>

<td><?= htmlspecialchars($s['programme_name']) ?></td>

<td>
<?= !empty($s['description'])
    ? htmlspecialchars($s['description'])
    : htmlspecialchars($s['semester']); ?>
</td>

<td>
<?=
(!empty($s['date_registered']) &&
$s['date_registered'] != '0000-00-00 00:00:00')
    ? date('d M Y H:i', strtotime($s['date_registered']))
    : '-';
?>
</td>

</tr>

<?php } ?>

</table>

</div>

<?php } ?>

</body>
</html>