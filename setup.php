<?php
declare(strict_types=1);
require_once __DIR__ . "/db.php";

$message = "";
$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $host = trim($_POST["host"] ?? "localhost");
    $user = trim($_POST["user"] ?? "root");
    $pass = (string)($_POST["pass"] ?? "");
    $name = trim($_POST["name"] ?? "");

    if ($host === "" || $user === "" || $name === "") {
        $error = "Host, username, and database name are required.";
    } elseif (!preg_match('/^[A-Za-z0-9_]+$/', $name)) {
        $error = "Database name can contain only letters, numbers, and underscore.";
    } else {
        $tmp = @new mysqli($host, $user, $pass);
        if ($tmp->connect_error) {
            $error = "Connection failed: " . $tmp->connect_error;
        } else {
            if (!$tmp->query("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")) {
                $error = "Could not create database: " . $tmp->error;
            } else {
                $config = "<?php\nreturn [\n"
                    . "    'host' => '" . addslashes($host) . "',\n"
                    . "    'user' => '" . addslashes($user) . "',\n"
                    . "    'pass' => '" . addslashes($pass) . "',\n"
                    . "    'name' => '" . addslashes($name) . "',\n"
                    . "];\n";
                file_put_contents(__DIR__ . "/db_config.php", $config);
                $tmp->close();
                try {
                    $db = get_db();
                    ensure_tables($db);
                    $message = "Setup completed. Database and tables are ready.";
                } catch (Throwable $e) {
                    $error = $e->getMessage();
                }
            }
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>SmartBank Setup</title>
  <style>
    body{font-family:Arial,sans-serif;background:#0b1020;color:#eef;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0}
    .card{width:420px;background:#131b31;border:1px solid #243252;border-radius:14px;padding:22px}
    h2{margin:0 0 14px}
    label{display:block;font-size:12px;margin:10px 0 6px;color:#9db}
    input{width:100%;padding:10px;border-radius:8px;border:1px solid #2d3c5f;background:#0f1730;color:#eef}
    button{margin-top:14px;width:100%;padding:11px;border:none;border-radius:8px;background:#00e5b0;color:#00170f;font-weight:700;cursor:pointer}
    .ok{background:#102a21;color:#8df0cc;padding:8px;border-radius:8px;margin-bottom:10px}
    .err{background:#3a1a24;color:#ff9eb0;padding:8px;border-radius:8px;margin-bottom:10px}
    a{color:#8fd3ff}
  </style>
</head>
<body>
  <div class="card">
    <h2>SmartBank Setup Form</h2>
    <?php if ($message !== ""): ?><div class="ok"><?= htmlspecialchars($message) ?></div><?php endif; ?>
    <?php if ($error !== ""): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <form method="post">
      <label>DB Host</label>
      <input name="host" value="<?= htmlspecialchars($_POST["host"] ?? "localhost") ?>" required>
      <label>DB User</label>
      <input name="user" value="<?= htmlspecialchars($_POST["user"] ?? "root") ?>" required>
      <label>DB Password</label>
      <input name="pass" type="password" value="<?= htmlspecialchars($_POST["pass"] ?? "") ?>">
      <label>Database Name</label>
      <input name="name" value="<?= htmlspecialchars($_POST["name"] ?? "smartbank_app") ?>" required>
      <button type="submit">Run Setup</button>
    </form>
    <p style="font-size:12px;color:#9db;margin-top:12px">After setup, open <a href="register.html">register.html</a> then <a href="login.html">login.html</a>.</p>
  </div>
</body>
</html>

