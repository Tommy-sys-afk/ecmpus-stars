<?php

$host = "localhost";
$user = "root";
$password = "";
$dbname = "elearning_ecampus2013";

$conn = new mysqli($host, $user, $password, $dbname);

if($conn->connect_error){
    die("Connection failed: " . $conn->connect_error);
}

?>