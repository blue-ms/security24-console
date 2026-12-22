<?php
// SECURITY24 (PHP版試作) 共通設定サンプル
// 設置時にこのファイルを編集してください。DBパスワードは必ず変更すること。
// ※このファイルはサンプル値のまま同梱しています。本番では lib/ の外や
//   ウェブ公開領域の外に置くことを推奨します（README参照）。

return [
    // MySQL 8.0 接続情報（さくらレンタルサーバーのコントロールパネルで確認）
    'db_host' => 'mysql.example.sakura.ne.jp', // 例: mysqlXX.db.sakura.ne.jp
    'db_name' => 'yourname_security24',
    'db_user' => 'yourname',
    'db_pass' => 'CHANGE_ME',                  // ←必ず変更
    'db_charset' => 'utf8mb4',

    // セッションCookie名
    'session_name' => 'S24PHPSESSID',

    // 勤務あたりの物件数（レガシー版と同一: 500）
    'property_count' => 500,

    // 発報生成レート（1分あたりの平均件数）。進行は経過時間ベースで計算するため、
    // tick間隔（cron 2分／API遅延tick）が変わっても発生率は変わらない
    'alarm_rate_per_min' => 0.6,

    // 受付番号の開始値（勤務ごとに連番）
    'reception_start' => 650000001,
];
