<?php
declare(strict_types=1);

function app_config(): array
{
    $config = require __DIR__ . '/db_config.php';
    return [
        'host' => $config['host'] ?? 'localhost',
        'user' => $config['user'] ?? 'root',
        'pass' => $config['pass'] ?? '',
        'name' => $config['name'] ?? 'smartbank_app',
    ];
}

function app_connect(bool $withDb = true): mysqli
{
    $cfg = app_config();
    $dbName = $withDb ? $cfg['name'] : '';
    $conn = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $dbName);
    if ($conn->connect_error) {
        throw new RuntimeException('Database connection failed: ' . $conn->connect_error);
    }
    $conn->set_charset('utf8mb4');
    return $conn;
}

function app_column_exists(mysqli $conn, string $table, string $column): bool
{
    $stmt = $conn->prepare(
        'SELECT COUNT(*) AS c FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return ((int) ($row['c'] ?? 0)) > 0;
}

function app_migrate_schema(mysqli $conn): void
{
    if (!app_column_exists($conn, 'users', 'full_name') && app_column_exists($conn, 'users', 'first_name')) {
        $conn->query(
            "ALTER TABLE users ADD COLUMN full_name VARCHAR(120) NOT NULL DEFAULT '' AFTER account_no"
        );
        $conn->query(
            "UPDATE users SET full_name = TRIM(CONCAT(first_name, ' ', last_name)) WHERE full_name = ''"
        );
    }

    if (!app_column_exists($conn, 'transfers', 'recipient_account')) {
        $conn->query(
            "ALTER TABLE transfers ADD COLUMN recipient_account VARCHAR(20) NOT NULL DEFAULT '' AFTER sender_account"
        );
    }
}

function app_get_user_by_account(mysqli $conn, string $accountNo): ?array
{
    $stmt = $conn->prepare('SELECT * FROM users WHERE account_no = ? LIMIT 1');
    $stmt->bind_param('s', $accountNo);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ?: null;
}

function app_get_balance(mysqli $conn, string $accountNo): float
{
    $stmt = $conn->prepare('SELECT balance FROM users WHERE account_no = ? LIMIT 1');
    $stmt->bind_param('s', $accountNo);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? (float) $row['balance'] : 0.0;
}

function app_adjust_balance(mysqli $conn, string $accountNo, float $delta): float
{
    $stmt = $conn->prepare('UPDATE users SET balance = balance + ? WHERE account_no = ?');
    $stmt->bind_param('ds', $delta, $accountNo);
    $stmt->execute();
    return app_get_balance($conn, $accountNo);
}

function app_record_txn(
    mysqli $conn,
    string $accountNo,
    string $txnType,
    float $amount,
    string $description,
    string $counterpartyName = '',
    string $counterpartyAccount = '',
    string $refNo = ''
): void {
    $stmt = $conn->prepare(
        'INSERT INTO account_transactions (account_no, txn_type, amount, description, counterparty_name, counterparty_account, ref_no)
         VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->bind_param('ssdssss', $accountNo, $txnType, $amount, $description, $counterpartyName, $counterpartyAccount, $refNo);
    $stmt->execute();
}

function app_init_schema(mysqli $conn): void
{
    $queries = [
        "CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            account_no VARCHAR(20) UNIQUE NOT NULL,
            first_name VARCHAR(100) NOT NULL,
            last_name VARCHAR(100) NOT NULL,
            full_name VARCHAR(120) NOT NULL DEFAULT '',
            email VARCHAR(150) UNIQUE NOT NULL,
            mobile VARCHAR(20) UNIQUE NOT NULL,
            address VARCHAR(255) NOT NULL DEFAULT '',
            account_type VARCHAR(50) NOT NULL DEFAULT 'Savings Account',
            password_hash VARCHAR(255) NOT NULL,
            mpin_hash VARCHAR(255) NOT NULL DEFAULT '',
            balance DECIMAL(14,2) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS account_transactions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            account_no VARCHAR(20) NOT NULL,
            txn_type ENUM('credit','debit') NOT NULL,
            amount DECIMAL(14,2) NOT NULL,
            description VARCHAR(255) NOT NULL,
            counterparty_name VARCHAR(120) NOT NULL DEFAULT '',
            counterparty_account VARCHAR(20) NOT NULL DEFAULT '',
            ref_no VARCHAR(40) NOT NULL DEFAULT '',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_account_created (account_no, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS transfers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            sender_account VARCHAR(20) NOT NULL,
            recipient_account VARCHAR(20) NOT NULL DEFAULT '',
            recipient_name VARCHAR(120) NOT NULL,
            recipient_bank VARCHAR(120) NOT NULL,
            mode VARCHAR(30) NOT NULL DEFAULT 'bank',
            amount DECIMAL(14,2) NOT NULL,
            fee DECIMAL(14,2) NOT NULL DEFAULT 0,
            vat DECIMAL(14,2) NOT NULL DEFAULT 0,
            total_debit DECIMAL(14,2) NOT NULL DEFAULT 0,
            purpose VARCHAR(120) NOT NULL DEFAULT '',
            remarks VARCHAR(255) DEFAULT '',
            ref_no VARCHAR(40) UNIQUE NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS loan_applications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            account_no VARCHAR(20) NOT NULL,
            loan_type VARCHAR(40) NOT NULL,
            amount DECIMAL(14,2) NOT NULL,
            annual_rate DECIMAL(8,2) NOT NULL,
            tenure_months INT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS support_tickets (
            id INT AUTO_INCREMENT PRIMARY KEY,
            account_no VARCHAR(20) NOT NULL,
            subject VARCHAR(150) NOT NULL,
            message TEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'open',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];

    foreach ($queries as $sql) {
        if (!$conn->query($sql)) {
            throw new RuntimeException('Schema creation failed: ' . $conn->error);
        }
    }

    app_migrate_schema($conn);
}

function app_split_name(string $fullName): array
{
    $fullName = trim(preg_replace('/\s+/', ' ', $fullName));
    if ($fullName === '') {
        return ['', ''];
    }
    $parts = explode(' ', $fullName, 2);
    return [$parts[0], $parts[1] ?? ''];
}

function app_display_name(array $user): string
{
    if (!empty($user['full_name'])) {
        return trim((string) $user['full_name']);
    }
    return trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
}
