<?php
require 'db.php';

/* UPDATE */
if(isset($_POST['update'])){

    $adm_no = trim($_POST['adm_no']);
    $new_balance = (float)$_POST['new_balance'];

    $stmt = $conn->prepare("
        UPDATE student_fee_bal
        SET fee_bal = ?,
            last_updated = NOW()
        WHERE adm_no = ?
    ");

    $stmt->bind_param(
        "ds",
        $new_balance,
        $adm_no
    );

    $stmt->execute();

    /* RELOAD PAGE FROM DATABASE */
    header("Location: ".$_SERVER['PHP_SELF']."?success=1");
    exit();
}

/* LOAD STUDENTS + LIVE BALANCES FROM DATABASE */
$sql = "
SELECT
    s.admission_no,
    s.name,
    s.programme,
    COALESCE(f.fee_bal,0) AS fee_bal,
    f.last_updated
FROM student_new s
LEFT JOIN student_fee_bal f
    ON s.admission_no = f.adm_no
ORDER BY s.name
";

$result = $conn->query($sql);
?>

<!DOCTYPE html>
<html>
<head>
<title>Fee Balance Update</title>

<style>

body{
    font-family:Arial;
    background:#f5f6fa;
    margin:0;
}

.header{
    background:#00695c;
    color:white;
    padding:15px;
    font-size:20px;
}

.container{
    padding:20px;
}

.success{
    background:#d4edda;
    color:#155724;
    padding:12px;
    border-radius:5px;
    margin-bottom:15px;
}

table{
    width:100%;
    border-collapse:collapse;
    background:white;
}

th{
    background:#00796b;
    color:white;
    padding:10px;
}

td{
    padding:10px;
    border-bottom:1px solid #eee;
}

input[type=text]{
    width:120px;
    padding:6px;
}

button{
    background:#00796b;
    color:white;
    border:none;
    padding:8px 15px;
    cursor:pointer;
}

button:hover{
    background:#004d40;
}

.balance{
    font-weight:bold;
}

</style>

</head>
<body>

<div class="header">
    Student Fee Balance Update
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
!empty($row['last_updated'])
    ? date('d M Y H:i', strtotime($row['last_updated']))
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