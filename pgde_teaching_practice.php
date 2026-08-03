<?php
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();
require 'db.php';

function h(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/**
 * Split a pipe-separated string into cleaned, uppercase unit codes.
 */
function parse_unit_string(?string $str): array
{
    if ($str === null || trim($str) === '') {
        return [];
    }
    $parts = explode('|', $str);
    $cleaned = [];
    foreach ($parts as $p) {
        $p = strtoupper(trim($p));
        if ($p !== '') {
            $cleaned[] = $p;
        }
    }
    return array_values(array_unique($cleaned));
}

/**
 * Convert an array of unit codes to a pipe-separated string ending with |.
 */
function build_unit_pipe_string(array $units): string
{
    $cleaned = [];
    foreach ($units as $u) {
        $u = strtoupper(trim((string)$u));
        if ($u !== '') {
            $cleaned[] = $u;
        }
    }
    $cleaned = array_values(array_unique($cleaned));
    return empty($cleaned) ? '' : implode('|', $cleaned) . '|';
}

/**
 * Fetch student profile from student_new or student table.
 */
function fetch_student_profile(mysqli $conn, string $admission_no): ?array
{
    $stmt = $conn->prepare("
        SELECT s.admission_no, s.name, s.programme_id, p.name AS programme_name, p.code AS programme_code
        FROM student_new s
        LEFT JOIN programme p ON p.id = s.programme_id
        WHERE LOWER(TRIM(s.admission_no)) = LOWER(TRIM(?))
        LIMIT 1
    ");
    $stmt->bind_param('s', $admission_no);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    if ($res) {
        return $res;
    }

    $stmt2 = $conn->prepare("
        SELECT s.admission_no, s.name, s.programme_id, p.name AS programme_name, p.code AS programme_code
        FROM student s
        LEFT JOIN programme p ON p.id = s.programme_id
        WHERE LOWER(TRIM(s.admission_no)) = LOWER(TRIM(?))
        LIMIT 1
    ");
    $stmt2->bind_param('s', $admission_no);
    $stmt2->execute();
    return $stmt2->get_result()->fetch_assoc() ?: null;
}

if (!isset($_SESSION['admission_no']) || empty($_SESSION['admission_no'])) {
    header("Location: login.php");
    exit();
}

$admission_no = $_SESSION['admission_no'];
$message = '';

// 1. Fetch Student Profile
$student = fetch_student_profile($conn, $admission_no);
$is_pgde = ($student && (int)($student['programme_id'] ?? 0) === 2);

// 2. Fetch Current Semester
$res_curr = $conn->query("SELECT * FROM semester WHERE current = 1 LIMIT 1");
$current_semester = ($res_curr && $res_curr->num_rows > 0) ? $res_curr->fetch_assoc() : null;

// 3 & 4. Fetch All Past Semester Registrations (All Semesters EXCEPT Current Semester)
$previous_all_units = [];
$past_semesters_list = [];
if ($current_semester && !empty($current_semester['start_date'])) {
    $stmt_past_reg = $conn->prepare("
        SELECT sm.semester, sm.module_registered, s.description AS sem_desc
        FROM student_module sm
        LEFT JOIN semester s ON s.start_date = sm.semester
        WHERE LOWER(TRIM(sm.admission_no)) = LOWER(TRIM(?))
        AND sm.semester < ?
        ORDER BY sm.semester ASC
    ");
    $stmt_past_reg->bind_param('ss', $admission_no, $current_semester['start_date']);
    $stmt_past_reg->execute();
    $past_res = $stmt_past_reg->get_result();
    while ($p_row = $past_res->fetch_assoc()) {
        $past_semesters_list[] = $p_row['sem_desc'] ?? $p_row['semester'];
        $units = parse_unit_string($p_row['module_registered'] ?? '');
        foreach ($units as $u) {
            $previous_all_units[] = $u;
        }
    }
}
$previous_all_units = array_values(array_unique($previous_all_units));
$has_past_registrations = !empty($past_semesters_list);

// 5 & 6. Filter Out Excluded Units (EDU 521 & ECT 540)
$excluded_units = ['EDU 521', 'ECT 540'];
$eligible_units = array_values(array_filter($previous_all_units, function ($unit) use ($excluded_units) {
    return !in_array(strtoupper(trim($unit)), $excluded_units, true);
}));
$eligible_unit_count = count($eligible_units);

// 7. Unit Count Rule (minimum 18 units across previous semesters)
$meets_unit_count_rule = ($eligible_unit_count >= 18);

// 8. Search All Records to check if ECT 540 is already registered in ANY semester
$already_registered_ect540 = false;
$stmt_all_reg = $conn->prepare("
    SELECT module_registered, module_to_be_examined
    FROM student_module
    WHERE LOWER(TRIM(admission_no)) = LOWER(TRIM(?))
");
$stmt_all_reg->bind_param('s', $admission_no);
$stmt_all_reg->execute();
$all_reg_res = $stmt_all_reg->get_result();
while ($row = $all_reg_res->fetch_assoc()) {
    $reg_list = parse_unit_string($row['module_registered'] ?? '');
    $exm_list = parse_unit_string($row['module_to_be_examined'] ?? '');
    if (in_array('ECT 540', $reg_list, true) || in_array('ECT 540', $exm_list, true)) {
        $already_registered_ect540 = true;
        break;
    }
}

// Overall Eligibility Determination
$is_eligible = ($is_pgde && $current_semester && $has_past_registrations && $meets_unit_count_rule && !$already_registered_ect540);

// POST Handling: Registration Request
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['action']) && $_POST['action'] === 'register_ect540') {
    if (!$is_pgde) {
        $message = "<div class='alert alert-danger'>This registration page is only available to PGDE students.</div>";
    } elseif ($already_registered_ect540) {
        $message = "<div class='alert alert-warning'>You have already registered for Teaching Practice (ECT 540).</div>";
    } elseif (!$current_semester) {
        $message = "<div class='alert alert-danger'>No active current semester has been configured.</div>";
    } elseif (!$has_past_registrations) {
        $message = "<div class='alert alert-danger'>No previous semester registration records found. Cannot verify eligibility.</div>";
    } elseif (!$meets_unit_count_rule) {
        $message = "<div class='alert alert-danger'>Eligibility check failed: You must have at least 18 eligible registered units across previous semesters. Current count: {$eligible_unit_count}.</div>";
    } else {
        // Perform insertion/update into student_module
        try {
            $conn->begin_transaction();

            $stmt_curr_reg = $conn->prepare("
                SELECT id, module_registered, module_to_be_examined
                FROM student_module
                WHERE LOWER(TRIM(admission_no)) = LOWER(TRIM(?))
                AND semester = ?
                LIMIT 1
            ");
            $stmt_curr_reg->bind_param('ss', $admission_no, $current_semester['start_date']);
            $stmt_curr_reg->execute();
            $curr_reg = $stmt_curr_reg->get_result()->fetch_assoc();

            $has_module_reg_date = false;
            $col_check = $conn->query("SHOW COLUMNS FROM student_module LIKE 'module_reg_date'");
            if ($col_check && $col_check->num_rows > 0) {
                $has_module_reg_date = true;
            }

            if ($curr_reg) {
                $reg_units = parse_unit_string($curr_reg['module_registered'] ?? '');
                $exm_units = parse_unit_string($curr_reg['module_to_be_examined'] ?? '');

                if (!in_array('ECT 540', $reg_units, true)) {
                    $reg_units[] = 'ECT 540';
                }
                if (!in_array('ECT 540', $exm_units, true)) {
                    $exm_units[] = 'ECT 540';
                }

                $reg_str = build_unit_pipe_string($reg_units);
                $exm_str = build_unit_pipe_string($exm_units);

                if ($has_module_reg_date) {
                    $stmt_upd = $conn->prepare("
                        UPDATE student_module
                        SET module_registered = ?, module_to_be_examined = ?, date_registered = NOW(), module_reg_date = NOW()
                        WHERE id = ?
                    ");
                } else {
                    $stmt_upd = $conn->prepare("
                        UPDATE student_module
                        SET module_registered = ?, module_to_be_examined = ?, date_registered = NOW()
                        WHERE id = ?
                    ");
                }
                $stmt_upd->bind_param('ssi', $reg_str, $exm_str, $curr_reg['id']);
                $stmt_upd->execute();
            } else {
                $reg_str = 'ECT 540|';
                $exm_str = 'ECT 540|';

                if ($has_module_reg_date) {
                    $stmt_ins = $conn->prepare("
                        INSERT INTO student_module
                            (admission_no, semester, module_registered, module_to_be_examined, module_cost, fee_bal, date_registered, module_reg_date)
                        VALUES (?, ?, ?, ?, 0, 0, NOW(), NOW())
                    ");
                } else {
                    $stmt_ins = $conn->prepare("
                        INSERT INTO student_module
                            (admission_no, semester, module_registered, module_to_be_examined, module_cost, fee_bal, date_registered)
                        VALUES (?, ?, ?, ?, 0, 0, NOW())
                    ");
                }
                $stmt_ins->bind_param('ssss', $admission_no, $current_semester['start_date'], $reg_str, $exm_str);
                $stmt_ins->execute();
            }

            $conn->commit();
            $message = "<div class='alert alert-success'><i class='fa-solid fa-circle-check me-2'></i>Teaching Practice (ECT 540) registered successfully.</div>";
            $already_registered_ect540 = true;
            $is_eligible = false;
        } catch (Throwable $e) {
            $conn->rollback();
            $message = "<div class='alert alert-danger'><i class='fa-solid fa-triangle-exclamation me-2'></i>Registration failed: " . h($e->getMessage()) . "</div>";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>PGDE Teaching Practice (ECT 540) Registration</title>
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Font Awesome Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Roboto:wght@300;400;500;700&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: 'Roboto', sans-serif;
            background-color: #f4f7fb;
            color: #333;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }
        .topbar {
            background-color: #00695c;
            color: #ffffff;
            padding: 16px 24px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        .topbar h1 {
            font-size: 20px;
            font-weight: 500;
            margin: 0;
        }
        .main-container {
            max-width: 860px;
            margin: 35px auto;
            padding: 0 15px;
            flex-grow: 1;
        }
        .card-custom {
            background: #ffffff;
            border: 0;
            border-radius: 12px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.06);
            overflow: hidden;
        }
        .card-header-custom {
            background: #08a4d8;
            color: #ffffff;
            padding: 20px 24px;
        }
        .card-header-custom h2 {
            font-size: 20px;
            font-weight: 600;
            margin: 0;
        }
        .card-header-custom p {
            font-size: 13px;
            margin: 4px 0 0 0;
            opacity: 0.9;
        }
        .meta-row {
            padding: 12px 0;
            border-bottom: 1px solid #f0f3f6;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 14px;
        }
        .meta-row:last-child {
            border-bottom: 0;
        }
        .meta-label {
            color: #64748b;
            font-weight: 500;
        }
        .meta-val {
            font-weight: 600;
            color: #1e293b;
            text-align: right;
        }
        .badge-check {
            font-size: 13px;
            padding: 6px 12px;
            border-radius: 20px;
            font-weight: 600;
        }
        .unit-pill {
            display: inline-block;
            background: #e0f2fe;
            color: #0369a1;
            padding: 4px 10px;
            border-radius: 15px;
            font-size: 12px;
            font-weight: 600;
            margin: 2px;
        }
        .unit-pill.excluded {
            background: #f1f5f9;
            color: #94a3b8;
            text-decoration: line-through;
        }
        .btn-register {
            background-color: #16a34a;
            color: #ffffff;
            font-weight: 600;
            padding: 12px 28px;
            font-size: 16px;
            border-radius: 8px;
            border: 0;
            transition: all 0.2s ease;
        }
        .btn-register:hover {
            background-color: #15803d;
            color: #ffffff;
        }
        .btn-back {
            background-color: #64748b;
            color: #ffffff;
            text-decoration: none;
            padding: 10px 20px;
            border-radius: 6px;
            font-weight: 500;
            font-size: 14px;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: background 0.2s;
        }
        .btn-back:hover {
            background-color: #475569;
            color: #ffffff;
        }
    </style>
</head>
<body>

<div class="topbar">
    <div class="container-fluid d-flex justify-content-between align-items-center">
        <h1><i class="fa-solid fa-graduation-cap me-2"></i>Maseno University eCampus | PGDE Module Registration</h1>
        <a href="modules.php" class="btn btn-sm btn-outline-light"><i class="fa-solid fa-arrow-left me-1"></i> Dashboard</a>
    </div>
</div>

<div class="main-container">
    <?= $message ?>

    <?php if (!$is_pgde): ?>
        <div class="card card-custom">
            <div class="card-body p-4 text-center">
                <div class="mb-3 text-danger">
                    <i class="fa-solid fa-circle-xmark fa-3x"></i>
                </div>
                <h4 class="text-danger fw-bold mb-2">Access Restricted</h4>
                <p class="text-muted mb-4">This registration page is only available to PGDE students.</p>
                <a href="modules.php" class="btn-back"><i class="fa-solid fa-arrow-left"></i> Return to Dashboard</a>
            </div>
        </div>
    <?php else: ?>
        <div class="card card-custom">
            <div class="card-header-custom">
                <h2>Teaching Practice (ECT 540) Registration</h2>
                <p>Postgraduate Diploma in Education (PGDE) Eligibility Verification</p>
            </div>
            <div class="card-body p-4">

                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <div class="meta-row">
                            <span class="meta-label"><i class="fa-solid fa-user me-2 text-primary"></i>Student Name</span>
                            <span class="meta-val"><?= h($student['name'] ?? 'N/A') ?></span>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="meta-row">
                            <span class="meta-label"><i class="fa-solid fa-id-card me-2 text-primary"></i>Admission Number</span>
                            <span class="meta-val"><?= h($student['admission_no'] ?? $admission_no) ?></span>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="meta-row">
                            <span class="meta-label"><i class="fa-solid fa-book-open me-2 text-primary"></i>Programme</span>
                            <span class="meta-val">
                                <?= h($student['programme_name'] ?? 'PGDE') ?>
                                <span class="badge bg-success ms-1"><i class="fa-solid fa-check"></i> PGDE</span>
                            </span>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="meta-row">
                            <span class="meta-label"><i class="fa-solid fa-calendar-day me-2 text-primary"></i>Current Semester</span>
                            <span class="meta-val"><?= h($current_semester['description'] ?? $current_semester['start_date'] ?? 'N/A') ?></span>
                        </div>
                    </div>
                    <div class="col-md-12">
                        <div class="meta-row">
                            <span class="meta-label"><i class="fa-solid fa-clock-rotate-left me-2 text-primary"></i>Evaluated Previous Semesters</span>
                            <span class="meta-val">
                                <?php if (!empty($past_semesters_list)): ?>
                                    <?= h(implode(', ', array_unique($past_semesters_list))) ?>
                                    <span class="badge bg-success ms-1"><i class="fa-solid fa-check"></i> Evaluated</span>
                                <?php else: ?>
                                    <span class="text-danger"><i class="fa-solid fa-xmark"></i> No Past Registration Found</span>
                                <?php endif; ?>
                            </span>
                        </div>
                    </div>
                </div>

                <hr class="my-4">

                <h5 class="fw-bold mb-3"><i class="fa-solid fa-list-check me-2 text-primary"></i>Cumulative Past Semesters Unit Analysis</h5>

                <div class="mb-3">
                    <p class="mb-1 text-secondary font-semibold" style="font-size:14px;"><strong>All Registered Units Across Previous Semesters:</strong></p>
                    <div>
                        <?php if (empty($previous_all_units)): ?>
                            <span class="text-muted italic">No registered units found across previous semesters.</span>
                        <?php else: ?>
                            <?php foreach ($previous_all_units as $u): ?>
                                <?php $is_ex = in_array($u, $excluded_units, true); ?>
                                <span class="unit-pill <?= $is_ex ? 'excluded' : '' ?>" title="<?= $is_ex ? 'Excluded from count (EDU 521 / ECT 540)' : 'Eligible Unit' ?>">
                                    <?= h($u) ?> <?= $is_ex ? '(Excluded)' : '' ?>
                                </span>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="bg-light p-3 rounded-3 mb-4 border">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <span class="fw-bold text-secondary">Eligible Units Count (min. 18):</span>
                        <span class="fs-5 fw-bold <?= $meets_unit_count_rule ? 'text-success' : 'text-danger' ?>">
                            <?= $eligible_unit_count ?> / 18 Units
                        </span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center">
                        <span class="fw-bold text-secondary">Overall Status:</span>
                        <div>
                            <?php if ($already_registered_ect540): ?>
                                <span class="badge bg-warning text-dark badge-check"><i class="fa-solid fa-triangle-exclamation me-1"></i> ALREADY REGISTERED</span>
                            <?php elseif ($is_eligible): ?>
                                <span class="badge bg-success badge-check"><i class="fa-solid fa-circle-check me-1"></i> ELIGIBLE</span>
                            <?php else: ?>
                                <span class="badge bg-danger badge-check"><i class="fa-solid fa-circle-xmark me-1"></i> NOT ELIGIBLE</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if ($already_registered_ect540): ?>
                    <div class="alert alert-info d-flex align-items-center mb-4" role="alert">
                        <i class="fa-solid fa-info-circle fa-lg me-3"></i>
                        <div>
                            <strong>Notice:</strong> You have already registered for Teaching Practice (ECT 540). Duplicate registration is not permitted.
                        </div>
                    </div>
                <?php elseif (!$meets_unit_count_rule): ?>
                    <div class="alert alert-warning d-flex align-items-center mb-4" role="alert">
                        <i class="fa-solid fa-triangle-exclamation fa-lg me-3"></i>
                        <div>
                            <strong>Ineligible for Registration:</strong> You have registered <strong><?= $eligible_unit_count ?></strong> eligible units out of the required minimum <strong>18</strong> in the previous semester (excluding EDU 521 and ECT 540).
                        </div>
                    </div>
                <?php endif; ?>

                <div class="d-flex justify-content-between align-items-center mt-4">
                    <a href="modules.php" class="btn-back"><i class="fa-solid fa-arrow-left"></i> Return to Dashboard</a>

                    <?php if ($is_eligible): ?>
                        <form method="post" onsubmit="return confirm('Confirm registration for Teaching Practice (ECT 540)?');">
                            <input type="hidden" name="action" value="register_ect540">
                            <button type="submit" class="btn-register">
                                <i class="fa-solid fa-graduation-cap me-2"></i>Register ECT 540 Teaching Practice
                            </button>
                        </form>
                    <?php endif; ?>
                </div>

            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Bootstrap 5 JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
