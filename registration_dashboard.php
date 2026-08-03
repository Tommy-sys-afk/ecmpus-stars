
<?php
require 'db.php';

/* ==================================
   SELECTED SEMESTER
================================== */

$selected_semester =
$_GET['semester'] ?? '';

/* ==================================
   EXPORT
================================== */

$export =
isset($_GET['export']);

/* ==================================
   LOAD SEMESTERS
================================== */

$semester_sql = "
SELECT
    start_date,
    description
FROM semester
ORDER BY start_date DESC
";

$semester_list =
$conn->query($semester_sql);

if(!$semester_list){

    die(
        "Semester Query Error: "
        .$conn->error
    );
}

/* ==================================
   SELECTED SEMESTER NAME
================================== */

$selected_semester_name =
"All Semesters";

if(!empty($selected_semester)){

    $stmt = $conn->prepare("
        SELECT description
        FROM semester
        WHERE start_date = ?
        LIMIT 1
    ");

    $stmt->bind_param(
        "s",
        $selected_semester
    );

    $stmt->execute();

    $sem =
    $stmt->get_result()
         ->fetch_assoc();

    if($sem){

        $selected_semester_name =
        $sem['description'];
    }
}

/* ==================================
   DASHBOARD STATS
================================== */

if(!empty($selected_semester)){

    $stmt = $conn->prepare("
        SELECT
            COUNT(*) AS total_registrations,
            COUNT(DISTINCT admission_no)
            AS total_students
        FROM student_module
        WHERE semester = ?
    ");

    $stmt->bind_param(
        "s",
        $selected_semester
    );

    $stmt->execute();

    $stats =
    $stmt->get_result()
         ->fetch_assoc();

}else{

    $stats = $conn->query("
        SELECT
            COUNT(*) AS total_registrations,
            COUNT(DISTINCT admission_no)
            AS total_students
        FROM student_module
    ")->fetch_assoc();
}

/* ==================================
   LOAD MODULE NAMES
================================== */

$module_names = [];

$module_query =
$conn->query("
    SELECT
        code,
        name
    FROM programme_module
");

while(
    $m =
    $module_query->fetch_assoc()
){

    $module_names[
        trim($m['code'])
    ] = $m['name'];
}

/* ==================================
   REGISTRATIONS QUERY
================================== */

$sql = "
SELECT
    sm.id,
    sm.admission_no,
    sn.name,
    sn.programme,
    sm.module_registered,
    sm.semester,
    sm.date_registered
FROM student_module sm

LEFT JOIN student_new sn
ON sm.admission_no =
   sn.admission_no
";

$params = [];
$types  = "";

if(!empty($selected_semester)){

    $sql .= "
    WHERE sm.semester = ?
    ";

    $types .= "s";
    $params[] =
    $selected_semester;
}

$sql .= "
ORDER BY
sm.date_registered DESC
";

$stmt =
$conn->prepare($sql);

if(!empty($params)){

    $stmt->bind_param(
        $types,
        ...$params
    );
}

$stmt->execute();

$result =
$stmt->get_result();


/* ==================================
   EXPORT TO EXCEL
================================== */

if($export){

    header(
        "Content-Type: application/vnd.ms-excel"
    );

    header(
        "Content-Disposition: attachment; filename=registration_dashboard.xls"
    );

    echo "<table border='1'>";

    echo "
    <tr>
        <th>No</th>
        <th>Admission No</th>
        <th>Name</th>
        <th>Programme</th>
        <th>Semester</th>
        <th>No. Units</th>
        <th>Registered Units</th>
        <th>Date Registered</th>
    </tr>
    ";

    $counter = 1;

    while(
        $row =
        $result->fetch_assoc()
    ){

        $units_display = "";

        $codes = explode(
            "|",
            (string)($row['module_registered'] ?? '')
        );

        $unit_count = 0;

        foreach($codes as $code){

            $code = trim($code);

            if(empty($code)){
                continue;
            }

            $unit_count++;

            $unit_name =
                $module_names[$code]
                ?? "Unit Name Not Found";

            $units_display .=
                $code .
                " : " .
                $unit_name .
                "\n";
        }

        echo "<tr>";

        echo "<td>".$counter++."</td>";

        echo "<td>"
        .$row['admission_no']
        ."</td>";

        echo "<td>"
        .$row['name']
        ."</td>";

        echo "<td>"
        .$row['programme']
        ."</td>";

        echo "<td>"
        .$row['semester']
        ."</td>";

        echo "<td>"
        .$unit_count
        ."</td>";

        echo "<td>"
        .$units_display
        ."</td>";

        echo "<td>"
        .$row['date_registered']
        ."</td>";

        echo "</tr>";
    }

    echo "</table>";

    exit();
}
?>

<!DOCTYPE html>
<html>
<head>

<meta charset="utf-8">

<title>
Registration Dashboard
</title>

<style>

body{
    margin:0;
    background:#f5f7fa;
    font-family:Arial,sans-serif;
}

.header{
    background:#08a4d8;
    color:white;
    padding:20px;
    font-size:24px;
    font-weight:bold;
}

.container{
    padding:20px;
}

.filter-box{
    background:white;
    padding:15px;
    border-radius:10px;
    margin-bottom:20px;
    box-shadow:
    0 2px 8px rgba(0,0,0,.1);
}

.filter-box select{
    padding:10px;
    min-width:320px;
}

.filter-box button{
    padding:10px 20px;
    background:#0ea5d9;
    color:white;
    border:none;
    border-radius:5px;
    cursor:pointer;
}

.filter-box button:hover{
    background:#008fc4;
}

.semester-title{
    background:white;
    padding:15px;
    border-radius:10px;
    margin-bottom:20px;
    font-size:20px;
    color:#0ea5d9;
    font-weight:bold;
    box-shadow:
    0 2px 8px rgba(0,0,0,.1);
}

.stats{
    display:flex;
    gap:20px;
    flex-wrap:wrap;
    margin-bottom:20px;
}

.card{
    background:white;
    padding:20px;
    border-radius:10px;
    box-shadow:
    0 2px 8px rgba(0,0,0,.1);
    min-width:250px;
}

.card h2{
    margin:0;
    font-size:30px;
    color:#0ea5d9;
}

.export-btn{
    display:inline-block;
    background:#2e7d32;
    color:white;
    text-decoration:none;
    padding:10px 20px;
    border-radius:5px;
    margin-bottom:20px;
}

.export-btn:hover{
    background:#1b5e20;
}

table{
    width:100%;
    border-collapse:collapse;
    background:white;
    box-shadow:
    0 2px 8px rgba(0,0,0,.1);
}

th{
    background:#0ea5d9;
    color:white;
    padding:12px;
    text-align:left;
}

td{
    padding:10px;
    border-bottom:1px solid #ddd;
    vertical-align:top;
}

tr:nth-child(even){
    background:#fafafa;
}

.units{
    min-width:350px;
    line-height:1.8;
}

.no-data{
    text-align:center;
    color:#666;
    padding:20px;
}

</style>

</head>

<body>

<div class="header">
Student Registration Dashboard
</div>

<div class="container">

<div class="filter-box">

<form method="GET">

<select name="semester">

<option value="">
All Semesters
</option>

<?php
while(
$sem =
$semester_list->fetch_assoc()
){
?>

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

<div class="semester-title">

Semester:
<?= htmlspecialchars(
$selected_semester_name
) ?>

</div>

<div class="stats">

<div class="card">
<h2>
<?= number_format(
$stats['total_students']
) ?>
</h2>
Registered Students
</div>

<div class="card">
<h2>
<?= number_format(
$stats['total_registrations']
) ?>
</h2>
Registration Records
</div>

</div>

<a
href="?semester=<?= urlencode($selected_semester) ?>&export=1"
class="export-btn"
>
Export To Excel
</a>


<table>

<tr>
    <th>No</th>
    <th>Admission No</th>
    <th>Name</th>
    <th>Programme</th>
    <th>Registered Units</th>
    <th>No. Units</th>
    <th>Semester</th>
    <th>Date Registered</th>
</tr>

<?php

$counter = 1;

if($result->num_rows > 0){

    while($row = $result->fetch_assoc()){

        $units_display = "";

        $codes = explode(
            "|",
            (string)($row['module_registered'] ?? '')
        );

        $unit_count = 0;

        foreach($codes as $code){

            $code = trim($code);

            if(empty($code)){
                continue;
            }

            $unit_count++;

            $unit_name =
                $module_names[$code]
                ?? "Unit Name Not Found";

            $units_display .=
                htmlspecialchars($code)
                ." : ".
                htmlspecialchars($unit_name)
                ."<br>";
        }
?>

<tr>

<td>
<?= $counter++ ?>
</td>

<td>
<?= htmlspecialchars($row['admission_no']) ?>
</td>

<td>
<?= htmlspecialchars($row['name']) ?>
</td>

<td>
<?= htmlspecialchars($row['programme']) ?>
</td>


<td class="units">
<?= $units_display ?>
</td>

<td style="
font-weight:bold;
text-align:center;
color:#0ea5d9;
">
<?= $unit_count ?>
</td>

<td>

<?php

$sem_name = $row['semester'];

$sem_stmt = $conn->prepare("
    SELECT description
    FROM semester
    WHERE start_date = ?
    LIMIT 1
");

$sem_stmt->bind_param(
    "s",
    $row['semester']
);

$sem_stmt->execute();

$sem_res =
$sem_stmt->get_result();

if($sem_res->num_rows > 0){

    $sem_name =
    $sem_res->fetch_assoc()['description'];
}

echo htmlspecialchars($sem_name);

?>

</td>


<td>
<?= date(
'd M Y H:i:s',
strtotime($row['date_registered'])
) ?>
</td>

</tr>

<?php

    }

}else{

?>

<tr>

<td colspan="8" class="no-data">

No registration records found
for the selected semester.

</td>

</tr>

<?php
}
?>

</table>

</div>

</body>
</html>
```
