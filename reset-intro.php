<?php
session_start();
$_SESSION['intro_shown'] = false;
header('Location: coffee-landing.php');
exit;
