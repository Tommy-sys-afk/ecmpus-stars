<?php
session_start();
require_once 'session_timeout.php';
enforce_session_timeout();
require 'db.php';

/* ==========================================
   1. FETCH SEMESTER DESCRIPTIONS FOR FILTER
========================================== */
$semesters = [];

$semester_query = $conn->query("
    SELECT description
    FROM semester
    WHERE description IS NOT NULL
    AND description != ''
    ORDER BY start_date DESC
");

if ($semester_query) {
    while ($sem = $semester_query->fetch_assoc()) {
        $semesters[] = $sem['description'];
    }
}

/* ==========================================
   2. FETCH ACTUAL SCHOOL NAMES FROM FACULTY TABLE
========================================== */
$schools_query = $conn->query("SELECT DISTINCT code, name FROM faculty WHERE name IS NOT NULL AND name != '' ORDER BY name ASC");
$schools = [];
if ($schools_query) {
    while ($sch = $schools_query->fetch_assoc()) {
        $schools[] = [
            'code' => $sch['code'],
            'name' => $sch['name']
        ]; 
    }
}

/* ==========================================
   3. FETCH PROGRAMMES WITH FACULTY RELATIONSHIP
========================================== */
$programmes_query = $conn->query("SELECT DISTINCT name, faculty_code FROM programme WHERE name IS NOT NULL AND name != '' ORDER BY name ASC");
$programmes = [];
if ($programmes_query) {
    while ($prog = $programmes_query->fetch_assoc()) {
        $programmes[] = [
            'name' => $prog['name'],
            'faculty_code' => $prog['faculty_code']
        ];
    }
}

/* ==========================================
   4. FETCH UNIT NAMES FROM PROGRAMME_MODULE
========================================== */
$modules_lookup = [];
$modules_query = $conn->query("SELECT DISTINCT code, name FROM programme_module WHERE code IS NOT NULL AND code != ''");
if ($modules_query) {
    while ($mod = $modules_query->fetch_assoc()) {
        $modules_lookup[trim($mod['code'])] = trim($mod['name']);
    }
}

/* ==========================================
   5. MASTER QUERY: FETCH REGISTRATIONS WITH RECOGNIZED DESCRIPTIONS
========================================== */
$query = "
    SELECT
        sm.admission_no,
        COALESCE(sem.description, sm.semester) AS semester,
        sm.module_registered,
        s.name AS student_name,
        p.name AS programme_title,
        f.name AS school_name
    FROM student_module sm
    LEFT JOIN semester sem
        ON DATE(sm.semester) BETWEEN sem.start_date AND sem.end_date
    LEFT JOIN student_new s
        ON sm.admission_no = s.admission_no
    LEFT JOIN programme p
        ON s.programme_id = p.id
    LEFT JOIN faculty f
        ON p.faculty_code = f.code
    WHERE sm.module_registered IS NOT NULL
    AND sm.module_registered != ''
    ORDER BY sm.admission_no ASC
";
$master_result = $conn->query($query);

/* ==========================================
   6. PROCESS STRINGS AND PAIR WITH MODULE NAMES
========================================== */
$registration_rows = [];
if ($master_result) {
    while ($row = $master_result->fetch_assoc()) {
        $raw_modules = array_filter(explode('|', $row['module_registered']));
        
        foreach ($raw_modules as $module_code) {
            $trimmed_code = trim($module_code);
            if (empty($trimmed_code)) continue;

            $fetched_name = $modules_lookup[$trimmed_code] ?? '';
            $full_unit_display = !empty($fetched_name) ? $fetched_name : $trimmed_code;

            $registration_rows[] = [
                'admission_no'   => $row['admission_no'],
                'student_name'   => $row['student_name'] ?? 'Unknown Student',
                'semester'       => $row['semester'],
                'unit_code'      => $trimmed_code,
                'unit_name'      => $full_unit_display, 
                'programme_name' => $row['programme_title'] ?? 'N/A',
                'school_name'    => $row['school_name'] ?? 'N/A' 
            ];
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Student Course Registrations</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        html, body { 
            height: 100%; 
            margin: 0; 
            padding: 0; 
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; 
            background: #f4f6f9; 
            color: #333; 
            overflow: hidden; 
        }
        
        .app-wrapper {
            display: flex;
            flex-direction: column;
            height: 100vh;
            max-width: 1400px;
            margin: 0 auto;
            background: #fff;
            box-shadow: 0 0 10px rgba(0,0,0,0.1);
            position: relative;
        }
        
        .permanent-header-panel { 
            flex: 0 0 auto;
            background: #fff; 
            padding: 20px 25px 15px 25px;
            border-bottom: 2px solid #e2e8f0;
            z-index: 100;
        }
        .header-title-box h2 { margin: 0 0 15px 0; font-size: 24px; color: #2c3e50; }
        
        .filter-bar { display: flex; gap: 15px; align-items: flex-end; background: #eee; padding: 15px; border-radius: 6px; flex-wrap: wrap; }
        .filter-group { display: flex; flex-direction: column; gap: 5px; }
        select { padding: 8px; border-radius: 4px; border: 1px solid #ccc; min-width: 180px; font-size: 14px; background: #fff; }
        
        .btn-action-group { display: flex; gap: 10px; }
        .btn-filter { background: #00796b; color: white; border: none; padding: 9px 20px; border-radius: 4px; font-weight: bold; cursor: pointer; height: 38px; display: flex; align-items: center; gap: 8px; }
        .btn-filter:hover { background: #004d40; }
        
        .btn-download { background: #2196f3; color: white; border: none; padding: 9px 20px; border-radius: 4px; font-weight: bold; cursor: pointer; height: 38px; display: flex; align-items: center; gap: 8px; }
        .btn-download:hover { background: #0b7dda; }

        .scrollable-body-panel { 
            flex: 1 1 auto;
            overflow-y: auto; 
            padding: 0 25px;
            background: #fff;
            scroll-behavior: smooth;
        }

        /* ========================================================
            HIGH-VISIBILITY NATIVE SCROLLBAR ENGINE WITH BOLD ARROWS
        ======================================================== */
        .scrollable-body-panel::-webkit-scrollbar {
            width: 20px;
        }
        .scrollable-body-panel::-webkit-scrollbar-track {
            background: #f1f1f1;
            border-left: 1px solid #e2e8f0;
        }
        .scrollable-body-panel::-webkit-scrollbar-thumb {
            background: #a8a8a8; 
            border-radius: 4px;
            border: 3px solid #f1f1f1;
        }
        .scrollable-body-panel::-webkit-scrollbar-thumb:hover {
            background: #787878; 
        }

        .scrollable-body-panel::-webkit-scrollbar-button {
            display: block;
            height: 22px; 
            background-repeat: no-repeat;
            background-position: center;
            background-color: #e8e8e8;
        }
        .scrollable-body-panel::-webkit-scrollbar-button:hover {
            background-color: #dcdcdc;
        }

        .scrollable-body-panel::-webkit-scrollbar-button:single-button:start:decrement {
            background-image: url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%232c3e50'><path d='M7 14l5-5 5 5z'/></svg>");
            background-size: 16px;
            border-bottom: 1px solid #dcdcdc;
        }
        
        .scrollable-body-panel::-webkit-scrollbar-button:single-button:end:increment {
            background-image: url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='%232c3e50'><path d='M7 10l5 5 5-5z'/></svg>");
            background-size: 16px;
            border-top: 1px solid #dcdcdc;
        }

        .scrollable-body-panel.hide-native-arrows::-webkit-scrollbar-button {
            display: none !important;
        }

        table { width: 100%; border-collapse: collapse; margin-top: 0; }
        th, td { padding: 12px; text-align: left; border-bottom: 1px solid #ddd; }
        
        th { 
            background-color: #2c3e50; 
            color: white; 
            position: sticky; 
            top: 0; 
            z-index: 90; 
            box-shadow: 0 2px 2px -1px rgba(0,0,0,0.15);
        }
        tr:hover { background-color: #f9f9f9; }
        .no-data { text-align: center; padding: 30px; color: #777; font-weight: bold; }
        
        .pagination-container { 
            flex: 0 0 auto;
            display: flex; 
            justify-content: center; 
            align-items: center; 
            gap: 8px; 
            padding: 15px; 
            background: #fff; 
            border-top: 1px solid #eee;
            flex-wrap: wrap;
            z-index: 95;
        }
        .pagination-btn { background: #2c3e50; color: white; border: none; padding: 8px 14px; border-radius: 4px; cursor: pointer; font-size: 14px; font-weight: bold; display: flex; align-items: center; gap: 5px; }
        .pagination-btn:hover { background: #1a252f; }
        .pagination-btn:disabled { background: #bdc3c7; color: #7f8c8d; cursor: not-allowed; }
        
        .btn-view-all { background: #2ecc71; color: white; margin-left: 10px; }
        .btn-view-all:hover { background: #27ae60; }
        .btn-view-all:disabled { background: #bdc3c7; color: #7f8c8d; cursor: not-allowed; }
        
        .pagination-info { font-size: 14px; font-weight: 600; color: #555; margin: 0 10px; }

        /* ========================================================
            SEPARATED FLOATING PAGE JUMP SYSTEM
        ======================================================== */
        .fab-btn {
            position: absolute;
            right: 35px;
            width: 46px;
            height: 46px;
            border-radius: 50%;
            background-color: #2196f3;
            color: #ffffff;
            border: none;
            outline: none;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 16px;
            box-shadow: 0 4px 10px rgba(0, 0, 0, 0.3);
            transition: all 0.2s ease-in-out;
            z-index: 1000;
        }
        
        /* Dropped further down to comfortably sit aligned alongside data rows */
        .fab-top-trigger {
            top: 245px; 
        }
        
        /* Positioned nicely right where page data ends above pagination UI */
        .fab-bottom-trigger {
            bottom: 85px; 
        }

        .fab-btn:hover {
            background-color: #0b7dda;
            transform: scale(1.08);
            box-shadow: 0 6px 14px rgba(0, 0, 0, 0.35);
        }
        .fab-btn:active {
            transform: scale(0.95);
        }
    </style>
</head>
<body>

<div class="app-wrapper">
    <div class="permanent-header-panel">
        <div class="header-title-box">
            <h2>Course Registration Registry</h2>
        </div>

        <div class="filter-bar">
            <div class="filter-group">
                <label>Semester:</label>
                <select id="semesterFilter">
                    <option value="ALL">All Semesters</option>
                    <?php foreach ($semesters as $sem) {
                        echo "<option value='".htmlspecialchars($sem)."'>".htmlspecialchars($sem)."</option>";
                    } ?>
                </select>
            </div>

            <div class="filter-group">
                <label>School Name:</label>
                <select id="schoolFilter" onchange="handleSchoolChange()">
                    <option value="ALL" data-code="ALL">All Schools</option>
                    <?php foreach ($schools as $sch) {
                        echo "<option value='".htmlspecialchars($sch['name'])."' data-code='".htmlspecialchars($sch['code'])."'>".htmlspecialchars($sch['name'])."</option>";
                    } ?>
                </select>
            </div>

            <div class="filter-group">
                <label>Programme:</label>
                <select id="programmeFilter">
                    <option value="ALL">All Programmes</option>
                    <?php foreach ($programmes as $prog) {
                        echo "<option value='".htmlspecialchars($prog['name'])."'>".htmlspecialchars($prog['name'])."</option>";
                    } ?>
                </select>
            </div>

            <div class="btn-action-group">
                <button class="btn-filter" onclick="executeFilterAction()">
                    <i class="fas fa-filter"></i> Apply Filters
                </button>
                <button class="btn-download" onclick="downloadFilteredCSV()">
                    <i class="fas fa-download"></i> Download CSV
                </button>
            </div>
        </div>
    </div>

    <button class="fab-btn fab-top-trigger" onclick="goToPage(1)" title="First Page">
        <i class="fas fa-angle-double-up"></i>
    </button>

    <button class="fab-btn fab-bottom-trigger" onclick="goToPage(totalPageCount)" title="Last Page">
        <i class="fas fa-angle-double-down"></i>
    </button>

    <div class="scrollable-body-panel hide-native-arrows" id="mainScrollPanel">
        <table>
            <thead>
                <tr>
                    <th>Registration Number</th>
                    <th>Student Name</th>
                    <th>Allocated Unit Code</th>
                    <th>Unit Name / Title</th> 
                    <th>Semester</th>
                </tr>
            </thead>
            <tbody id="tableBody">
                <?php if (empty($registration_rows)) { ?>
                    <tr><td colspan="5" class="no-data">No registration logs found.</td></tr>
                <?php } else { 
                    foreach ($registration_rows as $reg) { ?>
                        <tr class="data-row" style="display: none;"
                            data-semester="<?= htmlspecialchars($reg['semester']) ?>"
                            data-school="<?= htmlspecialchars($reg['school_name']) ?>"
                            data-programme="<?= htmlspecialchars($reg['programme_name']) ?>"
                            data-adm="<?= htmlspecialchars($reg['admission_no']) ?>"
                            data-name="<?= htmlspecialchars($reg['student_name']) ?>"
                            data-code="<?= htmlspecialchars($reg['unit_code']) ?>"
                            data-unit="<?= htmlspecialchars($reg['unit_name']) ?>">
                            <td><strong><?= htmlspecialchars($reg['admission_no']) ?></strong></td>
                            <td><?= htmlspecialchars($reg['student_name']) ?></td>
                            <td style="color: #00796b; font-weight: bold;"><?= htmlspecialchars($reg['unit_code']) ?></td>
                            <td><?= htmlspecialchars($reg['unit_name']) ?></td> 
                            <td><?= htmlspecialchars($reg['semester']) ?></td>
                        </tr>
                    <?php } 
                } ?>
                <tr id="noResults" style="display: none;"><td colspan="5" class="no-data">No records match your filters.</td></tr>
            </tbody>
        </table>
    </div>
    
    <div class="pagination-container" id="paginationUI">
        <button class="pagination-btn" id="btnFirst" onclick="goToPage(1)">
            <i class="fas fa-angle-double-left"></i> First
        </button>
        <button class="pagination-btn" id="btnPrev" onclick="changePage(-1)">
            <i class="fas fa-angle-left"></i> Prev <span id="prevCountLabel"></span>
        </button>
        <span class="pagination-info" id="pageIndicator">Page 1 of 1</span>
        <button class="pagination-btn" id="btnNext" onclick="changePage(1)">
            Next <span id="nextCountLabel"></span> <i class="fas fa-angle-right"></i>
        </button>
        <button class="pagination-btn" id="btnLast" onclick="goToPage(totalPageCount)">
            Last <i class="fas fa-angle-double-right"></i>
        </button>
        
        <button class="pagination-btn btn-view-all" id="btnViewAll" onclick="viewAllRecords()">
            <i class="fas fa-eye"></i> View All
        </button>
    </div>
</div>

<script>
const allProgrammesDataset = <?php echo json_encode($programmes); ?>;

let currentPage = 1;
const itemsPerPage = 20;
let totalPageCount = 1;
let filteredRowsList = [];
let isViewAllMode = false;

function handleSchoolChange() {
    const schoolSelect = document.getElementById('schoolFilter');
    const selectedOption = schoolSelect.options[schoolSelect.selectedIndex];
    const schoolCode = selectedOption.getAttribute('data-code');
    const programmeSelect = document.getElementById('programmeFilter');
    
    programmeSelect.innerHTML = '<option value="ALL">All Programmes</option>';
    
    allProgrammesDataset.forEach(prog => {
        if (schoolCode === 'ALL' || prog.faculty_code === schoolCode) {
            const opt = document.createElement('option');
            opt.value = prog.name;
            opt.textContent = prog.name;
            programmeSelect.appendChild(opt);
        }
    });
}

function executeFilterAction() {
    isViewAllMode = false;
    applySystemFilters();
}

function applySystemFilters() {
    const sem = document.getElementById('semesterFilter').value;
    const school = document.getElementById('schoolFilter').value;
    const prog = document.getElementById('programmeFilter').value;
    
    const rows = document.querySelectorAll('.data-row');
    filteredRowsList = [];

    rows.forEach(row => {
        const rSem = row.getAttribute('data-semester');
        const rSchool = row.getAttribute('data-school');
        const rProg = row.getAttribute('data-programme');

        const matchSem = (sem === 'ALL' || rSem === sem);
        const matchSchool = (school === 'ALL' || rSchool === school);
        const matchProg = (prog === 'ALL' || rProg === prog);

        row.style.display = 'none';

        if (matchSem && matchSchool && matchProg) {
            filteredRowsList.push(row);
        }
    });

    document.getElementById('noResults').style.display = (filteredRowsList.length === 0 && rows.length > 0) ? '' : 'none';
    
    totalPageCount = Math.ceil(filteredRowsList.length / itemsPerPage);
    if (totalPageCount < 1) totalPageCount = 1;
    
    if (isViewAllMode) {
        renderViewAllRows();
    } else {
        goToPage(1);
    }
}

function renderActivePage() {
    document.querySelectorAll('.data-row').forEach(row => row.style.display = 'none');
    
    document.getElementById('mainScrollPanel').classList.add('hide-native-arrows');

    if (filteredRowsList.length === 0) {
        document.getElementById('paginationUI').style.display = 'none';
        return;
    }
    
    document.getElementById('paginationUI').style.display = 'flex';
    
    const startIndex = (currentPage - 1) * itemsPerPage;
    const endIndex = Math.min(startIndex + itemsPerPage, filteredRowsList.length);
    
    for (let i = startIndex; i < endIndex; i++) {
        filteredRowsList[i].style.display = '';
    }
    
    const itemsOnThisPage = endIndex - startIndex;
    const countText = `[${itemsOnThisPage}]`;
    document.getElementById('prevCountLabel').textContent = countText;
    document.getElementById('nextCountLabel').textContent = countText;
    
    document.getElementById('pageIndicator').textContent = `Page ${currentPage} of ${totalPageCount}`;
    
    document.getElementById('btnFirst').disabled = (currentPage === 1);
    document.getElementById('btnPrev').disabled = (currentPage === 1);
    document.getElementById('btnNext').disabled = (currentPage === totalPageCount);
    document.getElementById('btnLast').disabled = (currentPage === totalPageCount);
    document.getElementById('btnViewAll').disabled = false;
}

function viewAllRecords() {
    isViewAllMode = true;
    renderViewAllRows();
}

function renderViewAllRows() {
    document.querySelectorAll('.data-row').forEach(row => row.style.display = 'none');
    
    if (filteredRowsList.length === 0) {
        document.getElementById('paginationUI').style.display = 'none';
        return;
    }
    
    filteredRowsList.forEach(row => {
        row.style.display = '';
    });
    
    const totalCountText = `[${filteredRowsList.length}]`;
    document.getElementById('prevCountLabel').textContent = totalCountText;
    document.getElementById('nextCountLabel').textContent = totalCountText;
    
    document.getElementById('pageIndicator').textContent = `Showing All ${filteredRowsList.length} Records`;
    
    document.getElementById('btnFirst').disabled = false;
    document.getElementById('btnPrev').disabled = false;
    document.getElementById('btnNext').disabled = false;
    document.getElementById('btnLast').disabled = false;
    document.getElementById('btnViewAll').disabled = true;

    document.getElementById('mainScrollPanel').classList.remove('hide-native-arrows');
}

function changePage(direction) {
    isViewAllMode = false;
    const targetPage = currentPage + direction;
    if (targetPage >= 1 && targetPage <= totalPageCount) {
        goToPage(targetPage);
    }
}

function goToPage(pageNumber) {
    isViewAllMode = false;
    currentPage = pageNumber;
    renderActivePage();
    
    const container = document.getElementById('mainScrollPanel');
    if (container) container.scrollTop = 0;
}

function downloadFilteredCSV() {
    if (filteredRowsList.length === 0) {
        alert("No visible rows matching current filters to export.");
        return;
    }

    const activeSem = document.getElementById('semesterFilter').value;
    const activeSchool = document.getElementById('schoolFilter').value;
    const activeProg = document.getElementById('programmeFilter').value;

    const escapeCsv = (str) => '"' + String(str).replace(/"/g, '""') + '"';

    let csvContent = "";
    csvContent += `STUDENT COURSE REGISTRATION REGISTRY REPORT\n`;
    csvContent += `Scope/School,${escapeCsv(activeSchool === 'ALL' ? 'All Schools' : activeSchool)}\n`;
    csvContent += `semester,${escapeCsv(activeSem === 'ALL' ? 'All Semesters' : activeSem)}\n`;
    csvContent += `Programme,${escapeCsv(activeProg === 'ALL' ? 'All Programmes' : activeProg)}\n`;
    csvContent += `Total Records Found,${filteredRowsList.length}\n`;
    csvContent += `Generated On,${new Date().toLocaleString()}\n`;
    csvContent += `\n`;

    csvContent += "Registration Number,Student Name,Allocated Unit Code,Unit Name / Title,Semester\n";

    filteredRowsList.forEach(row => {
        const adm = escapeCsv(row.getAttribute('data-adm'));
        const name = escapeCsv(row.getAttribute('data-name'));
        const code = escapeCsv(row.getAttribute('data-code'));
        const unit = escapeCsv(row.getAttribute('data-unit'));
        const sem = escapeCsv(row.getAttribute('data-semester'));
        
        csvContent += `${adm},${name},${code},${unit},${sem}\n`;
    });

    const blob = new Blob([new Uint8Array([0xEF, 0xBB, 0xBF]), csvContent], { type: "text/csv;charset=utf-8;" });
    const link = document.createElement("a");
    
    let filename = "Course_Registrations";
    if (activeSchool !== 'ALL') {
        filename += "_" + activeSchool.replace(/[^a-z0-9]/gi, '_').toLowerCase();
    } else {
        filename += "_all_schools";
    }
    filename += ".csv";

    if (navigator.msSaveBlob) { 
        navigator.msSaveBlob(blob, filename);
    } else {
        link.href = URL.createObjectURL(blob);
        link.setAttribute("download", filename);
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
    }
}

document.addEventListener("DOMContentLoaded", () => {
    applySystemFilters();
});
</script>

</body>
</html>
