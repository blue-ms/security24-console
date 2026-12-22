-- SECURITY24 (PHP版試作) MySQL 8.0 スキーマ
-- 文字コード: utf8mb4 / エンジン: InnoDB
-- 時刻は UNIX タイムスタンプ (INT UNSIGNED) で保持する（試作の簡略化。README参照）
-- 設置: mysql -u <user> -p <dbname> < schema.sql

SET NAMES utf8mb4;

-- 利用者（管制員 / 隊員）。初回ログイン時に入力したパスワードで登録される
CREATE TABLE IF NOT EXISTS users (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    role        ENUM('controller','officer') NOT NULL,
    operator_id VARCHAR(16) NULL,          -- 管制員: OP-XXX 形式
    name        VARCHAR(64) NOT NULL,      -- 管制員: 名字 / 隊員: 本人が入力した氏名
    station_id  INT UNSIGNED NULL,         -- 隊員: 所属待機所 (stations.id)
    pass_hash   VARCHAR(255) NOT NULL,
    created_at  INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_controller (role, operator_id),
    UNIQUE KEY uq_officer (role, station_id, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 勤務（シフト）。同時に active な勤務は1つだけ（アプリ側で制御）
CREATE TABLE IF NOT EXISTS shifts (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    status           ENUM('active','ended') NOT NULL DEFAULT 'active',
    started_at       INT UNSIGNED NOT NULL,
    ended_at         INT UNSIGNED NULL,
    started_by       VARCHAR(80) NOT NULL DEFAULT '',
    next_reception_no INT UNSIGNED NOT NULL DEFAULT 650000001,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 待機所（勤務開始時にマスタ80か所を複製）
CREATE TABLE IF NOT EXISTS stations (
    id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id INT UNSIGNED NOT NULL,
    area     VARCHAR(32) NOT NULL,         -- 例: 東京・豊島
    city     VARCHAR(32) NOT NULL,         -- 例: 豊島
    name     VARCHAR(48) NOT NULL,         -- 例: 豊島待機所
    lat      DOUBLE NOT NULL,
    lng      DOUBLE NOT NULL,
    PRIMARY KEY (id),
    KEY idx_shift (shift_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 物件（勤務ごとに500件をランダム生成）
CREATE TABLE IF NOT EXISTS properties (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id   INT UNSIGNED NOT NULL,
    station_id INT UNSIGNED NOT NULL,      -- 最寄り（同エリア）待機所
    code       VARCHAR(8) NOT NULL,        -- 物件コード（5桁）
    cust_no    VARCHAR(10) NOT NULL,       -- 顧客番号 XXXX-XXXX
    name       VARCHAR(96) NOT NULL,
    area       VARCHAR(32) NOT NULL,
    addr       VARCHAR(128) NOT NULL,
    kind_tail  VARCHAR(32) NOT NULL DEFAULT '',
    ec_center  TINYINT NOT NULL DEFAULT 0, -- 緊急連絡先が防災センター（24h応答）
    machine_no VARCHAR(16) NOT NULL DEFAULT '',
    lat        DOUBLE NOT NULL,
    lng        DOUBLE NOT NULL,
    zones_json TEXT NOT NULL,              -- [{name, sensor}]
    PRIMARY KEY (id),
    KEY idx_shift (shift_id),
    KEY idx_station (station_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 隊員（ユニット）。NPC=常勤隊員 / 人間=応援隊員
CREATE TABLE IF NOT EXISTS units (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id    INT UNSIGNED NOT NULL,
    station_id  INT UNSIGNED NOT NULL,
    label       VARCHAR(48) NOT NULL,      -- 例: 豊島1（地名＋番号）
    slot        INT UNSIGNED NOT NULL,     -- 待機所内の番号
    kind        ENUM('npc','human') NOT NULL DEFAULT 'npc',
    user_id     INT UNSIGNED NULL,         -- human の場合の users.id
    status      ENUM('standby','enroute','onscene','searching','reported','returning','offduty')
                NOT NULL DEFAULT 'standby',
    case_id     INT UNSIGNED NULL,
    from_lat    DOUBLE NULL, from_lng DOUBLE NULL,
    to_lat      DOUBLE NULL,   to_lng   DOUBLE NULL,
    move_start  INT UNSIGNED NULL,         -- 移動開始時刻
    move_eta    INT UNSIGNED NULL,         -- 到着予定までの秒数
    search_end  INT UNSIGNED NULL,         -- NPC: 検索終了予定
    report_at   INT UNSIGNED NULL,         -- NPC: 報告予定
    PRIMARY KEY (id),
    KEY idx_shift (shift_id),
    KEY idx_station (station_id),
    KEY idx_case (case_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 案件（発報・予防派遣）
CREATE TABLE IF NOT EXISTS cases (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id      INT UNSIGNED NOT NULL,
    reception_no  INT UNSIGNED NOT NULL,   -- 受付番号（勤務内連番）
    property_id   INT UNSIGNED NOT NULL,
    type          VARCHAR(16) NOT NULL,    -- intrusion/fire/emergency/facility/trouble/power/patrol
    type_label    VARCHAR(32) NOT NULL,    -- 侵入警報 など
    detail        VARCHAR(64) NOT NULL DEFAULT '',  -- 内訳（防災盤発報・電池低下 等）
    zone_name     VARCHAR(64) NOT NULL DEFAULT '',
    zone_idx      INT NOT NULL DEFAULT 0,
    state         ENUM('new','claimed','dispatched','arrived','searching','reported','closed')
                  NOT NULL DEFAULT 'new',
    owner_kind    ENUM('none','human','npc') NOT NULL DEFAULT 'none',
    owner_user_id INT UNSIGNED NULL,       -- human 管制員
    owner_name    VARCHAR(80) NOT NULL DEFAULT '',  -- 表示用（名字（OP-番号）/ NPC名）
    unit_id       INT UNSIGNED NULL,
    silenced      TINYINT NOT NULL DEFAULT 0,
    is_double     TINYINT NOT NULL DEFAULT 0,
    double_zone_name VARCHAR(64) NULL,     -- 二重警報で追加されたゾーン
    double_at     INT UNSIGNED NULL,       -- 二重警報の発生予定（NULL=なし）
    is_misop      TINYINT NOT NULL DEFAULT 0, -- 誤操作発報（内部情報。電話で判明）
    misop_revealed TINYINT NOT NULL DEFAULT 0,
    prior_notice_json TEXT NULL,           -- 事前連絡 {title, from, body, window}
    notice_covers TINYINT NOT NULL DEFAULT 0, -- 発報時刻が事前連絡の時間帯内か
    report_json   TEXT NULL,               -- 現場報告 {result, detail, cause, summary, by, at}
    record_result VARCHAR(16) NULL,        -- 管制記録: 異常あり/異常なし/誤報（未入力はNULL）
    record_summary TEXT NULL,
    called110     TINYINT NOT NULL DEFAULT 0,
    called110_by  VARCHAR(80) NOT NULL DEFAULT '',
    called119     TINYINT NOT NULL DEFAULT 0,
    called119_by  VARCHAR(80) NOT NULL DEFAULT '',
    call_state    ENUM('none','calling','done') NOT NULL DEFAULT 'none', -- 緊急連絡先への電話
    call_result_at INT UNSIGNED NULL,
    call_outcome  VARCHAR(255) NULL,
    msg_viewed    TINYINT NOT NULL DEFAULT 0, -- 端末側で事案メッセージ表示済みか
    created_at    INT UNSIGNED NOT NULL,
    claimed_at    INT UNSIGNED NULL,
    dispatched_at INT UNSIGNED NULL,
    arrived_at    INT UNSIGNED NULL,
    closed_at     INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_shift_state (shift_id, state),
    KEY idx_unit (unit_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 信号履歴（案件ごと）
CREATE TABLE IF NOT EXISTS signals (
    id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id INT UNSIGNED NOT NULL,
    case_id  INT UNSIGNED NOT NULL,
    at       INT UNSIGNED NOT NULL,
    actor    VARCHAR(80) NOT NULL DEFAULT '',  -- 受信側の信号は空（発報は管制員の行為ではないため）
    text     VARCHAR(512) NOT NULL,
    PRIMARY KEY (id),
    KEY idx_case (case_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- スキーマ版数管理（マイグレーション適用状況。tools/migrate.php が参照・更新する）
CREATE TABLE IF NOT EXISTS schema_version (
    version    INT UNSIGNED NOT NULL,
    applied_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO schema_version (version, applied_at) VALUES (1, UNIX_TIMESTAMP())
    ON DUPLICATE KEY UPDATE version = version;
