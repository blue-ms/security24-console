-- 警戒開始を勤務開始起点ではなく実時刻（退勤・閉店時刻）に紐づける
ALTER TABLE properties ADD COLUMN arm_clock INT NULL;
