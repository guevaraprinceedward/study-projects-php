<?php
// Program 2: Even or Odd with Restriction
// Bawal ang negative at decimal

$msg = "";
$input_value = "";

if ( isset($_POST['btn']) ) {

    $input_value = $_POST['num'];
    $num = $_POST['num'];

    // Restriction 1: Bawal negative
    if ($num < 0) {
        
        $msg = "Invalid! Bawal ang negative number.";
    
    }

    // Restriction 2: Bawal decimal
    elseif (floor($num) != $num) {

        $msg = "Invalid! Bawal ang decimal. Whole number lang.";

    }

    // Restriction 3: Check kung zero
    elseif ($num == 0) {

        $msg = "0 is Zero. Hindi siya Even o Odd.";

    }

    // Kung pasado, check kung Even or Odd
    elseif ($num % 2 == 0) {

        $msg = "$num is Even.";

    } else {
        
        $msg = "$num is Odd.";
    
    }

}

?>

<!DOCTYPE html>

<html>

<body style="

    font-family:Arial; 
    background:#fefce8; 
    text-align:center; 
    padding:30px;
    
">

<div style="

    background:#fff; 
    padding:25px; 
    width:340px; 
    margin:auto; 
    border-radius:12px; 
    border:1px solid #ddd;
    
">

<h2>Even or Odd Checker</h2>
<p>Enter a whole number only.</p>

    <form method="POST">

    <input type="number" step="any" name="num" placeholder="Enter number" required
    value="<?php echo $input_value; ?>"
    style="padding:10px; width:85%; border-radius:6px; border:1px solid #ccc;"><br><br>

    <button name="btn" style="padding:10px 22px; background:#eab308; border:none; border-radius:6px; cursor:pointer;">Check</button>

    </form>

<p><b><?php echo $msg; ?></b></p>

<p style="font-size:12px; color:#888;">Note: Negative at decimal ay hindi pwede.</p>

</div>

</body>
</html>