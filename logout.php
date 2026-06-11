<?php
session_start();

/* Remove all session variables */
$_SESSION = [];

/* Destroy session */
session_destroy();

/* Prevent cached pages after logout */
header("Cache-Control: no-cache, no-store, must-revalidate");
header("Pragma: no-cache");
header("Expires: 0");

/* Back to login */
header("Location: login.php");
exit();
?>