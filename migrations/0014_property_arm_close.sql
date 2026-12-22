-- 日次サイクル: 保留中の警戒開始が属する終了時刻（未セット判定とセットミスの基準）
ALTER TABLE properties ADD COLUMN arm_close INT NULL;
