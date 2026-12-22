-- 物件の日次サイクル: 次回警戒開始の絶対時刻（終了時刻＋その日の遅れ）
ALTER TABLE properties ADD COLUMN arm_next INT NULL;
