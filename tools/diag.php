<?php
// 設置診断（CLI専用。ウェブから実行不可）
// 「画面は出るが動かない」場合の切り分けを1コマンドで行う。
// 使い方: php tools/diag.php
// 各項目を OK / NG で表示する。NG の項目が原因切り分けの起点になる。

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once dirname(__DIR__) . '/lib/bootstrap.php';

$ng = 0;
function diag_line(bool $ok, string $label, string $detail = ''): void
{
    global $ng;
    if (!$ok) {
        $ng++;
    }
    echo ($ok ? '[OK] ' : '[NG] ') . $label . ($detail !== '' ? ' ― ' . $detail : '') . "\n";
}

// 1) PHP バージョン（推奨 8.1 以上。8.0 未満でも動くようにはしてあるが要確認）
diag_line(true, 'PHP バージョン', PHP_VERSION . '（推奨: 8.1以上）');

// 2) PDO ドライバ
$drivers = PDO::getAvailableDrivers();
diag_line(in_array('mysql', $drivers, true), 'PDO mysql ドライバ', '利用可能ドライバ: ' . implode(',', $drivers));

// 3) 設定ファイル
try {
    $cfg = app_config();
    $isSample = ($cfg['db_pass'] ?? '') === 'CHANGE_ME' || ($cfg['db_host'] ?? '') === 'mysql.example.sakura.ne.jp';
    diag_line(!$isSample, 'config.php の接続情報', $isSample
        ? 'サンプル値のままです。config.sample.php を写し、実環境の値に書き換えてください'
        : 'host=' . ($cfg['db_host'] ?? '(dsn指定)') . ' db=' . ($cfg['db_name'] ?? ''));
} catch (Throwable $e) {
    diag_line(false, 'config.php の読み込み', $e->getMessage());
    echo "以降のDB診断は実施できません。\n";
    exit(1);
}

// 4) DB 接続
$pdo = null;
try {
    $pdo = db();
    $pdo->query('SELECT 1');
    diag_line(true, 'DB 接続', 'ドライバ: ' . $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
} catch (Throwable $e) {
    diag_line(false, 'DB 接続', $e->getMessage());
    echo "DBに接続できないため、以降の診断は実施できません。\n";
    exit(1);
}

// 5) テーブルの有無（schema.sql / マイグレーション適用済みか）
$expected = ['users', 'shifts', 'stations', 'properties', 'units', 'cases', 'signals', 'console_calls', 'key_loans', 'term_messages', 'routes', 'schema_version', 'world_meta'];
try {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $existing = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    } else {
        $existing = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    }
    $missing = array_values(array_diff($expected, $existing));
    diag_line($missing === [], 'テーブルの有無', $missing === []
        ? count($existing) . ' テーブル確認'
        : '不足: ' . implode(', ', $missing) . '（schema.sql を流すか php tools/migrate.php を実行してください）');
} catch (Throwable $e) {
    diag_line(false, 'テーブルの有無', $e->getMessage());
}

// 6) スキーマ版数
try {
    $v = $pdo->query('SELECT MAX(version) FROM schema_version')->fetchColumn();
    diag_line((int)$v === SCHEMA_VERSION, 'スキーマ版数', 'DB: ' . var_export($v, true) . ' / アプリ期待値: ' . SCHEMA_VERSION);
} catch (Throwable $e) {
    diag_line(false, 'スキーマ版数', $e->getMessage());
}

// 7) GET_LOCK（MySQL のみ。遅延tick の多重実行防止に使う）
if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
    try {
        $stmt = $pdo->query("SELECT GET_LOCK('s24_diag', 0)");
        $got = $stmt->fetchColumn();
        $stmt->closeCursor();
        if ($got) {
            $rel = $pdo->query("SELECT RELEASE_LOCK('s24_diag')");
            $rel->closeCursor();
        }
        diag_line((bool)$got, 'GET_LOCK', $got ? '取得・解放できました' : '取得できませんでした');
    } catch (Throwable $e) {
        diag_line(false, 'GET_LOCK', $e->getMessage());
    }
}

// 8) world_meta の読み書き（遅延tick の時計）
try {
    meta_set($pdo, 'diag_probe', (string)time());
    $back = meta_get($pdo, 'diag_probe');
    diag_line($back !== null && $back !== '', 'world_meta 読み書き', 'last_advance_at: ' . var_export(meta_get($pdo, 'last_advance_at'), true));
} catch (Throwable $e) {
    diag_line(false, 'world_meta 読み書き', $e->getMessage());
}

// 9) 世界の進行を1回実行（cron tick と同じ入口）
try {
    advance_world($pdo, true);
    $shift = active_shift($pdo);
    $caseCount = 0;
    if ($shift) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM cases WHERE shift_id = ?');
        $stmt->execute([$shift['id']]);
        $caseCount = (int)$stmt->fetchColumn();
    }
    diag_line(true, '世界の進行（advance_world）', $shift
        ? '進行中の勤務あり（id=' . $shift['id'] . '、案件 ' . $caseCount . ' 件）'
        : '勤務は未開始です（管制卓で勤務開始を押してください）');
} catch (Throwable $e) {
    diag_line(false, '世界の進行（advance_world）', get_class($e) . ': ' . $e->getMessage()
        . ' (' . $e->getFile() . ':' . $e->getLine() . ')');
}

echo $ng === 0
    ? "診断結果: 全項目 OK でした。\n"
    : "診断結果: NG が {$ng} 件あります。上記の NG 項目から確認してください。\n";
exit($ng === 0 ? 0 : 1);
