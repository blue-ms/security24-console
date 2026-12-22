-- 0007: 現場報告の管制員承認（ブルーの指示）
-- 報告済み案件は、担当管制員が現場報告を確認して承認するまで隊員は帰投できない。
-- 承認の記録（時刻と承認者）を cases に持つ。
ALTER TABLE cases
  ADD COLUMN report_approved_at INT NULL,
  ADD COLUMN report_approved_by VARCHAR(64) NULL;
