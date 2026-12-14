CREATE DATABASE IF NOT EXISTS conoce_hidalgo;
USE conoce_hidalgo;

CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(150) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('superadmin', 'negocio', 'usuario') NOT NULL,
    status ENUM('activo', 'pendiente', 'bloqueado') DEFAULT 'pendiente',
    terms_accepted_at DATETIME NULL,
    terms_version VARCHAR(20) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE business_categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL UNIQUE,
    status ENUM('activo', 'inactivo') NOT NULL DEFAULT 'activo',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

INSERT INTO business_categories (name) VALUES
    ('Agencias y Viajes'),
    ('Alimentos y Bebidas'),
    ('Automotriz y Vehículos'),
    ('Belleza y Cuidado Personal'),
    ('Centros Nocturnos y Bares'),
    ('Comida Mexicana y Local'),
    ('Deportes y Gimnasios'),
    ('Emprendedores y Pymes'),
    ('Eventos y Salones de Fiesta'),
    ('Hogar y Construcción'),
    ('Hospedaje y Hoteles'),
    ('Industria y Comercializadoras'),
    ('Mascotas y Veterinaria'),
    ('Moda y Accesorios'),
    ('Salud y Medicina'),
    ('Servicios Profesionales'),
    ('Tecnología y Educación'),
    ('Turismo y Atracciones');

CREATE TABLE password_reset_codes (
    user_id INT PRIMARY KEY,
    code_hash VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    last_sent_at DATETIME NOT NULL,
    send_count TINYINT UNSIGNED NOT NULL DEFAULT 1,
    send_window_started_at DATETIME NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE businesses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    name VARCHAR(150) NOT NULL,
    category VARCHAR(80) NOT NULL,
    municipality VARCHAR(80) NOT NULL,
    address VARCHAR(255) NOT NULL,
    phone VARCHAR(30),
    website VARCHAR(255),
    description TEXT,
    verification_status ENUM('pendiente', 'aprobado', 'rechazado') DEFAULT 'pendiente',
    rejection_reason TEXT NULL,
    suspension_reason TEXT NULL,
    preferred_plan VARCHAR(20) NOT NULL DEFAULT 'inicial_6_meses',
    legal_name VARCHAR(150),
    subcategory VARCHAR(100),
    neighborhood VARCHAR(120),
    postal_code VARCHAR(10),
    contact_email VARCHAR(150),
    social_url VARCHAR(255),
    facebook_url VARCHAR(255),
    instagram_url VARCHAR(255),
    tiktok_url VARCHAR(255) NULL,
    whatsapp_phone VARCHAR(30),
    business_hours TEXT,
    video_path VARCHAR(255) NULL,
    menu_pdf_path VARCHAR(255) NULL,
    logo_path VARCHAR(255) NULL,
    is_published BOOLEAN DEFAULT FALSE,
    comments_enabled BOOLEAN NOT NULL DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_businesses_public_created (is_published, verification_status, created_at, id),
    FOREIGN KEY (user_id) REFERENCES users(id)
);

CREATE TABLE business_photos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    business_id INT NOT NULL,
    file_path VARCHAR(255) NOT NULL,
    display_order INT NOT NULL DEFAULT 0,
    is_cover BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_business_photos_listing (business_id, is_cover, display_order, id),
    FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
);

CREATE TABLE business_visits (
    id INT AUTO_INCREMENT PRIMARY KEY,
    business_id INT NOT NULL,
    reviewer_id INT NOT NULL,
    visit_date DATETIME NOT NULL,
    evidence_url VARCHAR(255),
    notes TEXT,
    decision ENUM('aprobado', 'rechazado') NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_business_visits_review (business_id, reviewer_id, visit_date),
    FOREIGN KEY (business_id) REFERENCES businesses(id),
    FOREIGN KEY (reviewer_id) REFERENCES users(id)
);

CREATE TABLE coupons (
    id INT AUTO_INCREMENT PRIMARY KEY,
    business_id INT NOT NULL,
    title VARCHAR(150) NOT NULL,
    description TEXT NOT NULL,
    discount_value DECIMAL(10,2) DEFAULT 0,
    valid_from DATETIME NOT NULL,
    valid_until DATETIME NOT NULL,
    redemption_limit INT DEFAULT 0,
    status ENUM('activo', 'inactivo', 'caducado') DEFAULT 'activo',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_coupons_business_active (business_id, status, valid_from, valid_until),
    FOREIGN KEY (business_id) REFERENCES businesses(id)
);

CREATE TABLE business_announcements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    business_id INT NOT NULL,
    title VARCHAR(150) NOT NULL,
    content TEXT NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    status ENUM('activo', 'inactivo') DEFAULT 'inactivo',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_announcements_business_active (business_id, status, starts_at, ends_at),
    FOREIGN KEY (business_id) REFERENCES businesses(id)
);

CREATE TABLE site_announcements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    content TEXT NOT NULL,
    media_path VARCHAR(255) NULL,
    media_type ENUM('imagen', 'video') NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    status ENUM('activo', 'inactivo') NOT NULL DEFAULT 'activo',
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_site_announcements_public (status, starts_at, ends_at),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);

CREATE TABLE business_menu_items (
    id INT AUTO_INCREMENT PRIMARY KEY,
    business_id INT NOT NULL,
    name VARCHAR(150) NOT NULL,
    description TEXT NULL,
    price DECIMAL(10,2) NULL,
    status ENUM('activo', 'inactivo') NOT NULL DEFAULT 'inactivo',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (business_id) REFERENCES businesses(id) ON DELETE CASCADE
);

CREATE TABLE reviews (
    id INT AUTO_INCREMENT PRIMARY KEY,
    business_id INT NOT NULL,
    user_id INT NULL,
    reviewer_name VARCHAR(120) NULL,
    rating TINYINT NOT NULL,
    comment TEXT,
    business_reply TEXT NULL,
    business_replied_at DATETIME NULL,
    moderation_status ENUM('pendiente', 'aprobado', 'rechazado') DEFAULT 'pendiente',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_reviews_business_moderation_created (business_id, moderation_status, created_at, id),
    FOREIGN KEY (business_id) REFERENCES businesses(id),
    FOREIGN KEY (user_id) REFERENCES users(id)
);

CREATE TABLE review_likes (
    review_id INT NOT NULL,
    voter_token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (review_id, voter_token_hash),
    FOREIGN KEY (review_id) REFERENCES reviews(id) ON DELETE CASCADE
);

CREATE TABLE subscriptions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    business_id INT NOT NULL,
    provider VARCHAR(50) NOT NULL,
    status ENUM('activa', 'pendiente', 'cancelada') DEFAULT 'pendiente',
    start_date DATETIME NOT NULL,
    end_date DATETIME,
    amount DECIMAL(10,2) NOT NULL,
    plan_code VARCHAR(20),
    external_reference VARCHAR(100) UNIQUE,
    provider_subscription_id VARCHAR(100) UNIQUE,
    provider_preference_id VARCHAR(100) UNIQUE,
    provider_payment_id VARCHAR(100) UNIQUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_subscriptions_business_status_end (business_id, status, end_date),
    FOREIGN KEY (business_id) REFERENCES businesses(id)
);

CREATE TABLE subscription_invoices (
    id INT AUTO_INCREMENT PRIMARY KEY,
    subscription_id INT NOT NULL UNIQUE,
    status ENUM('generando', 'timbrada', 'error', 'incierta') NOT NULL DEFAULT 'generando',
    receiver_rfc VARCHAR(13) NOT NULL,
    receiver_name VARCHAR(150) NOT NULL,
    receiver_regime VARCHAR(3) NOT NULL,
    receiver_postal_code CHAR(5) NOT NULL,
    receiver_cfdi_use VARCHAR(3) NOT NULL,
    receiver_email VARCHAR(150) NOT NULL,
    payment_form VARCHAR(2) NOT NULL,
    facturama_id VARCHAR(100) NULL,
    cfdi_uuid CHAR(36) NULL,
    error_message VARCHAR(500) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (subscription_id) REFERENCES subscriptions(id) ON DELETE CASCADE
);
