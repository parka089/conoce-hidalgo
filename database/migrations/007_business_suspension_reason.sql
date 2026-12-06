ALTER TABLE businesses
    ADD COLUMN suspension_reason TEXT NULL AFTER rejection_reason;