-- 0003: レガシー版にあって PHP 版に無かった機能のための追加
-- shifts.mode（訓練モード）/ cases.search_at（検索開始時刻）/ units の実GPS列 /
-- console_calls（入電）/ key_loans（鍵貸出）/ term_messages（物資連絡・業務支援）
-- 適用: mysql -u <user> -p <dbname> < migrations/0003_legacy_features.sql
-- または tools/migrate.php

ALTER TABLE shifts ADD COLUMN mode VARCHAR(16) NOT NULL DEFAULT 'normal';
ALTER TABLE cases ADD COLUMN search_at INT UNSIGNED NULL;
ALTER TABLE units ADD COLUMN gps_lat DOUBLE NULL, ADD COLUMN gps_lng DOUBLE NULL, ADD COLUMN gps_at INT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS console_calls (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id    INT UNSIGNED NOT NULL,
    case_id     INT UNSIGNED NULL,
    from_label  VARCHAR(128) NOT NULL,
    prop_name   VARCHAR(96) NOT NULL DEFAULT '',
    content     TEXT NOT NULL,
    state       ENUM('ringing','done','closed') NOT NULL DEFAULT 'ringing',
    method      VARCHAR(16) NULL,
    created_at  INT UNSIGNED NOT NULL,
    answered_at INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_shift_state (shift_id, state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS key_loans (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id    INT UNSIGNED NOT NULL,
    station_id  INT UNSIGNED NOT NULL,
    property_id INT UNSIGNED NOT NULL,
    key_label   VARCHAR(16) NOT NULL,
    borrower    VARCHAR(64) NOT NULL,
    unit_label  VARCHAR(48) NOT NULL DEFAULT '',
    out_at      INT UNSIGNED NOT NULL,
    back_at     INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_shift_station (shift_id, station_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS term_messages (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id    INT UNSIGNED NOT NULL,
    unit_id     INT UNSIGNED NULL,
    unit_label  VARCHAR(48) NOT NULL DEFAULT '',
    station_name VARCHAR(48) NOT NULL DEFAULT '',
    kind        ENUM('supply','support') NOT NULL,
    body        TEXT NOT NULL,
    created_at  INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY idx_shift (shift_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO schema_version (version, applied_at) VALUES (3, UNIX_TIMESTAMP())
    ON DUPLICATE KEY UPDATE applied_at = applied_at;
