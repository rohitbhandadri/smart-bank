<?php
declare(strict_types=1);

function get_db(): mysqli
{
    $configFile = __DIR__ . DIRECTORY_SEPARATOR . "db_config.php";
    if (!file_exists($configFile)) {
        throw new RuntimeException("Database is not configured. Open setup.php first.");
    }

    $cfg = require $configFile;
    $host = $cfg["host"] ?? "localhost";
    $user = $cfg["user"] ?? "root";
    $pass = $cfg["pass"] ?? "";
    $name = $cfg["name"] ?? "";

    if ($name === "") {
        throw new RuntimeException("Database name is missing in config.");
    }

    $db = @new mysqli($host, $user, $pass, $name);
    if ($db->connect_error) {
        throw new RuntimeException("Database connection failed: " . $db->connect_error);
    }
    $db->set_charset("utf8mb4");
    return $db;
}

function ensure_tables(mysqli $db): void
{
    $sql = [];
    $sql[] = "CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        account_no VARCHAR(20) UNIQUE NOT NULL,
        first_name VARCHAR(100) NOT NULL,
        last_name VARCHAR(100) NOT NULL,
        email VARCHAR(150) UNIQUE NOT NULL,
        mobile VARCHAR(20) UNIQUE NOT NULL,
        address VARCHAR(255) NOT NULL,
        account_type VARCHAR(50) NOT NULL,
        password_hash VARCHAR(255) NOT NULL,
        mpin_hash VARCHAR(255) NOT NULL,
        balance DECIMAL(14,2) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    $sql[] = "CREATE TABLE IF NOT EXISTS transfers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        sender_account VARCHAR(20) NOT NULL,
        recipient_name VARCHAR(120) NOT NULL,
        recipient_bank VARCHAR(120) NOT NULL,
        mode VARCHAR(30) NOT NULL,
        amount DECIMAL(14,2) NOT NULL,
        fee DECIMAL(14,2) NOT NULL DEFAULT 0,
        vat DECIMAL(14,2) NOT NULL DEFAULT 0,
        total_debit DECIMAL(14,2) NOT NULL,
        purpose VARCHAR(120) NOT NULL,
        remarks VARCHAR(255) DEFAULT '',
        ref_no VARCHAR(40) UNIQUE NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    $sql[] = "CREATE TABLE IF NOT EXISTS loan_applications (
        id INT AUTO_INCREMENT PRIMARY KEY,
        account_no VARCHAR(20) NOT NULL,
        loan_type VARCHAR(40) NOT NULL,
        amount DECIMAL(14,2) NOT NULL,
        annual_rate DECIMAL(8,2) NOT NULL,
        tenure_months INT NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'pending',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    $sql[] = "CREATE TABLE IF NOT EXISTS support_tickets (
        id INT AUTO_INCREMENT PRIMARY KEY,
        account_no VARCHAR(20) NOT NULL,
        subject VARCHAR(150) NOT NULL,
        message TEXT NOT NULL,
        status VARCHAR(20) NOT NULL DEFAULT 'open',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

    foreach ($sql as $query) {
        if (!$db->query($query)) {
            throw new RuntimeException("Schema migration failed: " . $db->error);
        }
    }
}

