-- 0008: 鍵の出納（v0.11.9）のために units.status へ 'keyout'（鍵出納中）を追加
-- units.status は ENUM のため、値の追加にも列定義の変更が必要だった
-- （v0.11.9 で「スキーマ変更なし」としたのは誤り。出動指令時に MySQL の
--   1265 Data truncated で 'keyout' が受け付けられなかった）
-- 適用: mysql -u <user> -p <dbname> < migrations/0008_unit_keyout_status.sql
-- または tools/migrate.php

ALTER TABLE units MODIFY status ENUM('standby','keyout','enroute','onscene','searching','reported','returning','accident','offduty')
    NOT NULL DEFAULT 'standby';

INSERT INTO schema_version (version, applied_at) VALUES (8, UNIX_TIMESTAMP())
    ON DUPLICATE KEY UPDATE applied_at = applied_at;
