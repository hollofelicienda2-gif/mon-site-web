-- Yodel : mot de passe oublié (à importer dans phpMyAdmin, base « yodel »)
USE yodel;

CREATE TABLE IF NOT EXISTS yodel_reinitialisations (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    utilisateur_id  INT UNSIGNED NOT NULL,
    token_hash      CHAR(64) NOT NULL,                     -- SHA-256 du jeton (le jeton en clair n'est jamais stocké)
    expire_le       DATETIME NOT NULL,
    cree_le         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_reset_token (token_hash),
    KEY idx_reset_user (utilisateur_id, cree_le),
    CONSTRAINT fk_reset_user FOREIGN KEY (utilisateur_id) REFERENCES yodel_utilisateurs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
