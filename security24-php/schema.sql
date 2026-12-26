-- SECURITY24 (PHP版試作) MySQL 8.0 スキーマ
-- 文字コード: utf8mb4 / エンジン: InnoDB
-- 時刻は UNIX タイムスタンプ (INT UNSIGNED) で保持する（試作の簡略化。README参照）
-- 設置: mysql -u <user> -p <dbname> < schema.sql

SET NAMES utf8mb4;

-- 利用者（管制員 / 隊員）。初回ログイン時に入力したパスワードで登録される
CREATE TABLE IF NOT EXISTS users (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    role        ENUM('controller','officer') NOT NULL,
    operator_id VARCHAR(16) NULL,          -- 管制員: OP-XXX / 隊員: SP-XXX 形式
    name        VARCHAR(64) NULL,          -- ログイン後の設定画面で登録（未設定は NULL）
    station_id  INT UNSIGNED NULL,         -- 隊員: 所属待機所 (stations.id)
    pass_hash   VARCHAR(255) NOT NULL,
    created_at  INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_controller (role, operator_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 勤務（シフト）。同時に active な勤務は1つだけ（アプリ側で制御）
CREATE TABLE IF NOT EXISTS shifts (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    status           ENUM('active','ended') NOT NULL DEFAULT 'active',
    started_at       INT UNSIGNED NOT NULL,
    ended_at         INT UNSIGNED NULL,
    started_by       VARCHAR(80) NOT NULL DEFAULT '',
    mode             VARCHAR(16) NOT NULL DEFAULT 'normal',  -- normal / training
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
    has_key    TINYINT(1) NOT NULL DEFAULT 1, -- 警備鍵の有無（物件ごと）
    lock_contract TINYINT(1) NOT NULL DEFAULT 0, -- 施解錠契約の有無（センサー数の少ない物件に付く）
    arm_at     INT NOT NULL DEFAULT 0,        -- 警戒開始（勤務開始からのゲーム分。-1=24h常時一部警戒 / 0=開始時点で警戒済み）
    arm_clock  INT NULL,                      -- 警戒開始の実時刻（0時からの分。退勤・閉店時刻。arm_at はこれから導出する）
    arm_lag    INT NOT NULL DEFAULT 0,        -- 警戒開始の遅れ（分）。終了時刻＋遅れで実際に警戒開始する
    arm_next   INT NULL,                      -- 次回警戒開始の絶対時刻（日次サイクル。終了時刻＋その日の遅れ）
    arm_close  INT NULL,                      -- 保留中の警戒開始が属する終了時刻の絶対時刻（未セット判定の基準）
    disarm_next INT NULL,                     -- 次回解除の絶対時刻（日次サイクル。7:00–9:30から物件ごとに引く）
    sr         VARCHAR(8) NOT NULL DEFAULT 'armed', -- 警戒状態: off=解除 / armed=警戒中 / part=一部警戒
    night_disarm TINYINT(1) NOT NULL DEFAULT 0, -- 深夜の一時解除が起きた物件
    morning_disarm TINYINT(1) NOT NULL DEFAULT 0, -- 朝に解除された物件（その勤務では再警戒しない）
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
    status      ENUM('standby','keyout','enroute','onscene','searching','reported','returning','accident','offduty','dutyout')
                NOT NULL DEFAULT 'standby',
    case_id     INT UNSIGNED NULL,
    duty_id     INT UNSIGNED NULL,         -- 施解錠リスト処理中の場合の lock_duties.id
    duty_phase  VARCHAR(8) NULL,           -- unlock / lock
    busy_until  INT UNSIGNED NULL,         -- 交通事故: 待機所への復帰予定時刻
    route_json  TEXT NULL,                 -- 現在の移動の経路座標 [[lat,lng],...]（道路ルート時のみ）
    route_kind  VARCHAR(8) NULL,           -- road / line
    from_lat    DOUBLE NULL, from_lng DOUBLE NULL,
    to_lat      DOUBLE NULL,   to_lng   DOUBLE NULL,
    move_start  INT UNSIGNED NULL,         -- 移動開始時刻
    move_eta    INT UNSIGNED NULL,         -- 到着予定までの秒数
    search_end  INT UNSIGNED NULL,         -- NPC: 検索終了予定
    report_at   INT UNSIGNED NULL,         -- NPC: 報告予定
    gps_lat     DOUBLE NULL,               -- 人間隊員: 端末の実GPS（送信時のみ）
    gps_lng     DOUBLE NULL,
    gps_at      INT UNSIGNED NULL,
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
  report_approved_at INT NULL,           -- 現場報告の承認時刻（管制員承認）
  report_approved_by VARCHAR(64) NULL,   -- 現場報告の承認者
    record_result VARCHAR(16) NULL,        -- 管制記録: 異常あり/異常なし/誤報（未入力はNULL）
    record_summary TEXT NULL,
    called110     TINYINT NOT NULL DEFAULT 0,
    called110_by  VARCHAR(80) NOT NULL DEFAULT '',
    called119     TINYINT NOT NULL DEFAULT 0,
    called119_by  VARCHAR(80) NOT NULL DEFAULT '',
    call_state    ENUM('none','calling','talking','done') NOT NULL DEFAULT 'none', -- 緊急連絡先への電話
    call_result_at INT UNSIGNED NULL,      -- 接続（応答／不通確定）の予定時刻
    call_reveal_at INT UNSIGNED NULL,      -- 通話中: 結論の反映予定時刻
    call_line     TEXT NULL,               -- 通話中: 相手の発話文（読み上げ用。結論は含まない）
    call_pending  TEXT NULL,               -- 通話中: 保留中の結論（JSON。画面には出さない）
    call_outcome  VARCHAR(255) NULL,
    msg_viewed    TINYINT NOT NULL DEFAULT 0, -- 端末側で事案メッセージ表示済みか
    accident_at   INT UNSIGNED NULL,       -- 交通事故の発生予定時刻（出動指令のたびに判定。NULL=なし）
    accident      TINYINT NOT NULL DEFAULT 0, -- この案件で交通事故が発生したことがあるか
    accident_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at    INT UNSIGNED NOT NULL,
    claimed_at    INT UNSIGNED NULL,
    dispatched_at INT UNSIGNED NULL,
    arrived_at    INT UNSIGNED NULL,
    search_at     INT UNSIGNED NULL,       -- 検索開始時刻（経過表示用）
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

-- 入電（管制への電話。着信中は内容を表示しない）
CREATE TABLE IF NOT EXISTS console_calls (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id    INT UNSIGNED NOT NULL,
    case_id     INT UNSIGNED NULL,         -- 案件に紐づく入電のみ
    kind        VARCHAR(16) NOT NULL DEFAULT 'customer', -- customer=物件・契約先（廃止） / callback=折り返し / unit=隊員 / accident=交通事故 / lock=施錠完了・unlock=解錠完了（どちらも案件なし）
    from_label  VARCHAR(128) NOT NULL,     -- 例: ○○ビル 管理人
    prop_name   VARCHAR(96) NOT NULL DEFAULT '',
    content     TEXT NOT NULL,             -- 入電の全文（確認するまで画面に出さない）
    state       ENUM('ringing','done','closed') NOT NULL DEFAULT 'ringing',
    method      VARCHAR(16) NULL,          -- voice / text（確認方法）
    created_at  INT UNSIGNED NOT NULL,
    answered_at INT UNSIGNED NULL,
    answered_by VARCHAR(80) NULL,          -- 応答した管制員（施錠完了の入電は宛先なしのため）
    PRIMARY KEY (id),
    KEY idx_shift_state (shift_id, state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 警備鍵の貸出・返納（隊員端末）
CREATE TABLE IF NOT EXISTS key_loans (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id    INT UNSIGNED NOT NULL,
    station_id  INT UNSIGNED NOT NULL,
    property_id INT UNSIGNED NOT NULL,
    key_label   VARCHAR(16) NOT NULL,      -- 例: K-1234
    borrower    VARCHAR(64) NOT NULL,      -- 借りる人の名前（隊員が入力）
    unit_label  VARCHAR(48) NOT NULL DEFAULT '',  -- 記録した隊員
    out_at      INT UNSIGNED NOT NULL,
    back_at     INT UNSIGNED NULL,         -- NULL=貸出中
    PRIMARY KEY (id),
    KEY idx_shift_station (shift_id, station_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 施解錠リスト（計画業務）: 朝にまとめて立つ「解錠時間＋施錠時間」のペアの台帳
CREATE TABLE IF NOT EXISTS lock_duties (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    shift_id       INT UNSIGNED NOT NULL,
    duty_date      VARCHAR(10) NOT NULL,   -- 対象日 'Y-m-d'
    property_id    INT UNSIGNED NOT NULL,
    prop_name      VARCHAR(96) NOT NULL DEFAULT '',
    station_id     INT UNSIGNED NOT NULL,  -- 管轄待機所（この待機所の隊員が処理する）
    place          VARCHAR(32) NOT NULL DEFAULT '',  -- 玄関 / MDF / EPS など
    unlock_at      INT UNSIGNED NOT NULL,
    lock_at        INT UNSIGNED NOT NULL,
    state          ENUM('pending','sent','unlocked','done') NOT NULL DEFAULT 'pending',
    sent_by        VARCHAR(80) NULL,
    sent_at        INT UNSIGNED NULL,
    unlock_unit    VARCHAR(48) NULL,
    unlock_done_at INT UNSIGNED NULL,
    lock_unit      VARCHAR(48) NULL,
    lock_done_at   INT UNSIGNED NULL,
    PRIMARY KEY (id),
    KEY idx_shift_date (shift_id, duty_date),
    KEY idx_shift_state (shift_id, state)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 端末からの連絡（物資連絡・業務支援）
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

-- 道路ルート（OSRM）: 待機所→物件の経路をサーバー側に保持し、卓・端末で共有する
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

-- スキーマ版数管理（マイグレーション適用状況。tools/migrate.php が参照・更新する）
CREATE TABLE IF NOT EXISTS schema_version (
    version    INT UNSIGNED NOT NULL,
    applied_at INT UNSIGNED NOT NULL,
    PRIMARY KEY (version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO schema_version (version, applied_at) VALUES (18, UNIX_TIMESTAMP())
    ON DUPLICATE KEY UPDATE version = version;

-- 世界のメタ情報（遅延tickの最終実行時刻など、キー・バリュー）
CREATE TABLE IF NOT EXISTS world_meta (
    k VARCHAR(64) NOT NULL,
    v VARCHAR(255) NOT NULL,
    PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
