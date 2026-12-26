<?php
// 入口: 役割選択（管制卓 / 隊員端末）。ログイン済みなら各画面へ。
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$u = current_user();
if ($u) {
    header('Location: ' . ($u['role'] === 'controller' ? 'console.php' : 'terminal.php'));
    exit;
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
<title>SECURITY24</title>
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
    <p class="role-sub">機械警備 管制システム</p>
    <a class="role-btn" href="login.php?role=controller">管制卓</a>
    <a class="role-btn" href="login.php?role=officer">隊員端末</a>
    <p class="ver">SECURITY24 ver <?= htmlspecialchars(APP_VERSION) ?></p>
</main>
<script>
if ('serviceWorker' in navigator) { navigator.serviceWorker.register('sw.js').catch(function () {}); }
</script>
</body>
</html>
