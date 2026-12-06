CREATE TABLE IF NOT EXISTS business_categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(80) NOT NULL UNIQUE,
    status ENUM('activo', 'inactivo') NOT NULL DEFAULT 'activo',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

INSERT IGNORE INTO business_categories (name) VALUES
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

CREATE TABLE IF NOT EXISTS site_announcements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    content TEXT NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    status ENUM('activo', 'inactivo') NOT NULL DEFAULT 'activo',
    created_by INT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_site_announcements_public (status, starts_at, ends_at),
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
);
