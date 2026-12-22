<?php
// 名前の設定画面。ログイン（ID＋パスワード）の直後に来る。
// 管制員は名字、隊員は氏名と所属待機所を設定する。未設定の間は
// コンソール／端末へ進めず、この画面へ誘導される。後から変更もできる。
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';

$user = current_user();
if (!$user) {
    header('Location: index.php');
    exit;
}
$pdo = db();
$error = '';
$shift = active_shift($pdo);
$stations = [];
if ($shift) {
    $stmt = $pdo->prepare('SELECT id, name FROM stations WHERE shift_id = ? ORDER BY id');
    $stmt->execute([$shift['id']]);
    $stations = $stmt->fetchAll();
}
$isOfficer = $user['role'] === 'officer';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException($isOfficer ? '氏名を入力してください。' : '名字を入力してください。');
        }
        $stationId = null;
        if ($isOfficer) {
            $stationId = (int)($_POST['station_id'] ?? 0);
            if (!$stationId) {
                throw new RuntimeException('所属待機所を選んでください。');
            }
            $ok = false;
            foreach ($stations as $s) {
                if ((int)$s['id'] === $stationId) { $ok = true; break; }
            }
            if (!$ok) {
                throw new RuntimeException('所属待機所は現在の勤務の待機所から選んでください。');
            }
        }
        $user = update_profile($user, $name, $stationId);
        if ($isOfficer) {
            ensure_officer_unit($pdo, $user);
        }
        header('Location: ' . ($isOfficer ? 'terminal.php' : 'console.php'));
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
<title>名前の設定 ― SECURITY24</title>
<link rel="manifest" href="manifest.webmanifest">
<meta name="theme-color" content="#0b1220">
<link rel="icon" type="image/png" href="assets/icons/icon-192.png">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<link rel="stylesheet" href="assets/style.css">
</head>
<body class="role-select">
<main class="role-box">
    <h1 class="sysname">SECURITY24</h1>
    <p class="role-sub"><?= $isOfficer ? '隊員端末' : '管制卓' ?> ― 名前の設定（<?= htmlspecialchars((string)$user['operator_id']) ?>）</p>
    <?php if ($error): ?><p class="error"><?= htmlspecialchars($error) ?></p><?php endif; ?>
    <form method="post" class="login-form">
        <?php if ($isOfficer): ?>
            <?php if (!$shift): ?>
                <p class="error">勤務が開始されていません。管制卓で勤務が開始されると、所属待機所を選べます。</p>
            <?php endif; ?>
            <label>氏名<input name="name" autocomplete="name" value="<?= htmlspecialchars((string)($user['name'] ?? '')) ?>" required></label>
            <label>所属待機所
                <select name="station_id" required>
                    <option value="">選択してください</option>
                    <?php foreach ($stations as $s): ?>
                        <option value="<?= (int)$s['id'] ?>"<?= (int)($user['station_id'] ?? 0) === (int)$s['id'] ? ' selected' : '' ?>><?= htmlspecialchars($s['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
        <?php else: ?>
            <label>名字<input name="name" autocomplete="family-name" value="<?= htmlspecialchars((string)($user['name'] ?? '')) ?>" required></label>
        <?php endif; ?>
        <button class="role-btn" type="submit">設定して進む</button>
    </form>
    <p class="ver"><a href="logout.php">ログアウト</a></p>
</main>
</body>
</html>
