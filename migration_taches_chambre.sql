-- Yodel : rattacher une tâche à une chambre (à importer UNE SEULE FOIS dans phpMyAdmin, base « yodel »)
-- Prérequis : la table yodel_chambres doit exister.
USE yodel;

ALTER TABLE yodel_taches
    ADD COLUMN chambre_id INT UNSIGNED NULL AFTER service_id,   -- facultatif : une tâche n'a pas forcément de chambre
    ADD KEY idx_taches_chambre (chambre_id);

-- Une chambre qui a des tâches ne peut pas être supprimée (RESTRICT).
-- Si cette ligne échoue (erreur 1215), vérifie que yodel_chambres.id est bien INT UNSIGNED.
ALTER TABLE yodel_taches
    ADD CONSTRAINT fk_taches_chambre FOREIGN KEY (chambre_id) REFERENCES yodel_chambres (id) ON DELETE RESTRICT;
