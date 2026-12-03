<?php
declare(strict_types=1);
session_start();

// Handle POST login requests from the form script
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    header("Content-Type: application/json; charset=utf-8");

    $raw = file_get_contents("php://input");
    $input = json_decode($raw ?: "{}", true);
    if (!is_array($input)) {
        $input = $_POST;
    }

    $role = $input["role"] ?? "";
    $username = trim((string)($input["username"] ?? ""));
    $password = (string)($input["password"] ?? "");
    $remember = !empty($input["remember"]);

    // Map each role to its MySQL table and identifier column
    $roleMap = [
        "student" => ["table" => "student_table", "col" => "reg_no"],
        "faculty" => ["table" => "faculty_table", "col" => "emp_id"],
        "admin"   => ["table" => "admin_table",   "col" => "admin_username"],
    ];

    if (!isset($roleMap[$role]) || $username === "" || $password === "") {
        http_response_code(400);
        echo json_encode(["message" => "Please select a role and enter your ID and password."]);
        exit;
    }

    $dbHost = "localhost";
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

        $table = $roleMap[$role]["table"];
        $col = $roleMap[$role]["col"];

        $stmt = $pdo->prepare("SELECT id, full_name, password FROM {$table} WHERE {$col} = :username LIMIT 1");
        $stmt->execute(["username" => $username]);
        $user = $stmt->fetch();

        if (!$user || $password !== $user["password"]) {
            http_response_code(401);
            echo json_encode(["message" => "Incorrect ID or password. Check your details and try again."]);
            exit;
        }

        if ($remember) {
            $params = session_get_cookie_params();
            setcookie(session_name(), session_id(), [
                "expires"  => time() + (60 * 60 * 24 * 14),
                "path"     => $params["path"] ?: "/",
                "domain"   => $params["domain"] ?: "",
                "secure"   => (!empty($_SERVER["HTTPS"]) && $_SERVER["HTTPS"] !== "off"),
                "httponly" => true,
                "samesite" => "Lax",
            ]);
        }

        session_regenerate_id(true);
        $_SESSION["user_id"] = $user["id"];
        $_SESSION["role"] = $role;
        $_SESSION["full_name"] = $user["full_name"];

        echo json_encode([
            "ok" => true,
            "role" => $role,
            "name" => $user["full_name"],
        ]);
    // } catch (Throwable $e) {
    //     http_response_code(500);
    //     echo json_encode(["message" => "Database connection error."]);
    // }
    
    
    } catch (Throwable $e) {
      http_response_code(500);
      echo json_encode([
        "message" => "Database error: " . $e->getMessage(),
        ]);
        }
        
        exit;
        
    }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in · Campus ERP</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root{
  --a:#2563eb; --a-dark:#1e40af; --a-soft:#e8efff;
  --ink:#10162a; --muted:#68728a; --line:#e2e6f0; --danger:#d92d20; --ok:#12805c;
  --sans:"Plus Jakarta Sans",system-ui,-apple-system,"Segoe UI",sans-serif;
}
body[data-role="faculty"]{--a:#0d9488;--a-dark:#115e59;--a-soft:#dff7f4}
body[data-role="admin"]{--a:#7c3aed;--a-dark:#5b21b6;--a-soft:#efe7ff}

*{box-sizing:border-box;margin:0}
html,body{height:100%}
body{
  font-family:var(--sans);
  color:var(--ink);
  min-height:100vh;
  display:flex;
  align-items:center;
  justify-content:center;
  padding:20px;
  background:#0f172a;
  position:relative;
  overflow-y:auto;
  overflow-x:hidden;
}

/* Soft colour blobs that follow the role */
body::before,body::after{
  content:"";
  position:fixed;
  width:520px;
  height:520px;
  border-radius:50%;
  filter:blur(110px);
  opacity:.55;
  transition:background .6s;
  z-index:0;
  pointer-events:none;
}
body::before{background:var(--a);top:-160px;left:-120px}
body::after{background:var(--a-dark);bottom:-180px;right:-120px}

.shell{
  position:relative;
  z-index:1;
  width:100%;
  max-width:960px;
  max-height:min(700px, calc(100vh - 40px));
  display:grid;
  grid-template-columns:1fr 1.05fr;
  background:#fff;
  border-radius:28px;
  overflow:hidden;
  box-shadow:0 30px 80px rgba(0,0,0,.45);
}

/* Left showcase */
.showcase{
  position:relative;
  padding:40px 38px;
  color:#fff;
  display:flex;
  flex-direction:column;
  justify-content:space-between;
  background:linear-gradient(160deg,var(--a) 0%,var(--a-dark) 100%);
  transition:background .5s;
  overflow-y:auto;
}
.showcase::before{
  content:"";
  position:absolute;
  inset:0;
  background:
    radial-gradient(circle at 85% 12%,rgba(255,255,255,.18) 0 90px,transparent 91px),
    radial-gradient(circle at 10% 92%,rgba(255,255,255,.10) 0 150px,transparent 151px);
  pointer-events:none;
}
.logo{display:flex;align-items:center;gap:12px;font-weight:800;font-size:18px;position:relative}
.logo i{width:38px;height:38px;border-radius:11px;background:rgba(255,255,255,.2);display:grid;place-items:center;font-style:normal;backdrop-filter:blur(4px)}
.illus{position:relative;display:grid;place-items:center;margin:14px 0}
.illus svg{width:140px;height:140px;transition:opacity .3s,transform .4s}
.illus svg.swap{opacity:0;transform:scale(.85) rotate(-6deg)}
.copy{position:relative}
.copy h1{font-size:28px;line-height:1.2;font-weight:800;margin-bottom:10px;letter-spacing:-.02em}
.copy p{opacity:.88;line-height:1.6;font-size:14.5px;max-width:34ch}
.copy .fade{transition:opacity .25s}
.copy .fade.out{opacity:0}

/* Right form with dedicated vertical scrollbar */
.form-side{
  padding:36px 40px 32px;
  overflow-y:auto;
  max-height:100%;
  scrollbar-width:thin;
  scrollbar-color:#cbd5e1 transparent;
}
.form-side::-webkit-scrollbar{width:7px}
.form-side::-webkit-scrollbar-track{background:transparent}
.form-side::-webkit-scrollbar-thumb{background:#cbd5e1;border-radius:999px}
.form-side::-webkit-scrollbar-thumb:hover{background:#94a3b8}

.form-side h2{font-size:26px;font-weight:800;letter-spacing:-.02em}
.sub{color:var(--muted);font-size:14.5px;margin:6px 0 20px}

.roles{display:grid;grid-template-columns:repeat(3,1fr);gap:10px;margin-bottom:20px}
.role{
  border:1.5px solid var(--line);
  background:#fff;
  border-radius:14px;
  padding:12px 6px 10px;
  cursor:pointer;
  font:600 13px var(--sans);
  color:var(--muted);
  display:flex;
  flex-direction:column;
  align-items:center;
  gap:7px;
  transition:border-color .2s,background .2s,color .2s,transform .15s;
}
.role svg{width:24px;height:24px;stroke:currentColor;fill:none;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
.role:hover{border-color:var(--a)}
.role:active{transform:scale(.97)}
.role[aria-selected="true"]{border-color:var(--a);background:var(--a-soft);color:var(--a-dark)}

.field{margin-bottom:14px}
label{display:block;font-size:13.5px;font-weight:600;margin-bottom:6px}
.input{position:relative}
.input>svg{position:absolute;left:14px;top:50%;transform:translateY(-50%);width:18px;height:18px;stroke:#98a1b6;fill:none;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round;pointer-events:none}
input[type=text],input[type=password]{
  width:100%;
  height:48px;
  padding:0 74px 0 44px;
  border:1.5px solid var(--line);
  border-radius:12px;
  font:500 15px var(--sans);
  color:var(--ink);
  background:#f8f9fc;
  transition:border-color .15s,box-shadow .15s,background .15s;
}
input[type=text]{padding-right:14px}
input:focus{outline:none;background:#fff;border-color:var(--a);box-shadow:0 0 0 4px color-mix(in srgb,var(--a) 18%,transparent)}
.field.invalid input{border-color:var(--danger);background:#fffafa}
.msg{display:none;color:var(--danger);font-size:12.5px;font-weight:500;margin-top:5px;line-height:1.35}
.field.invalid .msg{display:block}
.toggle{position:absolute;right:8px;top:7px;height:34px;padding:0 12px;border:0;background:none;color:var(--a-dark);font:600 13px var(--sans);cursor:pointer;border-radius:8px}
.toggle:hover{background:var(--a-soft)}

.row{display:flex;justify-content:space-between;align-items:center;margin:4px 0 18px;font-size:13.5px;gap:12px;flex-wrap:wrap}
.check{display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:500;margin:0;color:var(--muted)}
.check input{width:16px;height:16px;accent-color:var(--a)}
a{color:var(--a-dark);font-weight:600;text-decoration:none}
a:hover{text-decoration:underline}

.submit{
  width:100%;
  height:50px;
  border:0;
  border-radius:12px;
  background:var(--a);
  color:#fff;
  font:700 15px var(--sans);
  cursor:pointer;
  display:flex;
  align-items:center;
  justify-content:center;
  gap:10px;
  box-shadow:0 8px 20px color-mix(in srgb,var(--a) 35%,transparent);
  transition:background .3s,transform .15s,box-shadow .3s;
}
.submit:hover{background:var(--a-dark)}
.submit:active{transform:translateY(1px)}
.submit:disabled{opacity:.75;cursor:progress}
.spinner{width:16px;height:16px;border:2px solid rgba(255,255,255,.4);border-top-color:#fff;border-radius:50%;animation:spin .7s linear infinite;display:none}
.submit.loading .spinner{display:block}
@keyframes spin{to{transform:rotate(360deg)}}

.alert{display:none;padding:11px 14px;border-radius:12px;font-size:13.5px;margin-bottom:14px;font-weight:500;line-height:1.4}
.alert.error{display:block;background:#fef0ee;color:var(--danger);border:1px solid rgba(217,45,32,.2)}
.alert.success{display:block;background:#e6f6ef;color:var(--ok);border:1px solid rgba(18,128,92,.2)}
.help{margin-top:18px;font-size:13px;color:var(--muted);text-align:center}

:focus-visible{outline:2px solid var(--a);outline-offset:2px}
@media (max-width:820px){
  body{align-items:flex-start;padding:14px}
  .shell{
    grid-template-columns:1fr;
    max-width:480px;
    max-height:calc(100vh - 28px);
    overflow-y:auto;
  }
  .showcase{padding:22px 24px;overflow-y:visible}
  .illus,.copy p{display:none}
  .copy h1{font-size:21px;margin:10px 0 0}
  .form-side{padding:24px 22px;overflow-y:visible;max-height:none}
}
@media (prefers-reduced-motion:reduce){*{transition:none!important;animation-duration:1.5s!important}}
</style>
</head>
<body data-role="student">
<div class="shell">
  <aside class="showcase">
    <div class="logo"><i aria-hidden="true">🎓</i> Your College Name</div>

    <div class="illus" aria-hidden="true">
      <svg id="illus" viewBox="0 0 120 120" fill="none" stroke="#fff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"></svg>
    </div>

    <div class="copy">
      <div class="fade" id="copyBox">
        <h1 id="heroTitle">Your classes, marks and fees in one place.</h1>
        <p id="heroText">Check attendance, view results, download hall tickets and pay fees without standing in a queue.</p>
      </div>
    </div>
  </aside>

  <section class="form-side" id="formSide">
    <h2>Welcome back</h2>
    <p class="sub">Select your role to sign in to the campus portal.</p>

    <div class="roles" role="tablist" aria-label="Sign in as">
      <button type="button" class="role" role="tab" aria-selected="true" data-role="student">
        <svg viewBox="0 0 24 24"><path d="M2 9l10-5 10 5-10 5L2 9z"/><path d="M6 11.5V16c0 1.5 3 3 6 3s6-1.5 6-3v-4.5"/></svg>Student
      </button>
      <button type="button" class="role" role="tab" aria-selected="false" data-role="faculty">
        <svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4M7 9h6M7 12h4"/></svg>Faculty
      </button>
      <button type="button" class="role" role="tab" aria-selected="false" data-role="admin">
        <svg viewBox="0 0 24 24"><path d="M12 3l8 3v6c0 4.5-3.2 8-8 9-4.8-1-8-4.5-8-9V6l8-3z"/><path d="M9 12l2 2 4-4"/></svg>Admin
      </button>
    </div>

    <div id="alert" class="alert" role="alert"></div>

    <form id="loginForm" novalidate>
      <div class="field" id="userField">
        <label for="username" id="userLabel">Register number</label>
        <div class="input">
          <svg viewBox="0 0 24 24"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4 3.6-7 8-7s8 3 8 7"/></svg>
          <input type="text" id="username" autocomplete="username" placeholder="e.g. 2025110022">
        </div>
        <div class="msg" id="userMsg"></div>
      </div>

      <div class="field" id="passField">
        <label for="password">Password</label>
        <div class="input">
          <svg viewBox="0 0 24 24"><rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 018 0v4"/></svg>
          <input type="password" id="password" autocomplete="current-password" placeholder="Enter your password">
          <button type="button" class="toggle" id="toggle" aria-label="Show password">Show</button>
        </div>
        <div class="msg" id="passMsg"></div>
      </div>

      <div class="row">
        <label class="check"><input type="checkbox" id="remember"> Keep me signed in</label>
        <a href="#" id="forgot">Forgot password?</a>
      </div>

      <button type="submit" class="submit" id="submitBtn">
        <span class="spinner" aria-hidden="true"></span>
        <span id="submitText">Sign in as student</span>
      </button>
    </form>

    <p class="help">Need help? <a href="mailto:erp-support@college.edu">Contact the ERP help desk</a></p>
  </section>
</div>

<script>
const ROLES = {
  student:{ label:"Register number", ph:"e.g. 21CS1042", re:/^[A-Za-z0-9]{6,15}$/, hint:"Enter a valid register number (6–15 letters or digits).",
    title:"Your classes, marks and fees in one place.", text:"Check attendance, view results, download hall tickets and pay fees without standing in a queue.",
    icon:'<path d="M10 48l50-26 50 26-50 26-50-26z"/><path d="M30 60v22c0 8 14 16 30 16s30-8 30-16V60"/><path d="M110 48v30"/>' },
  faculty:{ label:"Employee ID", ph:"e.g. FAC2087", re:/^[A-Za-z0-9]{4,15}$/, hint:"Enter a valid employee ID (4–15 letters or digits).",
    title:"Mark attendance and enter grades faster.", text:"Manage your class lists, upload internal marks, apply for leave and share notices with students.",
    icon:'<rect x="14" y="20" width="92" height="62" rx="8"/><path d="M40 104h40M60 82v22"/><path d="M34 44h32M34 58h20"/><circle cx="84" cy="52" r="8"/>' },
  admin:{ label:"Admin username", ph:"e.g. admin.office", re:/^[A-Za-z0-9._-]{4,30}$/, hint:"Enter your admin username (at least 4 characters).",
    title:"Run admissions, staff and reports.", text:"Control user access, review fee collections and keep academic records accurate across departments.",
    icon:'<path d="M60 12l42 16v30c0 26-17 44-42 50-25-6-42-24-42-50V28l42-16z"/><path d="M42 60l14 14 26-28"/>' }
};
const REDIRECTS = { student:"Student/Dashboard.php", faculty:"/faculty/dashboard", admin:"/admin/dashboard" };

let role = "student";
const $ = id => document.getElementById(id);
const tabs = document.querySelectorAll(".role");

function paintShowcase(r, animate){
  const apply = () => {
    $("illus").innerHTML = ROLES[r].icon;
    $("heroTitle").textContent = ROLES[r].title;
    $("heroText").textContent = ROLES[r].text;
    $("illus").classList.remove("swap"); $("copyBox").classList.remove("out");
  };
  if(!animate){ apply(); return; }
  $("illus").classList.add("swap"); $("copyBox").classList.add("out");
  setTimeout(apply, 220);
}

function setRole(r){
  role = r;
  document.body.dataset.role = r;
  tabs.forEach(t => t.setAttribute("aria-selected", t.dataset.role === r));
  $("userLabel").textContent = ROLES[r].label;
  $("username").placeholder = ROLES[r].ph;
  $("submitText").textContent = "Sign in as " + r;
  clearErrors();
  paintShowcase(r, true);
  $("username").focus();
}
tabs.forEach(t => t.addEventListener("click", () => setRole(t.dataset.role)));
paintShowcase("student", false);

$("toggle").addEventListener("click", () => {
  const show = $("password").type === "password";
  $("password").type = show ? "text" : "password";
  $("toggle").textContent = show ? "Hide" : "Show";
  $("toggle").setAttribute("aria-label", show ? "Hide password" : "Show password");
});

function clearErrors(){
  ["userField","passField"].forEach(id => $(id).classList.remove("invalid"));
  $("alert").className = "alert";
}
const fieldError = (f,m,t) => { $(f).classList.add("invalid"); $(m).textContent = t; };
const showAlert = (type,text) => {
  $("alert").className = "alert " + type;
  $("alert").textContent = text;
  $("formSide").scrollTo({ top: 0, behavior: "smooth" });
};

function validate(){
  clearErrors();
  let ok = true;
  const u = $("username").value.trim(), p = $("password").value;
  if(!u){ fieldError("userField","userMsg","Enter your " + ROLES[role].label.toLowerCase() + "."); ok = false; }
  else if(!ROLES[role].re.test(u)){ fieldError("userField","userMsg",ROLES[role].hint); ok = false; }
  if(!p){ fieldError("passField","passMsg","Enter your password."); ok = false; }
  else if(p.length < 6){ fieldError("passField","passMsg","Password must be at least 6 characters."); ok = false; }
  return ok;
}

// Posts directly to this same PHP file
async function authenticate(payload){
  const res = await fetch(window.location.href, {
    method:"POST",
    headers:{ "Content-Type":"application/json" },
    credentials:"same-origin",
    body: JSON.stringify(payload)
  });
  if(!res.ok){
    const d = await res.json().catch(() => ({}));
    throw new Error(d.message || "Incorrect ID or password. Check your details and try again.");
  }
  return res.json();
}

$("loginForm").addEventListener("submit", async e => {
  e.preventDefault();
  if(!validate()){
    const firstInvalid = document.querySelector(".field.invalid");
    if(firstInvalid) firstInvalid.scrollIntoView({ behavior: "smooth", block: "nearest" });
    return;
  }
  const btn = $("submitBtn");
  btn.disabled = true; btn.classList.add("loading");
  try{
    await authenticate({ role, username:$("username").value.trim(), password:$("password").value, remember:$("remember").checked });
    showAlert("success", "Signed in. Taking you to your dashboard…");
    setTimeout(() => { window.location.href = REDIRECTS[role]; }, 800);
  }catch(err){
    showAlert("error", err.message.toLowerCase().includes("fetch") ? "Can't reach the server." : err.message);
    btn.disabled = false; btn.classList.remove("loading");
  }
});

$("forgot").addEventListener("click", e => {
  e.preventDefault();
  showAlert("success", "Use the reset link sent to your college email, or contact the ERP help desk.");
});
</script>
</body>
</html>