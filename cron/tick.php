<?php
// 世界進行 tick（CLI専用）
// さくらの cron は最短2分間隔のため、cron からは2分ごとに実行する想定。
// ただし世界の進行は経過時間ベースで計算されるため、間隔が空いても破綻しない。
// また API リクエスト時にも遅延tickが併用されるため、cron は
// 「誰も接続していない間」の保険という位置づけ（README参照）。
// ウェブから実行できないよう、CLI以外は 403 を返す。

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

require_once dirname(__DIR__) . '/lib/bootstrap.php';

try {
    advance_world(db(), true);
    echo '[' . date('Y-m-d H:i:s') . "] tick ok (app " . APP_VERSION . ")\n";
} catch (Throwable $e) {
    // cron の標準出力は捨てられることが多いため、失敗はアプリログにも残す
    app_log_throwable('cron tick', $e);
    echo '[' . date('Y-m-d H:i:s') . '] tick FAILED: ' . $e->getMessage() . "\n";
    exit(1);
}
