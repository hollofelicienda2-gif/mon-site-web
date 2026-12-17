-- Yodel : messages envoyés depuis la page Contact (à importer dans phpMyAdmin, base « yodel »)
USE yodel;

CREATE TABLE IF NOT EXISTS yodel_messages (
    id        INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nom       VARCHAR(100) NOT NULL,
    email     VARCHAR(190) NOT NULL,
    sujet     VARCHAR(190) NOT NULL,
    message   TEXT NOT NULL,
    ip        VARCHAR(45) NOT NULL DEFAULT '',
    lu        TINYINT(1) NOT NULL DEFAULT 0,
    cree_le   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_msg_ip (ip, cree_le),
    KEY idx_msg_lu (lu, cree_le)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
