<?php
declare(strict_types=1);
session_start();
require_once __DIR__ . "/db.php";

header("Content-Type: application/json");

function json_out(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

try {
    $db = get_db();
    ensure_tables($db);
} catch (Throwable $e) {
    json_out(["ok" => false, "error" => $e->getMessage()], 500);
}

$action = $_GET["action"] ?? "";
$input = json_decode(file_get_contents("php://input"), true) ?: [];

if ($action === "register") {
    $required = ["firstName", "lastName", "email", "mobile", "address", "accountType", "password", "mpin", "deposit"];
    foreach ($required as $f) {
        if (!isset($input[$f]) || trim((string)$input[$f]) === "") {
            json_out(["ok" => false, "error" => "Missing field: $f"], 422);
        }
    }
    $accountNo = "98" . random_int(10000000, 99999999);
    $stmt = $db->prepare("INSERT INTO users(account_no,first_name,last_name,email,mobile,address,account_type,password_hash,mpin_hash,balance) VALUES(?,?,?,?,?,?,?,?,?,?)");
    if (!$stmt) {
        json_out(["ok" => false, "error" => "Prepare failed: " . $db->error], 500);
    }
    $pw = password_hash((string)$input["password"], PASSWORD_DEFAULT);
    $mp = password_hash((string)$input["mpin"], PASSWORD_DEFAULT);
    $balance = (float)$input["deposit"];
    $stmt->bind_param(
        "sssssssssd",
        $accountNo,
        $input["firstName"],
        $input["lastName"],
        $input["email"],
        $input["mobile"],
        $input["address"],
        $input["accountType"],
        $pw,
        $mp,
        $balance
    );
    if (!$stmt->execute()) {
        json_out(["ok" => false, "error" => "Registration failed: " . $stmt->error], 400);
    }
    json_out(["ok" => true, "accountNo" => $accountNo]);
}

if ($action === "login") {
    $user = trim((string)($input["username"] ?? ""));
    $pass = trim((string)($input["password"] ?? ""));
    if ($user === "" || $pass === "") {
        json_out(["ok" => false, "error" => "Username and password are required"], 422);
    }
    $stmt = $db->prepare("SELECT account_no, first_name, last_name, password_hash, mpin_hash FROM users WHERE account_no=? OR mobile=? OR email=? LIMIT 1");
    if (!$stmt) {
        json_out(["ok" => false, "error" => "Prepare failed: " . $db->error], 500);
    }
    $stmt->bind_param("sss", $user, $user, $user);
    $stmt->execute();
    $res = $stmt->get_result()->fetch_assoc();
    if (!$res) {
        json_out(["ok" => false, "error" => "Account not found"], 404);
    }
    $valid = password_verify($pass, $res["password_hash"]) || password_verify($pass, $res["mpin_hash"]);
    if (!$valid) {
        json_out(["ok" => false, "error" => "Invalid password/MPIN"], 401);
    }
    $_SESSION["account_no"] = $res["account_no"];
    $_SESSION["user_name"] = trim($res["first_name"] . " " . $res["last_name"]);
    json_out(["ok" => true, "accountNo" => $res["account_no"], "name" => $_SESSION["user_name"]]);
}

if ($action === "me") {
    if (!isset($_SESSION["account_no"])) {
        json_out(["ok" => false, "error" => "Not logged in"], 401);
    }
    $accountNo = $_SESSION["account_no"];
    $stmt = $db->prepare("SELECT account_no, first_name, last_name, balance FROM users WHERE account_no=?");
    $stmt->bind_param("s", $accountNo);
    $stmt->execute();
    $u = $stmt->get_result()->fetch_assoc();
    json_out(["ok" => true, "user" => $u]);
}

if ($action === "transfer") {
    if (!isset($_SESSION["account_no"])) {
        json_out(["ok" => false, "error" => "Please login first"], 401);
    }
    $amount = (float)($input["amount"] ?? 0);
    $fee = (float)($input["fee"] ?? 0);
    $vat = (float)($input["vat"] ?? 0);
    $total = $amount + $fee + $vat;
    if ($amount <= 0) {
        json_out(["ok" => false, "error" => "Invalid amount"], 422);
    }
    $sender = $_SESSION["account_no"];
    $rName = trim((string)($input["recipientName"] ?? "Unknown"));
    $rBank = trim((string)($input["recipientBank"] ?? "N/A"));
    $mode = trim((string)($input["mode"] ?? "bank"));
    $purpose = trim((string)($input["purpose"] ?? "Personal Transfer"));
    $remarks = trim((string)($input["remarks"] ?? ""));

    $stmt = $db->prepare("SELECT balance FROM users WHERE account_no=?");
    if (!$stmt) {
        json_out(["ok" => false, "error" => "Prepare failed: " . $db->error], 500);
    }
    $stmt->bind_param("s", $sender);
    $stmt->execute();
    $u = $stmt->get_result()->fetch_assoc();
    if (!$u || (float)$u["balance"] < $total) {
        json_out(["ok" => false, "error" => "Insufficient balance"], 400);
    }

    $db->begin_transaction();
    try {
        $upd = $db->prepare("UPDATE users SET balance=balance-? WHERE account_no=?");
        if (!$upd) {
            throw new RuntimeException("Prepare update failed: " . $db->error);
        }
        $upd->bind_param("ds", $total, $sender);
        $upd->execute();

        $ref = "SB" . date("YmdHis") . random_int(100, 999);
        $ins = $db->prepare("INSERT INTO transfers(sender_account,recipient_name,recipient_bank,mode,amount,fee,vat,total_debit,purpose,remarks,ref_no) VALUES(?,?,?,?,?,?,?,?,?,?,?)");
        if (!$ins) {
            throw new RuntimeException("Prepare transfer failed: " . $db->error);
        }
        $ins->bind_param("ssssddddsss", $sender, $rName, $rBank, $mode, $amount, $fee, $vat, $total, $purpose, $remarks, $ref);
        if (!$ins->execute()) {
            throw new RuntimeException("Transfer insert failed: " . $ins->error);
        }
        $db->commit();
        json_out(["ok" => true, "refNo" => $ref]);
    } catch (Throwable $e) {
        $db->rollback();
        json_out(["ok" => false, "error" => "Transfer failed: " . $e->getMessage()], 500);
    }
}

if ($action === "loan_apply") {
    if (!isset($_SESSION["account_no"])) {
        json_out(["ok" => false, "error" => "Please login first"], 401);
    }
    $loanType = trim((string)($input["loanType"] ?? "general"));
    $amount = (float)($input["amount"] ?? 0);
    $rate = (float)($input["annualRate"] ?? 0);
    $tenure = (int)($input["tenureMonths"] ?? 0);
    if ($amount <= 0 || $rate <= 0 || $tenure <= 0) {
        json_out(["ok" => false, "error" => "Invalid loan details"], 422);
    }
    $acc = $_SESSION["account_no"];
    $stmt = $db->prepare("INSERT INTO loan_applications(account_no,loan_type,amount,annual_rate,tenure_months) VALUES(?,?,?,?,?)");
    $stmt->bind_param("ssddi", $acc, $loanType, $amount, $rate, $tenure);
    if (!$stmt->execute()) {
        json_out(["ok" => false, "error" => "Could not submit loan application"], 500);
    }
    json_out(["ok" => true]);
}

if ($action === "support") {
    if (!isset($_SESSION["account_no"])) {
        json_out(["ok" => false, "error" => "Please login first"], 401);
    }
    $subject = trim((string)($input["subject"] ?? ""));
    $message = trim((string)($input["message"] ?? ""));
    if ($subject === "" || $message === "") {
        json_out(["ok" => false, "error" => "Subject and message are required"], 422);
    }
    $acc = $_SESSION["account_no"];
    $stmt = $db->prepare("INSERT INTO support_tickets(account_no,subject,message) VALUES(?,?,?)");
    $stmt->bind_param("sss", $acc, $subject, $message);
    $stmt->execute();
    json_out(["ok" => true]);
}

if ($action === "statements") {
    if (!isset($_SESSION["account_no"])) {
        json_out(["ok" => false, "error" => "Please login first"], 401);
    }
    $acc = $_SESSION["account_no"];
    $stmt = $db->prepare("SELECT recipient_name, recipient_bank, amount, total_debit, ref_no, created_at, mode FROM transfers WHERE sender_account=? ORDER BY id DESC LIMIT 20");
    $stmt->bind_param("s", $acc);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    json_out(["ok" => true, "items" => $rows]);
}

if ($action === "analytics") {
    if (!isset($_SESSION["account_no"])) {
        json_out(["ok" => false, "error" => "Please login first"], 401);
    }
    $acc = $_SESSION["account_no"];
    $sum = $db->prepare("SELECT COALESCE(SUM(total_debit),0) as total_out, COUNT(*) as tx_count FROM transfers WHERE sender_account=?");
    $sum->bind_param("s", $acc);
    $sum->execute();
    $a = $sum->get_result()->fetch_assoc();
    $modeQ = $db->prepare("SELECT mode, COUNT(*) as c FROM transfers WHERE sender_account=? GROUP BY mode");
    $modeQ->bind_param("s", $acc);
    $modeQ->execute();
    $modes = $modeQ->get_result()->fetch_all(MYSQLI_ASSOC);
    json_out(["ok" => true, "summary" => $a, "modes" => $modes]);
}

if ($action === "logout") {
    session_destroy();
    json_out(["ok" => true]);
}

json_out(["ok" => false, "error" => "Unknown action"], 404);

