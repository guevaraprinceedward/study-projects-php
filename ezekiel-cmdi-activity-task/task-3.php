<?php
// Program 3: Multiplication Table using Loop
$out = "";
$title = "";
$num_input = "";

if (isset($_POST['btn'])) {
    $n = $_POST['num'];
    $num_input = $n;
    $title = "Multiplication Table of $n";

    $i = 1;
    // While loop from 1 to 10
    while ($i <= 10) {
        $answer = $n * $i;
        $out .= "$n x $i = $answer <br>";
        $i++;
    }
    $out .= "<br>Done! Yan ang table ng $n.";
}
?>

<!DOCTYPE html>
<html>
<body style="font-family:Arial; background:#eff6ff; text-align:center; padding:30px;">
<div style="background:#fff; padding:25px; width:340px; margin:auto; border-radius:12px; border:1px solid #ddd;">
<h2>Multiplication Table</h2>
<p>Type any number para makita ang table niya.</p>
<form method="POST">
<input type="number" name="num" placeholder="Enter number" required
value="<?php echo $num_input; ?>"
style="padding:10px; width:85%; border-radius:6px; border:1px solid #ccc;"><br><br>
<button name="btn" style="padding:10px 22px; background:#3b82f6; color:white; border:none; border-radius:6px;">Show Table</button>
</form>
<h3><?php echo $title; ?></h3>
<p><?php echo $out; ?></p>
</div>
</body>
</html>