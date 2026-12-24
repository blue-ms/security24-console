-- 0016: 施解錠契約のある物件
-- 契約はセンサー数（ゾーン数）の少ない物件に付ける（新規勤務では生成時に
-- ゾーン数3以下で判定する）。既存物件はゾーン数が一律6のため、移行措置
-- として小規模な種別に契約を付ける
ALTER TABLE properties ADD COLUMN lock_contract TINYINT(1) NOT NULL DEFAULT 0;
UPDATE properties SET lock_contract = 1 WHERE kind_tail IN ('薬局', '診療所', '集会所', '会館', 'コンビニ', '店舗');
