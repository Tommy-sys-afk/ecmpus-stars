<?php
require 'db.php';

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename=student_registrations.csv');

$output = fopen('php://output', 'w');

fputcsv($output, [
    'Admission No',
    'Student Name',
    'Programme',
    'Semester',
    'Units Registered',
    'Units To Be Examined',
    'Date Registered'
]);

$sql = "
SELECT
    sm.admission_no,
    sn.name,
    sn.programme,
    sm.semester,
    sm.module_registered,
    sm.module_to_be_examined,
    sm.date_registered
FROM student_module sm
INNER JOIN student_new sn
    ON sm.admission_no = sn.admission_no
ORDER BY sm.date_registered DESC
";

$result = $conn->query($sql);

while ($row = $result->fetch_assoc()) {

    fputcsv($output, [
        $row['admission_no'],
        $row['name'],
        $row['programme'],
        $row['semester'],
        $row['module_registered'],
        $row['module_to_be_examined'],
        $row['date_registered']
    ]);
}

fclose($output);
exit;
?>