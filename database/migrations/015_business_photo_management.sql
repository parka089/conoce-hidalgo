ALTER TABLE business_photos
    ADD COLUMN display_order INT NOT NULL DEFAULT 0 AFTER file_path,
    ADD COLUMN is_cover BOOLEAN NOT NULL DEFAULT FALSE AFTER display_order;

UPDATE business_photos
SET display_order = id;

UPDATE business_photos p
INNER JOIN (
    SELECT business_id, MIN(id) AS first_photo_id
    FROM business_photos
    GROUP BY business_id
) first_photo ON first_photo.business_id = p.business_id
SET p.is_cover = (p.id = first_photo.first_photo_id);
