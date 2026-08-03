<?php
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();
require 'db.php';

// Optional: Add an admin/staff session access gate here if needed

/* ==========================================
   1. FETCH AVAILABLE SEMESTERS FOR FILTER
========================================== */
$semester_query = $conn->query("SELECT DISTINCT semester FROM student_module ORDER BY semester DESC");
$semesters = [];
while ($sem = $semester_query->fetch_assoc()) {
    if (!empty($sem['semester'])) {
        $semesters[] = $sem['semester'];
    }
}

/* ==========================================
   2. FETCH CURRENT ACTIVE SEMESTER AS DEFAULT
========================================== */
$active_sem_res = $conn->query("SELECT start_date FROM semester WHERE current=1 LIMIT 1");
$active_semester_row = $active_sem_res->fetch_assoc();
$default_semester = $active_semester_row['start_date'] ?? ($semesters[0] ?? '');

/* ==========================================
   3. MASTER QUERY: FETCH STUDENTS & MODULE STRINGS
========================================== */
// Joins student details with registered units
$query = "
    SELECT 
        sm.admission_no, 
        sm.semester, 
        sm.module_registered,
        s.name AS student_name,
        s.programme_id
    FROM student_module sm
    LEFT JOIN student_new s ON sm.admission_no = s.admission_no
    WHERE sm.module_registered IS NOT NULL AND sm.module_registered != ''
    ORDER BY sm.admission_no ASC
";
$master_result = $conn->query($query);

/* ==========================================
   4. PROCESS & FLAT-MAP REGISTRATIONS
========================================== */
// We flatten the pipe-delimited database strings into clean distinct rows
$registration_rows = [];

while ($row = $master_result->fetch_assoc()) {
    $raw_modules = array_filter(explode('|', $row['module_registered']));
    
    foreach ($raw_modules as $module_code) {
        $registration_rows[] = [
            'admission_no' => $row['admission_no'],
            'student_name' => $row['student_name'] ?? 'Unknown Student',
            'semester'     => $row['semester'],
            'unit_code'    => trim($module_code)
        ];
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Admin - Student Course Registrations</title>
    
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', sans-serif;
            background: #f5f7fa;
            color: #1e293b;
            display: flex;
            min-height: 100vh;
        }

        /* ==========================================
           SIDEBAR LEAN NAVIGATION PANEL
        ========================================== */
        .sidebar {
            position: fixed;
            left: 0;
            top: 0;
            width: 270px;
            height: 100%;
            background: #08a4d8;
            color: #ffffff;
            display: flex;
            flex-direction: column;
            z-index: 100;
            box-shadow: 3px 0 16px rgba(15,23,42,.08);
        }

        .sidebar-header {
            padding: 30px 24px;
            background: rgba(255,255,255,.08);
            border-bottom: 1px solid rgba(255,255,255,.16);
        }

        .sidebar-header h2 {
            font-size: 19px;
            font-weight: 700;
            letter-spacing: -0.5px;
        }

        .sidebar-header p {
            font-size: 11px;
            color: #e5f8ff;
            text-transform: uppercase;
            letter-spacing: 1px;
            margin-top: 4px;
        }

        .menu {
            list-style: none;
            padding: 25px 14px;
            flex-grow: 1;
        }

        .menu li a {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 12px 18px;
            color: #e8f8fd;
            text-decoration: none;
            font-size: 14px;
            font-weight: 500;
            border-radius: 8px;
            transition: all .2s ease;
        }

        .menu li.active a {
            background: #ec9b12;
            color: #ffffff;
        }

        /* ==========================================
           MAIN MAIN CONTENT SECTION
        ========================================== */
        .main {
            margin-left: 270px;
            width: calc(100% - 270px);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }

        .topbar {
            background: #ffffff;
            padding: 0 40px;
            height: 85px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid #e2e8f0;
        }

        .welcome h2 {
            font-size: 22px;
            color: #0f172a;
            font-weight: 600;
        }

        .content {
            padding: 40px;
            flex-grow: 1;
            max-width: 1400px;
            width: 100%;
        }

        /* ==========================================
           CONTROL UTILITIES (FILTER & EXPORT)
        ========================================== */
        .control-bar {
            background: #ffffff;
            padding: 20px 25px;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            margin-bottom: 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
        }

        .filter-group {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .filter-group label {
            font-size: 14px;
            font-weight: 600;
            color: #475569;
        }

        .select-input {
            padding: 10px 16px;
            font-family: 'Inter', sans-serif;
            font-size: 14px;
            color: #1e293b;
            background-color: #f8fafc;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            outline: none;
            cursor: pointer;
            min-width: 200px;
            transition: border .2s ease;
        }

        .select-input:focus {
            border-color: #0ea5d9;
        }

        .btn-export {
            background: #ec9b12;
            color: #ffffff;
            border: none;
            padding: 11px 22px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 14px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: background .2s ease;
            box-shadow: 0 2px 4px rgba(236,155,18,0.15);
        }

        .btn-export:hover {
            background: #e5941a;
        }

        /* ==========================================
           DATA TABLE VISUALS
        ========================================== */
        .section-table {
            background: #ffffff;
            border-radius: 12px;
            border: 1px solid #e2e8f0;
            overflow: hidden;
            box-shadow: 0 1px 3px rgba(0,0,0,0.02);
        }

        .table-responsive {
            width: 100%;
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
        }

        th {
            background: #f8fafc;
            color: #475569;
            padding: 16px 24px;
            text-align: left;
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            border-bottom: 2px solid #e2e8f0;
        }

        td {
            padding: 16px 24px;
            border-bottom: 1px solid #e2e8f0;
            font-size: 14.5px;
            color: #334155;
        }

        tr:last-child td {
            border-bottom: none;
        }

        .reg-number-cell {
            font-weight: 600;
            color: #0f172a;
        }

        .badge-semester {
            background: #e0f2fe;
            color: #0284c7;
            padding: 4px 10px;
            border-radius: 4px;
            font-size: 12px;
            font-weight: 500;
        }

        .no-data-row {
            text-align: center;
            color: #64748b;
            padding: 50px !important;
            font-weight: 500;
        }
    </style>
</head>

<body>

<div class="sidebar">
    <div class="sidebar-header">
        <h2>Maseno Admin</h2>
        <p>Registration Node</p>
    </div>
    <ul class="menu">
        <li class="active">
            <a href="#">
                <i class="fas fa-users"></i>
                Unit Enrollments
            </a>
        </li>
    </ul>
</div>

<div class="main">
    <div class="topbar">
        <div class="welcome">
            <h2>Course Registration Registry</h2>
        </div>
    </div>

    <div class="content">

        <div class="control-bar">
            <div class="filter-group">
                <label for="semesterFilter"><i class="fas fa-filter"></i> Filter Semester:</label>
                <select id="semesterFilter" class="select-input" onchange="filterTable()">
                    <option value="ALL">Show All Semesters</option>
                    <?php foreach ($semesters as $sem_option) { 
                        $selected = ($sem_option == $default_semester) ? 'selected' : '';
                        echo "<option value='".htmlspecialchars($sem_option)."' {$selected}>".htmlspecialchars($sem_option)."</option>";
                    } ?>
                </select>
            </div>
            
            <button class="btn-export" onclick="exportToCSV()">
                <i class="fas fa-file-excel"></i> Export Selected to CSV
            </button>
        </div>

        <div class="section-table">
            <div class="table-responsive">
                <table id="registrationTable">
                    <thead>
                        <tr>
                            <th>Registration Number</th>
                            <th>Student Name</th>
                            <th>Allocated Unit Code</th>
                            <th>Semester Period</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($registration_rows)) { ?>
                            <tr class="no-data-master">
                                <td colspan="4" class="no-data-row">No active student registrations found in database data logs.</td>
                            </tr>
                        <?php } else { 
                            foreach ($registration_rows as $reg) { ?>
                                <tr class="data-row" data-semester="<?= htmlspecialchars($reg['semester']) ?>">
                                    <td class="reg-number-cell"><?= htmlspecialchars($reg['admission_no']) ?></td>
                                    <td><?= htmlspecialchars($reg['student_name']) ?></td>
                                    <td style="font-weight: 500; color: #0ea5d9;"><?= htmlspecialchars($reg['unit_code']) ?></td>
                                    <td><span class="badge-semester"><?= htmlspecialchars($reg['semester']) ?></span></td>
                                </tr>
                            <?php } 
                        } ?>
                        <tr id="noResultsRow" style="display: none;">
                            <td colspan="4" class="no-data-row">No rows found matching the selected semester cycle.</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

    </div>
</div>

<script>
/* ==========================================================
   DYNAMIC LIVE JAVASCRIPT FILTER
========================================================== */
function filterTable() {
    const selectedSemester = document.getElementById('semesterFilter').value;
    const rows = document.querySelectorAll('.data-row');
    let visibleCount = 0;

    rows.forEach(row => {
        const rowSemester = row.getAttribute('data-semester');
        if (selectedSemester === 'ALL' || rowSemester === selectedSemester) {
            row.style.display = '';
            visibleCount++;
        } else {
            row.style.display = 'none';
        }
    });

    // Handle empty table placeholder state
    const noResultsRow = document.getElementById('noResultsRow');
    if (visibleCount === 0 && rows.length > 0) {
        noResultsRow.style.display = '';
    } else {
        noResultsRow.style.display = 'none';
    }
}

/* ==========================================================
   PURE JAVASCRIPT EXPORT TO EXCEL/CSV COMPATIBLE DATA
========================================================== */
function exportToCSV() {
    const table = document.getElementById('registrationTable');
    const rows = table.querySelectorAll('tr');
    let csvContent = [];

    // Loop through headers and visible data rows
    rows.forEach(row => {
        if (row.style.display !== 'none' && row.id !== 'noResultsRow') {
            let rowData = [];
            const cells = row.querySelectorAll('th, td');
            
            cells.forEach(cell => {
                // Remove formatting spacing linebreaks and quotes
                let cellText = cell.innerText.replace(/"/g, '""').trim();
                rowData.push('"' + cellText + '"');
            });
            
            csvContent.push(rowData.join(','));
        }
    });

    if(csvContent.length <= 1) {
        alert("There is no data available to export.");
        return;
    }

    // Build the trigger payload link
    const csvString = csvContent.join('\n');
    const blob = new Blob([csvString], { type: 'text/csv;charset=utf-8;' });
    const link = document.createElement('a');
    const selectedSem = document.getElementById('semesterFilter').value;
    
    const fileName = `Student_Registrations_${selectedSem.replace(/[^a-zA-Z0-0]/g, '_')}.csv`;
    
    if (navigator.msSaveBlob) { 
        navigator.msSaveBlob(blob, fileName);
    } else {
        link.href = URL.createObjectURL(blob);
        link.setAttribute('download', fileName);
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
    }
}

// Initialize live system filters instantly on complete document render cycles
document.addEventListener("DOMContentLoaded", function() {
    filterTable();
});
</script>

</body>
</html>
