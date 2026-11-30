ALTER TABLE debts
  ADD start_month CHAR(7) NULL COMMENT 'First month to set aside (YYYY-MM); NULL: the month after the purchase' AFTER purchased_on;
