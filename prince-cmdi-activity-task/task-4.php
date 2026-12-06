<?php

    // Exercise 4: Factorial Calculator while using PHP Function.
    function factorial($x){ 
        
        // Loop pababa mula sa number na hanggang 1 at i-multiply ang bawa't number sa total variable na $t = total.
        $t=1; 

        
        for($i=$x;$i>=1;$i--) { 
            
            $t*=$i;
            
        } 
        
        return $t; 
    
    }

    // Variable declaration.
    $ans = "";

    // Check kung may na-click na button.
    if ( isset($_POST['btn']) ) {

        $n = $_POST['num'];
        $ans = "Factorial of $n is " . factorial($n);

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

<h2 style="margin:0;">Factorial Calculator</h2>
<p style="color:#64748b;">Using PHP Function</p>

<form method="POST">

<input type="number" 
       name="num" 
       placeholder="Enter number" 
       required style="
       
        width:100%; 
        padding:13px; 
        border-radius:12px; 
        border:1.5px solid #e2e8f0; 
        box-sizing:border-box;
        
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
            
">Calculate</button>

</form>

<?php 

    // Check kung may laman ang variable na $ans = answer at i-display ito sa mismong screen.
    if($ans) 
    
        echo "<div style='
        
            margin-top:14px; 
            background:#f8fafc; 
            border:1px solid #e2e8f0; 
            padding:13px; 
            border-radius:12px; 
            font-weight:bold;
            
        '>$ans</div>"; 
        
?>

</div>
</body>