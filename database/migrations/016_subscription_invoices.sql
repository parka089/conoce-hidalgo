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
