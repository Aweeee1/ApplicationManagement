<?php

require_once __DIR__ . '/config.php';

function db(): PDO
{
    static $pdo = null;

    // Reuse existing database connection
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    // SQL Server connection
    $server = DB_HOST;
    $database = DB_NAME;
    $username = DB_USER;
    $password = DB_PASS;

    $dsn = "sqlsrv:Server=$server;Database=$database;Encrypt=yes;TrustServerCertificate=yes";

    try {

        $pdo = new PDO(
            $dsn,
            $username,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false
            ]
        );

        return $pdo;

    } catch (PDOException $e) {

        error_log("MSSQL Database Error: " . $e->getMessage());

        throw new RuntimeException(
            "Unable to connect to the SQL Server database.",
            0,
            $e
        );
    }
}