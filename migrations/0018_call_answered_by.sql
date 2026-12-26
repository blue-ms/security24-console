-- 0018: 入電に応答した管制員の記録
-- 施錠完了の入電（宛先なし・全管制員の卓で鳴る）で、誰が出たかを残すために使う
ALTER TABLE console_calls ADD COLUMN answered_by VARCHAR(80) NULL;
