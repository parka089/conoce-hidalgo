ALTER TABLE site_announcements
    ADD COLUMN media_path VARCHAR(255) NULL AFTER content,
    ADD COLUMN media_type ENUM('imagen', 'video') NULL AFTER media_path;
