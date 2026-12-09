ALTER TABLE people
  ADD spending_income_until CHAR(7) NULL COMMENT 'Last month whose spending counts as income (YYYY-MM); NULL: no end' AFTER spending_is_income;
