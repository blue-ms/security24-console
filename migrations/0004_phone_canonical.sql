-- 0004: 電話・入電まわりを正本（レガシー版 admin.html）の仕様に合わせるための追加
-- cases.call_state に 'talking'（通話中: 接続済み・結論の反映待ち）を追加し、
-- 結論の保留に使う列（call_reveal_at / call_line / call_pending）を足す。
-- console_calls に kind（customer=物件・契約先 / callback=折り返し / unit=隊員）を追加。
-- 適用: mysql -u <user> -p <dbname> < migrations/0004_phone_canonical.sql
-- または tools/migrate.php

ALTER TABLE cases MODIFY call_state ENUM('none','calling','talking','done') NOT NULL DEFAULT 'none';
ALTER TABLE cases ADD COLUMN call_reveal_at INT UNSIGNED NULL, ADD COLUMN call_line TEXT NULL, ADD COLUMN call_pending TEXT NULL;
ALTER TABLE console_calls ADD COLUMN kind VARCHAR(16) NOT NULL DEFAULT 'customer';

INSERT INTO schema_version (version, applied_at) VALUES (4, UNIX_TIMESTAMP())
    ON DUPLICATE KEY UPDATE applied_at = applied_at;
