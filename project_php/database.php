<?php

    $db_server = "";
    $db_user = "root";
    $db_pass = "";
    $db_name = "project_php_db";

    try {

    $conn = mysqli_connect (
        
        $db_server, 
        $db_user, 
        $db_pass, 
        $db_name
        
    );

    } catch (mysqli_sql_exception) {
    
        echo "Could not connect! <br>";
    }

    if ($conn) {

        echo "You are connected! <br>";

    }

?>