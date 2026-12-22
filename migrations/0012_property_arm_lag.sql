-- 警戒開始の遅れ（セット忘れの素）: 終了時刻から実際に警戒開始するまでの遅れ分
ALTER TABLE properties ADD COLUMN arm_lag INT NOT NULL DEFAULT 0;
