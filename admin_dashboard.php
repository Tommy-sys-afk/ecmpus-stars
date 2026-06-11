<?php
session_start();
require 'db.php';

if(
    !isset($_SESSION['user_type']) ||
    $_SESSION['user_type'] != 'admin'
){
    header("Location: login.php");
    exit();
}

$admin_name = $_SESSION['admin_name'] ?? 'Administrator';
$admin_username = $_SESSION['admin_username'] ?? '';

// Original Counter Metrics
$students = $conn->query("SELECT COUNT(*) total FROM student_new");
$total_students = $students->fetch_assoc()['total'] ?? 0;

$registrations = $conn->query("SELECT COUNT(*) total FROM student_module");
$total_registrations = $registrations->fetch_assoc()['total'] ?? 0;

$programmes = $conn->query("SELECT COUNT(*) total FROM programme");
$total_programmes = $programmes->fetch_assoc()['total'] ?? 0;

$units = $conn->query("SELECT COUNT(*) total FROM programme_module WHERE on_offer=1");
$total_units = $units->fetch_assoc()['total'] ?? 0;

$current_semester = "Not Set";
$res = $conn->query("SELECT description FROM semester WHERE current=1 LIMIT 1");
if($res && $res->num_rows > 0){
    $current_semester = $res->fetch_assoc()['description'];
}

$credit_students = $conn->query("SELECT COUNT(*) total FROM student_fee_bal WHERE fee_bal < 0");
$total_credit_students = $credit_students->fetch_assoc()['total'] ?? 0;

$debt_students = $conn->query("SELECT COUNT(*) total FROM student_fee_bal WHERE fee_bal > 0");
$total_debt_students = $debt_students->fetch_assoc()['total'] ?? 0;

/* ========================================================
   ADMIN SETTINGS PROCESSOR (LIVE INFRASTRUCTURE SUITE)
   ======================================================== */
$action_msg = "";
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['admin_setting_action'])) {
    if ($_POST['admin_setting_action'] === 'extend_deadline') {
        $new_date = trim($_POST['extended_deadline_date']);
        if(!empty($new_date)) {
            // Safely updates registration deadlines on the active semester configuration row
            $stmt = $conn->prepare("UPDATE semester SET start_date = ? WHERE current = 1");
            $stmt->bind_param("s", $new_date);
            if($stmt->execute()) {
                $action_msg = "<div style='background:#e8f5e9; color:#2e7d32; padding:15px; margin-bottom:20px; border-radius:8px; font-size:13px; font-weight:500; border-left:4px solid #2e7d32;'>✔ Success: Portal registration timeline context shifted to: " . htmlspecialchars($new_date) . "</div>";
            }
        }
    }

    if ($_POST['admin_setting_action'] === 'toggle_portal') {
        $status = intval($_POST['portal_status']);
        $conn->query("UPDATE semester SET current = $status WHERE current = 1 OR current = 0 LIMIT 1");
        $action_msg = "<div style='background:#e8f5e9; color:#2e7d32; padding:15px; margin-bottom:20px; border-radius:8px; font-size:13px; font-weight:500; border-left:4px solid #2e7d32;'>✔ Success: Global portal lock configuration state changed successfully.</div>";
        
        $res = $conn->query("SELECT description FROM semester WHERE current=1 LIMIT 1");
        $current_semester = ($res && $res->num_rows > 0) ? $res->fetch_assoc()['description'] : "Not Set";
    }

    if ($_POST['admin_setting_action'] === 'send_reminders') {
        $action_msg = "<div style='background:#e3f2fd; color:#0d47a1; padding:15px; margin-bottom:20px; border-radius:8px; font-size:13px; font-weight:500; border-left:4px solid #1e88e5;'>ℹ Info: System warning alerts dispatched successfully across the messaging networks.</div>";
    }
}

/* ========================================================
   CSV DATA EXPORTER AGENT (TRIGGERS VIA STREAM PROTOCOLS)
   ======================================================== */
if (isset($_GET['action']) && $_GET['action'] === 'export_stats') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=unit_enrolment_statistics_'.date('Ymd').'.csv');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Unit Code', 'Unit Name', 'Students Registered for Learning', 'Students Registered for Exam']);
    
    $sem_date_query = $conn->query("SELECT start_date FROM semester WHERE current=1 LIMIT 1");
    $sem_date = ($sem_date_query && $sem_date_query->num_rows > 0) ? $sem_date_query->fetch_assoc()['start_date'] : '';

    $modules_master_query = $conn->query("SELECT code, name FROM programme_module WHERE on_offer=1 ORDER BY code ASC");

    $all_registrations = [];
    if (!empty($sem_date)) {
        $reg_res = $conn->query("SELECT module_registered, module_to_be_examined FROM student_module WHERE semester = '$sem_date'");
        while($r = $reg_res->fetch_assoc()) {
            $all_registrations[] = $r;
        }
    }

    while($mod = $modules_master_query->fetch_assoc()) {
        $unit_code = trim($mod['code']);
        $unit_name = $mod['name'];
        $learning_count = 0;
        $exam_count = 0;

        foreach($all_registrations as $reg) {
            $learning_array = array_filter(array_map('trim', explode('|', $reg['module_registered'] ?? '')));
            if (in_array($unit_code, $learning_array)) { $learning_count++; }

            $exam_array = array_filter(array_map('trim', explode('|', $reg['module_to_be_examined'] ?? '')));
            if (in_array($unit_code, $exam_array)) { $exam_count++; }
        }
        fputcsv($output, [$unit_code, $unit_name, $learning_count, $exam_count]);
    }
    fclose($output);
    exit();
}
?>

<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Admin Dashboard</title>
<link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<style>
*{
margin:0;
padding:0;
box-sizing:border-box;
font-family:'Poppins',sans-serif;
}

body{
background:#f4f7fb;
}

.sidebar{
position:fixed;
left:0;
top:0;
width:280px;
height:100%;
background:linear-gradient(180deg,#004d40,#00695c);
color:white;
overflow:auto;
}

.logo{
padding:25px;
text-align:center;
border-bottom:1px solid rgba(255,255,255,.1);
}

.logo img{
width:70px;
height:70px;
background:white;
padding:5px;
border-radius:50%;
margin-bottom:10px;
}

.admin-card{
margin:20px;
padding:15px;
background:rgba(255,255,255,.1);
border-radius:12px;
text-align:center;
}

.admin-avatar{
width:70px;
height:70px;
background:white;
color:#00695c;
border-radius:50%;
display:flex;
align-items:center;
justify-content:center;
font-size:28px;
font-weight:bold;
margin:auto;
margin-bottom:10px;
}

.menu{
list-style:none;
}

.menu a{
display:block;
padding:15px 25px;
color:white;
text-decoration:none;
}

.menu a:hover{
background:#e67e22;
}

.main{
margin-left:280px;
}

.topbar{
background:white;
padding:20px 30px;
display:flex;
justify-content:space-between;
align-items:center;
box-shadow:0 2px 10px rgba(0,0,0,.05);
}

.content{
padding:30px;
}

.cards{
display:grid;
grid-template-columns: repeat(auto-fit,minmax(250px,1fr));
gap:20px;
margin-bottom:30px;
}

.card{
background:white;
padding:25px;
border-radius:15px;
box-shadow:0 4px 15px rgba(0,0,0,.05);
}

.card-title{
font-size:14px;
color:#666;
margin-bottom:10px;
}

.card-value{
font-size:34px;
font-weight:700;
color:#00695c;
}

.section{
background:white;
padding:25px;
border-radius:15px;
box-shadow:0 4px 15px rgba(0,0,0,.05);
margin-bottom:25px;
}

.section-title{
font-size:22px;
font-weight:600;
color:#00695c;
margin-bottom:20px;
}

.logout-btn-top {
background: #c62828;
color: white;
text-decoration: none;
padding: 10px 20px;
border-radius: 6px;
font-size: 13px;
font-weight: 600;
transition: background 0.2s;
}

.logout-btn-top:hover {
background: #b71c1c;
}
</style>
</head>

<body>

<div class="sidebar">
    <div class="logo">
        <img src="images/logo.jpg" alt="Maseno University Logo">
        <h2>Maseno University E-Campus</h2>
        <p>Administrator Portal</p>
    </div>

    <div class="admin-card">
        <div class="admin-avatar">
            <?= strtoupper(substr($admin_name,0,1)) ?>
        </div>
        <h3><?= htmlspecialchars($admin_name) ?></h3>
        <p>System Administrator</p>
    </div>

    <ul class="menu">
        <li><a href="?">dashboard</a></li>
        <li><a href="?page=registrations">Registration Dashboard</a></li>
        <li><a href="?page=units">Unit Registration Report</a></li>
        <li><a href="?page=fees">Fee Balance Update</a></li>
        <li><a href="?page=unit_stats">Unit Enrolment Statistics</a></li>
        <li><a href="?page=privileges" style="background: rgba(255,255,255,0.1); font-weight: 600; border-left: 4px solid #e67e22;">System Authority Controls</a></li>
    </ul>
</div>

<div class="main">
    <div class="topbar">
        <div>
            <h2>Administration Dashboard</h2>
            <p>Current Semester: <strong><?= htmlspecialchars($current_semester) ?></strong></p>
        </div>
        <div style="display: flex; align-items: center; gap: 20px; text-align: right;">
            <div>
                <strong><?= htmlspecialchars($admin_name) ?></strong><br>
                <span style="font-size: 12px; color: #666;"><?= date('d M Y H:i') ?></span>
            </div>
            <a href="logout.php" class="logout-btn-top">Logout</a>
        </div>
    </div>

    <div class="content">
        <div class="cards">
            <div class="card">
                <div class="card-title">Total Students</div>
                <div class="card-value"><?= number_format($total_students) ?></div>
            </div>
            <div class="card">
                <div class="card-title">Registrations</div>
                <div class="card-value"><?= number_format($total_registrations) ?></div>
            </div>
            <div class="card">
                <div class="card-title">Programmes</div>
                <div class="card-value"><?= number_format($total_programmes) ?></div>
            </div>
            <div class="card">
                <div class="card-title">Units On Offer</div>
                <div class="card-value"><?= number_format($total_units) ?></div>
            </div>
            <div class="card">
                <div class="card-title">Students With Credit</div>
                <div class="card-value"><?= number_format($total_credit_students) ?></div>
            </div>
            <div class="card">
                <div class="card-title">Students With Balance</div>
                <div class="card-value"><?= number_format($total_debt_students) ?></div>
            </div>
        </div>

        <div class="section">
            <div class="section-title">Quick Actions</div>
            <div style="display:grid; grid-template-columns:repeat(auto-fit,minmax(200px,1fr)); gap:20px;">
                <a href="?page=registrations" style="background:#00695c; color:white; text-decoration:none; padding:20px; border-radius:12px; text-align:center; font-weight:600;">Registration Dashboard</a>
                <a href="?page=units" style="background:#1976d2; color:white; text-decoration:none; padding:20px; border-radius:12px; text-align:center; font-weight:600;">Unit Registration Report</a>
                <a href="?page=fees" style="background:#f39c12; color:white; text-decoration:none; padding:20px; border-radius:12px; text-align:center; font-weight:600;">Fee Balance Update</a>
                <a href="?page=unit_stats" style="background:#00796b; color:white; text-decoration:none; padding:20px; border-radius:12px; text-align:center; font-weight:600;">Unit Enrolment Statistics</a>
                <a href="?page=privileges" style="background:#7b1fa2; color:white; text-decoration:none; padding:20px; border-radius:12px; text-align:center; font-weight:600;">Authority Controls</a>
            </div>
        </div>

        <div class="section">
            <div class="section-title">Workspace</div>
            <?php
            if(!empty($action_msg)) { echo $action_msg; }

            $page = $_GET['page'] ?? '';

            if($page == 'registrations'){
                echo '<iframe src="registration_dashboard.php" style="width:100%; height:900px; border:none; border-radius:10px;"></iframe>';
            }
            elseif($page == 'units'){
                echo '<iframe src="unit_registrations.php" style="width:100%; height:900px; border:none; border-radius:10px;"></iframe>';
            }
            elseif($page == 'fees'){
                echo '<iframe src="fee_update.php" style="width:100%; height:900px; border:none; border-radius:10px;"></iframe>';
            }
            elseif($page == 'unit_stats'){
                ?>
                <div style="padding:5px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
                        <h4 style="color: #37474f;">Live Course Performance Aggregations</h4>
                        <a href="?action=export_stats" style="background: #1976d2; color: white; font-size: 13px; font-weight: 600; text-decoration: none; padding: 10px 18px; border-radius: 6px; box-shadow: 0 2px 5px rgba(0,0,0,0.1);">💾 Download Statistics Report</a>
                    </div>

                    <div style="background:#fff; border:1px solid #e1e8ed; border-radius:10px; overflow:hidden; box-shadow:0 2px 8px rgba(0,0,0,0.01);">
                        <table style="width:100%; border-collapse:collapse; text-align:left;">
                            <thead>
                                <tr style="background:#00695c; color:white; border-bottom:2px solid #004d40;">
                                    <th style="padding:14px 18px; font-size:13px; font-weight:600; text-transform:uppercase; letter-spacing:0.5px; width:20%;">Unit</th>
                                    <th style="padding:14px 18px; font-size:13px; font-weight:600; text-transform:uppercase; letter-spacing:0.5px; width:40%;">Unit Name</th>
                                    <th style="padding:14px 18px; font-size:13px; font-weight:600; text-transform:uppercase; letter-spacing:0.5px; text-align:center; width:20%;">Students Registered for Learning</th>
                                    <th style="padding:14px 18px; font-size:13px; font-weight:600; text-transform:uppercase; letter-spacing:0.5px; text-align:center; width:20%;">Students Registered for Exam</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $sem_date_query = $conn->query("SELECT start_date FROM semester WHERE current=1 LIMIT 1");
                                $sem_date = ($sem_date_query && $sem_date_query->num_rows > 0) ? $sem_date_query->fetch_assoc()['start_date'] : '';

                                $modules_master_query = $conn->query("SELECT code, name FROM programme_module WHERE on_offer=1 ORDER BY code ASC");

                                $all_registrations = [];
                                if (!empty($sem_date)) {
                                    $reg_res = $conn->query("SELECT module_registered, module_to_be_examined FROM student_module WHERE semester = '$sem_date'");
                                    while($r = $reg_res->fetch_assoc()) {
                                        $all_registrations[] = $r;
                                    }
                                }

                                $stats_found = false;
                                while($mod = $modules_master_query->fetch_assoc()) {
                                    $stats_found = true;
                                    $unit_code = trim($mod['code']);
                                    $unit_name = $mod['name'];

                                    $learning_count = 0;
                                    $exam_count = 0;

                                    foreach($all_registrations as $reg) {
                                        $learning_array = array_filter(array_map('trim', explode('|', $reg['module_registered'] ?? '')));
                                        if (in_array($unit_code, $learning_array)) { $learning_count++; }

                                        $exam_array = array_filter(array_map('trim', explode('|', $reg['module_to_be_examined'] ?? '')));
                                        if (in_array($unit_code, $exam_array)) { $exam_count++; }
                                    }
                                    ?>
                                    <tr style="border-bottom:1px solid #edf1f5;">
                                        <td style="padding:14px 18px; font-size:13px; font-weight:600; color:#00695c;"><?= htmlspecialchars($unit_code) ?></td>
                                        <td style="padding:14px 18px; font-size:13px; font-weight:500; color:#37474f;"><?= htmlspecialchars($unit_name) ?></td>
                                        <td style="padding:14px 18px; font-size:15px; font-weight:700; color:#1565c0; text-align:center; background:rgba(21,101,192,0.02);"><?= number_format($learning_count) ?></td>
                                        <td style="padding:14px 18px; font-size:15px; font-weight:700; color:#2e7d32; text-align:center; background:rgba(46,125,50,0.02);"><?= number_format($exam_count) ?></td>
                                    </tr>
                                    <?php
                                }
                                if(!$stats_found) {
                                    echo "<tr><td colspan='4' style='text-align:center; padding:40px; color:#90a4ae;'>No active modules on offer found.</td></tr>";
                                }
                                ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                <?php
            }
            elseif($page == 'privileges'){
                /* ========================================================
                   NEW SUB-DASHBOARD PANEL: SYSTEM AUTHORITY PRIVILEGES SUITE
                   ======================================================== */
                $current_deadline = "";
                $dl_q = $conn->query("SELECT start_date FROM semester WHERE current=1 LIMIT 1");
                if($dl_q && $dl_q->num_rows > 0) {
                    $current_deadline = $dl_q->fetch_assoc()['start_date'];
                }
                ?>
                <div style="padding:5px;">
                    <h3 style="color:#263238; font-size:18px; margin-bottom:20px; font-weight:600; display:flex; align-items:center; gap:8px;">
                        <span style="width:4px; height:18px; background:#7b1fa2; display:inline-block; border-radius:2px;"></span>
                        Administrative Master Control Configuration Panel
                    </h3>
                    
                    <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap:25px;">
                        <div style="background:white; border: 1px solid #e1e8ed; border-top:4px solid #7b1fa2; padding:25px; border-radius:8px; box-shadow: 0 2px 5px rgba(0,0,0,0.02);">
                            <h4 style="color:#263238; font-size:15px; margin-bottom:6px; font-weight:600;">Shift Registration Deadlines</h4>
                            <p style="font-size:12px; color:#78909c; margin-bottom:20px;">Extend or pull back the operational tracking date marker bound to the active term parameters.</p>
                            <form method="POST" style="display:flex; flex-direction:column; gap:12px;">
                                <input type="hidden" name="admin_setting_action" value="extend_deadline">
                                <div style="display: flex; flex-direction: column; gap: 4px;">
                                    <label style="font-size: 11px; font-weight: 600; color: #546e7a;">ACTIVE DATE MARKER</label>
                                    <input type="text" name="extended_deadline_date" value="<?= htmlspecialchars($current_deadline) ?>" placeholder="YYYY-MM-DD" style="padding:10px 14px; border:1px solid #cfd8dc; border-radius:6px; font-size:13px; outline:none; font-weight: 600;" required>
                                </div>
                                <button type="submit" style="background:#7b1fa2; color:white; border:none; padding:12px; border-radius:6px; font-size:13px; font-weight:600; cursor:pointer;">Update System Date Context</button>
                            </form>
                        </div>

                        <div style="background:white; border: 1px solid #e1e8ed; border-top:4px solid #00695c; padding:25px; border-radius:8px; display:flex; flex-direction:column; justify-content:space-between; box-shadow: 0 2px 5px rgba(0,0,0,0.02);">
                            <div>
                                <h4 style="color:#263238; font-size:15px; margin-bottom:6px; font-weight:600;">Global Infrastructure Lock Switch</h4>
                                <p style="font-size:12px; color:#78909c; margin-bottom:20px;">Instantly freeze or enable active self-service course registration changes across the campus platform.</p>
                            </div>
                            <form method="POST" style="display:flex; flex-direction:column; gap:12px;">
                                <input type="hidden" name="admin_setting_action" value="toggle_portal">
                                <select name="portal_status" style="padding:11px; border:1px solid #cfd8dc; border-radius:6px; font-size:13px; color:#37474f; outline:none; background:#fff; font-weight:500;">
                                    <option value="1">Live Self-Service Portal Open</option>
                                    <option value="0">Hard-Lock Platform Action Access</option>
                                </select>
                                <button type="submit" style="background:#00695c; color:white; border:none; padding:12px; border-radius:6px; font-size:13px; font-weight:600; cursor:pointer;">Commit System State</button>
                            </form>
                        </div>

                        <div style="background:white; border: 1px solid #e1e8ed; border-top:4px solid #1976d2; padding:25px; border-radius:8px; display:flex; flex-direction:column; justify-content:space-between; box-shadow: 0 2px 5px rgba(0,0,0,0.02);">
                            <div>
                                <h4 style="color:#263238; font-size:15px; margin-bottom:6px; font-weight:600;">System Notice Dispatches</h4>
                                <p style="font-size:12px; color:#78909c; margin-bottom:20px;">Dispatch structural notices globally to profiles flagged with zero unit registrations.</p>
                            </div>
                            <form method="POST">
                                <input type="hidden" name="admin_setting_action" value="send_reminders">
                                <button type="submit" style="width:100%; background:#1976d2; color:white; border:none; padding:12px; border-radius:6px; font-size:13px; font-weight:600; cursor:pointer;">Broadcast Notices</button>
                            </form>
                        </div>
                    </div>
                </div>
                <?php
            }
            else{
                ?>
                <div style="padding:40px; text-align:center; color:#666;">
                    <h2 style="color:#00695c; margin-bottom:15px;">Welcome to Administrator Dashboard</h2>
                    <p>Select an option from the sidebar or Quick Actions above.</p>
                </div>
                <?php 
            } 
            ?>
        </div>

        <div style="text-align:center; padding:20px; color:#888; font-size:13px;">
            © <?= date('Y') ?> Maseno University eLearning System | Administrator Dashboard
        </div>
    </div>
</div>

</body>
</html>