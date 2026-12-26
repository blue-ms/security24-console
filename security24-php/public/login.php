<?php
// ログイン（初回は登録を兼ねる）。管制・端末は系統別で、どちらも
// ID（管制員 OP-XXX / 隊員 SP-XXX、自分で決める）＋パスワードのみ。
// 名前（と隊員の所属待機所）はログイン後の設定画面（profile.php）で登録する。
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$role = ($_GET['role'] ?? 'controller') === 'officer' ? 'officer' : 'controller';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $remember = !empty($_POST['remember']);
        $id = strtoupper(trim((string)($_POST['operator_id'] ?? '')));
        $pass = (string)($_POST['password'] ?? '');
        if ($pass === '') {
            throw new RuntimeException('パスワードを入力してください。');
        }
        if ($role === 'controller') {
            if (!preg_match('/^OP-\d{3}$/', $id)) {
                throw new RuntimeException('管制員IDは OP-＋数字3桁で入力してください。');
            }
            $u = login_controller($id, $pass, $remember);
            header('Location: ' . (profile_complete($u) ? 'console.php' : 'profile.php'));
            exit;
        }
        if (!preg_match('/^SP-\d{3}$/', $id)) {
            throw new RuntimeException('隊員IDは SP-＋数字3桁で入力してください。');
        }
        $u = login_officer($id, $pass, $remember);
        header('Location: ' . (profile_complete($u) ? 'terminal.php' : 'profile.php'));
        exit;
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}
?>
<!DOCTYPE html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta http-equiv="Cache-Control" content="no-store, no-cache, must-revalidate, max-age=0">
<meta http-equiv="Pragma" content="no-cache">
<meta http-equiv="Expires" content="0">
<script>/* 右クリック禁止（ブルーの指示） */
document.addEventListener('contextmenu', function (e) { e.preventDefault(); });
</script>
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ログイン ― SECURITY24</title>
<link rel="manifest" href="manifest.webmanifest">
<meta name="theme-color" content="#0b1220">
<link rel="icon" type="image/png" href="assets/icons/icon-192.png">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<link rel="stylesheet" href="assets/style.css">
</head>
<body class="role-select">
<main class="role-box">
    <img class="logo" src="assets/icons/icon-512.png" alt="SECURITY24">
    <h1 class="sysname">SECURITY24</h1>
    <p class="role-sub"><?= $role === 'controller' ? '管制卓 ログイン' : '隊員端末 ログイン' ?></p>
    <?php if ($error): ?><p class="error"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <form method="post" class="login-form">
        <?php if ($role === 'controller'): ?>
            <label>管制員ID<input name="operator_id" placeholder="OP-123" autocomplete="username" required></label>
        <?php else: ?>
            <label>隊員ID<input name="operator_id" placeholder="SP-123" autocomplete="username" required></label>
        <?php endif; ?>
        <label>パスワード<input type="password" name="password" autocomplete="current-password" required></label>
        <label class="remember"><input type="checkbox" name="remember" value="1"> ログイン状態を保存する</label>
        <button class="role-btn" type="submit">ログイン</button>
    </form>
    <p class="ver"><a href="index.php">戻る</a> ／ 初回ログイン時はそのまま登録されます</p>
</main>
</body>
</html>
