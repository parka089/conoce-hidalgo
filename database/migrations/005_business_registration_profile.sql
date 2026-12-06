ALTER TABLE businesses
    ADD COLUMN legal_name VARCHAR(150) NULL,
    ADD COLUMN subcategory VARCHAR(100) NULL,
    ADD COLUMN neighborhood VARCHAR(120) NULL,
    ADD COLUMN postal_code VARCHAR(10) NULL,
    ADD COLUMN contact_email VARCHAR(150) NULL,
    ADD COLUMN social_url VARCHAR(255) NULL,
    ADD COLUMN business_hours VARCHAR(150) NULL;

CREATE TABLE IF NOT EXISTS business_photos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    business_id INT NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
);