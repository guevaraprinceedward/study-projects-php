<?php

    error_reporting(E_ALL);
    ini_set('display_errors', 1);

    if (session_status() === PHP_SESSION_NONE) session_start();

    $conn = new mysqli("localhost", "root", "", "restaurant_db");

    if ($conn->connect_error) 
        
        die("Connection failed: " . $conn->connect_error);

    $error = "";
    $debug = false;

    if ($debug) {

        $result = $conn->query("DESCRIBE users");
        
        echo "<pre style='background:#111;color:lime;padding:20px;'>=== COLUMNS NG USERS TABLE ===\n";
    
    while ($row = $result->fetch_assoc()) 
        
        echo $row['Field'] . " (" . $row['Type'] . ")\n";

    echo "</pre>";

    }

    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        
        $username = trim($_POST["username"] ?? "");
        $password = trim($_POST["password"] ?? "");

        if ($username === "" || $password === "") {
            
            $error = "Punan ang lahat ng fields.";
        
        } else {
            
            $stmt = $conn->prepare("SELECT * FROM users WHERE username = ?");
            
            if (!$stmt) 
                
                die("SQL Error: " . $conn->error);
            
            $stmt->bind_param("s", $username);
            $stmt->execute();
            
            $result = $stmt->get_result();

            if ($result->num_rows === 1) {
                
                $user = $result->fetch_assoc();
                
                $dbPassword = null;
                
                $userLower  = array_change_key_case($user, CASE_LOWER);
                
                foreach ( [
                    
                    "password", 
                    "pass", 
                    "passwd", 
                    "user_password", 
                    "pwd", 
                    "user_pass"
                    
                ] as $col) {
                    
                    if (array_key_exists($col, $userLower)) { 
                        
                        $dbPassword = $userLower[$col]; 
                        
                        break; 
                        
                    }

                }

                if ($dbPassword === null) {
                    
                    $cols = implode(", ", array_keys($user));
                    
                    die("❌ Hindi mahanap ang password column!<br>Available columns: <strong>$cols</strong>");
                
                }

                if (password_get_info($dbPassword)['algo'] !== null) {

                    $loginOk = password_verify($password, $dbPassword);
                
                } else {
                    
                    $loginOk = ($password === $dbPassword);
                
                }

                if ($loginOk) {
                    
                    session_regenerate_id(true);
                    
                    $_SESSION["user"] = [
                        
                        'id'       => $user["id"],
                        'username' => $user["username"],
                        'name'     => $user["name"] ?? $user["username"]
                    
                    ];

                    header("Location: index.php");
                    
                    exit();
                
                } else {
                    
                    $error = "Mali ang password. Subukan ulit.";
                
                }

            } else {
                
                $error = "Hindi mahanap ang user. Siguraduhing tama ang username.";
            
            }

            $stmt->close();
        
        }

    }
    
$conn->close();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="theme-color" content="#0a0907">
<title>Sign in — SIPPERÉ Café</title>
<link rel="icon" href="data:,">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,500;1,400;1,500&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="auth.css?v=2">
</head>
<body class="login">
<div class="glow a"></div><div class="glow b"></div>

<header class="top">
 <a href="index.php" class="brand"><b><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" width="17" height="17" aria-hidden="true"><path d="M18 8h1a4 4 0 0 1 0 8h-1M2 8h16v9a4 4 0 0 1-4 4H6a4 4 0 0 1-4-4V8zM6 1v3M10 1v3M14 1v3"/></svg></b><span>SIPPERÉ <i>Café</i></span></a>
 <div class="top-right">
  <span class="greet" id="greet"></span>
  <a href="index.php" class="home"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>Return home</a>
 </div>
</header>

<div class="stage">
<div class="card">
 <main class="panel">
  <nav class="tabs" aria-label="Account">
   <a href="log-in.php" aria-current="page">Sign in</a>
   <a href="register.php">Register</a>
  </nav>
  <div class="head">
   <div>
    <h1>Welcome <em>back.</em></h1>
    <p class="sub">Sign in to pick up where you left off.</p>
   </div>
   <div class="meter" id="meter" aria-hidden="true">
    <svg viewBox="0 0 72 66" fill="none">
     <defs><clipPath id="cupIn"><path d="M11 22h42v18a16 16 0 0 1-16 16H27a16 16 0 0 1-16-16z"/></clipPath></defs>
     <g class="mst" stroke="#eed79a" stroke-width="2" stroke-linecap="round"><path d="M26 15c-4-5 4-7 0-12"/><path d="M38 15c-4-5 4-7 0-12"/></g>
     <g clip-path="url(#cupIn)"><g class="fill"><rect x="6" y="18" width="52" height="44" fill="#8a4e22"/><rect x="6" y="18" width="52" height="5" fill="#d9a866"/></g></g>
     <path d="M11 22h42v18a16 16 0 0 1-16 16H27a16 16 0 0 1-16-16z" stroke="#d8bd7a" stroke-width="2.2"/>
     <path d="M53 27h3a8 8 0 0 1 0 16h-4M6 62h52" stroke="#d8bd7a" stroke-width="2.2" stroke-linecap="round"/>
    </svg>
    <small>0% poured</small>
   </div>
  </div>
  <?php if ($error !== ''): ?><div class="alert" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="POST" id="auth">
     <div class="field">
      <label for="username">Username</label>
      <div class="control"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg><input type="text" id="username" name="username" value="<?= htmlspecialchars($_POST['username'] ?? '') ?>" required autocomplete="username" autocapitalize="none" spellcheck="false"></div>
     </div>
     <div class="field">
      <label for="password">Password</label>
      <div class="control"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="3"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg><input type="password" id="password" name="password" required autocomplete="current-password"><button type="button" class="show" aria-controls="password" aria-label="Show password" aria-pressed="false">Show</button></div>
     </div>
     <p class="hint caps" id="caps" role="status"></p>
     <button type="submit" class="submit"><span>Sign in</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
  </form>
  <p class="switch">New to the house? <a href="register.php">Create an account</a></p>
  <div class="note">
   <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><ellipse cx="12" cy="12" rx="7" ry="10" transform="rotate(30 12 12)"/><path d="M15.5 4C9 9 15 14 8.5 20"/></svg>
   <div><small>Coffee note</small><p id="note">An espresso shot usually takes about 25 to 30 seconds to pull.</p></div>
  </div>
 </main>
<?php include 'auth-sides.php'; ?>
</div>
</div>

<footer class="bottom"><span>&copy; <?= date('Y') ?> SIPPERÉ Café</span><span>Laguna &middot; Manila</span></footer>
<script src="auth.js?v=2"></script>
</body>
</html>