ALTER TABLE businesses
    ADD COLUMN comments_enabled BOOLEAN NOT NULL DEFAULT TRUE AFTER is_published;
