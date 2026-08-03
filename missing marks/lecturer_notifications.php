<?php
session_start();
require_once '../session_timeout.php';
enforce_session_timeout('../login.php');
require '../db.php';

if (!isset($_SESSION['admin_logged_in']) && !isset($_SESSION['user_type'])) {
    die("Unauthorized");
}

$message = "";

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action_type'] ?? '') === 'mark_resolved') {
    $request_id = intval($_POST['request_id'] ?? 0);
    if ($request_id > 0) {
        $stmt = $conn->prepare("
            UPDATE missing_marks_requests
            SET status = 'approved', resolved_at = NOW()
            WHERE id = ?
        ");
        $stmt->bind_param("i", $request_id);
        $stmt->execute();
        $message = "Request marked as resolved.";
    }
}

$requests = $conn->query("
    SELECT
        mmr.*,
        COALESCE(sn.name, mmr.admission_no) AS student_name,
        COALESCE(sem.description, mmr.semester) AS semester_description,
        COALESCE(cf.facilitator_name, 'Not assigned') AS lecturer_name
    FROM missing_marks_requests mmr
    LEFT JOIN student_new sn ON sn.admission_no = mmr.admission_no
    LEFT JOIN semester sem ON mmr.semester = sem.start_date
    LEFT JOIN (
        SELECT
            REPLACE(COALESCE(NULLIF(TRIM(module_code), ''), NULLIF(TRIM(sem_code), '')), ' ', '') AS clean_module_code,
            MIN(facilitator_name) AS facilitator_name
        FROM course_facilitators
        GROUP BY REPLACE(COALESCE(NULLIF(TRIM(module_code), ''), NULLIF(TRIM(sem_code), '')), ' ', '')
    ) cf ON cf.clean_module_code = REPLACE(mmr.unit_code, ' ', '')
    WHERE
        mmr.status IN ('pending', 'escalated')
        AND (
            mmr.student_attended_notice_at IS NOT NULL
            OR mmr.escalated_at IS NOT NULL
            OR mmr.created_at <= DATE_SUB(NOW(), INTERVAL 72 HOUR)
        )
    ORDER BY
        CASE WHEN mmr.escalated_at IS NOT NULL OR mmr.created_at <= DATE_SUB(NOW(), INTERVAL 72 HOUR) THEN 0 ELSE 1 END,
        mmr.created_at ASC
");
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Missing Mark Notifications</title>
<style>
*{box-sizing:border-box;font-family:Arial,sans-serif}
body{margin:0;background:#f5f7fa;color:#1e293b;padding:24px}
.panel{background:#fff;border:1px solid #e2e8f0;border-radius:12px;box-shadow:0 2px 10px rgba(15,23,42,.06);overflow:hidden}
.head{padding:22px 24px;border-bottom:1px solid #eef2f7}
h1{font-size:22px;margin:0 0 6px;color:#0ea5d9}
p{margin:0;color:#64748b;font-size:14px}
.msg{margin-bottom:16px;background:#ecfdf5;color:#047857;border:1px solid #bbf7d0;border-radius:8px;padding:12px 14px;font-weight:700;font-size:14px}
table{width:100%;border-collapse:collapse}
th{background:#0ea5d9;color:#fff;text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;padding:13px 14px}
td{padding:14px;border-bottom:1px solid #eef2f7;font-size:13px;vertical-align:top}
.pill{display:inline-flex;border-radius:999px;padding:4px 10px;font-weight:700;font-size:12px;background:#fff7ed;color:#c2410c;border:1px solid #fed7aa}
.pill.notice{background:#e0f2fe;color:#0ea5d9;border-color:#bae6fd}
.btn{background:#2e7d32;color:#fff;border:0;border-radius:6px;padding:9px 12px;font-weight:700;cursor:pointer}
.btn:hover{background:#215824}
.empty{text-align:center;color:#94a3b8;padding:36px}
</style>
</head>
<body>
<?php if($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>
<div class="panel">
    <div class="head">
        <h1>Missing Mark Notifications</h1>
        <p>Student attended notices and requests that have passed 72 hours appear here for lecturer or academic office action.</p>
    </div>
    <table>
        <thead>
            <tr>
                <th>Student</th>
                <th>Unit</th>
                <th>Lecturer</th>
                <th>Semester</th>
                <th>Notification</th>
                <th>Action</th>
            </tr>
        </thead>
        <tbody>
            <?php if(!$requests || $requests->num_rows === 0): ?>
                <tr><td colspan="6" class="empty">No missing mark notifications are waiting.</td></tr>
            <?php else: ?>
                <?php while($row = $requests->fetch_assoc()):
                    $created_at = strtotime($row['created_at'] ?? '');
                    $is_overdue = ($created_at && (time() - $created_at) >= (72 * 60 * 60));
                    $notice_text = !empty($row['student_attended_notice_at'])
                        ? 'Student says attended to'
                        : ($is_overdue ? 'Over 72 hours pending' : 'Escalated');
                    $pill_class = !empty($row['student_attended_notice_at']) ? 'notice' : '';
                ?>
                    <tr>
                        <td>
                            <strong><?= htmlspecialchars($row['student_name']) ?></strong><br>
                            <?= htmlspecialchars($row['admission_no']) ?>
                        </td>
                        <td>
                            <strong><?= htmlspecialchars($row['unit_code']) ?></strong><br>
                            <?= htmlspecialchars($row['unit_name']) ?>
                        </td>
                        <td><?= htmlspecialchars($row['lecturer_name']) ?></td>
                        <td><?= htmlspecialchars($row['semester_description']) ?></td>
                        <td><span class="pill <?= $pill_class ?>"><?= htmlspecialchars($notice_text) ?></span></td>
                        <td>
                            <form method="post">
                                <input type="hidden" name="action_type" value="mark_resolved">
                                <input type="hidden" name="request_id" value="<?= intval($row['id']) ?>">
                                <button type="submit" class="btn">Mark Resolved</button>
                            </form>
                        </td>
                    </tr>
                <?php endwhile; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>
</body>
</html>
