-- 物件の警戒状態（正本の armAt 方式）: 警戒開始時刻・現在の警戒状態・深夜の一時解除・朝の解除
ALTER TABLE properties ADD COLUMN arm_at INT NOT NULL DEFAULT 0;
ALTER TABLE properties ADD COLUMN sr VARCHAR(8) NOT NULL DEFAULT 'armed';
ALTER TABLE properties ADD COLUMN night_disarm TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE properties ADD COLUMN morning_disarm TINYINT(1) NOT NULL DEFAULT 0;
