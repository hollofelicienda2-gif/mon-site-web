-- Yodel : base de données (utilisateurs, services, tâches, notifications, historique, droits, paramètres)
-- À importer dans phpMyAdmin (onglet « Importer ») ou : mysql -u root < database.sql

SET NAMES utf8mb4;
CREATE DATABASE IF NOT EXISTS yodel CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE yodel;

CREATE TABLE IF NOT EXISTS yodel_utilisateurs (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nom           VARCHAR(100) NOT NULL,
    email         VARCHAR(190) NOT NULL,
    mot_de_passe  VARCHAR(255) NOT NULL,          -- hash bcrypt (password_hash), jamais en clair
    role          VARCHAR(30)  NOT NULL,                 -- Administrateur | Responsable | Employé | Direction (validé par api.php)
    service       VARCHAR(100) NOT NULL DEFAULT '',
    actif         TINYINT(1) NOT NULL DEFAULT 1,
    cree_le       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modifie_le    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Comptes de démonstration (mot de passe : 1234) — à changer ou supprimer avant mise en service
INSERT IGNORE INTO yodel_utilisateurs (id, nom, email, mot_de_passe, role, service, actif) VALUES
(1, 'Administrateur Yodel', 'admin@yodel.ci',     '$2y$10$tqHa.kWj6mBLKLz5A8UZXOdm0nfQvbmcN92sH3HUjUxIptYwXR3q.', 'Administrateur', 'Direction',    1),
(2, 'Kouassi Awa',          'resp@yodel.ci',      '$2y$10$tqHa.kWj6mBLKLz5A8UZXOdm0nfQvbmcN92sH3HUjUxIptYwXR3q.', 'Responsable',    'Réception',    1),
(3, 'Traoré Ibrahim',       'employe@yodel.ci',   '$2y$10$tqHa.kWj6mBLKLz5A8UZXOdm0nfQvbmcN92sH3HUjUxIptYwXR3q.', 'Employé',        'Maintenance',  1),
(4, 'Koné Mariam',          'employe2@yodel.ci',  '$2y$10$tqHa.kWj6mBLKLz5A8UZXOdm0nfQvbmcN92sH3HUjUxIptYwXR3q.', 'Employé',        'Housekeeping', 1),
(5, 'Yao Directeur',        'direction@yodel.ci', '$2y$10$tqHa.kWj6mBLKLz5A8UZXOdm0nfQvbmcN92sH3HUjUxIptYwXR3q.', 'Direction',      'Direction',    1);

-- ================= SERVICES =================
CREATE TABLE IF NOT EXISTS yodel_services (
    id       INT UNSIGNED NOT NULL AUTO_INCREMENT,
    nom      VARCHAR(100) NOT NULL,
    cree_le  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_service_nom (nom)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO yodel_services (id, nom) VALUES
(1, 'Réception'), (2, 'Housekeeping'), (3, 'Maintenance'), (4, 'Restauration'), (5, 'Direction');

-- ================= TÂCHES =================
CREATE TABLE IF NOT EXISTS yodel_taches (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    titre       VARCHAR(190) NOT NULL,
    service_id  INT UNSIGNED NOT NULL,
    priorite    VARCHAR(10)  NOT NULL DEFAULT 'Normale',   -- Faible | Normale | Haute | Urgente (validé par api.php)
    echeance    DATE NOT NULL,
    statut      VARCHAR(20)  NOT NULL DEFAULT 'À faire',   -- À faire | En cours | Terminée | Validée (validé par api.php)
    cree_par    INT UNSIGNED NULL,
    cree_le     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modifie_le  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_taches_service (service_id),
    CONSTRAINT fk_taches_service FOREIGN KEY (service_id) REFERENCES yodel_services (id) ON DELETE RESTRICT,
    CONSTRAINT fk_taches_createur FOREIGN KEY (cree_par) REFERENCES yodel_utilisateurs (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Affectation d'une tâche à un ou plusieurs employés
CREATE TABLE IF NOT EXISTS yodel_taches_affectations (
    tache_id        INT UNSIGNED NOT NULL,
    utilisateur_id  INT UNSIGNED NOT NULL,
    PRIMARY KEY (tache_id, utilisateur_id),
    CONSTRAINT fk_aff_tache FOREIGN KEY (tache_id) REFERENCES yodel_taches (id) ON DELETE CASCADE,
    CONSTRAINT fk_aff_user  FOREIGN KEY (utilisateur_id) REFERENCES yodel_utilisateurs (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tâches de démonstration
INSERT IGNORE INTO yodel_taches (id, titre, service_id, priorite, echeance, statut, cree_par) VALUES
(1, 'Réparer la climatisation chambre 12', 3, 'Haute',   '2026-10-10', 'En cours', 2),
(2, 'Nettoyer la chambre 204',             2, 'Normale', '2026-10-05', 'À faire',  2);
INSERT IGNORE INTO yodel_taches_affectations (tache_id, utilisateur_id) VALUES (1, 3), (2, 4);

-- ================= NOTIFICATIONS =================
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

-- ================= HISTORIQUE =================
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

-- ================= DROITS PAR RÔLE =================
CREATE TABLE IF NOT EXISTS yodel_droits (
    role   VARCHAR(30) NOT NULL,
    droit  VARCHAR(30) NOT NULL,                           -- users | roles | services | params | gerer | statut | recherche | dashboard | historique | notifs | planning | profil
    PRIMARY KEY (role, droit)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO yodel_droits (role, droit) VALUES
('Administrateur', 'users'), ('Administrateur', 'roles'), ('Administrateur', 'services'), ('Administrateur', 'params'),
('Administrateur', 'profil'), ('Administrateur', 'historique'),
('Responsable', 'gerer'), ('Responsable', 'statut'), ('Responsable', 'recherche'), ('Responsable', 'dashboard'),
('Responsable', 'historique'), ('Responsable', 'notifs'), ('Responsable', 'planning'), ('Responsable', 'profil'),
('Employé', 'statut'), ('Employé', 'notifs'), ('Employé', 'planning'), ('Employé', 'profil'),
('Direction', 'recherche'), ('Direction', 'dashboard'), ('Direction', 'historique'), ('Direction', 'planning'), ('Direction', 'profil');

-- ================= PARAMÈTRES =================
CREATE TABLE IF NOT EXISTS yodel_parametres (
    cle         VARCHAR(50)  NOT NULL,
    valeur      VARCHAR(255) NOT NULL DEFAULT '',
    modifie_le  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (cle)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO yodel_parametres (cle, valeur) VALUES ('nom_hotel', 'Gestion hôtelière');
