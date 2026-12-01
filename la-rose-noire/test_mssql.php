<?php

$server = "10.2.0.167";
$database = "LRNPH_OJT";
$username = "lrnph_ojt";
$password = "Trainee@2026";

try {

    $conn = new PDO(
        "sqlsrv:Server=$server;Database=$database;Encrypt=yes;TrustServerCertificate=yes",
        $username,
        $password
    );

    $conn->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    echo "MSSQL CONNECTION SUCCESSFUL!<br>";

    echo "Database: " . $conn->query("SELECT DB_NAME()")->fetchColumn();

    echo "<br>Login: " . $conn->query("SELECT SUSER_SNAME()")->fetchColumn();

} catch (PDOException $e) {

    echo "ERROR: " . $e->getMessage();

}