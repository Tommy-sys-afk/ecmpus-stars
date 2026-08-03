<?php
session_start();
require_once '../session_timeout.php';
enforce_session_timeout('../login.php');
require '../db.php';
if(!isset($_SESSION['admission_no'])) die("Please login first.");
$admission_no = $_SESSION['admission_no'];
$student_name = $_SESSION['student_name'] ?? '';
$embedded = isset($_GET['embedded']);
$status_filter = $_GET['status'] ?? 'all';
$embedded_query_prefix = $embedded ? '?embedded=1' : '';
$embedded_query_suffix = $embedded ? '&embedded=1' : '';

function mm_db_table_exists($conn, $table) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $stmt->bind_param("s", $table);
    $stmt->execute();
    return intval($stmt->get_result()->fetch_assoc()['total'] ?? 0) > 0;
}

function mm_db_column_exists($conn, $table, $column) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->bind_param("ss", $table, $column);
    $stmt->execute();
    return intval($stmt->get_result()->fetch_assoc()['total'] ?? 0) > 0;
}

$facilitator_table = null;
foreach (['course_facilitors', 'course_facilitators'] as $candidate_table) {
    if (mm_db_table_exists($conn, $candidate_table)) {
        $facilitator_table = $candidate_table;
        break;
    }
}

$fac_unit_key_sql = "''";
if ($facilitator_table) {
    $has_module = mm_db_column_exists($conn, $facilitator_table, 'module_code');
    $has_sem = mm_db_column_exists($conn, $facilitator_table, 'sem_code');
    if ($has_module && $has_sem) {
        $fac_unit_key_sql = "REPLACE(COALESCE(NULLIF(TRIM(module_code), ''), NULLIF(TRIM(sem_code), '')), ' ', '')";
    } elseif ($has_module) {
        $fac_unit_key_sql = "REPLACE(module_code, ' ', '')";
    } elseif ($has_sem) {
        $fac_unit_key_sql = "REPLACE(sem_code, ' ', '')";
    }
}

$requests_sql = "
    SELECT
        mmr.*,
        COALESCE(sem.description, mmr.semester) AS semester_description,
        COALESCE(cf.facilitator_name, 'Details not available') AS lecturer_name,
        COALESCE(cf.facilitator_email, '') AS lecturer_email,
        COALESCE(cf.facilitator_phone_number, '') AS lecturer_phone
    FROM missing_marks_requests mmr
    LEFT JOIN semester sem ON mmr.semester = sem.start_date
";

if ($facilitator_table) {
    $requests_sql .= "
    LEFT JOIN (
        SELECT
            $fac_unit_key_sql AS clean_module_code,
            MIN(facilitator_name) AS facilitator_name,
            MIN(facilitator_email) AS facilitator_email,
            MIN(facilitator_phone_number) AS facilitator_phone_number
        FROM `$facilitator_table`
        GROUP BY $fac_unit_key_sql
    ) cf ON cf.clean_module_code = REPLACE(mmr.unit_code, ' ', '')
    ";
} else {
    $requests_sql .= "
    LEFT JOIN (
        SELECT '' AS clean_module_code, 'Details not available' AS facilitator_name, '' AS facilitator_email, '' AS facilitator_phone_number
    ) cf ON 1 = 0
    ";
}

$requests_sql .= "
    WHERE mmr.admission_no = ?
    ORDER BY mmr.created_at DESC
";

$requests_stmt = $conn->prepare($requests_sql);
$requests_stmt->bind_param("s", $admission_no);
$requests_stmt->execute();
$requests = $requests_stmt->get_result();
$all_request_rows = [];
$request_rows = [];
$status_counts = [
    'pending' => 0,
    'under_review' => 0,
    'approved' => 0,
    'rejected' => 0,
    'escalated' => 0
];
$needs_escalation_count = 0;

if ($requests) {
    while($row = $requests->fetch_assoc()){
        $status_key = strtolower(trim($row['status'] ?? ''));
        $status_key = str_replace([' ', '-'], '_', $status_key);
        if (isset($status_counts[$status_key])) {
            $status_counts[$status_key]++;
        }

        $created_at = strtotime($row['created_at'] ?? '');
        $is_overdue = ($status_key === 'pending' && $created_at && (time() - $created_at) >= (72 * 60 * 60));
        $row['needs_escalation'] = ($status_key === 'escalated' || $is_overdue);
        if ($row['needs_escalation']) {
            $needs_escalation_count++;
        }

        $all_request_rows[] = $row;

        if (
            $status_filter === 'all' ||
            $status_filter === $status_key ||
            ($status_filter === 'needs_escalation' && $row['needs_escalation'])
        ) {
            $request_rows[] = $row;
        }
    }
}

$total_requests = count($all_request_rows);
$flash_message = '';
if (isset($_GET['success'])) {
    $flash_message = 'Missing marks request submitted successfully.';
} elseif (($_GET['error'] ?? '') === 'duplicate') {
    $flash_message = 'You already have a request for this unit.';
} elseif (isset($_GET['error'])) {
    $flash_message = 'Unable to submit the request. Please check your selections and try again.';
}
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Missing Marks Request</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
    *{ box-sizing:border-box; }
    body{ font-family:Arial,sans-serif; background:#f5f7fa; color:#1f2937; margin:0; padding:26px; }
    body.embedded{ padding:0; }
    .page-shell{ max-width:1320px; margin:0 auto; }
    body.embedded .page-shell{ max-width:none; }
    .page-header{ display:flex; justify-content:space-between; align-items:flex-start; gap:20px; margin-bottom:22px; }
    .page-title h1{ font-size:26px; line-height:1.2; margin:0 0 7px; color:#111827; }
    .page-title p{ margin:0; color:#64748b; font-size:14px; }
    .stats-grid{ display:grid; grid-template-columns:repeat(4, minmax(150px, 1fr)); gap:16px; margin-bottom:24px; }
    .stat-card{ background:#fff; min-height:126px; border:1px solid #e5e7eb; border-radius:10px; padding:22px 24px; position:relative; box-shadow:0 2px 8px rgba(15,23,42,.08); display:block; color:inherit; text-decoration:none; transition:transform .18s ease, box-shadow .18s ease, border-color .18s ease; }
    .stat-card:hover{ transform:translateY(-2px); box-shadow:0 10px 20px rgba(15,23,42,.10); }
    .stat-card.active{ border-color:#0ea5d9; box-shadow:0 10px 22px rgba(14,165,217,.14); }
    .stat-card h3{ margin:0 64px 13px 0; color:#64748b; font-size:13px; line-height:1.25; text-transform:uppercase; letter-spacing:.055em; }
    .stat-card .count{ display:block; font-size:32px; line-height:1; color:#111827; font-weight:800; }
    .stat-icon{ position:absolute; top:22px; right:22px; width:48px; height:48px; border-radius:10px; color:#fff; display:flex; align-items:center; justify-content:center; font-weight:800; font-size:20px; box-shadow:0 6px 12px rgba(15,23,42,.16); }
    .blue{ background:#0ea5d9; } .amber{ background:#ec9b12; } .green{ background:#16a34a; } .red{ background:#ef4444; }
    .panel{ background:#fff; border:1px solid #e5e7eb; border-radius:10px; box-shadow:0 2px 8px rgba(15,23,42,.06); }
    .panel-head{ padding:22px 24px 17px; border-bottom:1px solid #eef2f7; }
    .panel-head h2{ margin:0 0 6px; font-size:22px; color:#111827; }
    .panel-head p{ margin:0; color:#64748b; font-size:14px; }
    .table-wrap{ width:100%; overflow-x:auto; }
    table{ width:100%; border-collapse:collapse; }
    table th{ background:#f8fafc; color:#64748b; text-align:left; font-size:12px; text-transform:uppercase; letter-spacing:.055em; padding:14px 18px; border-bottom:1px solid #eef2f7; }
    table td{ color:#334155; font-size:14px; padding:16px 18px; border-bottom:1px solid #f1f5f9; vertical-align:middle; }
    .status-pill{ display:inline-flex; align-items:center; min-height:26px; padding:4px 10px; border-radius:999px; background:#fff7ed; color:#c2410c; border:1px solid #fed7aa; font-size:12px; font-weight:700; text-transform:capitalize; }
    .status-pill.resolved{ background:#ecfdf5; color:#047857; border-color:#bbf7d0; }
    .status-pill.rejected{ background:#fef2f2; color:#b91c1c; border-color:#fecaca; }
    .status-pill.escalated{ background:#fff7ed; color:#c2410c; border-color:#fed7aa; }
    .lecturer-contact{ position:relative; display:inline-block; }
    .lecturer-link{ border:0; background:transparent; color:#0ea5d9; padding:0; min-height:auto; font-size:14px; font-weight:700; cursor:pointer; text-decoration:underline; }
    .contact-card{ display:none; position:absolute; left:0; top:26px; z-index:20; width:260px; background:#fff; border:1px solid #dbe3ec; border-top:3px solid #0ea5d9; border-radius:8px; padding:12px; box-shadow:0 14px 28px rgba(15,23,42,.16); }
    .lecturer-contact:hover .contact-card{ display:block; }
    .action-row{ display:flex; gap:8px; flex-wrap:wrap; }
    .mini-action{ border:0; border-radius:6px; min-height:32px; padding:7px 10px; font-size:12px; font-weight:700; cursor:pointer; transition:background .18s ease; }
    .mini-action.notice{ background:#e0f2fe; color:#0ea5d9; }
    .mini-action.escalate{ background:#fff7ed; color:#c2410c; }
    .mini-action.delete{ background:#fef2f2; color:#b91c1c; }
    .muted-note{ display:block; color:#94a3b8; font-size:12px; }
    .lower-grid{ display:grid; grid-template-columns:minmax(0, 1fr); gap:24px; margin-top:24px; }
    form{ padding:22px 28px 28px; }
    .form-grid{ display:grid; grid-template-columns:1fr 1fr; gap:18px; }
    .form-field.full{ grid-column:1 / -1; }
    label{ display:block; color:#334155; font-size:14px; font-weight:700; margin-bottom:8px; }
    input, select, textarea{ width:100%; min-height:50px; padding:12px 14px; border:1px solid #e2e8f0; border-radius:8px; outline:none; }
    textarea{ min-height:116px; resize:vertical; }
    button{ background:#0ea5d9; color:white; border:none; border-radius:8px; min-height:46px; padding:12px 22px; cursor:pointer; font-weight:700; }
    .success{ background:#ecfdf5; color:#047857; padding:13px 16px; margin-bottom:18px; border:1px solid #bbf7d0; border-radius:8px; }
    .back-link{ display:inline-flex; align-items:center; gap:8px; color:#0ea5d9; text-decoration:none; font-weight:700; margin-bottom:18px; }
</style>
<script>
function loadUnits(){
    let semester = document.getElementById('semester').value;
    if(semester == ''){ return; }
    let yearMatch = semester.match(/\d{4}/);
    if(yearMatch) {
        let yr = parseInt(yearMatch[0]);
        document.getElementById('academic_year').value = yr + "/" + (yr + 1);
    }
    fetch('load_student_units.php?semester='+ encodeURIComponent(semester))
    .then(response => response.text())
    .then(data => { document.getElementById('unit_code').innerHTML = data; });
}
function setUnitName(){
    let select = document.getElementById('unit_code');
    let text = select.options[select.selectedIndex].text;
    let parts = text.split('-');
    if(parts.length > 1){
        document.getElementById('unit_name').value = parts.slice(1).join('-').trim();
    }
}
</script>
</head>
<body class="<?php echo $embedded ? 'embedded' : ''; ?>">
<div class="page-shell">
    <a class="back-link" href="../modules.php">&larr; Back to student portal</a>
    <div class="page-header">
        <div class="page-title">
            <h1>Missing Marks Request Portal</h1>
            <p>Track submissions and confirm when attended to.</p>
        </div>
    </div>
    <?php if($flash_message): ?>
        <div class="success"><?php echo htmlspecialchars($flash_message); ?></div>
    <?php endif; ?>
    <div class="stats-grid">
        <a class="stat-card <?php echo $status_filter === 'all' ? 'active' : ''; ?>" href="?status=all<?php echo $embedded_query_suffix; ?>">
            <h3>Total Requests</h3><span class="count"><?php echo $total_requests; ?></span>
            <span class="stat-icon blue"><i class="fas fa-file-alt"></i></span>
        </a>
        <a class="stat-card <?php echo $status_filter === 'pending' ? 'active' : ''; ?>" href="?status=pending<?php echo $embedded_query_suffix; ?>">
            <h3>Pending Requests</h3><span class="count"><?php echo $status_counts['pending']; ?></span>
            <span class="stat-icon amber"><i class="fas fa-clock"></i></span>
        </a>
        <a class="stat-card <?php echo $status_filter === 'needs_escalation' ? 'active' : ''; ?>" href="?status=needs_escalation<?php echo $embedded_query_suffix; ?>">
            <h3>Needs Escalation</h3><span class="count"><?php echo $needs_escalation_count; ?></span>
            <span class="stat-icon red"><i class="fas fa-bell"></i></span>
        </a>
        <a class="stat-card <?php echo $status_filter === 'approved' ? 'active' : ''; ?>" href="?status=approved<?php echo $embedded_query_suffix; ?>">
            <h3>Resolved Requests</h3><span class="count"><?php echo $status_counts['approved']; ?></span>
            <span class="stat-icon green"><i class="fas fa-check-circle"></i></span>
        </a>
    </div>
    <div class="panel">
        <div class="panel-head"><h2>Missing Marks Requests</h2></div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Unit Code</th><th>Unit Name</th><th>Lecturer</th><th>Status</th><th>Date Submitted</th><th>Semester</th><th>Actions</th></tr></thead>
                <tbody>
                    <?php if(empty($request_rows)): ?>
                        <tr><td colspan="7" style="text-align:center; padding:34px;">No requests found.</td></tr>
                    <?php else: foreach($request_rows as $row): 
                        $status_key = strtolower(trim($row['status'] ?? ''));
                        $status_key = str_replace([' ', '-'], '_', $status_key);
                        $status_class = $status_key === 'approved' ? 'resolved' : ($status_key === 'rejected' ? 'rejected' : '');
                        $status_label = $status_key === 'approved' ? 'resolved' : $status_key;
                    ?>
                        <tr>
                            <td><?php echo htmlspecialchars($row['unit_code']); ?></td>
                            <td><?php echo htmlspecialchars($row['unit_name']); ?></td>
                            <td>
                                <div class="lecturer-contact">
                                    <button type="button" class="lecturer-link"><?php echo htmlspecialchars($row['lecturer_name']); ?></button>
                                    <div class="contact-card">
                                        <strong><?php echo htmlspecialchars($row['lecturer_name']); ?></strong>
                                        <span>Email: <?php echo htmlspecialchars($row['lecturer_email'] ?: 'N/A'); ?></span>
                                        <span>Phone: <?php echo htmlspecialchars($row['lecturer_phone'] ?: 'N/A'); ?></span>
                                    </div>
                                </div>
                            </td>
                            <td><span class="status-pill <?php echo $status_class; ?>"><?php echo htmlspecialchars($status_label); ?></span></td>
                            <td><?php echo htmlspecialchars($row['created_at']); ?></td>
                            <td><?php echo htmlspecialchars($row['semester_description'] ?? $row['semester']); ?></td>
                            <td>
                                <?php if($status_key === 'approved'): ?>
                                    <span class="muted-note">Resolved</span>
                                <?php else: ?>
                                    <div class="action-row">
                                        <form method="post" action="student_missing_mark_action.php<?php echo $embedded_query_prefix; ?>">
                                            <input type="hidden" name="request_id" value="<?php echo intval($row['id']); ?>">
                                            <input type="hidden" name="action_type" value="attended_notice">
                                            <button type="submit" class="mini-action notice">Notify Attended</button>
                                        </form>
                                        <form method="post" action="student_missing_mark_action.php<?php echo $embedded_query_prefix; ?>" onsubmit="return confirm('Delete this request?');">
                                            <input type="hidden" name="request_id" value="<?php echo intval($row['id']); ?>">
                                            <input type="hidden" name="action_type" value="delete_request">
                                            <button type="submit" class="mini-action delete">Delete</button>
                                        </form>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <div class="lower-grid">
        <div class="panel">
            <div class="panel-head"><h2>Submit Missing Marks Request</h2></div>
            <form method="post" action="submit_missing_marks.php<?php echo $embedded_query_prefix; ?>">
                <div class="form-grid">
                    <div class="form-field">
                        <label>Semester</label>
                        <select name="semester" id="semester" onchange="loadUnits()" required>
                            <option value="">Select Semester</option>
                            <?php
                            $semesters = $conn->query("SELECT DISTINCT sm.semester, COALESCE(sem.description, sm.semester) AS sd FROM student_module sm LEFT JOIN semester sem ON sm.semester = sem.start_date WHERE sm.admission_no='$admission_no' ORDER BY sm.semester DESC");
                            while($s = $semesters->fetch_assoc()) echo "<option value='".htmlspecialchars($s['semester'])."'>".htmlspecialchars($s['sd'])."</option>";
                            ?>
                        </select>
                    </div>
                    <div class="form-field">
                        <label>Academic Unit</label>
                        <select name="unit_code" id="unit_code" onchange="setUnitName()" required><option>Select Semester First</option></select>
                    </div>
                    <input type="hidden" name="unit_name" id="unit_name">
                    <div class="form-field"><label>Academic Year</label><input type="text" name="academic_year" id="academic_year" readonly required></div>
                    <div class="form-field full"><label>Reason (Optional)</label><textarea name="reason"></textarea></div>
                </div>
                <div class="actions"><button type="submit">Submit Request</button></div>
            </form>
        </div>
    </div>
</div>
</body>
</html>
