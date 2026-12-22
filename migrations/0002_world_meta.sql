-- 0002: 世界のメタ情報テーブル（遅延tickの最終実行時刻などを保持）
CREATE TABLE IF NOT EXISTS world_meta (
    k VARCHAR(64) NOT NULL,
    v VARCHAR(255) NOT NULL,
    PRIMARY KEY (k)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
