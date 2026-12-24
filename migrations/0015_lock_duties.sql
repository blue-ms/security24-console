-- 0015: 施解錠リスト（計画業務）
-- 朝にまとめて立つ、その日の「解錠時間＋施錠時間」のペアの台帳。
-- 管制員が送付し、隊員が自律的に2回の出向（解錠／施錠）で処理する。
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

-- 隊員の施解錠出向（dutyout）と、処理中の施解錠リストへの紐付け
ALTER TABLE units MODIFY status ENUM('standby','keyout','enroute','onscene','searching','reported','returning','accident','offduty','dutyout')
    NOT NULL DEFAULT 'standby';
ALTER TABLE units ADD COLUMN duty_id INT UNSIGNED NULL;
ALTER TABLE units ADD COLUMN duty_phase VARCHAR(8) NULL;
