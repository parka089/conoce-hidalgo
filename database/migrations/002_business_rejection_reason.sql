ALTER TABLE businesses
    ADD COLUMN rejection_reason TEXT NULL AFTER verification_status;