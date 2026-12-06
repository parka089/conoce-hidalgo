ALTER TABLE reviews
    ADD COLUMN business_reply TEXT NULL AFTER comment,
    ADD COLUMN business_replied_at DATETIME NULL AFTER business_reply;