<?php
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();
require 'db.php';
require_once __DIR__ . '/EmailService.php';

if (!isset($_SESSION['user_type']) || $_SESSION['user_type'] !== 'admin' || !isset($_SESSION['admin_logged_in'])) {
    header("Location: login.php");
    exit();
}

function ac_h($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function ac_json($payload, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload);
    exit();
}

function ac_table_exists($conn, $table) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $stmt->bind_param("s", $table);
    $stmt->execute();
    return intval($stmt->get_result()->fetch_assoc()['total'] ?? 0) > 0;
}

function ac_column_exists($conn, $table, $column) {
    $stmt = $conn->prepare("SELECT COUNT(*) AS total FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
    $stmt->bind_param("ss", $table, $column);
    $stmt->execute();
    return intval($stmt->get_result()->fetch_assoc()['total'] ?? 0) > 0;
}

function ac_columns($conn, $table) {
    $stmt = $conn->prepare("SELECT COLUMN_NAME, IS_NULLABLE, COLUMN_DEFAULT, DATA_TYPE, EXTRA FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
    $stmt->bind_param("s", $table);
    $stmt->execute();
    $columns = [];
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $columns[$row['COLUMN_NAME']] = $row;
    }
    return $columns;
}

function ac_default_for_column($meta) {
    $type = strtolower($meta['DATA_TYPE'] ?? '');
    if (strpos($type, 'int') !== false || in_array($type, ['decimal', 'float', 'double'], true)) {
        return 0;
    }
    if (in_array($type, ['date'], true)) {
        return date('Y-m-d');
    }
    if (in_array($type, ['datetime', 'timestamp'], true)) {
        return date('Y-m-d H:i:s');
    }
    return '';
}

function ac_insert_row($conn, $table, $values) {
    $columns = ac_columns($conn, $table);
    $insert = [];
    foreach ($columns as $column => $meta) {
        if (stripos($meta['EXTRA'] ?? '', 'auto_increment') !== false) {
            continue;
        }
        if (array_key_exists($column, $values)) {
            $insert[$column] = $values[$column];
        } elseif (($meta['IS_NULLABLE'] ?? 'YES') === 'NO' && is_null($meta['COLUMN_DEFAULT'])) {
            $insert[$column] = ac_default_for_column($meta);
        }
    }
    if (!$insert) {
        throw new Exception("No writable columns found for $table.");
    }
    $field_sql = implode(',', array_map(fn($field) => "`$field`", array_keys($insert)));
    $placeholders = implode(',', array_fill(0, count($insert), '?'));
    $types = str_repeat('s', count($insert));
    $params = array_map(fn($value) => (string)$value, array_values($insert));
    $stmt = $conn->prepare("INSERT INTO `$table` ($field_sql) VALUES ($placeholders)");
    $stmt->bind_param($types, ...$params);
    if (!$stmt->execute()) {
        throw new Exception($stmt->error ?: $conn->error);
    }
    return $conn->insert_id;
}

function ac_fetch_all($conn, $sql) {
    $rows = [];
    $res = $conn->query($sql);
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
    }
    return $rows;
}

function ac_clean_code($value) {
    return strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)$value));
}

function ac_school_code($conn, $name) {
    $words = preg_split('/\s+/', strtoupper(trim($name)));
    $code = '';
    foreach ($words as $word) {
        if (!in_array($word, ['OF', 'AND', 'THE'], true) && $word !== '') {
            $code .= substr($word, 0, 1);
        }
    }
    $code = substr($code ?: ac_clean_code($name), 0, 8);
    $base = $code ?: 'SCH';
    $suffix = 1;
    while (true) {
        $candidate = $suffix === 1 ? $base : substr($base, 0, 6) . $suffix;
        $stmt = $conn->prepare("SELECT code FROM faculty WHERE code = ? LIMIT 1");
        $stmt->bind_param("s", $candidate);
        $stmt->execute();
        if ($stmt->get_result()->num_rows === 0) {
            return $candidate;
        }
        $suffix++;
    }
}

function ac_prepare_schema($conn) {
    if (ac_table_exists($conn, 'departments') && !ac_column_exists($conn, 'departments', 'programme_id')) {
        $conn->query("ALTER TABLE departments ADD COLUMN programme_id INT NULL AFTER dept_name");
    }
    if (ac_table_exists($conn, 'programme_module') && !ac_column_exists($conn, 'programme_module', 'dept_id')) {
        $conn->query("ALTER TABLE programme_module ADD COLUMN dept_id INT NULL AFTER programme_id");
    }
    $conn->query("
        CREATE TABLE IF NOT EXISTS course_facilitators (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sem_code VARCHAR(100) NULL,
            module_code VARCHAR(100) NOT NULL,
            module_title VARCHAR(255) NULL,
            facilitator_name VARCHAR(255) NOT NULL,
            facilitator_email VARCHAR(255) NULL,
            facilitator_phone_number VARCHAR(50) NULL,
            INDEX idx_module_code (module_code),
            INDEX idx_facilitator_email (facilitator_email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function ac_bootstrap($conn) {
    $schools = ac_fetch_all($conn, "SELECT code, name FROM faculty ORDER BY name");
    $programmes = ac_fetch_all($conn, "SELECT id, name, faculty_code FROM programme ORDER BY name");
    $dept_programme_select = ac_column_exists($conn, 'departments', 'programme_id') ? "programme_id" : "NULL AS programme_id";
    $departments = ac_fetch_all($conn, "
        SELECT d.dept_id, d.dept_name, $dept_programme_select, p.name AS programme_name, p.faculty_code
        FROM departments d
        LEFT JOIN programme p ON p.id = d.programme_id
        ORDER BY d.dept_name
    ");
    $units = ac_fetch_all($conn, "
        SELECT pm.code, pm.name, pm.programme_id, pm.dept_id, pm.faculty_code, d.dept_name, p.name AS programme_name
        FROM programme_module pm
        LEFT JOIN departments d ON d.dept_id = pm.dept_id
        LEFT JOIN programme p ON p.id = pm.programme_id
        ORDER BY pm.code
    ");
    $hods = ac_fetch_all($conn, "
        SELECT h.hod_id, h.hod_name, h.email, h.phone_no, h.status, h.current, h.dept_id, d.dept_name
        FROM hods h
        LEFT JOIN departments d ON d.dept_id = h.dept_id
        WHERE h.status = 1
        ORDER BY h.hod_name
    ");
    $lecturers = ac_fetch_all($conn, "
        SELECT
            MIN(id) AS id,
            facilitator_name AS name,
            facilitator_email AS email,
            facilitator_phone_number AS phone
        FROM course_facilitators
        WHERE facilitator_name IS NOT NULL AND facilitator_name != ''
        GROUP BY facilitator_name, facilitator_email, facilitator_phone_number
        ORDER BY facilitator_name
    ");
    $assignments = ac_fetch_all($conn, "
        SELECT cf.id, cf.sem_code, cf.module_code, cf.module_title, cf.facilitator_name, cf.facilitator_email, cf.facilitator_phone_number
        FROM course_facilitators cf
        ORDER BY cf.module_code, cf.facilitator_name
    ");
    $semesters = ac_fetch_all($conn, "SELECT start_date, description FROM semester ORDER BY start_date DESC");
    return compact('schools', 'programmes', 'departments', 'units', 'hods', 'lecturers', 'assignments', 'semesters');
}

ac_prepare_schema($conn);

if (isset($_GET['api'])) {
    $action = $_GET['api'];
    $input = json_decode(file_get_contents('php://input'), true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    try {
        if ($action === 'bootstrap') {
            ac_json(['ok' => true, 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'save_school') {
            $name = trim($input['name'] ?? '');
            if ($name === '') {
                ac_json(['ok' => false, 'message' => 'School name is required.'], 422);
            }
            ac_insert_row($conn, 'faculty', ['code' => ac_school_code($conn, $name), 'name' => $name]);
            ac_json(['ok' => true, 'message' => 'School saved in the faculty table.', 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'delete_school') {
            $code = trim($input['code'] ?? '');
            $stmt = $conn->prepare("DELETE FROM faculty WHERE code = ?");
            $stmt->bind_param("s", $code);
            $stmt->execute();
            ac_json(['ok' => true, 'message' => 'School removed from the faculty table.', 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'save_programme') {
            $name = trim($input['name'] ?? '');
            $faculty_code = trim($input['faculty_code'] ?? '');
            if ($name === '' || $faculty_code === '') {
                ac_json(['ok' => false, 'message' => 'Programme name and school are required.'], 422);
            }
            ac_insert_row($conn, 'programme', ['name' => $name, 'faculty_code' => $faculty_code]);
            ac_json(['ok' => true, 'message' => 'Programme saved in the programme table.', 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'delete_programme') {
            $id = intval($input['id'] ?? 0);
            $stmt = $conn->prepare("DELETE FROM programme WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            ac_json(['ok' => true, 'message' => 'Programme removed from the programme table.', 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'save_department') {
            $name = trim($input['name'] ?? '');
            $programme_id = intval($input['programme_id'] ?? 0);
            if ($name === '' || $programme_id <= 0) {
                ac_json(['ok' => false, 'message' => 'Department name and programme are required.'], 422);
            }
            ac_insert_row($conn, 'departments', ['dept_name' => $name, 'programme_id' => $programme_id]);
            ac_json(['ok' => true, 'message' => 'Department saved in the departments table.', 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'delete_department') {
            $id = intval($input['dept_id'] ?? 0);
            $stmt = $conn->prepare("DELETE FROM departments WHERE dept_id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            ac_json(['ok' => true, 'message' => 'Department removed from the departments table.', 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'assign_hod') {
            $dept_id = intval($input['dept_id'] ?? 0);
            $lecturer = $input['lecturer'] ?? [];
            $name = trim($lecturer['name'] ?? '');
            $email = trim($lecturer['email'] ?? '');
            $phone = trim($lecturer['phone'] ?? '');
            if ($dept_id <= 0 || $name === '') {
                ac_json(['ok' => false, 'message' => 'Select a department and lecturer.'], 422);
            }
            $conn->query("UPDATE hods SET status = 0, current = 0 WHERE dept_id = " . intval($dept_id));
            $stmt = $conn->prepare("INSERT INTO hods (hod_name, email, phone_no, status, dept_id, current) VALUES (?, ?, ?, 1, ?, 1)");
            $stmt->bind_param("sssi", $name, $email, $phone, $dept_id);
            $stmt->execute();
            ac_json(['ok' => true, 'message' => 'HOD assignment saved in the hods table.', 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'remove_hod') {
            $dept_id = intval($input['dept_id'] ?? 0);
            $stmt = $conn->prepare("UPDATE hods SET status = 0, current = 0 WHERE dept_id = ?");
            $stmt->bind_param("i", $dept_id);
            $stmt->execute();
            ac_json(['ok' => true, 'message' => 'HOD assignment removed from the hods table.', 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'save_unit') {
            $original_code = trim($input['original_code'] ?? '');
            $code = trim($input['code'] ?? '');
            $name = trim($input['name'] ?? '');
            $dept_id = intval($input['dept_id'] ?? 0);
            if ($code === '' || $name === '' || $dept_id <= 0) {
                ac_json(['ok' => false, 'message' => 'Unit code, title, and department are required.'], 422);
            }
            $dept = null;
            $stmt = $conn->prepare("SELECT d.dept_id, d.programme_id, p.faculty_code FROM departments d LEFT JOIN programme p ON p.id = d.programme_id WHERE d.dept_id = ? LIMIT 1");
            $stmt->bind_param("i", $dept_id);
            $stmt->execute();
            $dept = $stmt->get_result()->fetch_assoc();
            $programme_id = intval($dept['programme_id'] ?? 0);
            $faculty_code = trim($dept['faculty_code'] ?? '');
            if ($original_code !== '') {
                $stmt = $conn->prepare("UPDATE programme_module SET code = ?, name = ?, dept_id = ?, programme_id = ?, faculty_code = ? WHERE code = ?");
                $stmt->bind_param("ssiiss", $code, $name, $dept_id, $programme_id, $faculty_code, $original_code);
                $stmt->execute();
                $stmt = $conn->prepare("UPDATE course_facilitators SET module_code = ?, module_title = ? WHERE module_code = ?");
                $stmt->bind_param("sss", $code, $name, $original_code);
                $stmt->execute();
            } else {
                ac_insert_row($conn, 'programme_module', [
                    'code' => $code,
                    'name' => $name,
                    'dept_id' => $dept_id,
                    'programme_id' => $programme_id,
                    'faculty_code' => $faculty_code,
                    'on_offer' => 1
                ]);
            }
            ac_json(['ok' => true, 'message' => 'Unit saved in the programme_module table.', 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'delete_unit') {
            $code = trim($input['code'] ?? '');
            $stmt = $conn->prepare("DELETE FROM programme_module WHERE code = ?");
            $stmt->bind_param("s", $code);
            $stmt->execute();
            ac_json(['ok' => true, 'message' => 'Unit deleted from the programme_module table.', 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'save_assignment') {
            $unit_code = trim($input['unit_code'] ?? '');
            $sem_code = trim($input['sem_code'] ?? '');
            $lecturer = $input['lecturer'] ?? [];
            $name = trim($lecturer['name'] ?? '');
            $email = trim($lecturer['email'] ?? '');
            $phone = trim($lecturer['phone'] ?? '');
            if ($unit_code === '' || $name === '') {
                ac_json(['ok' => false, 'message' => 'Select a unit and lecturer.'], 422);
            }
            $stmt = $conn->prepare("
                SELECT id FROM course_facilitators
                WHERE REPLACE(module_code, ' ', '') = REPLACE(?, ' ', '')
                  AND COALESCE(sem_code, '') = ?
                  AND (facilitator_email = ? OR facilitator_name = ?)
                LIMIT 1
            ");
            $stmt->bind_param("ssss", $unit_code, $sem_code, $email, $name);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                ac_json(['ok' => false, 'message' => 'This lecturer already has that unit for the selected semester.'], 422);
            }
            $title = '';
            $stmt = $conn->prepare("SELECT name FROM programme_module WHERE code = ? LIMIT 1");
            $stmt->bind_param("s", $unit_code);
            $stmt->execute();
            $title = $stmt->get_result()->fetch_assoc()['name'] ?? '';
            $stmt = $conn->prepare("INSERT INTO course_facilitators (sem_code, module_code, module_title, facilitator_name, facilitator_email, facilitator_phone_number) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("ssssss", $sem_code, $unit_code, $title, $name, $email, $phone);
            $stmt->execute();
            ac_json(['ok' => true, 'message' => 'Lecturer assignment saved in the course_facilitators table.', 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'delete_assignment') {
            $id = intval($input['id'] ?? 0);
            $stmt = $conn->prepare("DELETE FROM course_facilitators WHERE id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            ac_json(['ok' => true, 'message' => 'Lecturer assignment removed from the course_facilitators table.', 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'update_assignment') {
            $id = intval($input['id'] ?? 0);
            $unit_code = trim($input['unit_code'] ?? '');
            $sem_code = trim($input['sem_code'] ?? '');
            $lecturer = $input['lecturer'] ?? [];
            $name = trim($lecturer['name'] ?? '');
            $email = trim($lecturer['email'] ?? '');
            $phone = trim($lecturer['phone'] ?? '');
            if ($id <= 0 || $unit_code === '' || $name === '') {
                ac_json(['ok' => false, 'message' => 'Select a unit and lecturer before saving.'], 422);
            }
            $stmt = $conn->prepare("
                SELECT id FROM course_facilitators
                WHERE id != ?
                  AND REPLACE(module_code, ' ', '') = REPLACE(?, ' ', '')
                  AND COALESCE(sem_code, '') = ?
                  AND (facilitator_email = ? OR facilitator_name = ?)
                LIMIT 1
            ");
            $stmt->bind_param("issss", $id, $unit_code, $sem_code, $email, $name);
            $stmt->execute();
            if ($stmt->get_result()->num_rows > 0) {
                ac_json(['ok' => false, 'message' => 'This lecturer already has that unit for the selected semester.'], 422);
            }
            $stmt = $conn->prepare("SELECT name FROM programme_module WHERE code = ? LIMIT 1");
            $stmt->bind_param("s", $unit_code);
            $stmt->execute();
            $title = $stmt->get_result()->fetch_assoc()['name'] ?? '';
            $stmt = $conn->prepare("UPDATE course_facilitators SET sem_code = ?, module_code = ?, module_title = ?, facilitator_name = ?, facilitator_email = ?, facilitator_phone_number = ? WHERE id = ?");
            $stmt->bind_param("ssssssi", $sem_code, $unit_code, $title, $name, $email, $phone, $id);
            $stmt->execute();
            ac_json(['ok' => true, 'message' => 'Lecturer assignment updated in the course_facilitators table.', 'data' => ac_bootstrap($conn)]);
        }

        if ($action === 'lecturer_search') {
            $school = trim($input['school'] ?? '');
            $term = trim($input['term'] ?? '');
            $like = $term . '%';
            $stmt = $conn->prepare("
                SELECT
                    MIN(cf.id) AS id,
                    cf.facilitator_name AS name,
                    cf.facilitator_email AS email,
                    cf.facilitator_phone_number AS phone
                FROM course_facilitators cf
                LEFT JOIN programme_module pm ON REPLACE(pm.code, ' ', '') = REPLACE(cf.module_code, ' ', '')
                WHERE cf.facilitator_name IS NOT NULL
                  AND cf.facilitator_name != ''
                  AND (? = '' OR cf.facilitator_name LIKE ?)
                  AND (? = '' OR pm.faculty_code = ? OR pm.faculty_code IS NULL OR pm.faculty_code = '')
                GROUP BY cf.facilitator_name, cf.facilitator_email, cf.facilitator_phone_number
                ORDER BY cf.facilitator_name
                LIMIT 10
            ");
            $stmt->bind_param("ssss", $term, $like, $school, $school);
            $stmt->execute();
            $lecturers = [];
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $lecturers[] = $row;
            }
            ac_json(['ok' => true, 'lecturers' => $lecturers]);
        }

        if ($action === 'allocation_units') {
            $school = trim($input['school'] ?? '');
            $semester = trim($input['semester'] ?? '');
            $email = trim($input['email'] ?? '');
            $name = trim($input['name'] ?? '');
            $semester_description = '';
            if ($semester !== '') {
                $sem_stmt = $conn->prepare("SELECT description FROM semester WHERE start_date = ? LIMIT 1");
                $sem_stmt->bind_param("s", $semester);
                $sem_stmt->execute();
                $semester_description = trim($sem_stmt->get_result()->fetch_assoc()['description'] ?? '');
            }
            $stmt = $conn->prepare("
                SELECT
                    cf.module_code AS code,
                    COALESCE(pm.name, cf.module_title) AS title,
                    COALESCE(d.dept_name, 'Unmapped') AS department,
                    COALESCE(cf.sem_code, '') AS sem_code,
                    COALESCE(NULLIF(sem.description, ''), NULLIF(cf.sem_code, ''), '') AS semester_description
                FROM course_facilitators cf
                LEFT JOIN programme_module pm ON REPLACE(pm.code, ' ', '') = REPLACE(cf.module_code, ' ', '')
                LEFT JOIN departments d ON d.dept_id = pm.dept_id
                LEFT JOIN semester sem ON sem.start_date = cf.sem_code OR sem.description = cf.sem_code
                WHERE (cf.facilitator_email = ? OR cf.facilitator_name = ?)
                  AND (? = '' OR pm.faculty_code = ? OR pm.faculty_code IS NULL OR pm.faculty_code = '')
                  AND (? = '' OR cf.sem_code = ? OR cf.sem_code = ? OR cf.sem_code IS NULL OR cf.sem_code = '')
                ORDER BY cf.module_code
            ");
            $stmt->bind_param("sssssss", $email, $name, $school, $school, $semester, $semester, $semester_description);
            $stmt->execute();
            $units = [];
            $seen_units = [];
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $unit_key = strtolower(preg_replace('/\s+/', '', $row['code'] ?? ''));
                if ($unit_key === '' || isset($seen_units[$unit_key])) {
                    continue;
                }
                $seen_units[$unit_key] = true;
                $units[] = $row;
            }
            ac_json(['ok' => true, 'units' => $units]);
        }

        if ($action === 'send_allocation_email') {
            $lecturer = $input['lecturer'] ?? [];
            $to_email = trim($lecturer['email'] ?? '');
            $to_name = trim($lecturer['name'] ?? 'Lecturer');

            $mail_config = require __DIR__ . '/mail_config.php';
            $reply_to = trim($input['from_email'] ?? '');
            if (!filter_var($reply_to, FILTER_VALIDATE_EMAIL)) {
                $reply_to = $mail_config['from_address'];
            }
            $from_name = $mail_config['from_name'];
            $filename = trim($input['filename'] ?? 'unit_allocation.pdf');
            $filename = preg_replace('/[^a-z0-9_.-]/i', '_', $filename) ?: 'unit_allocation.pdf';
            if (!filter_var($mail_config['from_address'], FILTER_VALIDATE_EMAIL)) {
                ac_json(['ok' => false, 'message' => 'The system sender email is invalid. Please contact the administrator.'], 500);
            }
            
            $semester_description = trim($input['semester_description'] ?? 'Unspecified semester');
            $units = $input['units'] ?? [];
            $pdf_base64 = trim($input['pdf_base64'] ?? '');
            
            if ($to_email === '' || !filter_var($to_email, FILTER_VALIDATE_EMAIL)) {
                ac_json(['ok' => false, 'message' => 'The selected lecturer does not have a valid email address.'], 422);
            }
            if ($pdf_base64 === '') {
                ac_json(['ok' => false, 'message' => 'The PDF attachment could not be generated.'], 422);
            }
            $pdf_base64 = preg_replace('/\s+/', '', $pdf_base64);
            if (base64_decode($pdf_base64, true) === false) {
                ac_json(['ok' => false, 'message' => 'The PDF attachment is not valid. Please generate it again.'], 422);
            }
            
            $subject = "Unit Allocation Summary - $semester_description";
            
            $unit_lines = [];
            $unit_rows = '';
            foreach ($units as $unit) {
                $code = trim($unit['code'] ?? '');
                $title = trim($unit['title'] ?? '');
                $department = trim($unit['department'] ?? 'Unmapped') ?: 'Unmapped';
                $semester_label = trim($unit['semester_description'] ?? $semester_description) ?: $semester_description;
                $unit_lines[] = "- $code - $title ($department, $semester_label)";
                $unit_rows .= '<tr>'
                    . '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb;font-weight:700;color:#0f172a;">' . ac_h($code) . '</td>'
                    . '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb;color:#334155;">' . ac_h($title) . '</td>'
                    . '<td style="padding:8px 10px;border-bottom:1px solid #e5e7eb;color:#334155;">' . ac_h($department) . '</td>'
                    . '</tr>';
            }
            $body_text = "Dear $to_name,\n\nYou have been assigned the following unit(s) for $semester_description. A PDF copy is attached for your records.\n\n";
            $body_text .= $unit_lines ? implode("\n", $unit_lines) . "\n\n" : "";
            $body_text .= "Regards,\n$from_name";

            $body_html = '<!doctype html><html><body style="margin:0;padding:0;background:#f8fafc;font-family:Arial,sans-serif;color:#0f172a;">'
                . '<div style="max-width:680px;margin:0 auto;padding:24px;">'
                . '<div style="background:#0ea5d9;color:#fff;padding:18px 22px;border-radius:8px 8px 0 0;">'
                . '<h1 style="margin:0;font-size:20px;line-height:1.3;">Unit Allocation Summary</h1>'
                . '<p style="margin:6px 0 0;font-size:13px;">' . ac_h($semester_description) . '</p>'
                . '</div>'
                . '<div style="background:#fff;border:1px solid #e5e7eb;border-top:0;padding:22px;border-radius:0 0 8px 8px;">'
                . '<p style="margin:0 0 12px;">Dear ' . ac_h($to_name) . ',</p>'
                . '<p style="margin:0 0 18px;line-height:1.55;">You have been assigned the unit(s) below. A designed PDF allocation letter is attached to this email.</p>'
                . '<table style="border-collapse:collapse;width:100%;font-size:13px;">'
                . '<thead><tr style="background:#f1f5f9;"><th align="left" style="padding:9px 10px;color:#475569;">Code</th><th align="left" style="padding:9px 10px;color:#475569;">Unit Title</th><th align="left" style="padding:9px 10px;color:#475569;">Department</th></tr></thead>'
                . '<tbody>' . ($unit_rows ?: '<tr><td colspan="3" style="padding:10px;color:#64748b;">No unit rows were supplied.</td></tr>') . '</tbody>'
                . '</table>'
                . '<p style="margin:18px 0 0;line-height:1.55;">Regards,<br>' . ac_h($from_name) . '</p>'
                . '</div></div></body></html>';
            
            $email_options = [
                'reply_to' => ['email' => $reply_to, 'name' => $from_name],
                'attachments' => [[
                    'data' => base64_decode($pdf_base64),
                    'filename' => $filename,
                    'encoding' => 'base64',
                    'mime' => 'application/pdf',
                ]],
            ];
            
            // Attempt to send – remove the @ to see any warnings
            $sent = sendEmail([['email' => $to_email, 'name' => $to_name]], $subject, $body_html, $body_text, $email_options);
            
            if (!$sent) {
                // Log the error (optional) – you can write to a file or error_log
                ac_json(['ok' => false, 'message' => 'Email could not be sent right now. Please check the mail configuration or try again later.'], 500);
            }
            ac_json(['ok' => true, 'message' => "Allocation email sent to $to_email with the PDF attachment."]);
        }
        // **************************************

        ac_json(['ok' => false, 'message' => 'Unknown API action.'], 404);
    } catch (Throwable $e) {
        ac_json(['ok' => false, 'message' => $e->getMessage()], 500);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Academic Administration Controls</title>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js"></script>
<style>
:root { --blue:#0ea5d9; --blue-dark:#0284c7; --gold:#e5941a; --shell:#f5f7fa; --ink:#212529; --muted:#728197; --line:#e7ecf2; --success:#22c55e; --danger:#ef4444; --warning:#e5941a; --nav:#08a4d8; }
* { box-sizing:border-box; }
html, body { margin:0; min-height:100%; font-family:Inter, "Segoe UI", Arial, sans-serif; color:var(--ink); background:var(--shell); }
body.embedded { background:#fff; }
button, input, select { font:inherit; }
.admin-shell { display:grid; grid-template-columns:270px minmax(0, 1fr); min-height:100vh; }
.embedded .admin-shell { grid-template-columns:1fr; min-height:auto; }
.local-nav { background:var(--nav); color:#fff; padding:18px; position:sticky; top:0; height:100vh; overflow:auto; box-shadow:3px 0 16px rgba(15,23,42,.08); }
.embedded .local-nav { display:none; }
.local-nav h1 { font-size:17px; color:#fff; margin:0 0 4px; }
.local-nav p { margin:0 0 18px; color:#e5f8ff; font-size:12px; }
.nav-list { display:grid; gap:7px; }
.nav-btn { width:100%; display:flex; align-items:center; justify-content:space-between; gap:10px; border:0; border-radius:8px; padding:12px; color:#e8f8fd; background:rgba(255,255,255,.08); cursor:pointer; text-align:left; font-weight:700; font-size:13px; }
.nav-btn::after { content:">"; font-size:14px; line-height:1; opacity:.72; }
.nav-btn:hover, .nav-btn.active { background:var(--gold); color:#fff; }
.workspace { min-width:0; padding:22px; }
.embedded .workspace { padding:0; }
.toolbar { display:flex; align-items:center; justify-content:space-between; gap:12px; margin-bottom:18px; flex-wrap:wrap; }
.toolbar h2 { margin:0; font-size:22px; color:#0f172a; }
.toolbar p { margin:4px 0 0; color:var(--muted); font-size:13px; }
.grid { display:grid; grid-template-columns:360px minmax(0, 1fr); gap:18px; align-items:start; }
.panel { background:#fff; border:1px solid var(--line); border-radius:10px; padding:18px; min-width:0; }
.panel h3 { margin:0 0 12px; font-size:15px; color:var(--blue-dark); }
.form-grid { display:grid; gap:12px; }
label { display:grid; gap:6px; font-size:12px; font-weight:800; color:#526176; text-transform:uppercase; }
input, select { width:100%; min-height:40px; border:1px solid #dbe4ee; border-radius:7px; padding:8px 10px; background:#fff; color:#172033; outline:none; }
input:focus, select:focus { border-color:var(--blue); box-shadow:0 0 0 3px rgba(14,165,217,.14); }
.actions { display:flex; gap:8px; flex-wrap:wrap; }
.btn { border:0; border-radius:7px; padding:9px 12px; cursor:pointer; font-weight:800; font-size:12px; min-height:38px; white-space:nowrap; }
.btn:disabled { opacity:.65; cursor:not-allowed; }
.btn.primary { background:var(--blue); color:#fff; }
.btn.secondary { background:#edf2f7; color:#334155; }
.btn.danger { background:#fee2e2; color:#b91c1c; }
.btn.success { background:#dcfce7; color:#166534; }
.table-wrap { overflow:auto; border:1px solid var(--line); border-radius:8px; }
table { width:100%; border-collapse:collapse; min-width:700px; background:#fff; }
th, td { padding:11px 12px; border-bottom:1px solid var(--line); text-align:left; font-size:13px; vertical-align:middle; }
th { background:#f8fafc; color:#64748b; text-transform:uppercase; font-size:11px; letter-spacing:.02em; }
tr:last-child td { border-bottom:0; }
.empty { padding:20px; text-align:center; color:var(--muted); }
.toast { position:fixed; right:18px; bottom:18px; max-width:360px; padding:13px 15px; border-radius:9px; background:#0f172a; color:#fff; box-shadow:0 14px 35px rgba(15,23,42,.25); display:none; z-index:20; font-size:13px; }
.toast.show { display:block; }
.toast.error { background:#b91c1c; }
.popup-backdrop { position:fixed; inset:0; display:none; place-items:center; background:rgba(15,23,42,.38); z-index:40; padding:18px; }
.popup-backdrop.show { display:grid; }
.popup-card { width:min(420px, 100%); background:#fff; border-radius:10px; border:1px solid var(--line); box-shadow:0 22px 70px rgba(15,23,42,.28); padding:20px; }
.popup-card h3 { margin:0 0 8px; color:#0f172a; font-size:18px; }
.popup-card p { margin:0 0 16px; color:#475569; font-size:14px; line-height:1.5; }
.popup-card.error { border-color:#fecaca; }
.popup-card.error h3 { color:#b91c1c; }
.db-hint { display:inline-flex; align-items:center; width:max-content; margin:0 0 12px; border-radius:999px; background:#f1f5f9; color:#475569; padding:5px 9px; font-size:11px; font-weight:800; }
.suggestions { border:1px solid var(--line); border-radius:8px; background:#fff; margin-top:6px; overflow:hidden; display:none; }
.suggestions button { width:100%; padding:10px 12px; border:0; border-bottom:1px solid var(--line); background:#fff; text-align:left; cursor:pointer; }
.suggestions button:hover { background:#eaf6fb; }
.pill { display:inline-flex; align-items:center; border-radius:999px; background:#eef6ff; color:#0369a1; padding:4px 8px; font-size:11px; font-weight:800; }
.split { display:grid; grid-template-columns:repeat(3, minmax(0, 1fr)); gap:12px; }
.unit-title-cell { min-width:220px; }
.allocation-note { color:var(--muted); font-size:12px; margin-top:6px; text-transform:none; font-weight:600; }
@media (max-width: 980px) {
    .admin-shell { grid-template-columns:1fr; }
    .local-nav { position:relative; height:auto; border-right:0; border-bottom:1px solid var(--line); box-shadow:none; }
    .nav-list { display:grid; grid-template-columns:repeat(2, minmax(0, 1fr)); gap:8px; }
    .nav-btn { margin:0; min-height:44px; }
    .grid { grid-template-columns:1fr; }
    .workspace { padding:16px; }
    .split { grid-template-columns:1fr; }
}
@media (max-width: 560px) {
    .nav-list { grid-template-columns:1fr; }
    .toolbar h2 { font-size:18px; }
    .toolbar { align-items:stretch; }
    .toolbar .btn { width:100%; }
    .panel { padding:14px; border-radius:8px; }
    .actions .btn { flex:1 1 120px; }
    table { min-width:640px; }
    .toast { left:14px; right:14px; max-width:none; }
}
</style>
</head>
<body class="<?= isset($_GET['embed']) ? 'embedded' : '' ?>">
<div class="admin-shell">
    <aside class="local-nav">
        <h1>Administration</h1>
        <p>Academic structure and unit allocation</p>
        <div class="nav-list" id="sectionNav">
            <button class="nav-btn active" data-section="schools">Schools</button>
            <button class="nav-btn" data-section="programmes">Programmes</button>
            <button class="nav-btn" data-section="departments">Departments</button>
            <button class="nav-btn" data-section="hod">HOD Assignment</button>
            <button class="nav-btn" data-section="units">Units</button>
            <button class="nav-btn" data-section="lecturers">Lecturer Assignment</button>
            <button class="nav-btn" data-section="allocation">Unit Allocation</button>
        </div>
    </aside>
    <main class="workspace">
        <div class="toolbar">
            <div>
                <h2 id="sectionTitle">Schools</h2>
                <p id="sectionHint">Manage academic schools from the faculty table.</p>
            </div>
            <button class="btn secondary" id="refreshBtn">Refresh Data</button>
        </div>
        <section id="content"></section>
    </main>
</div>
<div class="toast" id="toast"></div>
<div class="popup-backdrop" id="messagePopup" aria-live="polite">
    <div class="popup-card" id="messagePopupCard" role="dialog" aria-modal="true" aria-labelledby="messagePopupTitle">
        <h3 id="messagePopupTitle"></h3>
        <p id="messagePopupText"></p>
        <div class="actions"><button class="btn primary" type="button" id="messagePopupClose">OK</button></div>
    </div>
</div>

<script>
const API = 'admin_academic_controls.php?api=';
let state = { schools: [], programmes: [], departments: [], units: [], hods: [], lecturers: [], assignments: [], semesters: [] };
const allowedSections = ['schools', 'programmes', 'departments', 'hod', 'units', 'lecturers', 'allocation'];
const requestedSection = '<?= ac_h($_GET['section'] ?? 'schools') ?>';
let activeSection = allowedSections.includes(requestedSection) ? requestedSection : 'schools';
let selectedAllocationLecturer = null;
let allocationUnits = [];
let isSendingAllocationEmail = false;

const content = document.getElementById('content');
const toast = document.getElementById('toast');
const messagePopup = document.getElementById('messagePopup');
const messagePopupCard = document.getElementById('messagePopupCard');
const messagePopupTitle = document.getElementById('messagePopupTitle');
const messagePopupText = document.getElementById('messagePopupText');
const messagePopupClose = document.getElementById('messagePopupClose');
const titles = {
    schools: ['Schools', 'Manage academic schools from the faculty table.'],
    programmes: ['Programmes', 'Create and remove programmes under schools.'],
    departments: ['Departments', 'Map departments to programmes.'],
    hod: ['HOD Assignment', 'Assign or remove a Head of Department.'],
    units: ['Units', 'Maintain unit codes, titles, and department links.'],
    lecturers: ['Lecturer Assignment', 'Attach course facilitators directly to units.'],
    allocation: ['Unit Allocation', 'Search facilitators and email PDF allocation summaries.']
};

function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
}

function showToast(message, isError = false) {
    toast.textContent = message;
    toast.className = 'toast show' + (isError ? ' error' : '');
    setTimeout(() => toast.className = 'toast', 3600);
}

function showPopup(title, message, isError = false) {
    messagePopupTitle.textContent = title;
    messagePopupText.textContent = message;
    messagePopupCard.className = 'popup-card' + (isError ? ' error' : '');
    messagePopup.className = 'popup-backdrop show';
}

function closePopup() {
    messagePopup.className = 'popup-backdrop';
}

messagePopupClose.addEventListener('click', closePopup);
messagePopup.addEventListener('click', event => {
    if (event.target === messagePopup) closePopup();
});
document.addEventListener('keydown', event => {
    if (event.key === 'Escape') closePopup();
});

async function api(action, payload = {}) {
    const res = await fetch(API + action, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    });
    const json = await res.json();
    if (!json.ok) throw new Error(json.message || 'Request failed.');
    if (json.data) state = json.data;
    return json;
}

async function loadData() {
    content.innerHTML = '<div class="panel"><div class="empty">Loading current academic records...</div></div>';
    try {
        const json = await api('bootstrap');
        state = json.data;
        render();
    } catch (err) {
        content.innerHTML = `<div class="panel"><div class="empty">${escapeHtml(err.message)}</div></div>`;
    }
}

function optionList(items, valueKey, labelKey, selected = '') {
    return items.map(item => `<option value="${escapeHtml(item[valueKey])}" ${String(item[valueKey]) === String(selected) ? 'selected' : ''}>${escapeHtml(item[labelKey])}</option>`).join('');
}

function lecturerValue(lecturer) {
    return encodeURIComponent(JSON.stringify({ name: lecturer.name, email: lecturer.email, phone: lecturer.phone }));
}

function parseLecturer(value) {
    try { return JSON.parse(decodeURIComponent(value)); } catch (_) { return {}; }
}

function lecturerMatches(option, assignment) {
    return String(option.email || '').toLowerCase() === String(assignment.facilitator_email || '').toLowerCase()
        && String(option.name || '').toLowerCase() === String(assignment.facilitator_name || '').toLowerCase();
}

function unitSelectOptions(selected = '') {
    return `<option value="">Select unit</option>${state.units.map(u => `<option value="${escapeHtml(u.code)}" ${String(u.code) === String(selected) ? 'selected' : ''}>${escapeHtml(u.code)} - ${escapeHtml(u.name)}</option>`).join('')}`;
}

function semesterSelectOptions(selected = '', emptyLabel = 'Any semester') {
    return `<option value="" ${selected === '' ? 'selected' : ''}>${emptyLabel}</option>${state.semesters.map(s => `<option value="${escapeHtml(s.start_date)}" ${String(s.start_date) === String(selected) ? 'selected' : ''}>${escapeHtml(s.description || s.start_date)}</option>`).join('')}`;
}

function semesterDescription(value) {
    const semester = state.semesters.find(s => String(s.start_date) === String(value));
    return semester ? (semester.description || semester.start_date || '') : '';
}

function allocationSemesterLabel(unit = null) {
    const selected = document.getElementById('allocationSemester')?.value || '';
    return unit?.semester_description || semesterDescription(unit?.sem_code || '') || semesterDescription(selected) || 'Unspecified semester';
}

function lecturerSelectOptions(selectedAssignment = null) {
    return `<option value="">Select lecturer</option>${state.lecturers.map(l => `<option value="${lecturerValue(l)}" ${selectedAssignment && lecturerMatches(l, selectedAssignment) ? 'selected' : ''}>${escapeHtml(l.name)}${l.email ? ' - ' + escapeHtml(l.email) : ''}</option>`).join('')}`;
}

function uniqueAllocationUnits(units) {
    const seen = new Set();
    return (units || []).filter(unit => {
        const key = String(unit.code || '').replace(/\s+/g, '').toLowerCase();
        if (!key || seen.has(key)) return false;
        seen.add(key);
        return true;
    });
}

function sectionShell(form, table) {
    return `<div class="grid"><div class="panel">${form}</div><div class="panel">${table}</div></div>`;
}

function renderSchools() {
    const rows = state.schools.map(s => `<tr><td><strong>${escapeHtml(s.name)}</strong></td><td>${escapeHtml(s.code)}</td><td><button class="btn danger" data-action="delete_school" data-code="${escapeHtml(s.code)}">Remove</button></td></tr>`).join('');
    content.innerHTML = sectionShell(
        `<h3>Add School</h3><div class="db-hint">DB table: faculty</div><form class="form-grid" data-form="save_school"><label>School Name<input name="name" required placeholder="School of Computing"></label><button class="btn primary">Save School</button></form>`,
        `<h3>All Schools</h3><div class="table-wrap"><table><thead><tr><th>Name</th><th>Code</th><th>Actions</th></tr></thead><tbody>${rows || '<tr><td colspan="3"><div class="empty">No schools found.</div></td></tr>'}</tbody></table></div>`
    );
}

function renderProgrammes() {
    const rows = state.programmes.map(p => {
        const school = state.schools.find(s => s.code === p.faculty_code)?.name || p.faculty_code || 'Unmapped';
        return `<tr><td><strong>${escapeHtml(p.name)}</strong></td><td>${escapeHtml(school)}</td><td><button class="btn danger" data-action="delete_programme" data-id="${escapeHtml(p.id)}">Remove</button></td></tr>`;
    }).join('');
    content.innerHTML = sectionShell(
        `<h3>Add Programme</h3><div class="db-hint">DB table: programme</div><form class="form-grid" data-form="save_programme"><label>Programme Name<input name="name" required placeholder="Bachelor of Science"></label><label>School<select name="faculty_code" required><option value="">Select school</option>${optionList(state.schools, 'code', 'name')}</select></label><button class="btn primary">Save Programme</button></form>`,
        `<h3>Programmes</h3><div class="table-wrap"><table><thead><tr><th>Name</th><th>School</th><th>Actions</th></tr></thead><tbody>${rows || '<tr><td colspan="3"><div class="empty">No programmes found.</div></td></tr>'}</tbody></table></div>`
    );
}

function renderDepartments() {
    const rows = state.departments.map(d => `<tr><td><strong>${escapeHtml(d.dept_name)}</strong></td><td>${escapeHtml(d.programme_name || 'Unmapped')}</td><td><button class="btn danger" data-action="delete_department" data-id="${escapeHtml(d.dept_id)}">Remove</button></td></tr>`).join('');
    content.innerHTML = sectionShell(
        `<h3>Add Department</h3><div class="db-hint">DB table: departments</div><form class="form-grid" data-form="save_department"><label>Department Name<input name="name" required placeholder="Computer Science"></label><label>Programme<select name="programme_id" required><option value="">Select programme</option>${optionList(state.programmes, 'id', 'name')}</select></label><button class="btn primary">Save Department</button></form>`,
        `<h3>Departments</h3><div class="table-wrap"><table><thead><tr><th>Department</th><th>Programme</th><th>Actions</th></tr></thead><tbody>${rows || '<tr><td colspan="3"><div class="empty">No departments found.</div></td></tr>'}</tbody></table></div>`
    );
}

function renderHod() {
    const rows = state.departments.map(d => {
        const hod = state.hods.find(h => String(h.dept_id) === String(d.dept_id));
        return `<tr>
            <td><strong>${escapeHtml(d.dept_name)}</strong></td>
            <td>${hod ? escapeHtml(hod.hod_name) : '<span class="pill">No HOD assigned</span>'}</td>
            <td><select data-hod-select="${escapeHtml(d.dept_id)}"><option value="">Select lecturer</option>${state.lecturers.map(l => `<option value="${lecturerValue(l)}">${escapeHtml(l.name)}${l.email ? ' - ' + escapeHtml(l.email) : ''}</option>`).join('')}</select></td>
            <td class="actions"><button class="btn primary" data-action="assign_hod" data-id="${escapeHtml(d.dept_id)}">Assign</button><button class="btn danger" data-action="remove_hod" data-id="${escapeHtml(d.dept_id)}">Remove</button></td>
        </tr>`;
    }).join('');
    content.innerHTML = `<div class="panel"><h3>Department HOD Assignments</h3><div class="db-hint">DB table: hods</div><div class="table-wrap"><table><thead><tr><th>Department</th><th>Current HOD</th><th>Lecturer</th><th>Actions</th></tr></thead><tbody>${rows || '<tr><td colspan="4"><div class="empty">No departments available.</div></td></tr>'}</tbody></table></div></div>`;
}

function renderUnits() {
    const deptOptions = `<option value="">Select department</option>${optionList(state.departments, 'dept_id', 'dept_name')}`;
    const rows = state.units.map(u => `<tr>
        <td><input value="${escapeHtml(u.code)}" data-unit-code="${escapeHtml(u.code)}"></td>
        <td><input value="${escapeHtml(u.name)}" data-unit-name="${escapeHtml(u.code)}"></td>
        <td><select data-unit-dept="${escapeHtml(u.code)}">${deptOptions.replace(`value="${escapeHtml(u.dept_id)}"`, `value="${escapeHtml(u.dept_id)}" selected`)}</select></td>
        <td class="actions"><button class="btn success" data-action="save_unit" data-code="${escapeHtml(u.code)}">Save</button><button class="btn danger" data-action="delete_unit" data-code="${escapeHtml(u.code)}">Delete</button></td>
    </tr>`).join('');
    content.innerHTML = sectionShell(
        `<h3>Add Unit</h3><div class="db-hint">DB table: programme_module</div><form class="form-grid" data-form="save_unit"><label>Unit Code<input name="code" required placeholder="COM 101"></label><label>Unit Title<input name="name" required placeholder="Introduction to Computing"></label><label>Department<select name="dept_id" required>${deptOptions}</select></label><button class="btn primary">Add Unit</button></form>`,
        `<h3>Unit Catalogue</h3><div class="table-wrap"><table><thead><tr><th>Code</th><th>Title</th><th>Department</th><th>Actions</th></tr></thead><tbody>${rows || '<tr><td colspan="4"><div class="empty">No units found.</div></td></tr>'}</tbody></table></div>`
    );
}

function renderLecturers() {
    const rows = state.assignments.map(a => `<tr>
        <td><select data-assignment-unit="${escapeHtml(a.id)}">${unitSelectOptions(a.module_code)}</select></td>
        <td><select data-assignment-lecturer="${escapeHtml(a.id)}">${lecturerSelectOptions(a)}</select></td>
        <td><select data-assignment-semester="${escapeHtml(a.id)}">${semesterSelectOptions(a.sem_code || '', 'Select semester')}</select></td>
        <td class="actions"><button class="btn success" data-action="update_assignment" data-id="${escapeHtml(a.id)}">Save</button><button class="btn danger" data-action="delete_assignment" data-id="${escapeHtml(a.id)}">Remove</button></td>
    </tr>`).join('');
    content.innerHTML = sectionShell(
        `<h3>Assign Lecturer</h3><div class="db-hint">DB table: course_facilitators</div><form class="form-grid" data-form="save_assignment"><label>Unit<select name="unit_code" required>${unitSelectOptions()}</select></label><label>Semester<select name="sem_code">${semesterSelectOptions('', 'Select semester')}</select></label><label>Lecturer<select name="lecturer" required>${lecturerSelectOptions()}</select></label><button class="btn primary">Save Assignment</button></form>`,
        `<h3>Current Course Facilitators</h3><div class="table-wrap"><table><thead><tr><th>Unit</th><th>Lecturer</th><th>Semester</th><th>Actions</th></tr></thead><tbody>${rows || '<tr><td colspan="4"><div class="empty">No lecturer assignments found in course_facilitators.</div></td></tr>'}</tbody></table></div>`
    );
}

function renderAllocation() {
    content.innerHTML = `<div class="panel">
        <h3>Unit Allocation</h3>
        <div class="db-hint">Reads DB table: course_facilitators</div>
        <div class="form-grid">
            <div class="split">
                <label>School<select id="allocationSchool"><option value="">All schools</option>${optionList(state.schools, 'code', 'name')}</select></label>
                <label>Semester<select id="allocationSemester">${semesterSelectOptions('', 'Select semester')}</select></label>
                <label>Lecturer Search<input id="lecturerSearch" autocomplete="off" placeholder="Start typing lecturer name"><div class="suggestions" id="suggestions"></div><span class="allocation-note">Suggestions are fetched from current course facilitator records.</span></label>
            </div>
            <div id="allocationResult"></div>
        </div>
    </div>`;
    bindAllocation();
}

function renderAllocationResult() {
    const result = document.getElementById('allocationResult');
    if (!selectedAllocationLecturer) {
        result.innerHTML = '<div class="empty">Select a lecturer to view allocated units.</div>';
        return;
    }
    const rows = allocationUnits.map(u => `<tr><td><strong>${escapeHtml(u.code)}</strong></td><td>${escapeHtml(u.title || '')}</td><td>${escapeHtml(u.department || '')}</td><td>${escapeHtml(allocationSemesterLabel(u))}</td></tr>`).join('');
    const actionButtons = allocationUnits.length ? `<div class="actions"><button class="btn secondary" id="downloadUnitsBtn">Download Units</button><button class="btn primary" id="sendEmailBtn">${isSendingAllocationEmail ? 'Sending...' : 'Send Email'}</button></div>` : '';
    result.innerHTML = `<div class="toolbar" style="margin-top:12px"><div><strong>${escapeHtml(selectedAllocationLecturer.name)}</strong><p>${escapeHtml(selectedAllocationLecturer.email || '')}</p></div>${actionButtons}</div>
    <div class="table-wrap"><table><thead><tr><th>Code</th><th>Title</th><th>Department</th><th>Semester</th></tr></thead><tbody>${rows || '<tr><td colspan="4"><div class="empty">No allocated units found for the selected context.</div></td></tr>'}</tbody></table></div>`;
    document.getElementById('downloadUnitsBtn')?.addEventListener('click', downloadAllocationPdf);
    document.getElementById('sendEmailBtn')?.addEventListener('click', sendAllocationEmail);
    if (isSendingAllocationEmail) {
        document.getElementById('sendEmailBtn')?.setAttribute('disabled', 'disabled');
    }
}

function debounce(fn, wait = 250) {
    let timeout;
    return (...args) => {
        clearTimeout(timeout);
        timeout = setTimeout(() => fn(...args), wait);
    };
}

function bindAllocation() {
    const search = document.getElementById('lecturerSearch');
    const box = document.getElementById('suggestions');
    const updateSuggestions = debounce(async () => {
        const school = document.getElementById('allocationSchool').value;
        const term = search.value.trim();
        if (term.length < 1) {
            box.style.display = 'none';
            box.innerHTML = '';
            return;
        }
        box.innerHTML = '<button type="button" disabled>Searching...</button>';
        box.style.display = 'block';
        try {
            const json = await api('lecturer_search', { term, school });
            const matches = json.lecturers || [];
            box.innerHTML = matches.length
                ? matches.map(l => `<button type="button" data-lecturer="${lecturerValue(l)}">${escapeHtml(l.name)}${l.email ? ' - ' + escapeHtml(l.email) : ''}</button>`).join('')
                : '<button type="button" disabled>No matching lecturers found</button>';
        } catch (err) {
            box.innerHTML = `<button type="button" disabled>${escapeHtml(err.message)}</button>`;
        }
    }, 300);
    search.addEventListener('input', updateSuggestions);
    box.addEventListener('click', async event => {
        const btn = event.target.closest('button[data-lecturer]');
        if (!btn) return;
        selectedAllocationLecturer = parseLecturer(btn.dataset.lecturer);
        search.value = selectedAllocationLecturer.name || '';
        box.style.display = 'none';
        await loadAllocationUnits();
    });
    document.getElementById('allocationSchool').addEventListener('change', () => { selectedAllocationLecturer = null; allocationUnits = []; search.value = ''; box.innerHTML = ''; box.style.display = 'none'; renderAllocationResult(); });
    document.getElementById('allocationSemester').addEventListener('change', async () => { if (selectedAllocationLecturer) await loadAllocationUnits(); });
    renderAllocationResult();
}

async function loadAllocationUnits() {
    const result = document.getElementById('allocationResult');
    result.innerHTML = '<div class="empty">Loading lecturer units...</div>';
    try {
        const json = await api('allocation_units', {
            school: document.getElementById('allocationSchool').value,
            semester: document.getElementById('allocationSemester').value,
            email: selectedAllocationLecturer.email || '',
            name: selectedAllocationLecturer.name || ''
        });
        allocationUnits = uniqueAllocationUnits(json.units || []);
        renderAllocationResult();
    } catch (err) {
        allocationUnits = [];
        result.innerHTML = `<div class="empty">${escapeHtml(err.message)}</div>`;
    }
}

function buildAllocationPdf() {
    const { jsPDF } = window.jspdf || {};
    if (!jsPDF) {
        throw new Error('PDF library is not available. Check the CDN connection.');
    }
    if (!selectedAllocationLecturer || !allocationUnits.length) {
        throw new Error('Select a lecturer with assigned units before generating the PDF.');
    }
    const doc = new jsPDF({ unit: 'mm', format: 'a4' });
    const semester = document.getElementById('allocationSemester').value;
    const semesterLabel = semesterDescription(semester) || 'Unspecified semester';
    const pageWidth = doc.internal.pageSize.getWidth();
    const pageHeight = doc.internal.pageSize.getHeight();
    const margin = 14;
    const tableWidth = pageWidth - (margin * 2);
    const generatedDate = new Date().toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: '2-digit' });
    const addFooter = () => {
        doc.setDrawColor(226, 232, 240);
        doc.line(margin, pageHeight - 16, pageWidth - margin, pageHeight - 16);
        doc.setFont('helvetica', 'normal');
        doc.setFontSize(8);
        doc.setTextColor(100, 116, 139);
        doc.text('Generated by Academic Administration', margin, pageHeight - 10);
        doc.text(`Page ${doc.internal.getNumberOfPages()}`, pageWidth - margin, pageHeight - 10, { align: 'right' });
    };
    const addHeader = () => {
        doc.setFillColor(14, 165, 217);
        doc.rect(0, 0, pageWidth, 34, 'F');
        doc.setTextColor(255, 255, 255);
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(18);
        doc.text('Unit Allocation Summary', margin, 15);
        doc.setFont('helvetica', 'normal');
        doc.setFontSize(9);
        doc.text(`Semester: ${semesterLabel}`, margin, 23);
        doc.text(`Generated: ${generatedDate}`, pageWidth - margin, 23, { align: 'right' });
    };

    addHeader();
    doc.setFillColor(248, 250, 252);
    doc.setDrawColor(226, 232, 240);
    doc.roundedRect(margin, 43, tableWidth, 32, 2, 2, 'FD');
    doc.setTextColor(15, 23, 42);
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(11);
    doc.text('Lecturer Details', margin + 5, 53);
    doc.setFont('helvetica', 'normal');
    doc.setFontSize(9);
    doc.setTextColor(51, 65, 85);
    doc.text(`Name: ${selectedAllocationLecturer.name || 'Not recorded'}`, margin + 5, 61);
    doc.text(`Email: ${selectedAllocationLecturer.email || 'Not recorded'}`, margin + 5, 68);
    doc.setFont('helvetica', 'bold');
    doc.setTextColor(14, 165, 217);
    doc.setFontSize(18);
    doc.text(String(allocationUnits.length), pageWidth - margin - 9, 57, { align: 'center' });
    doc.setFont('helvetica', 'normal');
    doc.setFontSize(8);
    doc.setTextColor(71, 85, 105);
    doc.text(allocationUnits.length === 1 ? 'Assigned unit' : 'Assigned units', pageWidth - margin - 9, 65, { align: 'center' });

    doc.setTextColor(15, 23, 42);
    doc.setFont('helvetica', 'bold');
    doc.setFontSize(10);
    doc.text('Assigned Units', margin, 88);
    let y = 94;
    const drawTableHeader = () => {
        doc.setFillColor(15, 23, 42);
        doc.roundedRect(margin, y, tableWidth, 10, 1.5, 1.5, 'F');
        doc.setTextColor(255, 255, 255);
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(8.5);
        doc.text('Code', margin + 4, y + 6.5);
        doc.text('Unit Title', margin + 34, y + 6.5);
        doc.text('Department', margin + 118, y + 6.5);
        doc.text('Semester', margin + 154, y + 6.5);
        y += 10;
    };
    drawTableHeader();
    allocationUnits.forEach((unit, index) => {
        const titleLines = doc.splitTextToSize(unit.title || '', 80);
        const departmentLines = doc.splitTextToSize(unit.department || 'Unmapped', 32);
        const semesterLines = doc.splitTextToSize(allocationSemesterLabel(unit), 30);
        const rowHeight = Math.max(14, 6 + Math.max(titleLines.length, departmentLines.length, semesterLines.length) * 4.5);
        if (y + rowHeight > pageHeight - 22) {
            addFooter();
            doc.addPage();
            y = 22;
            drawTableHeader();
        }
        doc.setFillColor(index % 2 === 0 ? 255 : 248, index % 2 === 0 ? 255 : 250, index % 2 === 0 ? 255 : 252);
        doc.rect(margin, y, tableWidth, rowHeight, 'F');
        doc.setDrawColor(226, 232, 240);
        doc.line(margin, y + rowHeight, pageWidth - margin, y + rowHeight);
        doc.setTextColor(15, 23, 42);
        doc.setFont('helvetica', 'bold');
        doc.setFontSize(8.5);
        doc.text(String(unit.code || ''), margin + 4, y + 7);
        doc.setFont('helvetica', 'normal');
        doc.setTextColor(51, 65, 85);
        doc.text(titleLines, margin + 34, y + 7);
        doc.text(departmentLines, margin + 118, y + 7);
        doc.text(semesterLines, margin + 154, y + 7);
        y += rowHeight;
    });
    doc.setTextColor(71, 85, 105);
    doc.setFont('helvetica', 'normal');
    doc.setFontSize(9);
    y += 12;
    if (y > pageHeight - 32) {
        addFooter();
        doc.addPage();
        y = 24;
    }
    doc.text('Please review the assigned unit(s) and keep this document for your teaching records.', margin, y);
    addFooter();
    return doc;
}

function allocationFileName() {
    const name = String(selectedAllocationLecturer?.name || 'lecturer').replace(/[^a-z0-9]+/gi, '_').replace(/^_+|_+$/g, '').toLowerCase();
    const semester = String(semesterDescription(document.getElementById('allocationSemester')?.value || '') || 'semester').replace(/[^a-z0-9]+/gi, '_').replace(/^_+|_+$/g, '').toLowerCase();
    return `unit_allocation_${name || 'lecturer'}_${semester || 'semester'}.pdf`;
}

function downloadAllocationPdf() {
    try {
        buildAllocationPdf().save(allocationFileName());
        showToast('Unit allocation PDF downloaded.');
    } catch (err) {
        showToast(err.message, true);
    }
}

async function sendAllocationEmail() {
    if (isSendingAllocationEmail) return;
    try {
        isSendingAllocationEmail = true;
        renderAllocationResult();
        const doc = buildAllocationPdf();
        const semester = document.getElementById('allocationSemester').value;
        const pdf_base64 = doc.output('datauristring').split(',')[1];
        const reply_to_email = 'justinevans258@gmail.com';
        const json = await api('send_allocation_email', {
            from_email: reply_to_email,
            lecturer: selectedAllocationLecturer,
            semester,
            semester_description: semesterDescription(semester) || 'Unspecified semester',
            school: document.getElementById('allocationSchool').value,
            units: allocationUnits,
            filename: allocationFileName(),
            pdf_base64
        });
        const message = json.message || `Allocation email sent to ${selectedAllocationLecturer.email || 'lecturer'} with PDF attachment.`;
        showToast(message);
        showPopup('Email sent', message);
    } catch (err) {
        showToast(err.message, true);
        showPopup('Email failed', err.message, true);
    } finally {
        isSendingAllocationEmail = false;
        renderAllocationResult();
    }
}

function render() {
    const [title, hint] = titles[activeSection];
    document.getElementById('sectionTitle').textContent = title;
    document.getElementById('sectionHint').textContent = hint;
    document.querySelectorAll('.nav-btn').forEach(btn => btn.classList.toggle('active', btn.dataset.section === activeSection));
    ({ schools: renderSchools, programmes: renderProgrammes, departments: renderDepartments, hod: renderHod, units: renderUnits, lecturers: renderLecturers, allocation: renderAllocation })[activeSection]();
}

document.getElementById('sectionNav').addEventListener('click', event => {
    const btn = event.target.closest('.nav-btn');
    if (!btn) return;
    activeSection = btn.dataset.section;
    render();
});

document.getElementById('refreshBtn').addEventListener('click', loadData);

content.addEventListener('submit', async event => {
    const form = event.target.closest('form[data-form]');
    if (!form) return;
    event.preventDefault();
    const data = Object.fromEntries(new FormData(form).entries());
    if (data.lecturer) data.lecturer = parseLecturer(data.lecturer);
    try {
        const json = await api(form.dataset.form, data);
        showToast(json.message || 'Saved.');
        render();
    } catch (err) {
        showToast(err.message, true);
    }
});

content.addEventListener('click', async event => {
    const btn = event.target.closest('button[data-action]');
    if (!btn) return;
    const action = btn.dataset.action;
    try {
        if (action.startsWith('delete') || action === 'remove_hod') {
            if (!confirm('Confirm this removal?')) return;
        }
        let payload = {};
        if (action === 'delete_school') payload = { code: btn.dataset.code };
        if (action === 'delete_programme') payload = { id: btn.dataset.id };
        if (action === 'delete_department') payload = { dept_id: btn.dataset.id };
        if (action === 'assign_hod') payload = { dept_id: btn.dataset.id, lecturer: parseLecturer(document.querySelector(`[data-hod-select="${btn.dataset.id}"]`).value) };
        if (action === 'remove_hod') payload = { dept_id: btn.dataset.id };
        if (action === 'save_unit') payload = {
            original_code: btn.dataset.code,
            code: document.querySelector(`[data-unit-code="${CSS.escape(btn.dataset.code)}"]`).value,
            name: document.querySelector(`[data-unit-name="${CSS.escape(btn.dataset.code)}"]`).value,
            dept_id: document.querySelector(`[data-unit-dept="${CSS.escape(btn.dataset.code)}"]`).value
        };
        if (action === 'delete_unit') payload = { code: btn.dataset.code };
        if (action === 'update_assignment') payload = {
            id: btn.dataset.id,
            unit_code: document.querySelector(`[data-assignment-unit="${CSS.escape(btn.dataset.id)}"]`).value,
            sem_code: document.querySelector(`[data-assignment-semester="${CSS.escape(btn.dataset.id)}"]`).value,
            lecturer: parseLecturer(document.querySelector(`[data-assignment-lecturer="${CSS.escape(btn.dataset.id)}"]`).value)
        };
        if (action === 'delete_assignment') payload = { id: btn.dataset.id };
        const json = await api(action, payload);
        showToast(json.message || 'Updated.');
        render();
    } catch (err) {
        showToast(err.message, true);
    }
});

loadData();
</script>
</body>
</html>
