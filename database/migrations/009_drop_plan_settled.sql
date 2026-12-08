-- "Paid off early" only zeroed the balance in the list: the card bill and the projection kept charging the plan.
-- Paying off early is now done with the last payment month. A plan marked as paid off that still runs ends last month.
UPDATE installment_plans
  SET end_month = GREATEST(start_month, DATE_FORMAT(CURDATE() - INTERVAL 1 MONTH, '%Y-%m'))
  WHERE settled = 1 AND end_month >= DATE_FORMAT(CURDATE(), '%Y-%m');

ALTER TABLE installment_plans DROP COLUMN settled;
