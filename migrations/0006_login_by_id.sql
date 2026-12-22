-- 0006: ログイン系統の分離と、勤務終了時のログイン情報抹消（ブルーの提案）
-- ・管制・端末ともログインは ID＋パスワードのみとし、名前はログイン後の
--   設定画面（profile.php）で登録する方式に変えるため、users.name を
--   NULL 許可にする（未設定 = NULL）
-- ・隊員の同一性は operator_id（SP-XXX）で担保するため、
--   (role, station_id, name) の一意キー uq_officer は廃止する
-- 適用: tools/migrate.php

ALTER TABLE users DROP INDEX uq_officer;
ALTER TABLE users MODIFY name VARCHAR(64) NULL;

INSERT INTO schema_version (version, applied_at) VALUES (6, UNIX_TIMESTAMP())
    ON DUPLICATE KEY UPDATE applied_at = applied_at;
