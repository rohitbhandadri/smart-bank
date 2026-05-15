<?php
declare(strict_types=1);
require_once __DIR__ . '/db.php';

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $cfg = app_config();
        $server = new mysqli($cfg['host'], $cfg['user'], $cfg['pass']);
        if ($server->connect_error) {
            throw new RuntimeException('Connection failed: ' . $server->connect_error);
        }
        $dbName = $cfg['name'];
        $server->query("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $server->close();

        $conn = app_connect();
        app_init_schema($conn);
        $conn->close();

        $message = 'Setup completed. Database and tables are ready.';
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>SmartBank Setup</title>
  <style>
    body { font-family: Arial, sans-serif; max-width: 640px; margin: 40px auto; padding: 0 16px; }
    .card { border: 1px solid #ddd; border-radius: 10px; padding: 20px; }
    button { background: #00b386; color: #fff; border: 0; padding: 10px 14px; border-radius: 6px; cursor: pointer; }
    .ok { color: #0a7f44; margin-top: 12px; }
    .err { color: #b00020; margin-top: 12px; }
    code { background: #f3f3f3; padding: 2px 5px; border-radius: 4px; }
  </style>
</head>
<body>
  <h1>SmartBank Database Setup</h1>
  <div class="card">
    <p>Click this once after updating <code>db_config.php</code>.</p>
    <form method="post">
      <button type="submit">Run Setup</button>
    </form>
    <?php if ($message !== ''): ?><div class="ok"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="err"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>
  </div>
</body>
</html>

