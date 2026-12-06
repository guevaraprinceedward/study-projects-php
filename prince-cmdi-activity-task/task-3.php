<?php

    // Exercise 3: Multiplication Table Generator.
    $rows = ""; 
    $title = "";

    // Check kung may na-click na button.
    if ( isset($_POST['btn']) ) {

        $n = $_POST['num'];
        $title = "Table of $n";

        // Loop mula na 1 hanggang 10 para makuha ang multiplication table ng number na $n.
        for ($i=1; $i<=10; $i++) {
            
            $rows .= "<div style='
            
                display:flex; 
                justify-content:space-between; 
                padding:10px 12px; 
                background:#f8fafc; 
                border:1px solid #e2e8f0; 
                border-radius:10px; 
                margin-bottom:6px;'
                
            > <span>$n x $i</span><b>"
            
            .($n*$i)."</b></div>";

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

<h2 style="margin:0;">Multiplication Table</h2>
<p style="color:#64748b;">Generate table in seconds</p>

<form method="POST">

<input type="number" 
       name="num" 
       placeholder="Ex: 5" 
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
            
">Generate</button>

</form>

<?php 

    // Check kung may na-click na button at kung may laman ang variable na $title.
    if($title) 
    
        echo "<h3 style='margin-top:18px;'>$title</h3>"; 
        
?>

<?php echo $rows; ?>

</div>
</body>