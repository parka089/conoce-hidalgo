ALTER TABLE businesses
    ADD COLUMN preferred_plan VARCHAR(20) NOT NULL DEFAULT 'anual' AFTER rejection_reason;