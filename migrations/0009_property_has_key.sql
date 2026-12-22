-- 物件ごとの鍵の有無（ブルーの指示）。既存の物件は鍵ありとして扱う
ALTER TABLE properties ADD COLUMN has_key TINYINT(1) NOT NULL DEFAULT 1;
