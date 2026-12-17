-- Yodel : historique et notifications partagés (à importer dans phpMyAdmin, base « yodel »)
-- Ces deux tables existent déjà si tu as importé database.sql ; ce fichier ne fait rien dans ce cas (CREATE TABLE IF NOT EXISTS).
USE yodel;

CREATE TABLE IF NOT EXISTS yodel_notifications (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    utilisateur_id  INT UNSIGNED NOT NULL,                 -- destinataire
    tache_id        INT UNSIGNED NULL,
    message         VARCHAR(255) NOT NULL,
    lu              TINYINT(1) NOT NULL DEFAULT 0,
    cree_le         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_notif_user (utilisateur_id, lu),
    CONSTRAINT fk_notif_user  FOREIGN KEY (utilisateur_id) REFERENCES yodel_utilisateurs (id) ON DELETE CASCADE,
    CONSTRAINT fk_notif_tache FOREIGN KEY (tache_id) REFERENCES yodel_taches (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS yodel_historique (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    utilisateur_id  INT UNSIGNED NULL,                     -- auteur du changement
    auteur_nom      VARCHAR(100) NOT NULL DEFAULT '',      -- conservé même si le compte est supprimé
    tache_id        INT UNSIGNED NULL,
    message         VARCHAR(255) NOT NULL,
    cree_le         TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_histo_tache (tache_id),
    KEY idx_histo_date (cree_le),
    CONSTRAINT fk_histo_user  FOREIGN KEY (utilisateur_id) REFERENCES yodel_utilisateurs (id) ON DELETE SET NULL,
    CONSTRAINT fk_histo_tache FOREIGN KEY (tache_id) REFERENCES yodel_taches (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
