<?php
// 共通DB接続。接続はこのファイル経由に一元化する（各所で new PDO しない）。
// 設定はプロジェクト直下の config.php（配列を return するファイル）から読む。

function app_config(): array
{
    static $cfg = null;
    if ($cfg === null) {
        // テスト用フック: 環境変数 S24_CONFIG_PATH があればそちらを読む（通常運用では未設定）
        $path = getenv('S24_CONFIG_PATH') ?: dirname(__DIR__) . '/config.php';
        if (!is_file($path)) {
            http_response_code(500);
            exit('config.php が見つかりません。config.sample.php を config.php にコピーして編集してください。');
        }
        $cfg = require $path;
    }
    return $cfg;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $c = app_config();
        if (!empty($c['dsn'])) {
            // DSN直接指定（テスト・特殊構成用。通常は下の MySQL 構築を使う）
            $pdo = new PDO($c['dsn'], $c['db_user'] ?? null, $c['db_pass'] ?? null);
        } else {
            $dsn = sprintf(
                'mysql:host=%s;dbname=%s;charset=%s',
                $c['db_host'],
                $c['db_name'],
                $c['db_charset'] ?? 'utf8mb4'
            );
            $pdo = new PDO($dsn, $c['db_user'], $c['db_pass']);
        }
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    }
    return $pdo;
}
