<?php
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();
require 'db.php';

$selected_school   = $_GET['school'] ?? '';
$selected_semester = $_GET['semester'] ?? '';

$school_list = $conn->query("SELECT code,name FROM faculty ORDER BY name");
$semester_list = $conn->query("SELECT start_date,description FROM semester ORDER BY start_date ASC");
$units = $conn->query("SELECT DISTINCT code,name FROM programme_module WHERE on_offer = 1 ORDER BY code");
?>

<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Unit Registrations</title>
<style>
    body { margin:0; padding:20px; background:#f4f6f9; font-family:Arial,sans-serif; }
    .page-title { text-align:center; color:#00a2e8; margin-bottom:20px; }
    .filter-box { background:#fff; padding:15px; margin-bottom:25px; border-radius:10px; box-shadow:0 2px 8px rgba(0,0,0,.1); text-align:center; }
    .filter-box select { padding:10px; min-width:250px; margin:5px; border:1px solid #ccc; border-radius:5px; }
    .filter-box button, .btn-download { padding:10px 20px; background:#00a2e8; color:#fff; border:none; border-radius:5px; cursor:pointer; text-decoration:none; display:inline-block; font-weight:bold; }
    .filter-box button:hover, .btn-download:hover { background:#008ac5; }
    .unit-card { background:#fff; margin-bottom:20px; border-radius:10px; overflow:hidden; box-shadow:0 2px 8px rgba(0,0,0,.1); }
    .unit-header { background:#00a2e8; color:#fff; padding:15px; font-size:18px; font-weight:bold; display: flex; justify-content: space-between; align-items: center; }
    .count { background:#fff; color:#00a2e8; padding:4px 10px; border-radius:20px; font-size:13px; }
    table { width:100%; border-collapse:collapse; }
    th { background:#e1f5fe; padding:12px; text-align:left; }
    td { padding:12px; border-bottom:1px solid #ddd; }
    tr:nth-child(even) { background:#fafafa; }
</style>
</head>
<body>

<h1 class="page-title">Unit Registration Report</h1>

<div class="filter-box">
    <form method="GET">
        <select name="school"><option value="">All Schools</option>
            <?php while($s = $school_list->fetch_assoc()){ ?>
                <option value="<?= $s['code'] ?>" <?= ($selected_school == $s['code']) ? 'selected' : '' ?>><?= htmlspecialchars($s['name']) ?></option>
            <?php } ?>
        </select>
        <select name="semester"><option value="">All Semesters</option>
            <?php while($sem = $semester_list->fetch_assoc()){ ?>
                <option value="<?= $sem['start_date'] ?>" <?= ($selected_semester == $sem['start_date']) ? 'selected' : '' ?>><?= htmlspecialchars($sem['description']) ?></option>
            <?php } ?>
        </select>
        <button type="submit">Filter</button>
        <a href="export.php?all=1&school=<?= urlencode($selected_school) ?>&semester=<?= urlencode($selected_semester) ?>" class="btn-download">Download All Data</a>
    </form>
</div>

<?php
while($unit = $units->fetch_assoc()){
    $code = $unit['code'];
    $sql = "SELECT sm.admission_no, sn.name, p.name AS programme_name, sm.date_registered 
            FROM student_module sm 
            INNER JOIN student_new sn ON sm.admission_no = sn.admission_no 
            INNER JOIN programme p ON sn.programme_id = p.id 
            WHERE sm.module_registered LIKE ? ";
    
    $types = "s"; $params = ["%$code%"];
    if(!empty($selected_school)){ $sql .= " AND p.faculty_code = ? "; $types .= "s"; $params[] = $selected_school; }
    if(!empty($selected_semester)){ $sql .= " AND sm.semester = ? "; $types .= "s"; $params[] = $selected_semester; }
    
    $stmt = $conn->prepare($sql); $stmt->bind_param($types, ...$params); $stmt->execute();
    $students = $stmt->get_result();
    if($students->num_rows == 0) continue;
?>
<div class="unit-card">
    <div class="unit-header">
        <?= htmlspecialchars($unit['code']) ?> - <?= htmlspecialchars($unit['name']) ?>
        <div>
            <span class="count"><?= $students->num_rows ?> Student(s)</span>
            <a href="export.php?code=<?= urlencode($code) ?>&school=<?= urlencode($selected_school) ?>&semester=<?= urlencode($selected_semester) ?>" class="btn-download" style="background:#fff; color:#00a2e8; padding:5px 10px; margin-left:10px;">Download Unit</a>
        </div>
    </div>
    <table>
        <tr><th>#</th><th>Admission No</th><th>Student Name</th><th>Programme</th><th>Date Registered</th></tr>
        <?php $i=1; while($s = $students->fetch_assoc()){ ?>
        <tr><td><?= $i++ ?></td><td><?= $s['admission_no'] ?></td><td><?= $s['name'] ?></td><td><?= $s['programme_name'] ?></td><td><?= $s['date_registered'] ?></td></tr>
        <?php } ?>
    </table>
</div>
<?php } ?>
</body>
</html>
