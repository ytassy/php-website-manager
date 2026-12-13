-- Jeu de démonstration minimal. Les lots suivants y ajouteront les tables
-- nécessaires aux tests de sauvegarde et de restauration.
CREATE DATABASE IF NOT EXISTS wm_demo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE wm_demo;

CREATE TABLE IF NOT EXISTS demo_users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(190) NOT NULL,
    display_name VARCHAR(80) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_demo_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO demo_users (email, display_name) VALUES
    ('alice@example.test', 'Alice'),
    ('bob@example.test', 'Bob')
ON DUPLICATE KEY UPDATE display_name = VALUES(display_name);

-- Table utilisée par la source de sauvegarde de démonstration.
USE wm_dev;

CREATE TABLE IF NOT EXISTS demo_notes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    email VARCHAR(190) NOT NULL,
    note TEXT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO demo_notes (email, note) VALUES
    ('demo@example.test', 'Première note de démonstration'),
    ('admin@example.test', 'Deuxième note');
