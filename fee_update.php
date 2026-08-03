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

/* UPDATE OR INSERT */
if(isset($_POST['update'])){

    $adm_no = trim($_POST['adm_no']);
    $new_balance = (float)$_POST['new_balance'];

    $stmt = $conn->prepare("
        INSERT INTO student_fee_bal (adm_no, fee_bal, last_update) 
        VALUES (?, ?, NOW()) 
        ON DUPLICATE KEY UPDATE 
            fee_bal = VALUES(fee_bal), 
            last_update = NOW()
    ");

    $stmt->bind_param("sd", $adm_no, $new_balance);
    $stmt->execute();

    header("Location: ".$_SERVER['PHP_SELF']."?success=1");
    exit();
}

/* EXPORT TO CSV (DOWNLOAD FUNCTIONALITY) */
if(isset($_GET['download_csv'])){
    // Create a meaningful filename using the current date
    $filename = "student_fee_balances_" . date('Y-m-d') . ".csv";
    
    // Set headers to force download with our specific filename
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    
    $output = fopen('php://output', 'w');
    
    // Column headings for the CSV file
    fputcsv($output, array('Admission No', 'Name', 'Programme', 'Current Balance', 'Last Updated'));
    
    // Fetch records to write into the CSV
    $csv_sql = "
    SELECT 
        all_students.admission_no,
        all_students.name,
        all_students.programme,
        COALESCE(f.fee_bal, 0) AS fee_bal,
        f.last_update
    FROM (
        SELECT admission_no, name, programme FROM student
        UNION
        SELECT admission_no, name, programme FROM student_new
    ) AS all_students
    LEFT JOIN student_fee_bal f ON all_students.admission_no = f.adm_no
    ORDER BY all_students.name
    ";
    
    $csv_result = $conn->query($csv_sql);
    while($row = $csv_result->fetch_assoc()){
        fputcsv($output, array(
            $row['admission_no'],
            $row['name'],
            $row['programme'],
            number_format((float)$row['fee_bal'], 2),
            !empty($row['last_update']) ? date('d M Y H:i', strtotime($row['last_update'])) : '-'
        ));
    }
    fclose($output);
    exit();
}

/* LOAD ALL STUDENTS FOR DISPLAY */
$sql = "
SELECT 
    all_students.admission_no,
    all_students.name,
    all_students.programme,
    COALESCE(f.fee_bal, 0) AS fee_bal,
    f.last_update
FROM (
    SELECT admission_no, name, programme FROM student
    UNION
    SELECT admission_no, name, programme FROM student_new
) AS all_students
LEFT JOIN student_fee_bal f ON all_students.admission_no = f.adm_no
ORDER BY all_students.name
";

$result = $conn->query($sql);
?>

<!DOCTYPE html>
<html>
<head>
<title>Fee Balance Update</title>

<style>
body {
    font-family: Arial;
    background: #f5f6fa;
    margin: 0;
}

/* This keeps your top header bar locked in place */
.header {
    background: #00695c;
    color: white;
    padding: 15px;
    font-size: 20px;
    position: sticky;
    top: 0;
    z-index: 1000;
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.container {
    padding: 20px;
}

.success {
    background: #d4edda;
    color: #155724;
    padding: 12px;
    border-radius: 5px;
    margin-bottom: 15px;
}

table {
    width: 100%;
    border-collapse: collapse;
    background: white;
}

/* This keeps the table columns description sticky right under the main header */
th {
    background: #00796b;
    color: white;
    padding: 10px;
    position: sticky;
    top: 54px; /* Adjusts to sit perfectly underneath the main header bar */
    z-index: 999;
    box-shadow: 0 2px 2px -1px rgba(0,0,0,0.4);
}

td {
    padding: 10px;
    border-bottom: 1px solid #eee;
}

input[type=text] {
    width: 120px;
    padding: 6px;
}

button, .btn-download {
    background: #00796b;
    color: white;
    border: none;
    padding: 8px 15px;
    cursor: pointer;
    text-decoration: none;
    font-size: 14px;
    border-radius: 3px;
}

button:hover, .btn-download:hover {
    background: #004d40;
}

.btn-download {
    background: #ffffff;
    color: #00695c;
    font-weight: bold;
}

.btn-download:hover {
    background: #e0f2f1;
    color: #004d40;
}

.balance {
    font-weight: bold;
}
</style>

</head>
<body>

<div class="header">
    <span>Student Fee Balance Update</span>
    <a href="?download_csv=1" class="btn-download">📥 Download CSV</a>
</div>

<div class="container">

<?php if(isset($_GET['success'])){ ?>
<div class="success">
    Balance Updated Successfully
</div>
<?php } ?>

<table>

<tr>
    <th>Admission No</th>
    <th>Name</th>
    <th>Programme</th>
    <th>Current Balance</th>
    <th>Last Updated</th>
    <th>New Balance</th>
    <th>Action</th>
</tr>

<?php while($row = $result->fetch_assoc()) { ?>

<tr>

<form method="post">

<td>
    <?= htmlspecialchars($row['admission_no']) ?>

    <input
        type="hidden"
        name="adm_no"
        value="<?= htmlspecialchars($row['admission_no']) ?>">
</td>

<td>
    <?= htmlspecialchars($row['name']) ?>
</td>

<td>
    <?= htmlspecialchars($row['programme']) ?>
</td>

<td class="balance">
    <?= number_format((float)$row['fee_bal'], 2) ?>
</td>

<td>
<?=
!empty($row['last_update'])
    ? date('d M Y H:i', strtotime($row['last_update']))
    : '-'
?>
</td>

<td>
    <input
        type="text"
        name="new_balance"
        value="<?= htmlspecialchars($row['fee_bal']) ?>"
        required>
</td>

<td>
    <button type="submit" name="update">
        Update
    </button>
</td>

</form>

</tr>

<?php } ?>

</table>

</div>

</body>
</html>
