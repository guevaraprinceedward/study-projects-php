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
<meta name="theme-color" content="#090908">
<title>Register — SIPPERÉ Café</title>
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
   <a href="log-in.php">Sign in</a>
   <a href="register.php" aria-current="page">Register</a>
  </nav>
  <h1>Take a seat.</h1>
  <p class="sub">Create your account to order and reserve.</p>
  <?php if ($error !== ''): ?><div class="alert" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>
  <form method="POST" id="auth">
     <div class="field">
      <label for="username">Username</label>
      <div class="control"><input type="text" id="username" name="username" value="<?= htmlspecialchars($_POST['username'] ?? '') ?>" required autocomplete="username" autocapitalize="none" spellcheck="false" aria-describedby="userHint"></div>
      <p class="hint" id="userHint" aria-live="polite">At least 3 characters.</p>
     </div>
     <div class="pair">
     <div class="field">
      <label for="password">Password</label>
      <div class="control"><input type="password" id="password" name="password" required autocomplete="new-password" aria-describedby="passHint"><button type="button" class="show" aria-controls="password" aria-label="Show password" aria-pressed="false">Show</button></div>
      <p class="hint" id="passHint" aria-live="polite">At least 6 characters.</p>
     </div>
     <div class="field">
      <label for="confirm">Confirm password</label>
      <div class="control"><input type="password" id="confirm" name="confirm" required autocomplete="new-password" aria-describedby="matchHint"><button type="button" class="show" aria-controls="confirm" aria-label="Show confirm password" aria-pressed="false">Show</button></div>
      <p class="hint" id="matchHint" aria-live="polite">Type the same password again.</p>
     </div>
     </div>
     <p class="hint caps" id="caps" role="status"></p>
     <button type="submit" class="submit">Create account</button>
  </form>
  <p class="switch">Already a guest? <a href="log-in.php">Sign in</a></p>
 </main>
<?php include 'auth-sides.php'; ?>
</div>

<footer class="bottom"><span>&copy; <?= date('Y') ?> SIPPERÉ Café</span><span>Laguna &middot; Manila</span></footer>
<script src="auth.js"></script>
</body>
</html>