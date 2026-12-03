<?php
declare(strict_types=1);
session_start();

// Handle Sign Out
if (isset($_GET["action"]) && $_GET["action"] === "logout") {
    $_SESSION = [];
    if (ini_get("session.use_cookies")) {
        $p = session_get_cookie_params();
        setcookie(session_name(), "", time() - 42000, $p["path"], $p["domain"], $p["secure"], $p["httponly"]);
    }
    session_destroy();
    header("Location:../");
    exit;
}

// Protect route: only logged-in students allowed
if (empty($_SESSION["user_id"]) || ($_SESSION["role"] ?? "") !== "student") {
    header("Location:../");
    exit;
}

$studentId = (int)$_SESSION["user_id"];

$dbHost = "127.0.0.1";
$dbName = "campus_erp";
$dbUser = "root";
$dbPass = "";

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]
    );
} catch (Throwable $e) {
    http_response_code(500);
    exit("Database connection failed. Please check MySQL settings.");
}

// Fetch Student Record early so department & reg_no are available for POST and GET
$stmt = $pdo->prepare("SELECT * FROM student_table WHERE id = :id LIMIT 1");
$stmt->execute(["id" => $studentId]);
$student = $stmt->fetch();

if (!$student) {
    header("Location: ?action=logout");
    exit;
}

$studentDept = trim((string)($student["department"] ?? ""));

// Fetch Department Faculty Staff (gracefully handle schema variations)
$departmentStaff = [];
try {
    $fStmt = $pdo->prepare(
        "SELECT id, full_name, emp_id, department
         FROM faculty_table
         WHERE TRIM(department) = :dept
         ORDER BY full_name ASC"
    );
    $fStmt->execute(["dept" => $studentDept]);
    $departmentStaff = $fStmt->fetchAll();
} catch (Throwable $ignored) {
    try {
        $fStmt = $pdo->prepare(
            "SELECT id, full_name, department
             FROM faculty_table
             WHERE TRIM(department) = :dept
             ORDER BY full_name ASC"
        );
        $fStmt->execute(["dept" => $studentDept]);
        $departmentStaff = $fStmt->fetchAll();
    } catch (Throwable $ignored2) {}
}

$staffById = [];
foreach ($departmentStaff as $staff) {
    $staffById[(int)$staff["id"]] = $staff;
}

// Handle AJAX Query Submission
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    header("Content-Type: application/json; charset=utf-8");
    $input = json_decode(file_get_contents("php://input") ?: "{}", true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $allowedRecipients = ["Class Advisor", "Department HOD", "Subject Faculty"];
    $allowedCategories = ["Profile Mistake", "Attendance Discrepancy", "Academic / Marks", "General Query"];

    $recipient       = in_array($input["recipient"] ?? "", $allowedRecipients, true) ? $input["recipient"] : "Class Advisor";
    $targetFacultyId = isset($input["target_faculty_id"]) && $input["target_faculty_id"] !== "" ? (int)$input["target_faculty_id"] : null;
    $category        = in_array($input["category"] ?? "", $allowedCategories, true) ? $input["category"] : "Profile Mistake";
    $fieldName       = trim((string)($input["field_name"] ?? ""));
    $currentValue    = trim((string)($input["current_value"] ?? ""));
    $requestedValue  = trim((string)($input["requested_value"] ?? ""));
    $message         = trim((string)($input["message"] ?? ""));

    if ($recipient === "Subject Faculty") {
        if (!$targetFacultyId || !isset($staffById[$targetFacultyId])) {
            http_response_code(400);
            echo json_encode(["message" => "Please select a Subject Faculty member from your department."]);
            exit;
        }
    } else {
        $targetFacultyId = null;
    }

    if ($message === "") {
        http_response_code(400);
        echo json_encode(["message" => "Please describe your query or the correction needed."]);
        exit;
    }

    $selectedStaffName = $targetFacultyId && isset($staffById[$targetFacultyId])
        ? (string)$staffById[$targetFacultyId]["full_name"]
        : null;

    try {
        $ins = $pdo->prepare(
            "INSERT INTO student_queries
               (student_id, recipient, target_faculty_id, category, field_name, current_value, requested_value, message)
             VALUES
               (:sid, :rec, :tfid, :cat, :fname, :cval, :rval, :msg)"
        );
        $ins->execute([
            "sid"   => $studentId,
            "rec"   => $recipient,
            "tfid"  => $targetFacultyId,
            "cat"   => $category,
            "fname" => $fieldName !== "" ? $fieldName : null,
            "cval"  => $currentValue !== "" ? $currentValue : null,
            "rval"  => $requestedValue !== "" ? $requestedValue : null,
            "msg"   => $message,
        ]);

        $sentLabel = $selectedStaffName
            ? "Subject Faculty ({$selectedStaffName})"
            : $recipient;

        echo json_encode([
            "ok"      => true,
            "id"      => (int)$pdo->lastInsertId(),
            "message" => "Query submitted to {$sentLabel}. You can track its status and response below.",
        ]);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(["message" => "Could not save your query. Ensure student_queries has target_faculty_id."]);
    }
    exit;
}

// Helper for safe HTML output
$e = static fn($v): string => htmlspecialchars((string)($v ?? "—"), ENT_QUOTES, "UTF-8");

// Fetch Attendance Records
$attendanceRows = [];
try {
    $aStmt = $pdo->prepare(
        "SELECT * FROM student_attendance WHERE reg_no = :reg_no ORDER BY subject_code ASC"
    );
    $aStmt->execute(["reg_no" => $student["reg_no"]]);
    $attendanceRows = $aStmt->fetchAll();
} catch (Throwable $ignored) {}

$totalSubjects    = count($attendanceRows);
$eligibleSubjects = 0;
foreach ($attendanceRows as $row) {
    $att = (int)$row["attended_classes"];
    $tot = (int)$row["total_classes"];
    $pct = $tot > 0 ? ($att / $tot) * 100 : 0.0;
    if ($pct >= 75) {
        $eligibleSubjects++;
    }
}

// Fetch Digital Notices
$notices = [];
try {
    $nStmt = $pdo->prepare(
        "SELECT * FROM notices WHERE department = 'ALL' OR department = :dept ORDER BY created_at DESC LIMIT 20"
    );
    $nStmt->execute(["dept" => $student["department"] ?? "ALL"]);
    $notices = $nStmt->fetchAll();
} catch (Throwable $ignored) {}

// Fetch Student Queries (joined with faculty name when directed to a specific Subject Faculty)
$queries = [];
try {
    $qStmt = $pdo->prepare(
        "SELECT q.*, f.full_name AS target_faculty_name
         FROM student_queries q
         LEFT JOIN faculty_table f ON f.id = q.target_faculty_id
         WHERE q.student_id = :id
         ORDER BY q.created_at DESC"
    );
    $qStmt->execute(["id" => $studentId]);
    $queries = $qStmt->fetchAll();
} catch (Throwable $ignored) {
    try {
        $qStmt = $pdo->prepare("SELECT * FROM student_queries WHERE student_id = :id ORDER BY created_at DESC");
        $qStmt->execute(["id" => $studentId]);
        $queries = $qStmt->fetchAll();
    } catch (Throwable $ignored2) {}
}

$openQueriesCount = count(array_filter($queries, static fn($q) => in_array($q["status"], ["Pending", "In Review"], true)));

// Initials fallback for avatar
$nameParts = preg_split('/\s+/', trim((string)($student["full_name"] ?? "ST"))) ?: ["ST"];
$initials  = strtoupper(substr($nameParts[0], 0, 1) . (isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : ""));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Student Dashboard · Campus ERP</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{
  --a:#2563eb; --a-dark:#1e40af; --a-soft:#e8efff;
  --ink:#10162a; --muted:#68728a; --line:#e2e6f0; --bg:#f4f6fb;
  --danger:#d92d20; --danger-soft:#fef0ee;
  --warn:#b54708; --warn-soft:#fffaeb;
  --ok:#12805c; --ok-soft:#e6f6ef;
  --sans:"Plus Jakarta Sans",system-ui,-apple-system,"Segoe UI",sans-serif;
}
*{box-sizing:border-box;margin:0}
body{font-family:var(--sans);color:var(--ink);background:var(--bg);min-height:100vh;display:flex;overflow-x:hidden}

html, body {
  height: 100%;
}
body.no-scroll {
  overflow: hidden;
  height: 100vh;
}
body.no-scroll .main {
  height: 100vh;
  overflow: hidden;
  padding-bottom: 24px;
}

/* Sidebar */
.sidebar{width:270px;background:#0f172a;color:#fff;display:flex;flex-direction:column;padding:26px 18px;position:fixed;inset:0 auto 0 0;z-index:30;transition:transform .28s ease}
.brand{display:flex;align-items:center;gap:12px;padding:4px 10px 24px;border-bottom:1px solid rgba(255,255,255,.1);margin-bottom:20px}
.brand i{width:38px;height:38px;border-radius:11px;background:var(--a);display:grid;place-items:center;font-style:normal;font-size:18px;flex-shrink:0}
.brand strong{display:block;font-size:16px;font-weight:800;letter-spacing:-.01em}
.brand span{font-size:12px;color:#94a3b8}

.nav{display:flex;flex-direction:column;gap:6px;flex:1}
.nav-btn{width:100%;border:0;background:transparent;color:#cbd5e1;font:600 14px var(--sans);padding:12px 14px;border-radius:12px;cursor:pointer;
  display:flex;align-items:center;gap:12px;text-align:left;transition:background .18s,color .18s}
.nav-btn svg{width:19px;height:19px;stroke:currentColor;fill:none;stroke-width:1.9;stroke-linecap:round;stroke-linejoin:round;flex-shrink:0}
.nav-btn:hover{background:rgba(255,255,255,.07);color:#fff}
.nav-btn.active{background:var(--a);color:#fff;box-shadow:0 8px 20px rgba(37,99,235,.35)}
.badge-pill{margin-left:auto;background:rgba(255,255,255,.16);color:#fff;font-size:11.5px;font-weight:700;padding:2px 8px;border-radius:999px}
.nav-btn.active .badge-pill{background:rgba(255,255,255,.25)}

.logout-box{padding-top:16px;border-top:1px solid rgba(255,255,255,.1)}
.logout-link{display:flex;align-items:center;gap:12px;padding:12px 14px;border-radius:12px;color:#fda29b;font:600 14px var(--sans);text-decoration:none;transition:background .18s}
.logout-link:hover{background:rgba(217,45,32,.16);color:#fff}
.logout-link svg{width:19px;height:19px;stroke:currentColor;fill:none;stroke-width:1.9;stroke-linecap:round;stroke-linejoin:round}

/* Main Workspace */
.main {
  margin-left: 270px;
  flex: 1;
  padding: 28px 34px 64px;
  max-width: 1280px;
  width: 100%;
}
.topbar{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:24px}
.topbar-left{display:flex;align-items:center;gap:12px}
.menu-toggle{display:none;width:42px;height:42px;border-radius:12px;border:1.5px solid var(--line);background:#fff;cursor:pointer;place-items:center}
.topbar h1{font-size:24px;font-weight:800;letter-spacing:-.02em}
.topbar p{color:var(--muted);font-size:14px;margin-top:2px}
.date-chip{background:#fff;border:1.5px solid var(--line);padding:9px 14px;border-radius:12px;font-size:13px;font-weight:600;color:var(--muted);white-space:nowrap}

/* Sections */
.panel{display:none;animation:fadeIn .22s ease}
.panel.active{display:block}
@keyframes fadeIn{from{opacity:0;transform:translateY(4px)}to{opacity:1;transform:none}}

/* Profile Hero Card */
.hero-card{background:linear-gradient(135deg,var(--a) 0%,var(--a-dark) 100%);color:#fff;border-radius:24px;padding:28px 30px;
  display:flex;align-items:center;justify-content:space-between;gap:24px;flex-wrap:wrap;box-shadow:0 18px 40px rgba(37,99,235,.22);margin-bottom:22px;position:relative;overflow:hidden}
.hero-card::after{content:"";position:absolute;right:-60px;top:-60px;width:240px;height:240px;border-radius:50%;background:rgba(255,255,255,.1);pointer-events:none}
.hero-user{display:flex;align-items:center;gap:22px;position:relative;z-index:1}
.avatar{width:92px;height:92px;border-radius:22px;background:rgba(255,255,255,.2);border:3px solid rgba(255,255,255,.45);display:grid;place-items:center;
  font-size:30px;font-weight:800;overflow:hidden;flex-shrink:0}
.avatar img{width:100%;height:100%;object-fit:cover}
.hero-meta h2{font-size:25px;font-weight:800;letter-spacing:-.02em;margin-bottom:6px}
.hero-tags{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.tag{background:rgba(255,255,255,.18);backdrop-filter:blur(4px);padding:5px 12px;border-radius:999px;font-size:13px;font-weight:600}

/* KPI Strip */
.kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:22px}
.kpi{background:#fff;border:1.5px solid var(--line);border-radius:18px;padding:18px 20px}
.kpi span{display:block;font-size:13px;color:var(--muted);font-weight:600;margin-bottom:6px}
.kpi strong{font-size:24px;font-weight:800;letter-spacing:-.02em}
.kpi small{display:block;font-size:12.5px;margin-top:4px;font-weight:600}

/* Grid Cards */
.card{background:#fff;border:1.5px solid var(--line);border-radius:20px;padding:24px}
.card-head{display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:18px;padding-bottom:14px;border-bottom:1px solid var(--line)}
.card-head h3{font-size:17px;font-weight:800}

.info-list{display:grid;grid-template-columns:repeat(2,1fr);gap:16px 20px}
.info-item.full{grid-column:1/-1}
.info-item label{display:block;font-size:12px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.04em;margin-bottom:4px}
.info-item p{font-size:14.5px;font-weight:600;color:var(--ink);word-break:break-word}

/* Notice Board */
.filter-bar{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px}
.chip{border:1.5px solid var(--line);background:#fff;color:var(--muted);font:600 13px var(--sans);padding:8px 14px;border-radius:999px;cursor:pointer}
.chip.active{background:var(--a);border-color:var(--a);color:#fff}
.notices{display:grid;gap:14px}
.notice{background:#fff;border:1.5px solid var(--line);border-radius:18px;padding:20px 22px;display:flex;justify-content:space-between;align-items:flex-start;gap:16px}
.notice-tag{font-size:12px;font-weight:700;padding:4px 10px;border-radius:8px;background:var(--a-soft);color:var(--a-dark);display:inline-block;margin-bottom:8px}
.notice h4{font-size:16.5px;font-weight:800;margin-bottom:6px}
.notice p{font-size:14px;color:var(--muted);line-height:1.55}
.notice-meta{text-align:right;font-size:12.5px;color:var(--muted);white-space:nowrap}

/* Subject Cards with Center Circular Ring & Bottom 75% Status */
.subject-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
  gap: 18px;
  padding-bottom: 36px;
}
.subject-card {
  background: #fff;
  border: 1.5px solid var(--line);
  border-radius: 20px;
  padding: 20px;
  display: flex;
  flex-direction: column;
  align-items: center;
  text-align: center;
  gap: 10px;
  height: 100%;
}

.subject-card h4 {
  font-size: 16px;
  font-weight: 800;
  line-height: 1.35;
  margin-top: 2px;
  min-height: 43.2px; /* 16px * 1.35 * 2 lines = 43.2px */
  display: flex;
  align-items: center;
  justify-content: center;
}
.subject-top{
  width:100%;
  display:flex;
  justify-content:space-between;
  align-items:center;
  gap:8px;
}
.subject-code{font-size:12px;font-weight:800;background:var(--a-soft);color:var(--a-dark);padding:4px 10px;border-radius:8px}
.subject-classes{font-size:12.5px;font-weight:700;color:var(--muted)}
.subject-card h4{font-size:16px;font-weight:800;line-height:1.35;margin-top:2px}
.subject-card .fac{font-size:13px;color:var(--muted)}

/* Circular Progress Ring */
.ring-wrap{
  position:relative;
  width:118px;
  height:118px;
  margin:8px auto 6px;
  display:grid;
  place-items:center;
}
.ring-svg{
  width:118px;
  height:118px;
  transform:rotate(-90deg);
}
.ring-track{
  fill:none;
  stroke:#e2e6f0;
  stroke-width:10;
}
.ring-fill{
  fill:none;
  stroke:var(--ok);
  stroke-width:10;
  stroke-linecap:round;
  transition:stroke-dashoffset .45s ease;
}
.ring-fill.mid{stroke:#d97706}
.ring-fill.low{stroke:var(--danger)}
.ring-center{
  position:absolute;
  inset:0;
  display:flex;
  flex-direction:column;
  align-items:center;
  justify-content:center;
  pointer-events:none;
}
.ring-center strong{font-size:21px;font-weight:800;letter-spacing:-.02em;line-height:1.1}
.ring-center span{font-size:11px;font-weight:600;color:var(--muted);margin-top:2px}

.subject-status-bottom{
  width:100%;
  padding-top:12px;
  margin-top:auto;
  border-top:1px solid var(--line);
  display:flex;
  flex-direction:column;
  align-items:center;
  gap:4px;
}
.subject-status-bottom small{font-size:12px;color:var(--muted);font-weight:600}

.table-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:14px}
th{text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);padding:12px 14px;border-bottom:1.5px solid var(--line);background:#f8f9fc}
td{padding:14px;border-bottom:1px solid var(--line);vertical-align:middle}

.pill{display:inline-block;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:700}
.pill.ok{background:var(--ok-soft);color:var(--ok)}
.pill.warn{background:var(--warn-soft);color:var(--warn)}
.pill.bad{background:var(--danger-soft);color:var(--danger)}
.pill.info{background:var(--a-soft);color:var(--a-dark)}

/* Single-Column Grouped Query Form */
.query-groups{display:flex;flex-direction:column;gap:18px;max-width:720px}
.form-group{background:#f8f9fc;border:1.5px solid var(--line);border-radius:16px;padding:18px 20px;display:flex;flex-direction:column;gap:14px}
.group-title{font-size:12px;font-weight:800;text-transform:uppercase;letter-spacing:.05em;color:var(--a-dark);padding-bottom:8px;border-bottom:1px solid var(--line)}
.staff-spawn{display:none;flex-direction:column;gap:6px;padding-top:2px}
.staff-spawn.show{display:flex;animation:fadeIn .2s ease}
.field{display:flex;flex-direction:column;gap:6px}
.field label{font-size:13.5px;font-weight:700}
.field small.hint{font-size:12.5px;color:var(--muted)}
input[type=text],select,textarea{width:100%;padding:12px 14px;border:1.5px solid var(--line);border-radius:12px;font:500 14.5px var(--sans);color:var(--ink);background:#fff}
input:focus,select:focus,textarea:focus{outline:none;border-color:var(--a);box-shadow:0 0 0 4px rgba(37,99,235,.14)}
textarea{min-height:110px;resize:vertical}
.btn-primary{background:var(--a);color:#fff;border:0;border-radius:12px;padding:13px 22px;font:700 14.5px var(--sans);cursor:pointer;display:inline-flex;align-items:center;gap:8px;box-shadow:0 8px 20px rgba(37,99,235,.28)}
.btn-primary:hover{background:var(--a-dark)}
.btn-primary:disabled{opacity:.7;cursor:progress}

.alert{display:none;padding:12px 15px;border-radius:12px;font-size:14px;font-weight:600;margin-bottom:16px;max-width:720px}
.alert.success{display:block;background:var(--ok-soft);color:var(--ok)}
.alert.error{display:block;background:var(--danger-soft);color:var(--danger)}

.overlay{display:none;position:fixed;inset:0;background:rgba(15,23,42,.5);z-index:25}
.overlay.show{display:block}

@media (max-width:980px){
  .kpis{grid-template-columns:repeat(2,1fr)}
}
@media (max-width:820px){
  .sidebar{transform:translateX(-100%)}
  .sidebar.open{transform:translateX(0)}
  .main{margin-left:0;padding:20px 18px 40px}
  .menu-toggle{display:grid}
  .info-list{grid-template-columns:1fr}
  .form-group{padding:16px}
}
</style>
</head>
<body class="no-scroll">

<div class="overlay" id="overlay"></div>

<aside class="sidebar" id="sidebar" aria-label="Student Navigation">
  <div class="brand">
    <i aria-hidden="true">🎓</i>
    <div>
      <strong>Campus ERP</strong>
      <span>Student Portal</span>
    </div>
  </div>

  <nav class="nav">
    <button type="button" class="nav-btn active" data-target="profile">
      <svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-7 8-7s8 3 8 7"/></svg>
      My Profile
    </button>
    <button type="button" class="nav-btn" data-target="personal">
      <svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="11" r="2"/><path d="M6 16c0-1.5 1.5-2.5 3-2.5s3 1 3 2.5"/><line x1="14" y1="9" x2="18" y2="9"/><line x1="14" y1="13" x2="18" y2="13"/></svg>
      Personal Info
    </button>
    <button type="button" class="nav-btn" data-target="attendance">
      <svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18M9 16l2 2 4-4"/></svg>
      Attendance Report
    </button>
    <button type="button" class="nav-btn" data-target="notices">
      <svg viewBox="0 0 24 24"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>
      Digital Notice Board
      <?php if (count($notices) > 0): ?>
        <span class="badge-pill"><?= count($notices) ?></span>
      <?php endif; ?>
    </button>
    <button type="button" class="nav-btn" data-target="query">
      <svg viewBox="0 0 24 24"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
      Raise a Query
      <?php if ($openQueriesCount > 0): ?>
        <span class="badge-pill"><?= $openQueriesCount ?></span>
      <?php endif; ?>
    </button>
  </nav>

  <div class="logout-box">
    <a href="?action=logout" class="logout-link">
      <svg viewBox="0 0 24 24"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
      Sign Out
    </a>
  </div>
</aside>

<main class="main">
  <header class="topbar">
    <div class="topbar-left">
      <button type="button" class="menu-toggle" id="menuBtn" aria-label="Open menu">☰</button>
      <div>
        <h1 id="pageTitle">My Profile</h1>
        <p id="pageSub">Verified student identity and academic details.</p>
      </div>
    </div>
    <div class="date-chip"><?= date("D, d M Y") ?></div>
  </header>

  <!-- 1. MY PROFILE (LANDING PAGE) -->
  <section class="panel active" id="panel-profile">
    <div class="hero-card">
      <div class="hero-user">
        <div class="avatar">
          <?php if (!empty($student["photo_url"])): ?>
            <img src="<?= $e($student["photo_url"]) ?>" alt="Student photo">
          <?php else: ?>
            <?= $e($initials) ?>
          <?php endif; ?>
        </div>
        <div class="hero-meta">
          <h2><?= $e($student["full_name"]) ?></h2>
          <div class="hero-tags">
            <span class="tag">Reg No: <?= $e($student["reg_no"]) ?></span>
            <span class="tag"><?= $e($student["department"]) ?></span>
          </div>
        </div>
      </div>
    </div>

    <div class="kpis">
      <div class="kpi">
        <span>Exam Eligible Subjects</span>
        <strong><?= $totalSubjects > 0 ? "{$eligibleSubjects} / {$totalSubjects}" : "N/A" ?></strong>
        <small style="color:var(--muted)">Min 75% per subject</small>
      </div>
      <div class="kpi">
        <span>Academic Batch</span>
        <strong><?= $e($student["batch"]) ?></strong>
        <small style="color:var(--muted)"><?= $e($student["department"]) ?></small>
      </div>
      <div class="kpi">
        <span>Class Advisor</span>
        <strong style="font-size:18px"><?= $e($student["advisor_name"]) ?></strong>
        <small style="color:var(--a-dark)">Department Mentor</small>
      </div>
      <div class="kpi">
        <span>Open Queries</span>
        <strong><?= $openQueriesCount ?></strong>
        <small style="color:var(--muted)"><?= count($queries) ?> total submitted</small>
      </div>
    </div>

    <div class="card">
      <div class="card-head">
        <h3>Academic Information</h3>
      </div>
      <div class="info-list">
        <div class="info-item"><label>Register Number</label><p><?= $e($student["reg_no"]) ?></p></div>
        <div class="info-item"><label>Department</label><p><?= $e($student["department"]) ?></p></div>
        <div class="info-item"><label>Academic Batch</label><p><?= $e($student["batch"]) ?></p></div>
        <div class="info-item"><label>Class Advisor</label><p><?= $e($student["advisor_name"]) ?></p></div>
      </div>
    </div>
  </section>

  <!-- 2. PERSONAL INFORMATION TAB -->
  <section class="panel" id="panel-personal">
    <div class="card">
      <div class="card-head">
        <h3>Personal &amp; Contact Information</h3>
      </div>
      <div class="info-list">
        <div class="info-item"><label>Full Name</label><p><?= $e($student["full_name"]) ?></p></div>
        <div class="info-item"><label>Register Number</label><p><?= $e($student["reg_no"]) ?></p></div>
        <div class="info-item"><label>Date of Birth</label><p><?= $e($student["dob"]) ?></p></div>
        <div class="info-item"><label>Gender &amp; Blood Group</label><p><?= $e($student["gender"]) ?> · <?= $e($student["blood_group"]) ?></p></div>
        <div class="info-item"><label>Student Phone</label><p><?= $e($student["phone"]) ?></p></div>
        <div class="info-item"><label>Personal Email</label><p><?= $e($student["email"]) ?></p></div>
        <div class="info-item"><label>Guardian Name</label><p><?= $e($student["guardian_name"]) ?></p></div>
        <div class="info-item"><label>Guardian Phone</label><p><?= $e($student["guardian_phone"]) ?></p></div>
        <div class="info-item full"><label>Residential Address</label><p><?= $e($student["address"]) ?></p></div>
      </div>
    </div>
  </section>

  <!-- 3. ATTENDANCE REPORT TAB (CENTER CIRCLE + BOTTOM 75% STATUS) -->
  <section class="panel" id="panel-attendance">
    <?php if (empty($attendanceRows)): ?>
      <div class="card">
        <p style="color:var(--muted);font-size:14.5px">No attendance records have been uploaded for your register number yet.</p>
      </div>
    <?php else: ?>
      <?php
        $radius = 48;
        $circumference = round(2 * M_PI * $radius, 2);
      ?>
      <div class="subject-grid">
        <?php foreach ($attendanceRows as $a):
          $att = (int)$a["attended_classes"];
          $tot = (int)$a["total_classes"];
          $pct = $tot > 0 ? round(($att / $tot) * 100, 1) : 0.0;
          $clampedPct = min(100, max(0, $pct));
          $dashOffset = round($circumference * (1 - ($clampedPct / 100)), 2);
          $ringClass = $pct >= 75 ? "" : ($pct >= 65 ? "mid" : "low");
          $needed = max(0, (3 * $tot) - (4 * $att));
          $canMiss = max(0, (int)floor(((4 * $att) - (3 * $tot)) / 3));
        ?>
          <div class="subject-card">
            <div class="subject-top">
              <span class="subject-code"><?= $e($a["subject_code"]) ?></span>
              <span class="subject-classes"><?= $att ?> / <?= $tot ?> classes</span>
            </div>

            <h4><?= $e($a["subject_name"]) ?></h4>
            <p class="fac"><?= $e($a["faculty_name"]) ?></p>

            <!-- Center Circular Progress Ring -->
            <div class="ring-wrap" aria-label="<?= $pct ?> percent attendance">
              <svg class="ring-svg" viewBox="0 0 118 118">
                <circle class="ring-track" cx="59" cy="59" r="<?= $radius ?>"></circle>
                <circle
                  class="ring-fill <?= $ringClass ?>"
                  cx="59"
                  cy="59"
                  r="<?= $radius ?>"
                  stroke-dasharray="<?= $circumference ?>"
                  stroke-dashoffset="<?= $dashOffset ?>"
                ></circle>
              </svg>
              <div class="ring-center">
                <strong><?= $pct ?>%</strong>
                <span>Attended</span>
              </div>
            </div>

            <!-- 75% Status at Bottom -->
            <div class="subject-status-bottom">
              <?php if ($pct >= 75): ?>
                <span class="pill ok">Eligible for Exam (≥ 75%)</span>
                <small>Safe — can miss <?= $canMiss ?> class<?= $canMiss === 1 ? "" : "es" ?></small>
              <?php else: ?>
                <span class="pill bad">Not Eligible (&lt; 75%)</span>
                <small>Attend next <?= $needed ?> class<?= $needed === 1 ? "" : "es" ?> to reach 75%</small>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>

  <!-- 4. DIGITAL NOTICE BOARD -->
  <section class="panel" id="panel-notices">
    <div class="filter-bar">
      <button type="button" class="chip active" data-tag="ALL">All Notices</button>
      <button type="button" class="chip" data-tag="Exam">Exam</button>
      <button type="button" class="chip" data-tag="Academic">Academic</button>
      <button type="button" class="chip" data-tag="Event">Event</button>
      <button type="button" class="chip" data-tag="General">General</button>
    </div>

    <div class="notices" id="noticeList">
      <?php if (empty($notices)): ?>
        <div class="card"><p style="color:var(--muted)">No circulars posted for your department yet.</p></div>
      <?php else: ?>
        <?php foreach ($notices as $n): ?>
          <article class="notice" data-tag="<?= $e($n["tag"]) ?>">
            <div>
              <span class="notice-tag"><?= $e($n["tag"]) ?></span>
              <h4><?= $e($n["title"]) ?></h4>
              <p><?= nl2br($e($n["body"])) ?></p>
            </div>
            <div class="notice-meta">
              <strong><?= $e($n["posted_by"]) ?></strong><br>
              <span><?= date("d M Y", strtotime((string)$n["created_at"])) ?></span>
            </div>
          </article>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </section>

  <!-- 5. RAISE A QUERY TO HIGHER FACULTY -->
  <section class="panel" id="panel-query">
    <div class="card" style="margin-bottom:22px">
      <div class="card-head">
        <h3>Query Higher Faculty</h3>
      </div>

      <div id="queryAlert" class="alert" role="alert"></div>

      <form id="queryForm">
        <div class="query-groups">
          <!-- Group 1: Recipient & Department Subject Faculty -->
          <div class="form-group">
            <div class="group-title">1. Recipient &amp; Faculty Routing</div>

            <div class="field">
              <label for="qRecipient">Send To (Higher Authority)</label>
              <select id="qRecipient" name="recipient">
                <option value="Class Advisor">Class Advisor (<?= $e($student["advisor_name"]) ?>)</option>
                <option value="Department HOD">Department HOD (<?= $e($student["department"]) ?>)</option>
                <option value="Subject Faculty">Subject Faculty (Attendance / Marks)</option>
              </select>
            </div>

            <div class="staff-spawn" id="staffSpawnBox">
              <label for="qTargetFaculty">Select Subject Faculty (<?= $e($student["department"]) ?>)</label>
              <select id="qTargetFaculty" name="target_faculty_id">
                <option value="">-- Choose faculty member --</option>
                <?php foreach ($departmentStaff as $staff): ?>
                  <option value="<?= (int)$staff["id"] ?>">
                    <?= $e($staff["full_name"]) ?><?= !empty($staff["emp_id"]) ? " (" . $e($staff["emp_id"]) . ")" : "" ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <small class="hint">
                <?php if (empty($departmentStaff)): ?>
                  No staff found for <?= $e($student["department"]) ?> in <code>faculty_table</code>.
                <?php else: ?>
                  Only this selected faculty member will receive this complaint and reply.
                <?php endif; ?>
              </small>
            </div>
          </div>

          <!-- Group 2: Query Type & Related Field -->
          <div class="form-group">
            <div class="group-title">2. Query Type &amp; Related Field</div>

            <div class="field">
              <label for="qCategory">Query Type</label>
              <select id="qCategory" name="category">
                <option value="Profile Mistake">Profile Information Query</option>
                <option value="Attendance Discrepancy">Attendance Discrepancy</option>
                <option value="Academic / Marks">Internal Marks / Exam Query</option>
                <option value="General Query">General Academic Query</option>
              </select>
            </div>

            <div class="field">
              <label for="qField">Related Field / Subject (Optional)</label>
              <input type="text" id="qField" name="field_name" placeholder="e.g. 0123456789, Date of Birth, Name">
            </div>
          </div>

          <!-- Group 3: Value Correction Details -->
          <div class="form-group">
            <div class="group-title">3. Value Correction Details</div>

            <div class="field">
              <label for="qCurrent">Current Shown Value (Optional)</label>
              <input type="text" id="qCurrent" name="current_value" placeholder="What is currently displayed">
            </div>

            <div class="field">
              <label for="qRequested">Requested Value / Change (Optional)</label>
              <input type="text" id="qRequested" name="requested_value" placeholder="What it should be updated to">
            </div>
          </div>

          <!-- Group 4: Explanation & Submit -->
          <div class="form-group">
            <div class="group-title">4. Complaint / Explanation</div>

            <div class="field">
              <label for="qMessage">Explanation / Details *</label>
              <textarea id="qMessage" name="message" required placeholder="Explain your question or complaint clearly so they can respond..."></textarea>
            </div>

            <div>
              <button type="submit" class="btn-primary" id="querySubmitBtn">Submit Query</button>
            </div>
          </div>
        </div>
      </form>
    </div>

    <div class="card">
      <div class="card-head">
        <h3>My Submitted Queries</h3>
      </div>
      <?php if (empty($queries)): ?>
        <p style="color:var(--muted);font-size:14.5px">You haven't raised any queries yet.</p>
      <?php else: ?>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Ticket</th>
                <th>Sent To</th>
                <th>Category &amp; Field</th>
                <th>Details</th>
                <th>Status</th>
                <th>Faculty Remark</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($queries as $q):
                $st = $q["status"];
                $pillClass = $st === "Resolved" ? "ok" : ($st === "Rejected" ? "bad" : ($st === "In Review" ? "info" : "warn"));
                $sentDisplay = $q["recipient"];
                if ($q["recipient"] === "Subject Faculty" && !empty($q["target_faculty_name"])) {
                    $sentDisplay .= " · " . $q["target_faculty_name"];
                }
              ?>
                <tr>
                  <td><strong>#<?= (int)$q["id"] ?></strong><br><small style="color:var(--muted)"><?= date("d M Y", strtotime((string)$q["created_at"])) ?></small></td>
                  <td><?= $e($sentDisplay) ?></td>
                  <td>
                    <strong><?= $e($q["category"]) ?></strong>
                    <?php if (!empty($q["field_name"])): ?>
                      <br><small style="color:var(--muted)">Field: <?= $e($q["field_name"]) ?></small>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?= $e($q["message"]) ?>
                    <?php if (!empty($q["requested_value"])): ?>
                      <br><small style="color:var(--a-dark)">Requested: <?= $e($q["requested_value"]) ?></small>
                    <?php endif; ?>
                  </td>
                  <td><span class="pill <?= $pillClass ?>"><?= $e($st) ?></span></td>
                  <td><?= $e($q["faculty_remark"] ?: "Awaiting response") ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </section>
</main>

<script>
const META = {
  profile:    { title: "My Profile", sub: "Verified student identity and academic details." },
  personal:   { title: "Personal Information", sub: "Contact details, guardian info, and residential address." },
  attendance: { title: "Attendance Report", sub: "Subject-wise attendance rings and 75% exam eligibility per subject." },
  notices:    { title: "Digital Notice Board", sub: "Official circulars, exam schedules, and department updates." },
  query:      { title: "Raise a Query", sub: "Contact higher faculty regarding records, attendance, or academics." }
};

const navBtns = document.querySelectorAll(".nav-btn");
const panels  = document.querySelectorAll(".panel");
const sidebar = document.getElementById("sidebar");
const overlay = document.getElementById("overlay");

function switchTab(target) {
  document.body.classList.toggle("no-scroll", target === "profile");
  navBtns.forEach(b => b.classList.toggle("active", b.dataset.target === target));
  panels.forEach(p => p.classList.toggle("active", p.id === "panel-" + target));
  document.getElementById("pageTitle").textContent = META[target].title;
  document.getElementById("pageSub").textContent   = META[target].sub;
  sidebar.classList.remove("open");
  overlay.classList.remove("show");
}

navBtns.forEach(btn => btn.addEventListener("click", () => switchTab(btn.dataset.target)));

// Mobile drawer toggle
document.getElementById("menuBtn").addEventListener("click", () => {
  sidebar.classList.toggle("open");
  overlay.classList.toggle("show");
});
overlay.addEventListener("click", () => {
  sidebar.classList.remove("open");
  overlay.classList.remove("show");
});

// Digital Notice Board category filter
document.querySelectorAll(".chip").forEach(chip => {
  chip.addEventListener("click", () => {
    document.querySelectorAll(".chip").forEach(c => c.classList.remove("active"));
    chip.classList.add("active");
    const tag = chip.dataset.tag;
    document.querySelectorAll("#noticeList .notice").forEach(card => {
      card.style.display = (tag === "ALL" || card.dataset.tag === tag) ? "flex" : "none";
    });
  });
});

// Spawn / hide Subject Faculty dropdown for current student's department
const recipientSel = document.getElementById("qRecipient");
const staffSpawnBox = document.getElementById("staffSpawnBox");
const targetFacultySel = document.getElementById("qTargetFaculty");

function syncFacultyField() {
  const isSubjectFaculty = recipientSel.value === "Subject Faculty";
  staffSpawnBox.classList.toggle("show", isSubjectFaculty);
  targetFacultySel.required = isSubjectFaculty;
  if (!isSubjectFaculty) {
    targetFacultySel.value = "";
  }
}
recipientSel.addEventListener("change", syncFacultyField);
syncFacultyField();

// Submit Query via AJAX
document.getElementById("queryForm").addEventListener("submit", async e => {
  e.preventDefault();
  const btn   = document.getElementById("querySubmitBtn");
  const alert = document.getElementById("queryAlert");
  alert.className = "alert";
  btn.disabled = true;

  const payload = {
    recipient:         recipientSel.value,
    target_faculty_id: targetFacultySel.value,
    category:          document.getElementById("qCategory").value,
    field_name:        document.getElementById("qField").value,
    current_value:     document.getElementById("qCurrent").value,
    requested_value:   document.getElementById("qRequested").value,
    message:           document.getElementById("qMessage").value
  };

  try {
    const res = await fetch(window.location.href, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      credentials: "same-origin",
      body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.message || "Failed to submit query.");

    alert.className = "alert success";
    alert.textContent = data.message;
    setTimeout(() => window.location.reload(), 900);
  } catch (err) {
    alert.className = "alert error";
    alert.textContent = err.message;
    btn.disabled = false;
  }
});
</script>
</body>
</html>