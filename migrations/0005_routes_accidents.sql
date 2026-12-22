-- 0005: 道路ルート（OSRM）と交通事故を正本（レガシー版 admin.html）の仕様で実装するための追加
-- ・ routes: 待機所→物件の道路ルートをサーバー側に保持し、管制卓・隊員端末で共有する
--   （取得は画面側ブラウザが行い、結果を API 経由でサーバーへ報告する）
-- ・ units.status に 'accident'（交通事故で活動不可）を追加し、復帰予定時刻
--   （busy_until）と、現在の移動の経路（route_json / route_kind）を保持する
-- ・ cases に事故の予定時刻（accident_at）と発生記録（accident / accident_count）を追加
-- ・ console_calls.kind に 'accident' を使う（VARCHAR のため列変更は不要）
-- 適用: mysql -u <user> -p <dbname> < migrations/0005_routes_accidents.sql
-- または tools/migrate.php

CREATE TABLE IF NOT EXISTS routes (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id    INT UNSIGNED NOT NULL,
    station_id  INT UNSIGNED NOT NULL,
    property_id INT UNSIGNED NOT NULL,
    status      ENUM('ok','fail') NOT NULL,   -- ok=道路ルート取得済み / fail=取得できず直線にフォールバック
    km          DOUBLE NULL,                  -- 道路の実距離 (km)
    mins        INT UNSIGNED NULL,            -- 道路の実時間 (分)
    coords_json MEDIUMTEXT NULL,              -- 経路座標 [[lat,lng],...]（間引き済み）
    updated_at  INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pair (shift_id, station_id, property_id),
    KEY idx_shift (shift_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE units MODIFY status ENUM('standby','enroute','onscene','searching','reported','returning','accident','offduty')
    NOT NULL DEFAULT 'standby';
ALTER TABLE units ADD COLUMN busy_until INT UNSIGNED NULL, ADD COLUMN route_json TEXT NULL, ADD COLUMN route_kind VARCHAR(8) NULL;

ALTER TABLE cases ADD COLUMN accident_at INT UNSIGNED NULL, ADD COLUMN accident TINYINT NOT NULL DEFAULT 0,
    ADD COLUMN accident_count INT UNSIGNED NOT NULL DEFAULT 0;

INSERT INTO schema_version (version, applied_at) VALUES (5, UNIX_TIMESTAMP())
    ON DUPLICATE KEY UPDATE applied_at = applied_at;
