<?php
// スキーマ・マイグレーション適用ツール（CLI専用。ウェブから実行不可）
// 使い方:
//   php tools/migrate.php          未適用マイグレーションを番号順に適用
//   php tools/migrate.php status   現在の版数と未適用一覧を表示

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once dirname(__DIR__) . '/lib/bootstrap.php';

$pdo = db();
$dir = dirname(__DIR__) . '/migrations';

// schema_version テーブルが無い場合は作る（schema.sql 未適用の空DB向け）
$pdo->exec("CREATE TABLE IF NOT EXISTS schema_version (
    version INT UNSIGNED NOT NULL,
    applied_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$current = (int)($pdo->query('SELECT MAX(version) FROM schema_version')->fetchColumn() ?: 0);

$files = [];
foreach (glob($dir . '/*.sql') ?: [] as $f) {
    if (preg_match('/^(\d{4})_/', basename($f), $m)) {
        $files[(int)$m[1]] = $f;
    }
}
ksort($files);

$pending = array_filter($files, fn($n) => $n > $current, ARRAY_FILTER_USE_KEY);

if (($argv[1] ?? '') === 'status') {
    echo "現在のスキーマ版数: {$current}（アプリ期待値: " . SCHEMA_VERSION . "）\n";
    if (!$pending) {
        echo "未適用マイグレーション: なし\n";
    } else {
        echo "未適用マイグレーション:\n";
        foreach ($pending as $n => $f) {
            echo '  ' . basename($f) . "\n";
        }
    }
    exit(0);
}

if (!$pending) {
    echo "適用するマイグレーションはありません（版数 {$current}）。\n";
    exit(0);
}

foreach ($pending as $n => $f) {
    $sql = file_get_contents($f);
    echo basename($f) . " を適用中...\n";
    // 単純な文分割（このプロジェクトのSQLは手続き内区切りを使わない前提）
    foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $stmt) {
        if ($stmt !== '') {
            $pdo->exec($stmt);
        }
    }
    $stmt = $pdo->prepare('INSERT INTO schema_version (version, applied_at) VALUES (?, ?) '
        . 'ON DUPLICATE KEY UPDATE applied_at = VALUES(applied_at)');
    $stmt->execute([$n, time()]);
    echo "  → 版数 {$n} を記録しました\n";
}
echo "完了。現在のスキーマ版数: {$n}（アプリ期待値: " . SCHEMA_VERSION . "）\n";
