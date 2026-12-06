<?php
// Program 5: Associative Array at Foreach Loop

$info = array(
    "Name" => "Ezekiel A. Flores",
    "Age" => 17,
    "Course" => "BSIT",
    "Year" => "2nd Year",
    "School" => "CARD-MRI Development Institute",
    "Address" => "San Isidro, San Pablo City, Laguna"
);

$subjects = array("RDL 2", "PHP Programming", "DBMS", "SQL", "EAPP");
?>

<!DOCTYPE html>

<html>

<body style="

    font-family:Arial; 
    background:#f0fdf4; 
    text-align:center;  
    padding:30px;
    
">

<div style="

    background:#fff; 
    padding:25px; 
    width:360px; 
    margin:auto; 
    border-radius:12px; 
    border:1px solid #ddd; 
    text-align:left;
    
">

<h2 style="text-align:center;">My Profile</h2>
<p style="text-align:center;">Gamit ang Associative Array at Foreach Loop</p>

<hr>

<?php

// Foreach para sa associative array
    foreach ($info as $label => $value) {

        echo "<p><b>$label:</b> $value</p>";
        
    }

?>

<hr>
<h3 style="text-align:center;">My Subjects</h3>

<ul>

<?php
// Foreach para sa normal array
    foreach ($subjects as $sub) {

        echo "<li>$sub</li>";

    }

?>

</ul>

<p style="text-align:center; font-size:12px; color:#888;">Total subjects: <?php echo count($subjects); ?></p>

</div>

</body>
</html>