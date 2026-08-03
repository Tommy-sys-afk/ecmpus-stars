<?php
require 'db.php';
$code = $_GET['code'] ?? '';
$school = $_GET['school'] ?? '';
$semester = $_GET['semester'] ?? '';

header('Content-Type: text/plain');
header('Content-Disposition: attachment; filename="registrations.txt"');

$sql = "SELECT sm.admission_no, sn.name, p.name as prog 
        FROM student_module sm 
        JOIN student_new sn ON sm.admission_no = sn.admission_no 
        JOIN programme p ON sn.programme_id = p.id 
        WHERE 1=1";

$params = []; $types = "";

if(!empty($code)){ $sql .= " AND sm.module_registered LIKE ?"; $types .= "s"; $params[] = "%$code%"; }
if(!empty($school)){ $sql .= " AND p.faculty_code = ?"; $types .= "s"; $params[] = $school; }
if(!empty($semester)){ $sql .= " AND sm.semester = ?"; $types .= "s"; $params[] = $semester; }

$stmt = $conn->prepare($sql);
if($types) $stmt->bind_param($types, ...$params);
$stmt->execute();
$res = $stmt->get_result();

$i = 1;
while($row = $res->fetch_assoc()){
    echo $i++ . " | " . $row['admission_no'] . " | " . $row['name'] . " | " . $row['prog'] . "\n";
}
?>