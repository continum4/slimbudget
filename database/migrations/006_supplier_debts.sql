CREATE TABLE debts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  concept VARCHAR(120) NOT NULL,
  supplier VARCHAR(80) NULL,
  category_id INT UNSIGNED NOT NULL COMMENT 'Where its payments are recorded and budgeted',
  total_amount DECIMAL(12,2) NOT NULL,
  purchased_on DATE NOT NULL,
  due_on DATE NOT NULL COMMENT 'Pay the whole balance by this date; the amounts are free',
  note VARCHAR(255) NULL,
  KEY (due_on),
  FOREIGN KEY (category_id) REFERENCES categories(id)
) ENGINE=InnoDB;

ALTER TABLE expenses
  ADD debt_id INT UNSIGNED NULL COMMENT 'Payment towards a supplier debt' AFTER bill_id,
  ADD FOREIGN KEY (debt_id) REFERENCES debts(id) ON DELETE SET NULL;
