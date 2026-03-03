-- ============================================
--  FASE 5: Múltiples precios + Alertas
--  Ejecuta esto en phpMyAdmin > abarrotes_db > SQL
-- ============================================

USE abarrotes_db;

-- Agregar precio de mayoreo y cantidad mínima para mayoreo
ALTER TABLE productos
  ADD COLUMN precio_mayoreo DECIMAL(10,2) DEFAULT NULL AFTER precio,
  ADD COLUMN qty_mayoreo    INT DEFAULT 6 AFTER precio_mayoreo,
  ADD COLUMN notas          VARCHAR(255) DEFAULT NULL;

-- Tabla de configuración de alertas por correo/WhatsApp
CREATE TABLE IF NOT EXISTS alertas_config (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  tipo        ENUM('email','whatsapp') DEFAULT 'email',
  destino     VARCHAR(150) NOT NULL,
  activo      TINYINT(1) DEFAULT 1,
  alerta_stock TINYINT(1) DEFAULT 1,
  alerta_ventas TINYINT(1) DEFAULT 0,
  created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Tabla de log de alertas enviadas
CREATE TABLE IF NOT EXISTS alertas_log (
  id          INT AUTO_INCREMENT PRIMARY KEY,
  tipo        VARCHAR(30),
  mensaje     TEXT,
  enviado_a   VARCHAR(150),
  resultado   ENUM('ok','error') DEFAULT 'ok',
  created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- Insertar config de ejemplo (cámbiala con tus datos reales)
INSERT INTO alertas_config (tipo, destino, activo, alerta_stock, alerta_ventas) VALUES
('email', 'donpepe@gmail.com', 1, 1, 0);
