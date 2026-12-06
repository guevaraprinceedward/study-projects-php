<?php

    // Exercise 2: Even or Odd with Restrictions ( Negative and Decimal numbers are not allowed on this field ).
    $msg = ""; 
    $bg = "";

    // Check kung may na-click na button.
    if ( isset($_POST['btn']) ) {

        $num = $_POST['num'];

        // Restriction 1: Bawal ang mismong negative number
        if ($num < 0) { 
            
            $msg = "Invalid: Negative number is not allowed"; 
            $bg = "#fef2f2"; 
            
        }

        // Restriction 2: Bawal ang mismong decimal number
        elseif ( floor($num) != $num ) { 
            
            $msg = "Invalid: Decimal is not allowed"; 
            $bg = "#fef2f2"; 
            
        }

        // Restriction 3: Check kung 0
        elseif ($num % 2 == 0) { 
            
            $msg = "$num is Even"; 
            $bg = "#f0fdf4"; 
            
        }

        // Kung passed lahat ng restrictions, check kung Odd or Even
        else { 
            
            $msg = "$num is Odd"; $bg = "#eff6ff"; 
            
        }

    }

?>

<body style="

    margin:0; 
    font-family:Arial; 
    background:#f1f5f9; 
    display:flex; 
    align-items:center; 
    justify-content:center; 
    min-height:100vh; 
    padding:20px;
    
">

<div style="

    background:white; 
    width:100%; 
    max-width:360px; 
    padding:28px; 
    border-radius:20px; 
    box-shadow:0 10px 30px rgba(0,0,0,0.08); 
    text-align:center;
    
">

<h2 style="margin:0;">Even or Odd</h2>
<p style="color:#64748b;">Enter a whole number only</p>

<form method="POST">

<input type="number" 
       step="any" 
       name="num" 
       placeholder="Enter number" 
       required style="
       
        width:100%; 
        padding:13px; 
        border-radius:12px; 
        border:1.5px solid #e2e8f0; 
        box-sizing:border-box; 
        outline:none;
        
">

<button name="btn" 
        style="
        
            width:100%; 
            margin-top:12px; 
            padding:13px; 
            background:#111827; 
            color:white; 
            border:none; 
            border-radius:12px; 
            font-weight:bold; 
            cursor:pointer;">
            
        Check
            
</button>

</form>

<?php 

    // Check kung may na-click na button at kung may laman ang variable na $msg.
    if($msg) 
    
        echo "<div style='margin-top:14px; background:$bg; padding:12px; border-radius:12px; font-weight:bold;'>$msg</div>"; 
        
?>

</div>
</body>