<?php
// 勤務終了専用ページ（ブルーの指示による）。
// 管制コンソールには通常モードの「勤務を終える」ボタンを置かないため、
// 勤務を止めるときはこのファイルへブラウザでアクセスする。
// アクセスした時点で勤務を終了し、勤務記録サマリを表示する（ボタン・確認操作なし）。
// 管制員のログインが必要（未ログインならログイン画面へ誘導される）。
declare(strict_types=1);
require_once dirname(__DIR__) . '/lib/bootstrap.php';
$user = require_role('controller');
$label = controller_label($user);

$pdo = db();
$summary = null;
$ended = false;
$shift = active_shift($pdo);
if ($shift) {
    $summary = shift_summary_data($pdo, $shift);
    end_shift($pdo);
    $ended = true;
    $summary['ended_at'] = time();
    $summary['duration_sec'] = $summary['ended_at'] - $summary['started_at'];
}

function fmt_dur(int $sec): string
{
    $h = intdiv($sec, 3600);
    $m = intdiv($sec % 3600, 60);
    $s = $sec % 60;
    return ($h > 0 ? $h . '時間' : '') . $m . '分' . $s . '秒';
}
function fmt_time(int $ts): string
{
    return date('Y-m-d H:i:s', $ts);
}
function join_counts(array $obj): string
{
    if (!$obj) {
        return '—';
    }
    $parts = [];
    foreach ($obj as $k => $v) {
        $parts[] = htmlspecialchars((string)$k) . ' ' . (int)$v . '件';
    }
    return implode(' ／ ', $parts);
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
<title>SECURITY24 勤務終了</title>
<link rel="manifest" href="manifest.webmanifest">
<meta name="theme-color" content="#0b1220">
<link rel="icon" type="image/png" href="assets/icons/icon-192.png">
<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">
<link rel="stylesheet" href="assets/style.css">
<style>
.role-box { width: min(94vw, 560px); text-align: left; }
.summary-kv { display: grid; grid-template-columns: 140px 1fr; gap: 4px 10px; font-size: 13px; margin: 12px 0; }
.summary-kv dt { opacity: .75; }
.summary-kv dd { margin: 0; }
</style>
</head>
<body class="role-select">
<main class="role-box">
    <h1 class="sysname">SECURITY24</h1>
<?php if ($ended && $summary): ?>
    <p class="role-sub">勤務を終了しました（管制員：<?= htmlspecialchars($label) ?>）</p>
    <dl class="summary-kv">
        <dt>モード</dt><dd><?= $summary['mode'] === 'training' ? '訓練モード' : '通常モード' ?></dd>
        <dt>勤務時間</dt><dd><?= htmlspecialchars(fmt_time($summary['started_at'])) ?> 開始 ― <?= htmlspecialchars(fmt_time($summary['ended_at'])) ?> 終了（<?= htmlspecialchars(fmt_dur($summary['duration_sec'])) ?>）</dd>
        <dt>総件数</dt><dd><?= (int)$summary['total'] ?>件</dd>
        <dt>処理完了</dt><dd><?= (int)$summary['closed'] ?>件</dd>
        <dt>予防派遣</dt><dd><?= (int)$summary['patrol'] ?>件</dd>
        <dt>結果別（異常有無）</dt><dd><?= join_counts($summary['by_result']) ?></dd>
        <dt>種別別</dt><dd><?= join_counts($summary['by_type']) ?></dd>
        <dt>担当別</dt><dd><?php
            if ($summary['by_owner']) {
                $parts = [];
                foreach ($summary['by_owner'] as $o) {
                    $parts[] = htmlspecialchars((string)$o['name']) . ' ' . (int)$o['count'] . '件';
                }
                echo implode(' ／ ', $parts);
            } else {
                echo '—';
            }
        ?></dd>
        <dt>平均処理時間</dt><dd><?= $summary['avg_handling_sec'] !== null ? htmlspecialchars(fmt_dur($summary['avg_handling_sec'])) . '（' . (int)$summary['avg_count'] . '件）' : '—' ?></dd>
        <dt>110番通報</dt><dd><?= (int)$summary['calls110'] ?>件</dd>
        <dt>119番通報</dt><dd><?= (int)$summary['calls119'] ?>件</dd>
        <dt>鍵の未返納</dt><dd><?= (int)$summary['key_loans_out'] ?>件（貸出総数 <?= (int)$summary['key_loans_total'] ?>件）</dd>
    </dl>
<?php else: ?>
    <p class="role-sub">勤務は開始されていません（終了済みです）</p>
<?php endif; ?>
    <a class="role-btn" href="console.php">管制コンソールへ</a>
    <p class="ver">SECURITY24 ver <?= htmlspecialchars(APP_VERSION) ?></p>
</main>
</body>
</html>
