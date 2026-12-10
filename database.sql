-- Walk-Pet: base de datos para MySQL Workbench
-- Ejecuta este script completo (Ctrl+Shift+Enter) en una conexión a tu servidor MySQL.
-- Es seguro ejecutarlo sobre una base ya existente: no borra datos.

CREATE DATABASE IF NOT EXISTS walkpet
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE walkpet;

-- Datos comunes a dueños, paseadores y administradores
CREATE TABLE IF NOT EXISTS usuarios (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nombre        VARCHAR(100) NOT NULL,
  telefono      VARCHAR(20)  NOT NULL,
  correo        VARCHAR(150) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  rol           ENUM('dueno','paseador','admin') NOT NULL,
  creado_en     TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Si la tabla ya existía con los roles anteriores, esta línea agrega el rol 'admin'.
ALTER TABLE usuarios MODIFY rol ENUM('dueno','paseador','admin') NOT NULL;

-- Mascota del dueño (1 por dueño en el formulario actual)
CREATE TABLE IF NOT EXISTS mascotas (
  id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  usuario_id INT UNSIGNED NOT NULL,
  nombre     VARCHAR(60)  NOT NULL,
  tipo       VARCHAR(80)  NOT NULL,
  edad       TINYINT UNSIGNED NOT NULL,
  tamano     ENUM('Pequeño','Mediano','Grande') NOT NULL DEFAULT 'Mediano',
  notas      TEXT NULL,
  FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Datos profesionales del paseador (se crean cuando un administrador aprueba la solicitud)
CREATE TABLE IF NOT EXISTS paseadores (
  usuario_id  INT UNSIGNED PRIMARY KEY,
  experiencia ENUM('Sin experiencia','Menos de 1 año','1 a 3 años','Más de 3 años') NOT NULL,
  tarifa      INT UNSIGNED NOT NULL,
  descripcion TEXT NULL,
  FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Dueños que pidieron ser paseadores ("Quiero ser paseador"), pendientes de revisión.
-- Al aprobarse, la fila se elimina y el usuario pasa a la tabla paseadores.
CREATE TABLE IF NOT EXISTS solicitudes_paseador (
  usuario_id  INT UNSIGNED PRIMARY KEY,
  experiencia ENUM('Sin experiencia','Menos de 1 año','1 a 3 años','Más de 3 años') NOT NULL,
  tarifa      INT UNSIGNED NOT NULL,
  descripcion TEXT NULL,
  estado      ENUM('pendiente','rechazada') NOT NULL DEFAULT 'pendiente',
  creado_en   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Solicitudes de paseo (dueño -> paseador) y aceptaciones (paseador -> mascota)
CREATE TABLE IF NOT EXISTS solicitudes (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  solicitante_id  INT UNSIGNED NOT NULL,
  destinatario_id INT UNSIGNED NOT NULL,
  estado          ENUM('pendiente','aceptada','rechazada','completada') NOT NULL DEFAULT 'pendiente',
  creado_en       TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_par (solicitante_id, destinatario_id),
  FOREIGN KEY (solicitante_id)  REFERENCES usuarios(id) ON DELETE CASCADE,
  FOREIGN KEY (destinatario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Administrador inicial. Los administradores NO se registran desde la web.
--   Correo:     admin@walkpet.com
--   Contraseña: Admin12345   (cámbiala desde "Mi perfil" después de entrar)
INSERT IGNORE INTO usuarios (nombre, telefono, correo, password_hash, rol)
VALUES ('Administrador', '3000000000', 'admin@walkpet.com',
        '$2y$10$LAXp.3rz/j9YeKygJL9nKOWvKE4b6AomneMtHkdQa7izs/F0u6qtm', 'admin');