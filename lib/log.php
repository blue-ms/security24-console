<?php
// アプリ内エラーログ。失敗の原因を後から追えるよう、例外・致命的エラーを
// プロジェクト直下 logs/ の日別ファイルへ上限付きで残す（ログは外部ファイルに
// 上限付きで、という運用方針）。このファイルの関数は絶対に例外を投げない。

function app_log(string $message): void
{
    try {
        $dir = dirname(__DIR__) . '/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $file = $dir . '/app-' . date('Ymd') . '.log';
        // 上限: 1ファイル 1MB。超えたら .old へ退避する（保持は1世代のみ）
        if (is_file($file) && @filesize($file) > 1000000) {
            @rename($file, $file . '.old');
        }
        // レコードの保存期間は最大1年間（全体共通）: その日のログファイルを
        // 新規に作るタイミングで、1年を超えたログを削除する
        if (!is_file($file)) {
            foreach (glob($dir . '/app-*.log*') ?: [] as $old) {
                if (@filemtime($old) < time() - 365 * 86400) {
                    @unlink($old);
                }
            }
        }
        @file_put_contents($file, '[' . date('Y-m-d H:i:s') . '] ' . $message . "\n", FILE_APPEND | LOCK_EX);
    } catch (Throwable $e) {
        error_log('app_log failed: ' . $e->getMessage() . ' / original: ' . $message);
    }
}

function app_log_throwable(string $where, Throwable $e): void
{
    app_log($where . ': ' . get_class($e) . ': ' . $e->getMessage()
        . ' (' . $e->getFile() . ':' . $e->getLine() . ')');
}
