<?php

// Program 1: Hello World and Variables
// Dito natin matututunan kung paano gumawa at gumamit ng variables

    $name = "Ezekiel Andranda Flores";
    $age = 17;
    $course = "BSIT";
    $year = "2nd Year";
    $school = "CARD-MRI Development Institute";
    $hobby = "Coding, Reading, and Playing Mobile Legends";

?>

<!DOCTYPE html>
<html>
    
<head>
    
    <title>Program 1 - Variables</title>

</head>

<body style="font-family:Arial; background:#f9fafb; text-align:center; padding:30px;">

<div style="

    background:#fff; 
    padding:25px; 
    width:340px; margin:auto; 
    border-radius:12px; 
    border:1px solid #ddd;
    
">

<h2>Greetings Students!</h2>

<p>Welcome to my first PHP program.</p>

<hr>

<p><b>Name:</b> <?php echo $name; ?></p>
<p><b>Age:</b> <?php echo $age; ?> years old</p>
<p><b>Course:</b> <?php echo $course; ?></p>
<p><b>Year:</b> <?php echo $year; ?></p>
<p><b>School:</b> <?php echo $school; ?></p>
<p><b>Hobby:</b> <?php echo $hobby; ?></p>

<hr>

<p>Hello, my name is <?php echo "$name"; ?> and I am studying <?php echo $course; ?>.</p>

</div>

</body>
</html>