<?php
// 全エントリポイント（public/*.php, cron/tick.php, tools/*.php）の共通初期化。
// 設定読込・セッション開始・共通ライブラリの読込はここに集約する。

declare(strict_types=1);

require_once __DIR__ . '/version.php';
require_once __DIR__ . '/log.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/master.php';
require_once __DIR__ . '/world.php';
require_once __DIR__ . '/cases.php';
require_once __DIR__ . '/fetch.php';
require_once __DIR__ . '/api_controller.php';
require_once __DIR__ . '/api_officer.php';
require_once __DIR__ . '/auth.php';

// ログイン保持（「ログイン状態を保存」）の有効期間と、その意思を示すCookie名。
// ログイン時にこのCookieがある間は、セッションCookieにも同じ有効期間を持たせる。
const REMEMBER_COOKIE = 'S24REMEMBER';
const REMEMBER_LIFETIME = 2592000; // 30日

function start_app_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $cfg = app_config();
    session_name($cfg['session_name'] ?? 'S24PHPSESSID');
    session_set_cookie_params([
        'lifetime' => !empty($_COOKIE[REMEMBER_COOKIE]) ? REMEMBER_LIFETIME : 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/* キャッシュ保存の禁止（ブルーの指示）。全エントリポイント共通で HTTP ヘッダーを送る。
   画面側にも meta http-equiv を入れてあるが、効くのはこちらのヘッダー。
   静的アセット（CSS/JS）は Service Worker の版数管理キャッシュが更新手段のため対象外 */
function send_no_cache_headers(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}
send_no_cache_headers();

// 致命的エラー（未捕捉の例外・実行時エラー）をアプリログへ残す。
// これが無いと、実サーバーでは「画面が止まる」だけで原因が一切追えなかった。
register_shutdown_function(static function (): void {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        app_log('fatal: ' . $err['message'] . ' (' . $err['file'] . ':' . $err['line'] . ')'
            . ' script=' . ($_SERVER['SCRIPT_NAME'] ?? PHP_SAPI));
    }
});
