<?php
if (session_status() === PHP_SESSION_NONE) {
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();
}
require 'db.php';

if (!isset($_SESSION['admission_no'])) {
    header("Location: login.php");
    exit();
}

$admission_no = $_SESSION['admission_no'];

// 1. Get current active semester parameters
$res = $conn->query("SELECT * FROM semester WHERE current=1 LIMIT 1");
if (!$res || $res->num_rows == 0) {
    die("No active semester found.");
}
$currentSemester = $res->fetch_assoc();
$semester_date = $currentSemester['start_date'];
$semester_desc = $currentSemester['description'] ?? $semester_date;

// 2. Get Student Program & Cost parameters
$stmt = $conn->prepare("SELECT programme_id FROM student_new WHERE admission_no = ?");
$stmt->bind_param("s", $admission_no);
$stmt->execute();
$student = $stmt->get_result()->fetch_assoc();
$programme_id = $student['programme_id'] ?? 0;

$stmt = $conn->prepare("SELECT fee_per_module FROM programme WHERE id = ?");
$stmt->bind_param("i", $programme_id);
$stmt->execute();
$programme = $stmt->get_result()->fetch_assoc();
$fee_per_module = $programme['fee_per_module'] ?? 0;

// Fetch current fee balance BEFORE registration blocks execute
$stmt = $conn->prepare("SELECT fee_bal FROM student_fee_bal WHERE adm_no = ?");
$stmt->bind_param("s", $admission_no);
$stmt->execute();
$fee_row = $stmt->get_result()->fetch_assoc();
$current_balance = $fee_row['fee_bal'] ?? 0; // e.g., 316000 means they owe money

// 3. Process Checkbox array inputs
$new_modules = isset($_POST['modules']) ? $_POST['modules'] : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Fetch existing registration data to calculate added units precisely
    $stmt = $conn->prepare("SELECT id, module_registered, module_to_be_examined FROM student_module WHERE admission_no = ? AND semester = ?");
    $stmt->bind_param("ss", $admission_no, $semester_date);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();

    $old_registered = [];
    $existing_exams = [];
    if ($existing) {
        if (!empty($existing['module_registered'])) {
            $old_registered = array_filter(explode('|', $existing['module_registered']));
        }
        if (!empty($existing['module_to_be_examined'])) {
            $existing_exams = array_filter(explode('|', $existing['module_to_be_examined']));
        }
    }

    // Calculate variations
    $added_units = array_diff($new_modules, $old_registered);
    $units_added_count = count($added_units);
    $total_cost_addition = $units_added_count * $fee_per_module;

    /* ==========================================================
       CORRECTED FINANCIAL GATEKEEPER:
       If they have a positive fee balance (meaning they owe money), 
       or if adding these units pushes them into owing money, block them.
       ========================================================== */
    $projected_balance = $current_balance + $total_cost_addition;

    // BLOCK if they already owe money (current_balance > 0) 
    // OR if the new registration cost pushes them over their deposit credit.
    if (($current_balance > 0 || $projected_balance > 0) && $total_cost_addition > 0) {
        ?>
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset="utf-8">
            <title>Registration Blocked</title>
            <link href="https://fonts.googleapis.com/css2?family=Roboto:wght@400;500;700&display=swap" rel="stylesheet">
            <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
            <style>
                body { font-family: 'Roboto', sans-serif; background: #f4f7fb; padding: 40px 20px; color: #333; display: flex; justify-content: center; }
                .receipt-card { background: white; max-width: 600px; width: 100%; padding: 30px; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,0.06); border-top: 4px solid #b71c1c; }
                .error-header { display: flex; align-items: center; gap: 12px; color: #b71c1c; margin-bottom: 25px; }
                .error-header i { font-size: 28px; }
                .error-header h2 { font-size: 22px; font-weight: 500; }
                .msg-body { font-size: 14.5px; line-height: 1.6; color: #555; margin-bottom: 25px; background: #fff8f8; padding: 15px; border-radius: 6px; border-left: 4px solid #b71c1c; }
                .btn-ret { display: inline-block; background: #78909c; color: white; text-decoration: none; padding: 12px 30px; border-radius: 6px; font-weight: 500; font-size: 14px; transition: background .2s; text-align: center; width: 100%; }
                .btn-ret:hover { background: #546e7a; }
            </style>
        </head>
        <body>
            <div class="receipt-card">
                <div class="error-header">
                    <i class="fa-solid fa-circle-xmark"></i>
                    <h2>Registration Blocked: Outstanding Balance Hold</h2>
                </div>
                <div class="msg-body">
                    <strong>Transaction Aborted!</strong> You have an outstanding balance invoice on your account.<br><br>
                    Current Owed Invoice Account: <strong>KES <?= number_format($current_balance, 2) ?></strong>.<br>
                    Additional Registration Cost: <strong>KES <?= number_format($total_cost_addition, 2) ?></strong>.<br><br>
                    Please settle your account status balance before acquiring further modular units.
                </div>
                <a href="modules.php?page=register" class="btn-ret"><i class="fa fa-arrow-left"></i> Return to Unit Selection Matrix</a>
            </div>
        </body>
        </html>
        <?php
        exit(); // Abort database storage actions
    }

    // Merge old structural data with new updates safely
    $final_registered = array_filter(array_unique(array_merge($old_registered, $new_modules)));
    $final_exams = array_filter(array_unique(array_merge($existing_exams, $new_modules)));

    $registered_string = implode('|', $final_registered) . '|';
    $exams_string = implode('|', $final_exams) . '|';

    if ($existing) {
        $stmt = $conn->prepare("UPDATE student_module SET module_registered = ?, module_to_be_examined = ? WHERE id = ?");
        $stmt->bind_param("ssi", $registered_string, $exams_string, $existing['id']);
        $stmt->execute();
    } else {
        $stmt = $conn->prepare("INSERT INTO student_module (admission_no, semester, module_registered, module_to_be_examined) VALUES (?, ?, ?, ?)");
        $stmt->bind_param("ssss", $admission_no, $semester_date, $registered_string, $exams_string);
        $stmt->execute();
    }

    // Since they owe more money now, we ADD the registration cost to their debt balance.
    if ($total_cost_addition > 0) {
        $upd_fee = $conn->prepare("UPDATE student_fee_bal SET fee_bal = fee_bal + ?, last_updated = NOW(), last_action = 'UNIT_REGISTRATION', last_action_details = ? WHERE adm_no = ?");
        $details_str = "Registered " . $units_added_count . " Units for " . $semester_desc;
        $upd_fee->bind_param("dss", $total_cost_addition, $details_str, $admission_no);
        $upd_fee->execute();
    }

    // Refreshed balance view
    $stmt = $conn->prepare("SELECT fee_bal FROM student_fee_bal WHERE adm_no = ?");
    $stmt->bind_param("s", $admission_no);
    $stmt->execute();
    $updated_balance = $stmt->get_result()->fetch_assoc()['fee_bal'] ?? 0;
    ?>
    <!DOCTYPE html>
    <html>
    <head>
        <meta charset="utf-8">
        <title>Registration Status</title>
        <link href="https://fonts.googleapis.com/css2?family=Roboto:wght@400;500;700&display=swap" rel="stylesheet">
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
        <style>
            body { font-family: 'Roboto', sans-serif; background: #f4f7fb; padding: 40px 20px; color: #333; display: flex; justify-content: center; }
            .receipt-card { background: white; max-width: 600px; width: 100%; padding: 30px; border-radius: 12px; box-shadow: 0 4px 20px rgba(0,0,0,0.06); border-top: 4px solid #00695c; }
            .success-header { display: flex; align-items: center; gap: 12px; color: #2e7d32; margin-bottom: 25px; }
            .success-header i { font-size: 28px; }
            .success-header h2 { font-size: 22px; font-weight: 500; }
            .meta-table { width: 100%; border-collapse: collapse; margin-bottom: 25px; }
            .meta-table td { padding: 12px 0; border-bottom: 1px solid #eee; font-size: 14.5px; }
            .meta-table td.lbl { color: #666; font-weight: 500; width: 40%; }
            .meta-table td.val { color: #111; font-weight: bold; text-align: right; }
            .btn-ret { display: inline-block; background: #00695c; color: white; text-decoration: none; padding: 12px 30px; border-radius: 6px; font-weight: 500; font-size: 14px; transition: background .2s; text-align: center; width: 100%; box-shadow: 0 4px 12px rgba(0,105,92,0.15); }
            .btn-ret:hover { background: #004d40; }
        </style>
    </head>
    <body>
        <div class="receipt-card">
            <div class="success-header">
                <i class="fa-solid fa-circle-check"></i>
                <h2>Registration Saved Successfully</h2>
            </div>
            
            <table class="meta-table">
                <tr>
                    <td class="lbl">Semester Session</td>
                    <td class="val" style="color: #00695c;"><?= htmlspecialchars($semester_desc) ?></td>
                </tr>
                <tr>
                    <td class="lbl">Current Registered Units</td>
                    <td class="val" style="font-size: 12px; font-weight: 500; word-break: break-all; max-width: 300px;">
                        <?= !empty($final_registered) ? implode(', ', $final_registered) : 'None' ?>
                    </td>
                </tr>
                <tr>
                    <td class="lbl">Total Registered Units</td>
                    <td class="val"><?= count($final_registered) ?></td>
                </tr>
                <tr>
                    <td class="lbl">New Units Added</td>
                    <td class="val" style="color:#e67e22;"><?= $units_added_count ?></td>
                </tr>
                <tr>
                    <td class="lbl">Additional Cost Charged</td>
                    <td class="val">KES <?= number_format($total_cost_addition, 2) ?></td>
                </tr>
                <tr>
                    <td class="lbl">Updated Fee Balance</td>
                    <td class="val" style="color: #b71c1c; font-size: 16px;">KES <?= number_format($updated_balance, 2) ?></td>
                </tr>
            </table>

            <a href="modules.php?page=register" class="btn-ret"><i class="fa fa-arrow-left"></i> Return to Registration</a>
        </div>
    </body>
    </html>
    <?php
}
?>
