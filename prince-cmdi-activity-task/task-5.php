<?php

    // Exercise 5: Displaying Information with Associative Array and Foreach Loop.

    // Associative Array Data's
    $info = [
        
        "Name"=>"Guevara, Prince Edward M.",
        "Age"=>17,
        "Course"=>"BSIT",
        "School"=>"CARD-MRI Development Institute"
        
    ];

    $subs = [
        
        "PHP",
        "Database Management System (DBMS)",
        "SQL",
        "EAPP ( English for Academic and Professional Purposes )",
        "RDL 2 ( Research Daily Life 2 )"

    ];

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
    max-width:380px; 
    padding:28px; 
    border-radius:20px; 
    box-shadow:0 10px 30px rgba(0,0,0,0.08);
    
">

<h2 style="margin:0; text-align:center;">My Student Profile!</h2>
<p style="color:#64748b; text-align:center;">While using Associative Array</p>

<?php 

    // Looping through the associative array while using foreach loop to display the data's in the array.
    foreach($info as $k=>$v) { 
        
        echo "<div style='
        
            display:flex; 
            justify-content:space-between; 
            padding:11px 0; 
            border-bottom:1px solid #f1f5f9;
            
        '>
        
        <span style='color:#64748b;'>$k</span><b>$v</b></div>"; 
        
    } 
    
?>

<h3 style="margin-top:18px;">Subjects</h3>

<?php 

    // Looping through the subjects array while using foreach loop to display the data's in the array.
    foreach($subs as $s) { 
    
        echo "<span style='
        
            display:inline-block; 
            background:#f1f5f9; 
            border:1px solid #e2e8f0; 
            padding:7px 12px; 
            border-radius:20px; 
            margin:4px 4px 0 0; 
            font-size:13px; 
            font-weight:bold;'>$s</span>"; 
        
    } 
    
?>

</div>
</body>