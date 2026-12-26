-- 0017: 朝の解除を物件ごとの解除時刻方式にする
-- 物件ごとに 7:00–9:30 から引いた次回解除の絶対時刻を持つ
-- （警戒開始の arm_next と対。既存の物件は NULL で入り、世界の進行時に補われる）
ALTER TABLE properties ADD COLUMN disarm_next INT NULL;
