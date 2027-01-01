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
<meta name="theme-color" content="#090908">
<title>Sign in — SIPPERÉ Café</title>
<link rel="icon" href="data:,">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,500;1,400&family=Jost:wght@300;400;500&display=swap" rel="stylesheet">
<link rel="stylesheet" href="auth.css">
</head>
<body>
<header class="top">
 <a href="index.php" class="brand">SIPPERÉ <i>Café</i></a>
 <a href="index.php" class="home">Return home</a>
</header>

<div class="stage">
 <main class="panel">
  <span class="keystone" aria-hidden="true"></span>
  <nav class="tabs" aria-label="Account">
   <a href="log-in.php" aria-current="page">Sign in</a>
   <a href="register.php">Register</a>
  </nav>
  <h1>Welcome back.</h1>
  <p class="sub">Sign in to pick up where you left off.</p>
  <?php if ($error !== ''): ?><div class="alert" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="POST" id="auth">
     <div class="field">
      <label for="username">Username</label>
      <div class="control"><input type="text" id="username" name="username" value="<?= htmlspecialchars($_POST['username'] ?? '') ?>" required autocomplete="username" autocapitalize="none" spellcheck="false"></div>
     </div>
     <div class="field">
      <label for="password">Password</label>
      <div class="control"><input type="password" id="password" name="password" required autocomplete="current-password"><button type="button" class="show" aria-controls="password" aria-label="Show password" aria-pressed="false">Show</button></div>
     </div>
     <p class="hint caps" id="caps" role="status"></p>
     <button type="submit" class="submit">Sign in</button>
  </form>
  <p class="switch">New to the house? <a href="register.php">Create an account</a></p>
 </main>
<?php include 'auth-sides.php'; ?>
</div>

<footer class="bottom"><span>&copy; <?= date('Y') ?> SIPPERÉ Café</span><span>Laguna &middot; Manila</span></footer>
<script src="auth.js"></script>
</body>
</html>