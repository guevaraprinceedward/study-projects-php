<?php
// Program 4: Factorial using Function
// Halimbawa: 5! = 5 x 4 x 3 x 2 x 1 = 120

function getFactorial($x) {
    $total = 1;
    // Loop pababa mula sa number hanggang 1
    for ($a = $x; $a >= 1; $a--) {
        $total = $total * $a;
    }
    return $total;
}

$ans = "";
$explain = "";
$n_input = "";

if (isset($_POST['btn'])) {
    $n = $_POST['num'];
    $n_input = $n;
    $result = getFactorial($n);
    $ans = "Factorial of $n is $result";
    $explain = "Ibig sabihin, $n! = $result";
}
?>

<!DOCTYPE html>

<html>

<body style="

    font-family:Arial; 
    background:#fdf2f8; 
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

<h2>Factorial Calculator</h2>
<p>Enter a number para makuha ang factorial niya.</p>

<form method="POST">

<input type="number" name="num" placeholder="Enter number" required
value="<?php echo $n_input; ?>"
style="padding:10px; width:85%; border-radius:6px; border:1px solid #ccc;"><br><br>

<button name="btn" style="padding:10px 22px; background:#ec4899; color:white; border:none; border-radius:6px;">Compute</button>

</form>

<p><b><?php echo $ans; ?></b></p>
<p style="color:#666;"><?php echo $explain; ?></p>

</div>

</body>
</html>