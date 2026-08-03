<?php
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();
require 'db.php';

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function unit_list_from_pipe(?string $value): array
{
    $items = array_filter(array_map('trim', explode('|', (string)$value)));
    $items = array_map('strtoupper', $items);
    return array_values(array_unique($items));
}

function unit_pipe_from_list(array $items): string
{
    $items = array_values(array_unique(array_filter(array_map(function ($item) {
        return strtoupper(trim((string)$item));
    }, $items))));

    return empty($items) ? '' : implode('|', $items) . '|';
}

function same_units(array $left, array $right): bool
{
    sort($left);
    sort($right);
    return $left === $right;
}

function fetch_current_semester(mysqli $conn): array
{
    $res = $conn->query("SELECT start_date, description FROM semester WHERE current = 1 LIMIT 1");
    if (!$res || $res->num_rows === 0) {
        die('No active current semester has been configured.');
    }

    return $res->fetch_assoc();
}

function fetch_student(mysqli $conn, string $admission_no): ?array
{
    $stmt = $conn->prepare("
        SELECT s.admission_no, s.name, s.programme_id, p.name AS programme_name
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
        SELECT s.admission_no, s.name, s.programme_id, p.name AS programme_name
        FROM student s
        LEFT JOIN programme p ON p.id = s.programme_id
        WHERE LOWER(TRIM(s.admission_no)) = LOWER(TRIM(?))
        LIMIT 1
    ");
    $stmt2->bind_param('s', $admission_no);
    $stmt2->execute();
    return $stmt2->get_result()->fetch_assoc() ?: null;
}

function fetch_registration(mysqli $conn, string $admission_no, string $semester): ?array
{
    $stmt = $conn->prepare("SELECT * FROM student_module WHERE LOWER(TRIM(admission_no)) = LOWER(TRIM(?)) AND semester = ? LIMIT 1");
    $stmt->bind_param('ss', $admission_no, $semester);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

function fetch_programme_units(mysqli $conn, int $programme_id, array $current_units): array
{
    $stmt = $conn->prepare("
        SELECT code, name
        FROM programme_module
        WHERE programme_id = ? AND on_offer = 1
        ORDER BY code ASC
    ");
    $stmt->bind_param('i', $programme_id);
    $stmt->execute();
    $res = $stmt->get_result();

    $units = [];
    while ($row = $res->fetch_assoc()) {
        $units[strtoupper(trim($row['code']))] = $row['name'];
    }

    foreach ($current_units as $code) {
        if (!isset($units[$code])) {
            $units[$code] = 'Current Registered Unit';
        }
    }

    ksort($units);
    return $units;
}

function fetch_pending_student_request(mysqli $conn, string $admission_no, string $semester): ?array
{
    $stmt = $conn->prepare("
        SELECT *
        FROM unit_registration_edit_requests
        WHERE LOWER(TRIM(admission_no)) = LOWER(TRIM(?)) AND semester = ? AND status = 'pending'
        ORDER BY requested_at DESC
        LIMIT 1
    ");
    $stmt->bind_param('ss', $admission_no, $semester);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

$conn->query("
    CREATE TABLE IF NOT EXISTS unit_registration_edit_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        admission_no VARCHAR(80) NOT NULL,
        semester VARCHAR(80) NOT NULL,
        current_units TEXT NOT NULL,
        proposed_units TEXT NOT NULL,
        reason TEXT NULL,
        status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
        requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        reviewed_at DATETIME NULL,
        reviewed_by INT NULL,
        review_note TEXT NULL,
        INDEX idx_registration_edit_status (status),
        INDEX idx_registration_edit_student_semester (admission_no, semester)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

$message = '';
$current_semester = fetch_current_semester($conn);
$semester = $current_semester['start_date'];
$semester_title = $current_semester['description'] ?? $semester;
$embedded = isset($_GET['embedded']) && $_GET['embedded'] === '1';
$is_admin = (($_SESSION['user_type'] ?? '') === 'admin' && !empty($_SESSION['admin_logged_in']));
$is_student = !empty($_SESSION['admission_no']);

if (!$is_admin && !$is_student) {
    header('Location: login.php');
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'submit_student_request' && $is_student) {
        $admission_no = $_SESSION['admission_no'];
        $student = fetch_student($conn, $admission_no);
        if (!$student) {
            die('Student profile not found.');
        }

        $registration = fetch_registration($conn, $admission_no, $semester);
        $current_units = unit_list_from_pipe($registration['module_registered'] ?? '');
        $allowed_units = fetch_programme_units($conn, (int)$student['programme_id'], $current_units);
        $selected_units = $_POST['proposed_units'] ?? [];
        $proposed_units = [];

        foreach ($selected_units as $code) {
            $code = strtoupper(trim((string)$code));
            if (isset($allowed_units[$code])) {
                $proposed_units[] = $code;
            }
        }

        $proposed_units = array_values(array_unique($proposed_units));
        $reason = trim((string)($_POST['reason'] ?? ''));

        if (empty($proposed_units) && empty($current_units)) {
            $message = "<div class='alert warning'>Please select at least one unit to request registration.</div>";
        } elseif (same_units($current_units, $proposed_units)) {
            $message = "<div class='alert warning'>No edit request submitted because the proposed units match the current registration.</div>";
        } elseif (fetch_pending_student_request($conn, $admission_no, $semester)) {
            $message = "<div class='alert warning'>You already have a pending request for this current semester.</div>";
        } else {
            $current_pipe = unit_pipe_from_list($current_units);
            $proposed_pipe = unit_pipe_from_list($proposed_units);
            $stmt = $conn->prepare("
                INSERT INTO unit_registration_edit_requests
                    (admission_no, semester, current_units, proposed_units, reason)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->bind_param('sssss', $admission_no, $semester, $current_pipe, $proposed_pipe, $reason);
            $stmt->execute();
            $message = "<div class='alert success'>Your edit proposal has been submitted for approval.</div>";
        }
    }

    if ($is_admin && (
        $action === 'approve_request' || 
        $action === 'reject_request' || 
        $action === 'bulk_approve' || 
        $action === 'bulk_reject' || 
        $action === 'approve_all' || 
        !empty($_POST['single_approve']) || 
        !empty($_POST['single_reject'])
    )) {
        $admin_id = (int)($_SESSION['admin_id'] ?? 0);
        $review_note = trim((string)($_POST['review_note'] ?? $_POST['bulk_review_note'] ?? ''));

        $target_ids = [];
        $is_approve_action = false;

        if (!empty($_POST['single_approve'])) {
            $target_ids[] = (int)$_POST['single_approve'];
            $is_approve_action = true;
        } elseif (!empty($_POST['single_reject'])) {
            $target_ids[] = (int)$_POST['single_reject'];
            $is_approve_action = false;
        } elseif ($action === 'approve_request') {
            $target_ids[] = (int)($_POST['request_id'] ?? 0);
            $is_approve_action = true;
        } elseif ($action === 'reject_request') {
            $target_ids[] = (int)($_POST['request_id'] ?? 0);
            $is_approve_action = false;
        } elseif ($action === 'bulk_approve') {
            $raw_ids = $_POST['request_ids'] ?? [];
            foreach ($raw_ids as $id) {
                $id = (int)$id;
                if ($id > 0) $target_ids[] = $id;
            }
            $is_approve_action = true;
        } elseif ($action === 'bulk_reject') {
            $raw_ids = $_POST['request_ids'] ?? [];
            foreach ($raw_ids as $id) {
                $id = (int)$id;
                if ($id > 0) $target_ids[] = $id;
            }
            $is_approve_action = false;
        } elseif ($action === 'approve_all') {
            $res_all = $conn->query("SELECT id FROM unit_registration_edit_requests WHERE status = 'pending'");
            if ($res_all) {
                while ($row_all = $res_all->fetch_assoc()) {
                    $target_ids[] = (int)$row_all['id'];
                }
            }
            $is_approve_action = true;
        }

        $target_ids = array_values(array_unique(array_filter($target_ids)));

        if (empty($target_ids)) {
            $message = "<div class='alert warning'>Please select at least one pending request to process.</div>";
        } elseif (!$is_approve_action) {
            $stmt = $conn->prepare("
                UPDATE unit_registration_edit_requests
                SET status = 'rejected', reviewed_at = NOW(), reviewed_by = ?, review_note = ?
                WHERE id = ? AND status = 'pending'
            ");
            foreach ($target_ids as $req_id) {
                $stmt->bind_param('isi', $admin_id, $review_note, $req_id);
                $stmt->execute();
            }
            $message = "<div class='alert success'>The selected edit request(s) have been rejected.</div>";
        } else {
            $has_module_reg_date = false;
            $col_check = $conn->query("SHOW COLUMNS FROM student_module LIKE 'module_reg_date'");
            if ($col_check && $col_check->num_rows > 0) {
                $has_module_reg_date = true;
            }

            $approved_identities = [];
            $success_count = 0;

            foreach ($target_ids as $req_id) {
                $stmt = $conn->prepare("
                    SELECT r.*, COALESCE(NULLIF(sn.name, ''), NULLIF(st.name, '')) AS student_name
                    FROM unit_registration_edit_requests r
                    LEFT JOIN student_new sn ON LOWER(TRIM(sn.admission_no)) = LOWER(TRIM(r.admission_no))
                    LEFT JOIN student st ON LOWER(TRIM(st.admission_no)) = LOWER(TRIM(r.admission_no))
                    WHERE r.id = ? AND r.status = 'pending'
                    LIMIT 1
                ");
                $stmt->bind_param('i', $req_id);
                $stmt->execute();
                $request = $stmt->get_result()->fetch_assoc();

                if (!$request) {
                    continue;
                }

                $conn->begin_transaction();
                try {
                    $raw_sem = trim((string)$request['semester']);
                    $sem_date = $raw_sem;
                    $ts = strtotime($raw_sem);
                    if ($ts !== false && $ts > 0) {
                        $sem_date = date('Y-m-d', $ts);
                    }

                    $registration = fetch_registration($conn, $request['admission_no'], $raw_sem);
                    if (!$registration && $sem_date !== $raw_sem) {
                        $registration = fetch_registration($conn, $request['admission_no'], $sem_date);
                    }

                    $proposed_units = unit_list_from_pipe($request['proposed_units']);
                    $proposed_pipe = unit_pipe_from_list($proposed_units);

                    if ($registration) {
                        $current_exam_units = unit_list_from_pipe($registration['module_to_be_examined'] ?? '');
                        $current_registered_units = unit_list_from_pipe($registration['module_registered'] ?? '');
                        $resit_units = array_values(array_diff($current_exam_units, $current_registered_units));
                        $exam_pipe = unit_pipe_from_list(array_merge($proposed_units, $resit_units));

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
                        $stmt_upd->bind_param('ssi', $proposed_pipe, $exam_pipe, $registration['id']);
                        $stmt_upd->execute();
                    } else {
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
                        $stmt_ins->bind_param('ssss', $request['admission_no'], $sem_date, $proposed_pipe, $proposed_pipe);
                        $stmt_ins->execute();
                    }

                    $stmt_req = $conn->prepare("
                        UPDATE unit_registration_edit_requests
                        SET status = 'approved', reviewed_at = NOW(), reviewed_by = ?, review_note = ?
                        WHERE id = ?
                    ");
                    $stmt_req->bind_param('isi', $admin_id, $review_note, $req_id);
                    $stmt_req->execute();
                    $conn->commit();

                    $adm_no = trim((string)$request['admission_no']);
                    $st_name = trim((string)($request['student_name'] ?? ''));

                    if (empty($st_name)) {
                        $st_data = fetch_student($conn, $adm_no);
                        if ($st_data && !empty($st_data['name'])) {
                            $st_name = trim($st_data['name']);
                        }
                    }

                    if (!empty($st_name)) {
                        $approved_identities[] = $st_name . " (" . $adm_no . ")";
                    } else {
                        $approved_identities[] = $adm_no;
                    }
                    $success_count++;
                } catch (Throwable $error) {
                    $conn->rollback();
                    $message = "<div class='alert error'>Approval failed: " . h($error->getMessage()) . "</div>";
                }
            }

            if ($success_count > 0) {
                if (count($approved_identities) === 1) {
                    $message_text = "Request approved for " . $approved_identities[0] . " and student_module has been updated.";
                } else {
                    $message_text = "Requests approved for " . count($approved_identities) . " students (" . implode(", ", $approved_identities) . ") and student_module has been updated.";
                }

                $message = '';
                $popup_info = [
                    'message_text' => $message_text
                ];
            }
        }
    }
}

$student_context = null;
$student_registration = null;
$current_units = [];
$programme_units = [];
$pending_student_request = null;

if ($is_student) {
    $student_context = fetch_student($conn, $_SESSION['admission_no']);
    if (!$student_context) {
        die('Student profile not found.');
    }
    $student_registration = fetch_registration($conn, $student_context['admission_no'], $semester);
    $current_units = unit_list_from_pipe($student_registration['module_registered'] ?? '');
    $programme_units = fetch_programme_units($conn, (int)$student_context['programme_id'], $current_units);
    $pending_student_request = fetch_pending_student_request($conn, $student_context['admission_no'], $semester);
}

$pending_requests = [];
$recent_requests = [];

if ($is_admin) {
    $res = $conn->query("
        SELECT r.*, COALESCE(NULLIF(sn.name, ''), NULLIF(st.name, ''), r.admission_no) AS student_name, p.name AS programme_name
        FROM unit_registration_edit_requests r
        LEFT JOIN student_new sn ON LOWER(TRIM(sn.admission_no)) = LOWER(TRIM(r.admission_no))
        LEFT JOIN student st ON LOWER(TRIM(st.admission_no)) = LOWER(TRIM(r.admission_no))
        LEFT JOIN programme p ON p.id = COALESCE(sn.programme_id, st.programme_id)
        WHERE r.status = 'pending'
        ORDER BY r.requested_at ASC
    ");
    while ($row = $res->fetch_assoc()) {
        $pending_requests[] = $row;
    }

    $res = $conn->query("
        SELECT r.*, COALESCE(NULLIF(sn.name, ''), NULLIF(st.name, ''), r.admission_no) AS student_name
        FROM unit_registration_edit_requests r
        LEFT JOIN student_new sn ON LOWER(TRIM(sn.admission_no)) = LOWER(TRIM(r.admission_no))
        LEFT JOIN student st ON LOWER(TRIM(st.admission_no)) = LOWER(TRIM(r.admission_no))
        WHERE r.status <> 'pending'
        ORDER BY r.reviewed_at DESC
        LIMIT 20
    ");
    while ($row = $res->fetch_assoc()) {
        $recent_requests[] = $row;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Current Unit Registration Edit Requests</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#f5f7fa;color:#1f2937;font-family:Arial,sans-serif}
body.embedded{background:#f4f7fb}
.header{background:#08a4d8;color:#fff;padding:18px 28px}
.header h1{font-size:22px;margin:0 0 4px}
.header p{font-size:13px;margin:0;opacity:.9}
.wrap{max-width:1180px;margin:0 auto;padding:24px}
body.embedded .wrap{max-width:none;padding:0}
.card{background:#fff;border:1px solid #dbe5ef;border-radius:8px;padding:20px;margin-bottom:20px;box-shadow:0 2px 10px rgba(15,23,42,.04)}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:18px}
.meta{display:grid;grid-template-columns:180px 1fr;gap:10px;font-size:14px}
.meta strong{color:#475569}
.unit-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:10px;margin-top:14px}
.unit-option{display:flex;gap:10px;align-items:flex-start;border:1px solid #dbe5ef;border-radius:7px;padding:11px;background:#fff}
.unit-option.current{background:#f0fdf4;border-color:#bbf7d0}
.unit-option input{margin-top:3px}
.code{font-weight:700;font-family:Consolas,monospace;color:#0b87b5}
.name{display:block;color:#475569;font-size:12px;margin-top:3px;line-height:1.35}
.pill{display:inline-block;border-radius:999px;padding:4px 9px;font-size:11px;font-weight:700;background:#e0f2fe;color:#0369a1}
.pill.pending{background:#fef3c7;color:#92400e}
.pill.approved{background:#dcfce7;color:#166534}
.pill.rejected{background:#fee2e2;color:#991b1b}
.alert{padding:12px 14px;border-radius:7px;margin-bottom:18px;font-size:14px;border-left:4px solid #94a3b8}
.alert.success{background:#ecfdf5;color:#166534;border-color:#22c55e}
.alert.warning{background:#fffbeb;color:#92400e;border-color:#f59e0b}
.alert.error{background:#fef2f2;color:#991b1b;border-color:#ef4444}
textarea{width:100%;min-height:80px;border:1px solid #cbd5e1;border-radius:7px;padding:10px;font-family:Arial,sans-serif}
button{border:0;border-radius:6px;padding:10px 15px;background:#0ea5d9;color:#fff;font-weight:700;cursor:pointer}
button.approve{background:#16a34a}
button.approve:hover{background:#15803d}
button.approve-all{background:#0284c7}
button.approve-all:hover{background:#0369a1}
button.reject{background:#dc2626}
button.secondary{background:#64748b}
button:disabled{opacity:0.45;cursor:not-allowed}
.toolbar{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-bottom:16px;background:#f8fafc;padding:12px 16px;border:1px solid #e2e8f0;border-radius:8px}
.toolbar-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.toolbar-note{flex:1;min-width:200px;max-width:320px}
.toolbar-note input{width:100%;padding:9px 12px;border:1px solid #cbd5e1;border-radius:6px;font-size:13px}
th.checkbox-col,td.checkbox-col{width:40px;text-align:center}
table{width:100%;border-collapse:collapse}
th{background:#0ea5d9;color:#fff;text-align:left;padding:11px;font-size:13px}
td{border-bottom:1px solid #e5e7eb;padding:11px;vertical-align:top;font-size:13px}
.actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}
.muted{color:#64748b;font-size:13px}
@media(max-width:800px){.grid{grid-template-columns:1fr}.meta{grid-template-columns:1fr}}
</style>
</head>
<body class="<?= $embedded ? 'embedded' : '' ?>">
<?php if (!$embedded): ?>
<div class="header">
    <h1>Current Unit Registration Edit Requests</h1>
    <p>Current semester: <?= h($semester_title) ?></p>
</div>
<?php endif; ?>

<div class="wrap">
    <?= $message ?>

    <?php if ($is_student && $student_context): ?>
        <div class="card">
            <h2>My Current Registration</h2>
            <div class="meta">
                <strong>Name</strong><span><?= h($student_context['name']) ?></span>
                <strong>Admission Number</strong><span><?= h($student_context['admission_no']) ?></span>
                <strong>Programme</strong><span><?= h($student_context['programme_name'] ?? 'N/A') ?></span>
                <strong>Semester</strong><span><?= h($semester_title) ?></span>
            </div>
        </div>

        <?php if ($pending_student_request): ?>
            <div class="card">
                <h2>Pending Proposal</h2>
                <p class="muted">You already have a pending proposal for this semester. Wait for approval or rejection before submitting another one.</p>
                <p><span class="pill pending">Pending</span> Requested on <?= h($pending_student_request['requested_at']) ?></p>
                <p><strong>Proposed units:</strong> <?= h(implode(', ', unit_list_from_pipe($pending_student_request['proposed_units'])) ?: 'None') ?></p>
            </div>
        <?php else: ?>
            <form method="post" class="card">
                <input type="hidden" name="action" value="submit_student_request">
                <h2>Propose Edits</h2>
                <p class="muted">Explain the requested change first, then tick the units you want to appear in your current semester registration. Existing current units are preselected.</p>

                <p style="margin-top:16px"><strong>Reason for edit</strong></p>
                <textarea name="reason" placeholder="Briefly explain what should be added or removed."></textarea>

                <div class="unit-grid">
                    <?php foreach ($programme_units as $code => $name): ?>
                        <?php $checked = in_array($code, $current_units, true); ?>
                        <label class="unit-option <?= $checked ? 'current' : '' ?>">
                            <input type="checkbox" name="proposed_units[]" value="<?= h($code) ?>" <?= $checked ? 'checked' : '' ?>>
                            <span>
                                <span class="code"><?= h($code) ?></span>
                                <span class="name"><?= h($name) ?></span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>

                <div class="actions">
                    <button type="submit">Submit Proposal</button>
                </div>
            </form>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($is_admin): ?>
        <div class="card">
            <h2>Pending Approval Queue</h2>
            <?php if (empty($pending_requests)): ?>
                <p class="muted">No pending current-semester registration edit requests.</p>
            <?php else: ?>
                <form method="post" id="adminApprovalForm">
                    <div class="toolbar">
                        <div class="toolbar-actions">
                            <label style="display:inline-flex; align-items:center; gap:6px; font-weight:bold; cursor:pointer; font-size:13px; user-select:none;">
                                <input type="checkbox" id="selectAllHeader" onchange="toggleSelectAll(this)" style="width:16px; height:16px; cursor:pointer;"> Select All
                            </label>
                            <button type="submit" name="action" value="bulk_approve" id="btnBulkApprove" class="approve" disabled>
                                Approve Selected (<span id="selectedCount">0</span>)
                            </button>
                            <button type="submit" name="action" value="approve_all" class="approve-all" onclick="return confirm('Are you sure you want to approve ALL <?= count($pending_requests) ?> pending request(s)?');">
                                Approve All (<?= count($pending_requests) ?>)
                            </button>
                            <button type="submit" name="action" value="bulk_reject" id="btnBulkReject" class="reject" disabled onclick="return confirm('Are you sure you want to REJECT the selected request(s)?');">
                                Reject Selected
                            </button>
                        </div>
                        <div class="toolbar-note">
                            <input type="text" name="bulk_review_note" placeholder="Optional note / remark for selected or all requests...">
                        </div>
                    </div>

                    <table>
                        <thead>
                        <tr>
                            <th class="checkbox-col">
                                <input type="checkbox" id="selectAllTable" onchange="toggleSelectAll(this)" style="width:16px; height:16px; cursor:pointer;" title="Select All">
                            </th>
                            <th>Student</th>
                            <th>Current Units</th>
                            <th>Proposed Units</th>
                            <th>Decision</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($pending_requests as $request): ?>
                            <tr>
                                <td class="checkbox-col">
                                    <input type="checkbox" name="request_ids[]" value="<?= (int)$request['id'] ?>" class="req-checkbox" onchange="updateSelectedCount()" style="width:16px; height:16px; cursor:pointer;">
                                </td>
                                <td>
                                    <strong><?= h($request['student_name'] ?? 'Unknown Student') ?></strong><br>
                                    <?= h($request['admission_no']) ?><br>
                                    <span class="muted"><?= h($request['programme_name'] ?? 'N/A') ?></span><br>
                                    <span class="pill pending">Pending</span>
                                </td>
                                <td><?= h(implode(', ', unit_list_from_pipe($request['current_units'])) ?: 'None') ?></td>
                                <td>
                                    <?= h(implode(', ', unit_list_from_pipe($request['proposed_units'])) ?: 'None') ?>
                                    <?php if (!empty($request['reason'])): ?>
                                        <p class="muted"><strong>Reason:</strong> <?= h($request['reason']) ?></p>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="actions">
                                        <button type="submit" name="single_approve" value="<?= (int)$request['id'] ?>" class="approve">Approve</button>
                                        <button type="submit" name="single_reject" value="<?= (int)$request['id'] ?>" class="reject">Reject</button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </form>

                <script>
                function toggleSelectAll(master) {
                    var checkboxes = document.querySelectorAll('.req-checkbox');
                    for (var i = 0; i < checkboxes.length; i++) {
                        checkboxes[i].checked = master.checked;
                    }
                    var headerCb = document.getElementById('selectAllHeader');
                    var tableCb = document.getElementById('selectAllTable');
                    if (headerCb && headerCb !== master) headerCb.checked = master.checked;
                    if (tableCb && tableCb !== master) tableCb.checked = master.checked;
                    updateSelectedCount();
                }

                function updateSelectedCount() {
                    var checkboxes = document.querySelectorAll('.req-checkbox');
                    var checkedCount = 0;
                    for (var i = 0; i < checkboxes.length; i++) {
                        if (checkboxes[i].checked) checkedCount++;
                    }
                    var countSpan = document.getElementById('selectedCount');
                    if (countSpan) countSpan.textContent = checkedCount;

                    var btnApprove = document.getElementById('btnBulkApprove');
                    var btnReject = document.getElementById('btnBulkReject');
                    if (btnApprove) btnApprove.disabled = (checkedCount === 0);
                    if (btnReject) btnReject.disabled = (checkedCount === 0);

                    var headerCb = document.getElementById('selectAllHeader');
                    var tableCb = document.getElementById('selectAllTable');
                    var allChecked = (checkboxes.length > 0 && checkedCount === checkboxes.length);
                    if (headerCb) headerCb.checked = allChecked;
                    if (tableCb) tableCb.checked = allChecked;
                }
                </script>
            <?php endif; ?>
        </div>

        <div class="card">
            <h2>Recent Decisions</h2>
            <?php if (empty($recent_requests)): ?>
                <p class="muted">No approved or rejected requests yet.</p>
            <?php else: ?>
                <table>
                    <thead>
                    <tr>
                        <th>Student</th>
                        <th>Proposed Units</th>
                        <th>Status</th>
                        <th>Reviewed</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($recent_requests as $request): ?>
                        <tr>
                            <td><?= h($request['student_name'] ?? $request['admission_no']) ?><br><span class="muted"><?= h($request['admission_no']) ?></span></td>
                            <td><?= h(implode(', ', unit_list_from_pipe($request['proposed_units'])) ?: 'None') ?></td>
                            <td><span class="pill <?= h($request['status']) ?>"><?= h(ucfirst($request['status'])) ?></span></td>
                            <td><?= h($request['reviewed_at'] ?? 'N/A') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<?php if (!empty($popup_info)): ?>
<style>
@keyframes popModalIn {
    0% { transform: scale(0.92) translateY(12px); opacity: 0; }
    100% { transform: scale(1) translateY(0); opacity: 1; }
}
</style>
<div id="approvalModal" style="position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(15,23,42,0.6); backdrop-filter:blur(5px); display:flex; align-items:center; justify-content:center; z-index:99999;">
    <div style="background:#ffffff; border-radius:16px; padding:32px 28px; max-width:480px; width:92%; box-shadow:0 25px 50px -12px rgba(0,0,0,0.25); text-align:center; font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif; animation: popModalIn 0.25s cubic-bezier(0.16, 1, 0.3, 1);">
        
        <div style="width:60px; height:60px; background:#dcfce7; color:#166534; border-radius:50%; display:inline-flex; align-items:center; justify-content:center; font-size:30px; font-weight:bold; margin-bottom:18px; box-shadow:0 0 0 8px #f0fdf4;">✓</div>
        
        <h3 style="margin:0 0 24px 0; color:#0f172a; font-size:18px; font-weight:700; line-height:1.45;">
            <?= h($popup_info['message_text']) ?>
        </h3>

        <button type="button" onclick="document.getElementById('approvalModal').style.display='none';" style="display:block; width:100%; padding:13px; background:#08a4d8; color:#ffffff; border:0; border-radius:10px; font-weight:700; font-size:15px; cursor:pointer; box-shadow:0 4px 12px rgba(8,164,216,0.3);">OK, Got It</button>
    </div>
</div>
<?php endif; ?>

</body>
</html>
