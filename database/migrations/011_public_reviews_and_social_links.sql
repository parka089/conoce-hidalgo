ALTER TABLE businesses
    ADD COLUMN facebook_url VARCHAR(255) NULL AFTER social_url,
    ADD COLUMN instagram_url VARCHAR(255) NULL AFTER facebook_url,
    ADD COLUMN whatsapp_phone VARCHAR(30) NULL AFTER instagram_url;

ALTER TABLE reviews
    MODIFY COLUMN user_id INT NULL,
    ADD COLUMN reviewer_name VARCHAR(120) NULL AFTER user_id;
