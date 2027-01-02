<?php

    if (session_status() === PHP_SESSION_NONE) 
        
        session_start();
    
    if (isset($_SESSION["user"])) { 
        
        header("Location: index.php"); 
        
        exit(); 
        
    }

    include 'config.php';

    $error = '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {

        $username = trim($_POST['username'] ?? '');
        $password = trim($_POST['password'] ?? '');
        $confirm  = trim($_POST['confirm'] ?? '');

        if (empty($username) || empty($password) || empty($confirm)) {
            
            $error = 'Punan ang lahat ng fields.';
        
        } elseif (strlen($username) < 3) {
            
            $error = 'Username must be at least 3 characters.';
        
        } elseif (strlen($password) < 6) {
            
            $error = 'Password must be at least 6 characters.';
        
        } elseif ($password !== $confirm) {
            
            $error = 'Passwords do not match.';
        
        } else {
            
            $chk = $conn->prepare("SELECT id FROM users WHERE username = ?");
            $chk->bind_param("s", $username);
            $chk->execute();
            $chk->store_result();
            
            if ($chk->num_rows > 0) {
                
                $error = 'Username already taken. Please choose another.';
            
            } else {
                
                $hashed = password_hash($password, PASSWORD_DEFAULT);
                $ins = $conn->prepare("INSERT INTO users (username, password) VALUES (?, ?)");
                $ins->bind_param("ss", $username, $hashed);
                
                if ($ins->execute()) {
                    
                    session_regenerate_id(true);
                    
                    $_SESSION['user'] = [
                        
                        'id' => $conn->insert_id, 
                        'username' => $username, 
                        'name' => $username
                        
                    ];
                    
                    header("Location: index.php");
                    
                    exit();

                } else {
                    
                    $error = 'Something went wrong. Please try again.';
                
               }
            
           }
        
       }
    
   }

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="theme-color" content="#0a0907">
<title>Register — SIPPERÉ Café</title>
<link rel="icon" href="data:,">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,500;1,400;1,500&family=Jost:wght@300;400;500;600&display=swap" rel="stylesheet">
<link rel="stylesheet" href="auth.css?v=2">
</head>
<body class="register">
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
   <a href="log-in.php">Sign in</a>
   <a href="register.php" aria-current="page">Register</a>
  </nav>
  <div class="head">
   <div>
    <h1>Take a <em>seat.</em></h1>
    <p class="sub">Create your account to order and reserve.</p>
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
      <div class="control"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/></svg><input type="text" id="username" name="username" value="<?= htmlspecialchars($_POST['username'] ?? '') ?>" required autocomplete="username" autocapitalize="none" spellcheck="false" aria-describedby="userHint"></div>
      <p class="hint" id="userHint" aria-live="polite">At least 3 characters.</p>
     </div>
     <div class="pair">
     <div class="field">
      <label for="password">Password</label>
      <div class="control"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="3"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg><input type="password" id="password" name="password" required autocomplete="new-password" aria-describedby="passHint"><button type="button" class="show" aria-controls="password" aria-label="Show password" aria-pressed="false">Show</button></div>
      <p class="hint" id="passHint" aria-live="polite">At least 6 characters.</p>
     </div>
     <div class="field">
      <label for="confirm">Confirm password</label>
      <div class="control"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="m8 12 3 3 5-6"/></svg><input type="password" id="confirm" name="confirm" required autocomplete="new-password" aria-describedby="matchHint"><button type="button" class="show" aria-controls="confirm" aria-label="Show confirm password" aria-pressed="false">Show</button></div>
      <p class="hint" id="matchHint" aria-live="polite">Type the same password again.</p>
     </div>
     </div>
     <div class="strength" id="strength" data-s="0" aria-live="polite"><i></i><i></i><i></i><i></i><span>Strength</span></div>
     <p class="hint caps" id="caps" role="status"></p>
     <button type="submit" class="submit"><span>Create account</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></button>
  </form>
  <p class="switch">Already a guest? <a href="log-in.php">Sign in</a></p>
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