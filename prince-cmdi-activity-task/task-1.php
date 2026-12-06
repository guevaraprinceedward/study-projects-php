<?php

    // Exercise 1: Displaying Information with Variables.

    // Variable Declaration.
    $firstname = "Prince Edward";
    $middlename = "Mendoza";
    $lastname = "Guevara";
    $inc = "Inc.";
    $age = 17;
    $course = "BSIT / Bachelor of Science in Information Technology";
    $year = "2nd Year";
    $school = "CARD-MRI Development Institute";

?>

<!DOCTYPE html>
<html>
<body style="
    
    margin:0; font-family:Arial; 
    background:#f1f5f9; 
    display:flex; 
    align-items:center; 
    justify-content:center;
     min-height:100vh; padding:20px;
     
">

    <div style="

        background:white; 
        width:100%; 
        max-width:380px; 
        padding:28px; 
        border-radius:20px; 
        box-shadow:0 10px 30px rgba(0,0,0,0.08);
        
    ">

    <h1 style="margin:0; font-size:26px; font-weight:700; text-align:center;">Greetings Cmdian's!</h1>
    <p style="color:#64748b; margin:8px 0 0; text-align:center;">This is my first test of PHP program!</p>

    <div style="
        
        margin-top:20px; 
        background:#f8fafc; 
        padding:16px; 
        border-radius:14px; 
        border:1px solid #e2e8f0;
        
    ">

    <!-- Displaying the information while using the variables declared above. -->
    <p style="margin:6px 0;"><b>Name:</b> <?php echo $lastname . ", " . $firstname . " " . $middlename; ?></p>
    <p style="margin:6px 0;"><b>School:</b> <?php echo $school . " " . $inc; ?></p>
    <p style="margin:6px 0;"><b>Age:</b> <?php echo $age; ?></p>
    <p style="margin:6px 0;"><b>Course:</b> <?php echo $course; ?></p>
    <p style="margin:6px 0;"><b>Year:</b> <?php echo $year; ?></p>

</div>

</div>

</body>
</html> 