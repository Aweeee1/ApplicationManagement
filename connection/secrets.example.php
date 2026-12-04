<?php
// Template for connection/secrets.php (the private settings file).
// 1. Copy this file to connection/secrets.php on each computer or server that runs the system.
// 2. Fill in the values below. connection/secrets.php is listed in .gitignore, so it never goes to GitHub.

// ---- Database (SQL Server) ----
const DB_HOST = 'your-sql-server';  // server name or IP address
const DB_NAME = 'your_database';    // database name
const DB_USER = 'your_sql_login';
const DB_PASS = 'your_sql_password';

// ---- Applicant secret key ----
// A random 64-character hex value. Make one in PowerShell:
//   -join ((1..32) | ForEach-Object { '{0:x2}' -f (Get-Random -Maximum 256) })
// Use the SAME value on every copy that shares one database, and never change it once keys are stored:
// keys saved with an old value can no longer be read.
const SECRET_ENC_KEY = 'paste-64-hex-characters-here';
