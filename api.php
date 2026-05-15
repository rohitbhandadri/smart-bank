<?php
declare(strict_types=1);
session_start();
header('Content-Type: application/json');

require_once __DIR__ . '/db.php';

function json_input(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);
    return is_array($data) ? $data : [];
}

function respond(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

function require_account_no(): string
{
    if (empty($_SESSION['account_no'])) {
        respond(['ok' => false, 'message' => 'Please login first.'], 401);
    }
    return (string) $_SESSION['account_no'];
}

function normalize_account(string $value): string
{
    return preg_replace('/\D/', '', trim($value));
}

function fetch_current_user(mysqli $conn, string $accountNo): ?array
{
    $hasFullName = app_column_exists($conn, 'users', 'full_name');
    $cols = $hasFullName
        ? 'account_no, first_name, last_name, full_name, email, mobile, balance, account_type'
        : 'account_no, first_name, last_name, email, mobile, balance, account_type';
    $stmt = $conn->prepare("SELECT {$cols} FROM users WHERE account_no = ? LIMIT 1");
    $stmt->bind_param('s', $accountNo);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    if (!$user) {
        return null;
    }
    $user['name'] = app_display_name($user);
    $user['balance'] = (float) $user['balance'];
    return $user;
}

$action = $_GET['action'] ?? '';

try {
    $conn = app_connect();
    app_init_schema($conn);
    $input = json_input();
    $hasFullName = app_column_exists($conn, 'users', 'full_name');

    if ($action === 'register') {
        $fullName = trim((string) ($input['full_name'] ?? ''));
        $email = trim((string) ($input['email'] ?? ''));
        $mobile = trim((string) ($input['mobile'] ?? ''));
        $password = (string) ($input['password'] ?? '');
        $mpin = trim((string) ($input['mpin'] ?? ''));
        $accountType = trim((string) ($input['account_type'] ?? 'Savings Account'));
        $address = trim((string) ($input['address'] ?? ''));
        $deposit = max(0, (float) ($input['deposit'] ?? 0));

        if ($fullName === '' || $email === '' || $mobile === '' || $password === '') {
            respond(['ok' => false, 'message' => 'Required fields are missing.'], 422);
        }

        [$firstName, $lastName] = app_split_name($fullName);
        $accountNo = '98' . random_int(10000000, 99999999);
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $mpinHash = $mpin !== '' ? password_hash($mpin, PASSWORD_DEFAULT) : '';

        if ($hasFullName) {
            $stmt = $conn->prepare(
                "INSERT INTO users (account_no, first_name, last_name, full_name, email, mobile, address, account_type, password_hash, mpin_hash, balance)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->bind_param(
                'ssssssssssd',
                $accountNo,
                $firstName,
                $lastName,
                $fullName,
                $email,
                $mobile,
                $address,
                $accountType,
                $passwordHash,
                $mpinHash,
                $deposit
            );
        } else {
            $stmt = $conn->prepare(
                "INSERT INTO users (account_no, first_name, last_name, email, mobile, address, account_type, password_hash, mpin_hash, balance)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->bind_param(
                'sssssssssd',
                $accountNo,
                $firstName,
                $lastName,
                $email,
                $mobile,
                $address,
                $accountType,
                $passwordHash,
                $mpinHash,
                $deposit
            );
        }

        if (!$stmt->execute()) {
            respond(['ok' => false, 'message' => 'Registration failed: ' . $stmt->error], 500);
        }

        if ($deposit > 0) {
            app_record_txn(
                $conn,
                $accountNo,
                'credit',
                $deposit,
                'Initial deposit',
                'SmartBank',
                '',
                'REG' . date('YmdHis')
            );
        }

        respond(['ok' => true, 'account_no' => $accountNo]);
    }

    if ($action === 'login') {
        $identifier = trim((string) ($input['identifier'] ?? ''));
        $password = (string) ($input['password'] ?? '');
        if ($identifier === '' || $password === '') {
            respond(['ok' => false, 'message' => 'Login fields are required.'], 422);
        }

        $nameCols = $hasFullName
            ? 'id, account_no, first_name, last_name, full_name, password_hash, mpin_hash, balance'
            : 'id, account_no, first_name, last_name, password_hash, mpin_hash, balance';

        $stmt = $conn->prepare(
            "SELECT {$nameCols} FROM users
             WHERE account_no = ? OR mobile = ? OR email = ? LIMIT 1"
        );
        $stmt->bind_param('sss', $identifier, $identifier, $identifier);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();

        if (!$user) {
            respond(['ok' => false, 'message' => 'User not found. Register first or check your account number.'], 404);
        }

        $ok = password_verify($password, $user['password_hash']);
        if (!$ok && !empty($user['mpin_hash'])) {
            $ok = password_verify($password, $user['mpin_hash']);
        }
        if (!$ok) {
            respond(['ok' => false, 'message' => 'Invalid password or MPIN.'], 401);
        }

        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['account_no'] = $user['account_no'];
        respond([
            'ok' => true,
            'name' => app_display_name($user),
            'account_no' => $user['account_no'],
            'balance' => (float) $user['balance'],
        ]);
    }

    if ($action === 'dashboard') {
        $accountNo = require_account_no();
        $user = fetch_current_user($conn, $accountNo);
        if (!$user) {
            respond(['ok' => false, 'message' => 'User not found.'], 404);
        }

        $stmt = $conn->prepare(
            "SELECT txn_type, amount, description, counterparty_name, counterparty_account, ref_no, created_at
             FROM account_transactions WHERE account_no = ? ORDER BY id DESC LIMIT 15"
        );
        $stmt->bind_param('s', $accountNo);
        $stmt->execute();
        $transactions = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        $stmt = $conn->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN txn_type = 'credit' THEN amount ELSE 0 END), 0) AS income,
                COALESCE(SUM(CASE WHEN txn_type = 'debit' THEN amount ELSE 0 END), 0) AS expenses
             FROM account_transactions
             WHERE account_no = ? AND MONTH(created_at) = MONTH(CURRENT_DATE()) AND YEAR(created_at) = YEAR(CURRENT_DATE())"
        );
        $stmt->bind_param('s', $accountNo);
        $stmt->execute();
        $monthly = $stmt->get_result()->fetch_assoc();

        respond([
            'ok' => true,
            'user' => $user,
            'transactions' => $transactions,
            'monthly_income' => (float) ($monthly['income'] ?? 0),
            'monthly_expenses' => (float) ($monthly['expenses'] ?? 0),
        ]);
    }

    if ($action === 'receive_money') {
        $accountNo = require_account_no();
        $amount = (float) ($input['amount'] ?? 0);
        $senderName = trim((string) ($input['sender_name'] ?? 'External Bank'));
        $senderBank = trim((string) ($input['sender_bank'] ?? 'Wallet / Bank'));
        if ($amount <= 0) {
            respond(['ok' => false, 'message' => 'Enter a valid amount.'], 422);
        }

        $conn->begin_transaction();
        try {
            $ref = 'RCV' . date('Ymd') . random_int(10000, 99999);
            $newBalance = app_adjust_balance($conn, $accountNo, $amount);
            app_record_txn(
                $conn,
                $accountNo,
                'credit',
                $amount,
                'Received from ' . $senderBank,
                $senderName,
                '',
                $ref
            );
            $conn->commit();
            respond([
                'ok' => true,
                'message' => 'Money received successfully.',
                'balance' => $newBalance,
                'reference' => $ref,
            ]);
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    if ($action === 'loan_apply') {
        $accountNo = require_account_no();
        $loanType = trim((string) ($input['loan_type'] ?? 'Personal Loan'));
        $amount = (float) ($input['amount'] ?? 0);
        $rate = (float) ($input['annual_rate'] ?? 0);
        $months = (int) ($input['tenure_months'] ?? 0);
        if ($amount <= 0 || $rate <= 0 || $months <= 0) {
            respond(['ok' => false, 'message' => 'Invalid loan request.'], 422);
        }

        $stmt = $conn->prepare(
            "INSERT INTO loan_applications (account_no, loan_type, amount, annual_rate, tenure_months)
             VALUES (?, ?, ?, ?, ?)"
        );
        $stmt->bind_param('ssddi', $accountNo, $loanType, $amount, $rate, $months);
        $stmt->execute();
        respond(['ok' => true, 'message' => 'Loan application submitted.']);
    }

    if ($action === 'transfer_create') {
        $accountNo = require_account_no();
        $recipientName = trim((string) ($input['recipient_name'] ?? ''));
        $recipientBank = trim((string) ($input['recipient_bank'] ?? ''));
        $recipientAccount = normalize_account((string) ($input['recipient_account'] ?? ''));
        $mode = trim((string) ($input['transfer_type'] ?? 'bank'));
        $amount = (float) ($input['amount'] ?? 0);
        $fee = (float) ($input['fee'] ?? 0);
        $vat = (float) ($input['vat'] ?? 0);
        $purpose = trim((string) ($input['purpose'] ?? ''));
        $remarks = trim((string) ($input['remarks'] ?? ''));

        if ($recipientName === '' || $recipientBank === '' || $amount <= 0) {
            respond(['ok' => false, 'message' => 'Invalid transfer request.'], 422);
        }

        if ($recipientAccount !== '' && $recipientAccount === $accountNo) {
            respond(['ok' => false, 'message' => 'You cannot transfer to your own account.'], 422);
        }

        $totalDebit = $amount + $fee + $vat;
        $balance = app_get_balance($conn, $accountNo);
        if ($balance < $totalDebit) {
            respond([
                'ok' => false,
                'message' => 'Insufficient balance. Available: NPR ' . number_format($balance, 2),
            ], 422);
        }

        $recipientUser = $recipientAccount !== '' ? app_get_user_by_account($conn, $recipientAccount) : null;
        $reference = 'SB' . date('Ymd') . random_int(10000, 99999);
        $senderUser = fetch_current_user($conn, $accountNo);
        $senderName = $senderUser['name'] ?? 'SmartBank User';

        $conn->begin_transaction();
        try {
            $newBalance = app_adjust_balance($conn, $accountNo, -$totalDebit);
            app_record_txn(
                $conn,
                $accountNo,
                'debit',
                $totalDebit,
                'Transfer to ' . $recipientName . ($purpose !== '' ? ' — ' . $purpose : ''),
                $recipientName,
                $recipientAccount,
                $reference
            );

            $stmt = $conn->prepare(
                "INSERT INTO transfers (sender_account, recipient_account, recipient_name, recipient_bank, mode, amount, fee, vat, total_debit, purpose, remarks, ref_no)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->bind_param(
                'sssssddddsss',
                $accountNo,
                $recipientAccount,
                $recipientName,
                $recipientBank,
                $mode,
                $amount,
                $fee,
                $vat,
                $totalDebit,
                $purpose,
                $remarks,
                $reference
            );
            $stmt->execute();

            if ($recipientUser) {
                app_adjust_balance($conn, $recipientAccount, $amount);
                app_record_txn(
                    $conn,
                    $recipientAccount,
                    'credit',
                    $amount,
                    'Received from ' . $senderName,
                    $senderName,
                    $accountNo,
                    $reference
                );
            }

            $conn->commit();
            respond([
                'ok' => true,
                'reference' => $reference,
                'balance' => $newBalance,
                'credited_recipient' => (bool) $recipientUser,
            ]);
        } catch (Throwable $e) {
            $conn->rollback();
            throw $e;
        }
    }

    if ($action === 'support_create') {
        $accountNo = require_account_no();
        $subject = trim((string) ($input['subject'] ?? ''));
        $message = trim((string) ($input['message'] ?? ''));
        if ($subject === '' || $message === '') {
            respond(['ok' => false, 'message' => 'Subject and message are required.'], 422);
        }

        $stmt = $conn->prepare(
            "INSERT INTO support_tickets (account_no, subject, message) VALUES (?, ?, ?)"
        );
        $stmt->bind_param('sss', $accountNo, $subject, $message);
        $stmt->execute();
        respond(['ok' => true, 'message' => 'Support ticket submitted.']);
    }

    if ($action === 'statements') {
        $accountNo = require_account_no();
        $stmt = $conn->prepare(
            "SELECT created_at, txn_type, amount, description, counterparty_name, counterparty_account, ref_no AS reference_no
             FROM account_transactions WHERE account_no = ? ORDER BY id DESC LIMIT 50"
        );
        $stmt->bind_param('s', $accountNo);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        respond(['ok' => true, 'rows' => $rows, 'balance' => app_get_balance($conn, $accountNo)]);
    }

    if ($action === 'analytics') {
        $accountNo = require_account_no();
        $stats = [
            'total_transfer' => 0,
            'total_fees' => 0,
            'loan_count' => 0,
            'ticket_count' => 0,
            'balance' => app_get_balance($conn, $accountNo),
        ];

        $stmt = $conn->prepare(
            'SELECT COALESCE(SUM(amount), 0) AS total_transfer, COALESCE(SUM(fee + vat), 0) AS total_fees
             FROM transfers WHERE sender_account = ?'
        );
        $stmt->bind_param('s', $accountNo);
        $stmt->execute();
        $r = $stmt->get_result()->fetch_assoc();
        if ($r) {
            $stats['total_transfer'] = (float) $r['total_transfer'];
            $stats['total_fees'] = (float) $r['total_fees'];
        }

        $stmt = $conn->prepare('SELECT COUNT(*) AS c FROM loan_applications WHERE account_no = ?');
        $stmt->bind_param('s', $accountNo);
        $stmt->execute();
        $stats['loan_count'] = (int) ($stmt->get_result()->fetch_assoc()['c'] ?? 0);

        $stmt = $conn->prepare('SELECT COUNT(*) AS c FROM support_tickets WHERE account_no = ?');
        $stmt->bind_param('s', $accountNo);
        $stmt->execute();
        $stats['ticket_count'] = (int) ($stmt->get_result()->fetch_assoc()['c'] ?? 0);

        respond(['ok' => true, 'stats' => $stats]);
    }

    respond(['ok' => false, 'message' => 'Unknown action.'], 404);
} catch (Throwable $e) {
    respond(['ok' => false, 'message' => $e->getMessage()], 500);
}
