<?php
// API Yodel : authentification + gestion des utilisateurs (MySQL)
require __DIR__ . '/config.php';

// Jamais d'erreur PHP affichée au visiteur (elles vont dans le journal du serveur)
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

const ROLES = ['Administrateur', 'Responsable', 'Employé', 'Direction'];
const MDP_MIN = 10;
const PHOTO_MAX = 2 * 1024 * 1024; // 2 Mo
const PHOTO_DIR = 'uploads/avatars/';
const TYPES_PIECE = ['Carte nationale d\'identité', 'Passeport', 'Carte consulaire', 'Permis de conduire', 'Titre de séjour', 'Autre'];
const TYPES_CONTRAT = ['CDI', 'CDD', 'Stage', 'Intérim', 'Autre'];
const PRIORITES = ['Faible', 'Normale', 'Haute', 'Urgente'];
const STATUTS = ['À faire', 'En cours', 'Terminée', 'Validée'];
const TYPES_CHAMBRE = ['Simple', 'Double', 'Suite', 'Familiale'];
const STATUTS_CHAMBRE = ['Libre', 'Occupée', 'En nettoyage', 'En maintenance'];
const SERVICE_NETTOYAGE = 'Housekeeping';   // une tâche de ce service en cours met la chambre « En nettoyage »
const SERVICE_MAINTENANCE = 'Maintenance';  // une tâche de ce service en cours met la chambre « En maintenance »
const HEURE_DEBUT_DEFAUT = '08:00'; // début de service : au-delà, l'arrivée émargée est un retard
const HEURE_FIN_DEFAUT = '17:00';   // fin de service : en deçà, le départ émargé est un départ anticipé

date_default_timezone_set('Africa/Abidjan'); // heure officielle des émargements
function connexionHttps(): bool {
    return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') || ($_SERVER['SERVER_PORT'] ?? '') === '443' || FORCE_HTTPS;
}
// IP réelle du visiteur : REMOTE_ADDR, sauf derrière un proxy de confiance déclaré dans la configuration (PROXY_IP_HEADER)
function ipClient(): string {
    if (PROXY_IP_HEADER !== '' && !empty($_SERVER[PROXY_IP_HEADER])) {
        $c = trim(explode(',', (string)$_SERVER[PROXY_IP_HEADER])[0]);
        if (filter_var($c, FILTER_VALIDATE_IP)) return $c;
    }
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

ini_set('session.use_strict_mode', '1');   // refuse un identifiant de session imposé par un tiers
ini_set('session.use_only_cookies', '1');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'secure' => connexionHttps(), 'samesite' => 'Lax']);
session_start();
// Déconnexion automatique après une période d'inactivité
if (isset($_SESSION['derniere_activite']) && time() - (int)$_SESSION['derniere_activite'] > SESSION_IDLE) {
    $_SESSION = [];
    session_regenerate_id(true);
}
$_SESSION['derniere_activite'] = time();
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function longueur(string $s): int { return function_exists('mb_strlen') ? mb_strlen($s) : strlen($s); }

function rep(array $data, int $code = 200): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
function erreur(string $msg, int $code = 400): never { rep(['ok' => false, 'error' => $msg], $code); }

function publicUser(array $u, bool $avecEmail = true): array {
    $r = ['id' => (int)$u['id'], 'nom' => $u['nom'], 'role' => $u['role'], 'service' => $u['service'], 'actif' => (bool)$u['actif']];
    $r['photo'] = !empty($u['photo']) ? PHOTO_DIR . $u['photo'] : null;
    if ($avecEmail) $r['email'] = $u['email'];
    return $r;
}
function supprimerFichierPhoto(?string $nom): void {
    if ($nom && preg_match('/^[a-f0-9]{32}\.(jpg|png|webp)$/', $nom)) @unlink(__DIR__ . '/' . PHOTO_DIR . $nom);
}
// ---- Dossier du personnel (admin uniquement) : le numéro de pièce est chiffré en base (AES-256-GCM) ----
function chiffrer(string $clair): string {
    if ($clair === '') return '';
    if (!function_exists('openssl_encrypt') || !defined('CLE_CHIFFREMENT')) erreur('Chiffrement indisponible : active l\'extension openssl et définis CLE_CHIFFREMENT dans config.php.', 500);
    $iv = random_bytes(12);
    $c = openssl_encrypt($clair, 'aes-256-gcm', hash('sha256', CLE_CHIFFREMENT, true), OPENSSL_RAW_DATA, $iv, $tag);
    return base64_encode($iv . $tag . $c);
}
function dechiffrer(string $stocke): string {
    if ($stocke === '' || !function_exists('openssl_decrypt') || !defined('CLE_CHIFFREMENT')) return '';
    $b = base64_decode($stocke, true);
    if ($b === false || strlen($b) < 29) return '';
    $r = openssl_decrypt(substr($b, 28), 'aes-256-gcm', hash('sha256', CLE_CHIFFREMENT, true), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16));
    return $r === false ? '' : $r;
}
function dateValide(string $d): bool { $x = DateTime::createFromFormat('Y-m-d', $d); return $x && $x->format('Y-m-d') === $d; }
function lireDossier(array $in): ?array { // null = formulaire sans dossier ; sinon valeurs nettoyées
    if (!isset($in['dossier']) || !is_array($in['dossier'])) return null;
    $g = fn(string $k): string => trim((string)($in['dossier'][$k] ?? ''));
    $d = ['telephone' => $g('telephone'), 'date_naissance' => $g('date_naissance'), 'nationalite' => $g('nationalite'),
          'adresse' => $g('adresse'), 'type_piece' => $g('type_piece'), 'numero_piece' => $g('numero_piece'), 'expiration_piece' => $g('expiration_piece')];
    if ($d['telephone'] !== '' && !preg_match('/^[0-9+().\s-]{6,30}$/', $d['telephone'])) erreur('Numéro de téléphone invalide.');
    if (longueur($d['nationalite']) > 60) erreur('Nationalité trop longue (60 caractères max).');
    if (longueur($d['adresse']) > 255) erreur('Adresse trop longue (255 caractères max).');
    if ($d['type_piece'] !== '' && !in_array($d['type_piece'], TYPES_PIECE, true)) erreur('Type de pièce invalide.');
    if ($d['numero_piece'] !== '' && $d['type_piece'] === '') erreur('Choisis le type de la pièce d\'identité.');
    if ($d['numero_piece'] !== '' && !preg_match('/^[A-Za-z0-9 \/.-]{3,50}$/', $d['numero_piece'])) erreur('Numéro de pièce invalide (3 à 50 caractères : lettres, chiffres, espace, / . -).');
    foreach (['date_naissance' => 'Date de naissance', 'expiration_piece' => 'Date d\'expiration'] as $k => $lib) {
        if ($d[$k] !== '' && !dateValide($d[$k])) erreur($lib . ' invalide.');
    }
    if ($d['date_naissance'] !== '' && $d['date_naissance'] > date('Y-m-d')) erreur('La date de naissance ne peut pas être dans le futur.');
    return $d;
}
function enregistrerDossier(int $uid, array $d): void {
    db()->prepare('INSERT INTO yodel_dossiers (utilisateur_id, telephone, date_naissance, nationalite, adresse, type_piece, numero_piece_chiffre, expiration_piece)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE telephone = VALUES(telephone), date_naissance = VALUES(date_naissance), nationalite = VALUES(nationalite),
                       adresse = VALUES(adresse), type_piece = VALUES(type_piece), numero_piece_chiffre = VALUES(numero_piece_chiffre), expiration_piece = VALUES(expiration_piece)')
        ->execute([$uid, $d['telephone'], $d['date_naissance'] ?: null, $d['nationalite'], $d['adresse'], $d['type_piece'], chiffrer($d['numero_piece']), $d['expiration_piece'] ?: null]);
}
// Fiche employé (table yodel_employes) : poste, contrat, dates, contact d'urgence — comptes au rôle « Employé » uniquement
function lireEmploye(array $in): ?array { // null = formulaire sans fiche ; sinon valeurs nettoyées
    if (!isset($in['employe']) || !is_array($in['employe'])) return null;
    $g = fn(string $k): string => trim((string)($in['employe'][$k] ?? ''));
    $e = ['poste' => $g('poste'), 'type_contrat' => $g('type_contrat'), 'date_embauche' => $g('date_embauche'), 'date_fin_contrat' => $g('date_fin_contrat'),
          'urgence_nom' => $g('urgence_nom'), 'urgence_tel' => $g('urgence_tel')];
    if (longueur($e['poste']) > 100) erreur('Poste trop long (100 caractères max).');
    if ($e['type_contrat'] !== '' && !in_array($e['type_contrat'], TYPES_CONTRAT, true)) erreur('Type de contrat invalide.');
    foreach (['date_embauche' => 'Date d\'embauche', 'date_fin_contrat' => 'Date de fin de contrat'] as $k => $lib) {
        if ($e[$k] !== '' && !dateValide($e[$k])) erreur($lib . ' invalide.');
    }
    if ($e['date_embauche'] !== '' && $e['date_fin_contrat'] !== '' && $e['date_fin_contrat'] < $e['date_embauche']) erreur('La fin de contrat ne peut pas précéder la date d\'embauche.');
    if (longueur($e['urgence_nom']) > 100) erreur('Nom du contact d\'urgence trop long (100 caractères max).');
    if ($e['urgence_tel'] !== '' && !preg_match('/^[0-9+().\s-]{6,30}$/', $e['urgence_tel'])) erreur('Numéro du contact d\'urgence invalide.');
    return $e;
}
// Crée la fiche si elle n'existe pas (matricule EMP-0001…) ; si $e est fourni, met aussi à jour ses champs
function enregistrerEmploye(int $uid, ?array $e): void {
    $vide = ['poste' => '', 'type_contrat' => '', 'date_embauche' => '', 'date_fin_contrat' => '', 'urgence_nom' => '', 'urgence_tel' => ''];
    $st = db()->prepare('SELECT 1 FROM yodel_employes WHERE utilisateur_id = ?');
    $st->execute([$uid]);
    if (!$st->fetch()) {
        $d = $e ?? $vide;
        db()->prepare('INSERT INTO yodel_employes (utilisateur_id, matricule, poste, type_contrat, date_embauche, date_fin_contrat, urgence_nom, urgence_tel) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$uid, 'EMP-' . str_pad((string)$uid, 4, '0', STR_PAD_LEFT), $d['poste'], $d['type_contrat'], $d['date_embauche'] ?: null, $d['date_fin_contrat'] ?: null, $d['urgence_nom'], $d['urgence_tel']]);
    } elseif ($e !== null) {
        db()->prepare('UPDATE yodel_employes SET poste = ?, type_contrat = ?, date_embauche = ?, date_fin_contrat = ?, urgence_nom = ?, urgence_tel = ? WHERE utilisateur_id = ?')
            ->execute([$e['poste'], $e['type_contrat'], $e['date_embauche'] ?: null, $e['date_fin_contrat'] ?: null, $e['urgence_nom'], $e['urgence_tel'], $uid]);
    }
}
// ---- Historique et notifications : partagés entre tous les utilisateurs (tables yodel_historique et yodel_notifications) ----
function journaliser(array $acteur, string $message, ?int $tacheId = null): void {
    $message = mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $message)), 0, 255);
    if ($message === '') return;
    if ($tacheId !== null) { // la tâche doit exister (clé étrangère) ; sinon l'entrée est enregistrée sans lien
        $st = db()->prepare('SELECT 1 FROM yodel_taches WHERE id = ?');
        $st->execute([$tacheId]);
        if (!$st->fetch()) $tacheId = null;
    }
    db()->prepare('INSERT INTO yodel_historique (utilisateur_id, auteur_nom, tache_id, message, cree_le) VALUES (?, ?, ?, ?, ?)')
        ->execute([$acteur['id'], $acteur['nom'], $tacheId, $message, date('Y-m-d H:i:s')]); // l'auteur vient de la session, jamais du client
}
function creerNotification(int $uid, string $message, ?int $tacheId = null): void {
    db()->prepare('INSERT INTO yodel_notifications (utilisateur_id, tache_id, message, cree_le) VALUES (?, ?, ?, ?)')
        ->execute([$uid, $tacheId, mb_substr($message, 0, 255), date('Y-m-d H:i:s')]);
}
// Invitation : l'administrateur ne connaît JAMAIS le mot de passe ; l'utilisateur le choisit via un lien à usage unique
function inviterUtilisateur(array $u): array {
    db()->prepare('DELETE FROM yodel_reinitialisations WHERE utilisateur_id = ?')->execute([$u['id']]); // un seul lien valable à la fois
    $token = bin2hex(random_bytes(32)); // seul le hash est stocké en base
    db()->prepare('INSERT INTO yodel_reinitialisations (utilisateur_id, token_hash, expire_le) VALUES (?, ?, NOW() + INTERVAL ' . INVITATION_TTL_H . ' HOUR)')
        ->execute([$u['id'], hash('sha256', $token)]);
    $lien = urlApp() . '/nouveau-mdp.html?token=' . $token;
    $sujet = '=?UTF-8?B?' . base64_encode('Yodel : ton compte est créé, choisis ton mot de passe') . '?=';
    $corps = "Bonjour {$u['nom']},\r\n\r\n"
           . "Un compte Yodel a été créé pour toi (identifiant : {$u['email']}).\r\n"
           . "Clique sur ce lien pour choisir ton mot de passe (valable " . INVITATION_TTL_H . " heures, utilisable une seule fois) :\r\n\r\n$lien\r\n";
    $from = defined('MAIL_FROM') ? MAIL_FROM : 'Yodel <no-reply@yodel.com>';
    $envoye = @mail($u['email'], $sujet, $corps, "From: $from\r\nContent-Type: text/plain; charset=UTF-8\r\n");
    if (!$envoye) error_log('Yodel : e-mail d\'invitation non envoyé (mail() non configuré ?)');
    $r = ['envoye' => $envoye];
    if (defined('RESET_DEV_LINK') && RESET_DEV_LINK && connexionLocale()) $r['dev_link'] = $lien; // mode local (XAMPP) uniquement
    return $r;
}
// Empreinte du mot de passe enregistrée dans la session : si le mot de passe change (modification ou réinitialisation),
// toutes les AUTRES sessions de ce compte deviennent invalides.
function empreinteMdp(array $u): string { return substr(hash('sha256', (string)$u['mot_de_passe']), 0, 32); }
function courant(): ?array {
    if (empty($_SESSION['uid'])) return null;
    $st = db()->prepare('SELECT * FROM yodel_utilisateurs WHERE id = ? AND actif = 1');
    $st->execute([$_SESSION['uid']]);
    $u = $st->fetch();
    if (!$u) return null;
    if (!hash_equals(empreinteMdp($u), (string)($_SESSION['pw'] ?? ''))) { $_SESSION = []; return null; }
    return $u;
}

// ---- Limitation des tentatives de connexion (table yodel_tentatives) ----
const LOGIN_FENETRE_MIN = 15;    // fenêtre d'observation (minutes)
const LOGIN_MAX_COUPLE  = 5;     // échecs max pour un même e-mail depuis une même IP
const LOGIN_MAX_IP      = 20;    // échecs max depuis une même IP (tous e-mails confondus)
const LOGIN_MAX_EMAIL   = 30;    // échecs max sur un même e-mail (attaque répartie sur plusieurs IP)
const MDP_FACTICE = '$2y$10$vP1GofpJwtzki2HpnTNNNOnbMZ2kQqnOyC1yswMK7c3N57irYbsMC'; // hash sans valeur : rend le temps de réponse identique si l'e-mail n'existe pas
function verifierTentatives(string $email, string $ip): void {
    $st = db()->prepare('SELECT COALESCE(SUM(email = ? AND ip = ?), 0) AS c, COALESCE(SUM(ip = ?), 0) AS i, COALESCE(SUM(email = ?), 0) AS e
                         FROM yodel_tentatives WHERE cree_le > NOW() - INTERVAL ' . LOGIN_FENETRE_MIN . ' MINUTE AND (ip = ? OR email = ?)');
    $st->execute([$email, $ip, $ip, $email, $ip, $email]);
    $r = $st->fetch();
    if ((int)$r['c'] >= LOGIN_MAX_COUPLE || (int)$r['i'] >= LOGIN_MAX_IP || (int)$r['e'] >= LOGIN_MAX_EMAIL) {
        error_log('Yodel : connexions bloquées (trop de tentatives) pour ' . $email . ' depuis ' . $ip);
        erreur('Trop de tentatives de connexion. Réessaie dans ' . LOGIN_FENETRE_MIN . ' minutes.', 429);
    }
}
function enregistrerEchec(string $email, string $ip): void {
    db()->prepare('INSERT INTO yodel_tentatives (email, ip) VALUES (?, ?)')->execute([$email, $ip]);
    db()->exec('DELETE FROM yodel_tentatives WHERE cree_le < NOW() - INTERVAL 1 DAY'); // nettoyage
}
function effacerEchecs(string $email, string $ip): void {
    db()->prepare('DELETE FROM yodel_tentatives WHERE email = ? AND ip = ?')->execute([$email, $ip]);
}
function exigerConnecte(): array { return courant() ?? erreur('Session expirée, reconnecte-toi.', 401); }
function exigerAdmin(): array {
    $u = exigerConnecte();
    if ($u['role'] !== 'Administrateur') erreur('Action réservée à l\'administrateur.', 403);
    return $u;
}

// Rôles des comptes que chaque profil peut créer, modifier, activer/désactiver ou réinviter
function rolesGerables(string $role): array {
    return match ($role) {
        'Administrateur' => ROLES,
        'Responsable', 'Direction' => ['Employé'],
        default => [],
    };
}
function exigerGestionUsers(): array { // création / modification des comptes : Administrateur, Responsable et Direction
    $u = exigerConnecte();
    if (!in_array($u['role'], ['Administrateur', 'Responsable', 'Direction'], true)) erreur('Action non autorisée pour ton profil.', 403);
    return $u;
}

function exigerRole(string $role): array {
    $u = exigerConnecte();
    if ($u['role'] !== $role) erreur('Action non autorisée pour ton profil.', 403);
    return $u;
}
function idService(string $nom): int {
    $st = db()->prepare('SELECT id FROM yodel_services WHERE nom = ?');
    $st->execute([$nom]);
    return (int)($st->fetchColumn() ?: 0);
}
// Tâches visibles : l'employé ne voit que celles qui lui sont affectées
function listeTaches(array $me): array {
    $sql = 'SELECT t.id, t.titre, s.nom AS service, t.priorite, t.echeance, t.statut, t.chambre_id, c.numero AS chambre_num
            FROM yodel_taches t JOIN yodel_services s ON s.id = t.service_id
            LEFT JOIN yodel_chambres c ON c.id = t.chambre_id';
    $p = [];
    if ($me['role'] === 'Employé') {
        $sql .= ' WHERE EXISTS (SELECT 1 FROM yodel_taches_affectations a WHERE a.tache_id = t.id AND a.utilisateur_id = ?)';
        $p[] = $me['id'];
    }
    $st = db()->prepare($sql . ' ORDER BY t.id DESC');
    $st->execute($p);
    $taches = $st->fetchAll();
    $aff = [];
    foreach (db()->query('SELECT tache_id, utilisateur_id FROM yodel_taches_affectations ORDER BY utilisateur_id')->fetchAll() as $r) {
        $aff[(int)$r['tache_id']][] = (int)$r['utilisateur_id'];
    }
    return array_map(fn($t) => [
        'id' => (int)$t['id'], 'titre' => $t['titre'], 'service' => $t['service'], 'priorite' => $t['priorite'],
        'echeance' => $t['echeance'], 'statut' => $t['statut'], 'aff' => $aff[(int)$t['id']] ?? [],
        'chambre' => $t['chambre_id'] !== null ? (int)$t['chambre_id'] : null, 'chambre_num' => $t['chambre_num'],
    ], $taches);
}
function tacheExiste(int $id): array {
    $st = db()->prepare('SELECT * FROM yodel_taches WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: erreur('Tâche introuvable.', 404);
}

// ---- Chambres ----
function exigerGestionChambres(): array { // ajout / modification / statut / suppression
    $u = exigerConnecte();
    if (!in_array($u['role'], ['Administrateur', 'Responsable', 'Direction'], true)) erreur('Action non autorisée pour ton profil.', 403);
    return $u;
}
function chambreExiste(int $id): array {
    $st = db()->prepare('SELECT * FROM yodel_chambres WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: erreur('Chambre introuvable.', 404);
}
function formaterChambre(array $r): array {
    return ['id' => (int)$r['id'], 'numero' => $r['numero'], 'type' => $r['type'], 'etage' => (int)$r['etage'],
            'tarif' => (int)$r['tarif'], 'statut' => $r['statut']];
}
// Statut d'une chambre déduit de ses tâches (Housekeeping / Maintenance). Retourne le changement effectué, ou null.
// Règles : une chambre « Occupée » n'est jamais modifiée ; la maintenance l'emporte sur le nettoyage ;
// la chambre ne repasse « Libre » (si $liberer) que lorsqu'il ne reste aucune tâche en cours ni en attente de validation.
function synchroniserChambre(int $chambreId, bool $liberer = false): ?array {
    $st = db()->prepare('SELECT * FROM yodel_chambres WHERE id = ?');
    $st->execute([$chambreId]);
    $ch = $st->fetch();
    if (!$ch || $ch['statut'] === 'Occupée') return null;
    $st = db()->prepare("SELECT s.nom, t.statut FROM yodel_taches t JOIN yodel_services s ON s.id = t.service_id
                         WHERE t.chambre_id = ? AND t.statut IN ('En cours', 'Terminée') AND s.nom IN (?, ?)");
    $st->execute([$chambreId, SERVICE_NETTOYAGE, SERVICE_MAINTENANCE]);
    $maint = $net = $attente = false;
    foreach ($st->fetchAll() as $r) {
        if ($r['statut'] === 'Terminée') { $attente = true; continue; }
        if ($r['nom'] === SERVICE_MAINTENANCE) $maint = true; else $net = true;
    }
    $ancien = $ch['statut'];
    $cible = null;
    if ($maint) $cible = 'En maintenance';
    elseif ($net) $cible = ($ancien === 'En maintenance') ? null : 'En nettoyage';
    elseif ($liberer && !$attente && in_array($ancien, ['En nettoyage', 'En maintenance'], true)) $cible = 'Libre';
    if ($cible === null || $cible === $ancien) return null;
    db()->prepare('UPDATE yodel_chambres SET statut = ? WHERE id = ?')->execute([$cible, $chambreId]);
    return ['numero' => $ch['numero'], 'ancien' => $ancien, 'nouveau' => $cible];
}
// Applique la synchronisation pour une tâche (ligne de yodel_taches) si elle est rattachée à une chambre et relève d'un des deux services
function majChambreTache(array $t, bool $liberer): ?array {
    if (empty($t['chambre_id'])) return null;
    $st = db()->prepare('SELECT nom FROM yodel_services WHERE id = ?');
    $st->execute([$t['service_id']]);
    if (!in_array($st->fetchColumn(), [SERVICE_NETTOYAGE, SERVICE_MAINTENANCE], true)) return null;
    return synchroniserChambre((int)$t['chambre_id'], $liberer);
}

// ---- Émargement ----
function heureValide(string $h): bool { return (bool)preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $h); }
function heureParametre(string $cle, string $defaut): string { // réglage modifiable par l'administrateur (table yodel_parametres)
    $st = db()->prepare('SELECT valeur FROM yodel_parametres WHERE cle = ?');
    $st->execute([$cle]);
    $v = (string)($st->fetchColumn() ?: '');
    return heureValide($v) ? $v : $defaut;
}
function heureDebutService(): string { return heureParametre('heure_debut', HEURE_DEBUT_DEFAUT); }
function heureFinService(): string { return heureParametre('heure_fin', HEURE_FIN_DEFAUT); }
const EMARGE_DEPART_MAX_H = 20; // un départ peut être émargé jusqu'à 20 h après l'arrivée (service de nuit)
function formaterEmargement(array $r): array {
    $duree = $r['depart'] ? max(0, intdiv(strtotime($r['depart']) - strtotime($r['arrivee']), 60)) : null;
    return [
        'jour' => $r['jour'], 'arrivee' => substr($r['arrivee'], 11, 5),
        'depart' => $r['depart'] ? substr($r['depart'], 11, 5) : null, 'duree_min' => $duree,
        'retard_min' => (int)($r['retard_min'] ?? 0), 'depart_anticipe_min' => (int)($r['depart_anticipe_min'] ?? 0),
    ];
}
// État d'émargement d'un employé : pointage en cours (départ attendu), pointage du jour, 30 derniers jours
function emargementEmploye(int $uid): array {
    $st = db()->prepare('SELECT jour, arrivee, depart, retard_min, depart_anticipe_min FROM yodel_emargements WHERE utilisateur_id = ? ORDER BY arrivee DESC LIMIT 30');
    $st->execute([$uid]);
    $rows = $st->fetchAll();
    $limite = time() - EMARGE_DEPART_MAX_H * 3600;
    $aujourdhui = date('Y-m-d');
    $ouvert = null; $auj = null;
    foreach ($rows as $r) {
        if ($auj === null && $r['jour'] === $aujourdhui) $auj = formaterEmargement($r);
        if ($ouvert === null && $r['depart'] === null && strtotime($r['arrivee']) >= $limite) $ouvert = formaterEmargement($r);
    }
    return ['ouvert' => $ouvert, 'aujourdhui' => $auj, 'historique' => array_map('formaterEmargement', $rows)];
}

// ---- Mot de passe oublié ----
const RESET_TTL_MIN = 30;        // durée de validité du lien (minutes)
const INVITATION_TTL_H = 48;    // durée de validité du lien d'invitation d'un nouveau compte (heures)
const RESET_MAX_PAR_HEURE = 3;   // demandes max par compte et par heure

function urlApp(): string { return rtrim(defined('APP_URL') ? APP_URL : 'http://localhost/yodel', '/'); }
function connexionLocale(): bool { // requête émise depuis la machine du serveur lui-même (localhost ou son adresse réseau)
    // Derrière un proxy (Nginx, Cloudflare…), REMOTE_ADDR vaut 127.0.0.1 pour tout le monde : jamais « local » dans ce cas
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR']) || !empty($_SERVER['HTTP_X_REAL_IP']) || !empty($_SERVER['HTTP_CF_CONNECTING_IP'])) return false;
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    return in_array($ip, ['127.0.0.1', '::1'], true) || ($ip !== '' && $ip === ($_SERVER['SERVER_ADDR'] ?? null));
}
function envoyerMailReset(array $u, string $lien): bool {
    $sujet = '=?UTF-8?B?' . base64_encode('Yodel : réinitialisation de ton mot de passe') . '?=';
    $corps = "Bonjour {$u['nom']},\r\n\r\n"
           . "Tu as demandé la réinitialisation de ton mot de passe Yodel.\r\n"
           . "Clique sur ce lien (valable " . RESET_TTL_MIN . " minutes, utilisable une seule fois) :\r\n\r\n$lien\r\n\r\n"
           . "Si tu n'es pas à l'origine de cette demande, ignore simplement ce message : ton mot de passe reste inchangé.\r\n";
    $from = defined('MAIL_FROM') ? MAIL_FROM : 'Yodel <no-reply@yodel.com>';
    return @mail($u['email'], $sujet, $corps, "From: $from\r\nContent-Type: text/plain; charset=UTF-8\r\n");
}
// Retourne la ligne du jeton s'il est valide (bien formé, non expiré, compte actif), sinon null
function jetonReset(string $token): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $st = db()->prepare('SELECT r.id, r.utilisateur_id FROM yodel_reinitialisations r
                         JOIN yodel_utilisateurs u ON u.id = r.utilisateur_id
                         WHERE r.token_hash = ? AND r.expire_le > NOW() AND u.actif = 1');
    $st->execute([hash('sha256', $token)]);
    return $st->fetch() ?: null;
}

// ---------- Notification WhatsApp (API officielle WhatsApp Cloud / Meta) ----------
// Convertit un numéro saisi librement en format international sans « + » (ex. 0712345678 -> 2250712345678)
function numeroWhatsApp(string $tel): ?string {
    $n = preg_replace('/[^0-9+]/', '', $tel);
    if ($n === '') return null;
    if ($n[0] === '+') $n = substr($n, 1);
    elseif (str_starts_with($n, '00')) $n = substr($n, 2);
    elseif (strlen($n) === 10) $n = WHATSAPP_INDICATIF . $n;   // numéro local ivoirien à 10 chiffres
    return preg_match('/^[1-9][0-9]{7,14}$/', $n) ? $n : null;
}

// Envoie le message modèle « nouvelle tâche » ; retourne [succès, réponse brute]
function envoyerWhatsApp(string $numero, string $modele, array $variables): array {
    $payload = [
        'messaging_product' => 'whatsapp',
        'to'   => $numero,
        'type' => 'template',
        'template' => [
            'name'     => $modele,
            'language' => ['code' => WHATSAPP_LANGUE],
            'components' => [[
                'type'       => 'body',
                'parameters' => array_map(fn($v) => ['type' => 'text', 'text' => $v], $variables),
            ]],
        ],
    ];
    $ch = curl_init('https://graph.facebook.com/' . WHATSAPP_API_VERSION . '/' . WHATSAPP_PHONE_ID . '/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . WHATSAPP_TOKEN, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
    ]);
    $rep  = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return [$code >= 200 && $code < 300, $rep !== false ? (string)$rep : $err];
}

// Appelée à la création d'une tâche, pour chaque employé affecté. Ne bloque jamais la création en cas d'échec.
function notifierEmployeNouvelleTache(int $tacheId, int $employeId, string $titre, string $echeance, bool $modification = false): ?array {
    $st = db()->prepare('SELECT u.nom, d.telephone FROM yodel_utilisateurs u
                         LEFT JOIN yodel_dossiers d ON d.utilisateur_id = u.id
                         WHERE u.id = ? AND u.actif = 1');
    $st->execute([$employeId]);
    $e = $st->fetch();
    if (!$e) return null;

    $date    = DateTime::createFromFormat('Y-m-d', $echeance);
    $dateFr  = $date ? $date->format('d/m/Y') : $echeance;
    $modele  = $modification ? WHATSAPP_MODELE_MODIF : WHATSAPP_MODELE;
    $message = $modification
        ? "Bonjour {$e['nom']}, la tâche « {$titre} » a été modifiée (échéance : {$dateFr}). Connectez-vous à Yodel pour voir les détails."
        : "Bonjour {$e['nom']}, une nouvelle tâche vous a été attribuée : {$titre} (échéance : {$dateFr}). Connectez-vous à Yodel pour voir les détails.";

    $numero = numeroWhatsApp((string)($e['telephone'] ?? ''));
    $lien = null;
    if ($numero === null)       { $statut = 'numero_invalide'; $reponse = 'Numéro absent ou invalide dans le dossier.'; }
    elseif (WHATSAPP_MODE === 'lien') { // sans API : le responsable clique sur un lien wa.me qui ouvre WhatsApp avec le message prêt
        $lien = 'https://wa.me/' . $numero . '?text=' . rawurlencode($message);
        $statut = 'lien_genere'; $reponse = 'Mode lien wa.me';
    }
    elseif (!WHATSAPP_ACTIF)    { $statut = 'desactive';       $reponse = 'WHATSAPP_ACTIF = false'; }
    else {
        [$ok, $reponse] = envoyerWhatsApp($numero, $modele, [$e['nom'], $titre, $dateFr]);
        $statut = $ok ? 'envoye' : 'echec';
    }
    db()->prepare('INSERT INTO yodel_notifications_whatsapp (tache_id, utilisateur_id, telephone, message, statut, reponse)
                   VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$tacheId, $employeId, $numero ?? (string)($e['telephone'] ?? ''), $message, $statut, mb_substr((string)$reponse, 0, 1000)]);
    return $lien ? ['nom' => $e['nom'], 'lien' => $lien] : null;
}


$action = $_GET['action'] ?? '';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$in = [];
// photo_save est le seul envoi en multipart (fichier) ; il est protégé par un en-tête personnalisé
if ($post && $action !== 'photo_save') {
    // Exiger du JSON bloque les envois de formulaires venant d'un autre site (CSRF)
    if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== 0) erreur('Requête invalide.', 415);
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) erreur('Corps JSON invalide.');
}
$str = fn(string $k): string => trim((string)($in[$k] ?? ''));

try {
    switch ($action) {

        case 'me':
            $u = courant();
            rep(['ok' => true, 'user' => $u ? publicUser($u) : null]);

        case 'login':
            if (!$post) erreur('Méthode invalide.', 405);
            $emailCle = mb_substr(mb_strtolower($str('email')), 0, 190);
            $ip = substr(ipClient(), 0, 45);
            verifierTentatives($emailCle, $ip);
            $st = db()->prepare('SELECT * FROM yodel_utilisateurs WHERE email = ?');
            $st->execute([$str('email')]);
            $u = $st->fetch();
            // Même message ET même durée de calcul pour email inconnu / mauvais mot de passe
            $mdpOk = password_verify((string)($in['mdp'] ?? ''), $u ? $u['mot_de_passe'] : MDP_FACTICE);
            if (!$u || !$mdpOk) { enregistrerEchec($emailCle, $ip); erreur('Email ou mot de passe incorrect.', 401); }
            if (!$u['actif']) erreur('Compte désactivé.', 403);
            effacerEchecs($emailCle, $ip);
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$u['id'];
            $_SESSION['pw'] = empreinteMdp($u);
            rep(['ok' => true, 'user' => publicUser($u)]);

        case 'logout':
            if (!$post) erreur('Méthode invalide.', 405);
            $_SESSION = [];
            session_destroy();
            rep(['ok' => true]);

        case 'password_forgot': // 1) demande : envoie un lien à usage unique par e-mail
            if (!$post) erreur('Méthode invalide.', 405);
            $reponse = ['ok' => true]; // même réponse que l'e-mail existe ou non (pas d'énumération des comptes)
            $email = $str('email');
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                db()->exec("DELETE FROM yodel_reinitialisations WHERE expire_le < NOW() - INTERVAL 1 DAY"); // nettoyage
                $st = db()->prepare('SELECT * FROM yodel_utilisateurs WHERE email = ? AND actif = 1');
                $st->execute([$email]);
                $u = $st->fetch();
                if ($u) {
                    $st = db()->prepare('SELECT COUNT(*) FROM yodel_reinitialisations WHERE utilisateur_id = ? AND cree_le > NOW() - INTERVAL 1 HOUR');
                    $st->execute([$u['id']]);
                    if ((int)$st->fetchColumn() < RESET_MAX_PAR_HEURE) {
                        $token = bin2hex(random_bytes(32)); // seul le hash est stocké en base
                        db()->prepare('INSERT INTO yodel_reinitialisations (utilisateur_id, token_hash, expire_le) VALUES (?, ?, NOW() + INTERVAL ' . RESET_TTL_MIN . ' MINUTE)')
                            ->execute([$u['id'], hash('sha256', $token)]);
                        $lien = urlApp() . '/nouveau-mdp.html?token=' . $token;
                        $envoye = envoyerMailReset($u, $lien);
                        if (!$envoye) error_log('Yodel : e-mail de réinitialisation non envoyé (mail() non configuré ?)');
                        if (defined('RESET_DEV_LINK') && RESET_DEV_LINK && connexionLocale()) $reponse['dev_link'] = $lien;
                    }
                }
            }
            rep($reponse);

        case 'password_reset_check': // 2) la page vérifie que le lien est encore valide
            if (!$post) erreur('Méthode invalide.', 405);
            rep(['ok' => true, 'valide' => jetonReset($str('token')) !== null]);

        case 'password_reset': // 3) enregistrement du nouveau mot de passe
            if (!$post) erreur('Méthode invalide.', 405);
            $j = jetonReset($str('token')) ?? erreur('Lien invalide ou expiré. Refais une demande de réinitialisation.', 400);
            $nv = (string)($in['nouveau'] ?? '');
            if (longueur($nv) < MDP_MIN) erreur('Le mot de passe doit contenir au moins ' . MDP_MIN . ' caractères.');
            db()->beginTransaction();
            db()->prepare('UPDATE yodel_utilisateurs SET mot_de_passe = ? WHERE id = ?')
                ->execute([password_hash($nv, PASSWORD_DEFAULT), $j['utilisateur_id']]);
            db()->prepare('DELETE FROM yodel_reinitialisations WHERE utilisateur_id = ?')->execute([$j['utilisateur_id']]); // lien à usage unique
            db()->commit();
            rep(['ok' => true]);

        case 'contact_send': // formulaire de la page Contact (public, sans connexion)
            if (!$post) erreur('Méthode invalide.', 405);
            if ($str('site') !== '') rep(['ok' => true]); // champ piège invisible : un robot le remplit, on fait semblant d'accepter
            $nom = $str('nom'); $email = $str('email'); $sujet = $str('sujet'); $msg = $str('message');
            if ($nom === '' || longueur($nom) > 100) erreur('Nom obligatoire (100 caractères max).');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || longueur($email) > 190) erreur('Adresse email invalide.');
            if ($sujet === '' || longueur($sujet) > 190) erreur('Sujet obligatoire (190 caractères max).');
            if ($msg === '' || longueur($msg) > 5000) erreur('Message obligatoire (5000 caractères max).');
            $ip = substr(ipClient(), 0, 45);
            $st = db()->prepare('SELECT COUNT(*) FROM yodel_messages WHERE ip = ? AND cree_le > NOW() - INTERVAL 1 HOUR');
            $st->execute([$ip]);
            if ((int)$st->fetchColumn() >= 5) erreur('Trop de messages envoyés. Réessaie dans une heure.', 429);
            db()->prepare('INSERT INTO yodel_messages (nom, email, sujet, message, ip) VALUES (?, ?, ?, ?, ?)')
                ->execute([$nom, $email, $sujet, $msg, $ip]);
            // Copie par email (si mail() est configuré). Les retours à la ligne sont retirés des en-têtes (anti-injection).
            $propre = fn(string $s): string => str_replace(["\r", "\n"], ' ', $s);
            $dest = defined('CONTACT_TO') ? CONTACT_TO : '';
            if ($dest !== '') {
                $ok = @mail($dest, '=?UTF-8?B?' . base64_encode('Yodel - Contact : ' . $propre($sujet)) . '?=',
                    "Nom : $nom\r\nEmail : $email\r\n\r\n$msg\r\n",
                    'From: ' . (defined('MAIL_FROM') ? MAIL_FROM : 'Yodel <no-reply@yodel.com>') . "\r\nReply-To: " . $propre($email) . "\r\nContent-Type: text/plain; charset=UTF-8\r\n");
                if (!$ok) error_log('Yodel : e-mail de contact non envoyé (mail() non configuré ?) — message enregistré en base.');
            }
            rep(['ok' => true]);

        case 'users': // liste : l'admin voit tout, les autres voient les noms/rôles (pour l'affectation des tâches)
            $me = exigerConnecte();
            $rows = db()->query('SELECT * FROM yodel_utilisateurs ORDER BY id')->fetchAll();
            rep(['ok' => true, 'users' => array_map(
                fn($r) => publicUser($r, in_array($me['role'], ['Administrateur', 'Responsable', 'Direction'], true) || (int)$r['id'] === (int)$me['id']), $rows)]);

        case 'historique': // journal des changements : Administrateur, Responsable, Direction = tout ; autre rôle = seulement les tâches qui lui sont affectées
            $me = exigerConnecte();
            $tout = in_array($me['role'], ['Administrateur', 'Responsable', 'Direction'], true);
            $sql = 'SELECT id, auteur_nom, tache_id, message, cree_le FROM yodel_historique';
            $par = [];
            if (!$tout) { $sql .= ' WHERE tache_id IN (SELECT tache_id FROM yodel_taches_affectations WHERE utilisateur_id = ?)'; $par[] = $me['id']; }
            $st = db()->prepare($sql . ' ORDER BY id DESC LIMIT 300');
            $st->execute($par);
            rep(['ok' => true, 'historique' => array_map(fn($r) => [
                'id' => (int)$r['id'], 'date' => date('d/m/Y H:i', strtotime($r['cree_le'])), 'par' => $r['auteur_nom'] ?: '—',
                'txt' => $r['message'], 'tid' => $r['tache_id'] !== null ? (int)$r['tache_id'] : null,
            ], $st->fetchAll())]);

        case 'historique_add': // le client décrit l'événement ; l'auteur et la date sont fixés par le serveur
            if (!$post) erreur('Méthode invalide.', 405);
            $me = exigerConnecte();
            $txt = $str('txt');
            if ($txt === '') erreur('Message vide.');
            $tid = (int)($in['tid'] ?? 0);
            // Une entrée liée à une tâche n'est acceptée que si l'utilisateur a le droit de la voir (un employé : uniquement ses tâches)
            if ($tid > 0 && $me['role'] === 'Employé') {
                $st = db()->prepare('SELECT 1 FROM yodel_taches_affectations WHERE tache_id = ? AND utilisateur_id = ?');
                $st->execute([$tid, $me['id']]);
                if (!$st->fetch()) erreur('Cette tâche ne t\'est pas affectée.', 403);
            }
            // Volume limité (anti-inondation du journal)
            $st = db()->prepare('SELECT COUNT(*) FROM yodel_historique WHERE utilisateur_id = ? AND cree_le > ?');
            $st->execute([$me['id'], date('Y-m-d H:i:s', time() - 3600)]);
            if ((int)$st->fetchColumn() >= 120) erreur('Trop d\'entrées d\'historique en peu de temps.', 429);
            journaliser($me, $txt, $tid > 0 ? $tid : null);
            rep(['ok' => true]);

        case 'notifications': // les notifications de l'utilisateur connecté, et uniquement les siennes
            $me = exigerConnecte();
            $st = db()->prepare('SELECT id, message, lu, cree_le FROM yodel_notifications WHERE utilisateur_id = ? ORDER BY id DESC LIMIT 100');
            $st->execute([$me['id']]);
            rep(['ok' => true, 'notifications' => array_map(fn($r) => [
                'id' => (int)$r['id'], 'pour' => (int)$me['id'], 'txt' => $r['message'], 'lu' => (bool)$r['lu'],
                'date' => date('d/m/Y H:i', strtotime($r['cree_le'])),
            ], $st->fetchAll())]);

        case 'notification_read': // une notification (id) ou toutes (all) — jamais celles d'un autre utilisateur
            if (!$post) erreur('Méthode invalide.', 405);
            $me = exigerConnecte();
            if (!empty($in['all'])) db()->prepare('UPDATE yodel_notifications SET lu = 1 WHERE utilisateur_id = ?')->execute([$me['id']]);
            else db()->prepare('UPDATE yodel_notifications SET lu = 1 WHERE id = ? AND utilisateur_id = ?')->execute([(int)($in['id'] ?? 0), $me['id']]);
            rep(['ok' => true]);

        case 'employes': // liste des SEULS employés (rôle « Employé ») — Administrateur, Responsable et Direction, en lecture seule
            $me = exigerConnecte();
            if (!in_array($me['role'], ['Administrateur', 'Responsable', 'Direction'], true)) erreur('Action non autorisée pour ton profil.', 403);
            $rows = db()->query("SELECT u.*, e.matricule, e.poste, e.type_contrat, e.date_embauche, (SELECT COUNT(*) FROM yodel_taches_affectations a JOIN yodel_taches t ON t.id = a.tache_id
                                              WHERE a.utilisateur_id = u.id AND t.statut = 'En cours') AS en_cours
                                 FROM yodel_utilisateurs u LEFT JOIN yodel_employes e ON e.utilisateur_id = u.id
                                 WHERE u.role = 'Employé' ORDER BY u.nom")->fetchAll();
            rep(['ok' => true, 'employes' => array_map(fn($r) => publicUser($r, true) + [
                'taches_en_cours' => (int)$r['en_cours'], 'matricule' => $r['matricule'] ?? '', 'poste' => $r['poste'] ?? '',
                'date_embauche' => $r['date_embauche'] ?? '', 'type_contrat' => $r['type_contrat'] ?? '',
            ], $rows)]);

        case 'user_save': // création (sans id) ou modification (avec id) — Administrateur, Responsable, Direction (comptes Employé uniquement pour les deux derniers)
            if (!$post) erreur('Méthode invalide.', 405);
            $admin = exigerGestionUsers(); // l'acteur (nom de variable conservé)
            $estAdmin = $admin['role'] === 'Administrateur';
            $id = (int)($in['id'] ?? 0);
            $nom = $str('nom'); $email = $str('email'); $role = $str('role'); $service = $str('service');
            if ($nom === '' || longueur($nom) > 100) erreur('Nom obligatoire (100 caractères max).');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || longueur($email) > 190) erreur('Adresse email invalide.');
            if (!in_array($role, ROLES, true)) erreur('Rôle invalide.');
            if (!in_array($role, rolesGerables($admin['role']), true)) erreur('Tu ne peux pas attribuer ce rôle.', 403);
            if (longueur($service) > 100) erreur('Nom de service trop long.');

            $st = db()->prepare('SELECT id FROM yodel_utilisateurs WHERE email = ? AND id <> ?');
            $st->execute([$email, $id]);
            if ($st->fetch()) erreur('Cet email est déjà utilisé.', 409);
            $creation = ($id === 0);
            $emp = $role === 'Employé' ? lireEmploye($in) : null; // fiche employé validée elle aussi AVANT toute écriture
            $dossier = $estAdmin ? lireDossier($in) : null; // le dossier personnel (pièce d'identité) reste réservé à l'administrateur ; validé AVANT toute écriture : une erreur ne laisse pas de compte à moitié créé

            if ($id === 0) {
                $st = db()->prepare('INSERT INTO yodel_utilisateurs (nom, email, mot_de_passe, role, service) VALUES (?, ?, ?, ?, ?)');
                $st->execute([$nom, $email, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $role, $service]); // mot de passe aléatoire inutilisable : choisi par l'utilisateur via le lien d'invitation
                $id = (int)db()->lastInsertId();
            } else {
                $st = db()->prepare('SELECT * FROM yodel_utilisateurs WHERE id = ?');
                $st->execute([$id]);
                $cible = $st->fetch() ?: erreur('Utilisateur introuvable.', 404);
                if (!in_array($cible['role'], rolesGerables($admin['role']), true)) erreur('Tu ne peux pas modifier ce compte.', 403);
                // L'adresse e-mail d'un compte existant ne peut être changée que par l'administrateur : sinon, changer l'e-mail puis envoyer un lien d'invitation permettrait de prendre le compte de quelqu'un d'autre
                if (!$estAdmin && strcasecmp($email, (string)$cible['email']) !== 0) erreur('Seul un administrateur peut modifier l\'adresse e-mail d\'un compte existant.', 403);
                if ($id === (int)$admin['id'] && $role !== $cible['role']) erreur('Tu ne peux pas changer ton propre rôle.');
                $st = db()->prepare('UPDATE yodel_utilisateurs SET nom = ?, email = ?, role = ?, service = ? WHERE id = ?');
                $st->execute([$nom, $email, $role, $service, $id]);
            }
            if ($dossier !== null) enregistrerDossier($id, $dossier);
            if ($role === 'Employé') enregistrerEmploye($id, $emp); // crée la fiche (matricule) si besoin ; la conserve si le rôle change plus tard
            $rep = ['ok' => true, 'id' => $id];
            if ($creation) {
                $st = db()->prepare('SELECT * FROM yodel_utilisateurs WHERE id = ?');
                $st->execute([$id]);
                $rep['invitation'] = inviterUtilisateur($st->fetch());
            }
            rep($rep);

        case 'user_invite': // renvoyer un lien pour choisir / réinitialiser le mot de passe (admin : il ne le voit ni ne le choisit)
            if (!$post) erreur('Méthode invalide.', 405);
            $acteur = exigerGestionUsers();
            $st = db()->prepare('SELECT * FROM yodel_utilisateurs WHERE id = ? AND actif = 1');
            $st->execute([(int)($in['id'] ?? 0)]);
            $cible = $st->fetch() ?: erreur('Utilisateur introuvable ou désactivé.', 404);
            if (!in_array($cible['role'], rolesGerables($acteur['role']), true)) erreur('Action non autorisée sur ce compte.', 403);
            rep(['ok' => true, 'invitation' => inviterUtilisateur($cible)]);

        case 'employe_get': // fiche complète d'un employé — chargée à la demande (Administrateur, Responsable, Direction)
            exigerGestionUsers();
            $st = db()->prepare('SELECT matricule, poste, type_contrat, date_embauche, date_fin_contrat, urgence_nom, urgence_tel FROM yodel_employes WHERE utilisateur_id = ?');
            $st->execute([(int)($_GET['id'] ?? 0)]);
            $r = $st->fetch() ?: [];
            rep(['ok' => true, 'employe' => [
                'matricule' => $r['matricule'] ?? '', 'poste' => $r['poste'] ?? '', 'type_contrat' => $r['type_contrat'] ?? '',
                'date_embauche' => $r['date_embauche'] ?? '', 'date_fin_contrat' => $r['date_fin_contrat'] ?? '',
                'urgence_nom' => $r['urgence_nom'] ?? '', 'urgence_tel' => $r['urgence_tel'] ?? '']]);

        case 'dossier_get': // dossier d'un utilisateur — admin uniquement, chargé à la demande (jamais dans la liste)
            $admin = exigerAdmin();
            $uid = (int)($_GET['id'] ?? 0);
            $st = db()->prepare('SELECT * FROM yodel_dossiers WHERE utilisateur_id = ?');
            $st->execute([$uid]);
            $r = $st->fetch() ?: [];
            rep(['ok' => true, 'dossier' => [
                'telephone' => $r['telephone'] ?? '', 'date_naissance' => $r['date_naissance'] ?? '', 'nationalite' => $r['nationalite'] ?? '',
                'adresse' => $r['adresse'] ?? '', 'type_piece' => $r['type_piece'] ?? '',
                'numero_piece' => dechiffrer($r['numero_piece_chiffre'] ?? ''), 'expiration_piece' => $r['expiration_piece'] ?? '']]);

        case 'user_toggle': // activer / désactiver un compte — Administrateur, Responsable, Direction (comptes Employé uniquement pour les deux derniers)
            if (!$post) erreur('Méthode invalide.', 405);
            $admin = exigerGestionUsers();
            $id = (int)($in['id'] ?? 0);
            if ($id === (int)$admin['id']) erreur('Tu ne peux pas désactiver ton propre compte.');
            $st = db()->prepare('SELECT role FROM yodel_utilisateurs WHERE id = ?');
            $st->execute([$id]);
            if (!in_array($st->fetchColumn(), rolesGerables($admin['role']), true)) erreur('Action non autorisée sur ce compte.', 403);
            $st = db()->prepare('UPDATE yodel_utilisateurs SET actif = 1 - actif WHERE id = ?');
            $st->execute([$id]);
            if (!$st->rowCount()) erreur('Utilisateur introuvable.', 404);
            rep(['ok' => true]);

        case 'profile_save': // chaque utilisateur modifie son propre nom / email
            if (!$post) erreur('Méthode invalide.', 405);
            $me = exigerConnecte();
            $nom = $str('nom'); $email = $str('email');
            if ($nom === '') erreur('Le nom ne peut pas être vide.');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) erreur('Adresse email invalide.');
            if (strcasecmp($email, $me['email']) !== 0) {
                if (!password_verify((string)($in['mdp_actuel'] ?? ''), $me['mot_de_passe'])) erreur('Mot de passe actuel incorrect : impossible de changer l\'email.');
                $st = db()->prepare('SELECT id FROM yodel_utilisateurs WHERE email = ? AND id <> ?');
                $st->execute([$email, $me['id']]);
                if ($st->fetch()) erreur('Cet email est déjà utilisé par un autre compte.', 409);
            }
            db()->prepare('UPDATE yodel_utilisateurs SET nom = ?, email = ? WHERE id = ?')->execute([$nom, $email, $me['id']]);
            rep(['ok' => true]);

        case 'photo_save': // chaque utilisateur change sa propre photo (multipart/form-data)
            if (!$post) erreur('Méthode invalide.', 405);
            $me = exigerConnecte();
            // Un formulaire hébergé sur un autre site ne peut pas ajouter cet en-tête (anti-CSRF)
            if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'yodel') erreur('Requête invalide.', 400);
            $f = $_FILES['photo'] ?? null;
            if (!$f || $f['error'] === UPLOAD_ERR_NO_FILE) erreur('Aucun fichier reçu.');
            if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > PHOTO_MAX) erreur('Image trop lourde (2 Mo maximum).');
            if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) erreur('Échec de l\'envoi du fichier.');
            $info = @getimagesize($f['tmp_name']); // lit réellement l'image : ne se fie pas à l'extension envoyée
            $types = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];
            if (!$info || !isset($types[$info[2]])) erreur('Format non accepté (JPG, PNG ou WebP uniquement).');
            if ($info[0] > 4000 || $info[1] > 4000) erreur('Image trop grande (4000 × 4000 px maximum).');
            $dir = __DIR__ . '/' . PHOTO_DIR;
            if (!is_dir($dir) && !mkdir($dir, 0755, true)) erreur('Dossier d\'envoi inaccessible.', 500);
            $nom = bin2hex(random_bytes(16)) . '.' . $types[$info[2]]; // nom aléatoire, extension issue du vrai type
            if (!move_uploaded_file($f['tmp_name'], $dir . $nom)) erreur('Enregistrement du fichier impossible.', 500);
            db()->prepare('UPDATE yodel_utilisateurs SET photo = ? WHERE id = ?')->execute([$nom, $me['id']]);
            supprimerFichierPhoto($me['photo'] ?? null);
            rep(['ok' => true, 'photo' => PHOTO_DIR . $nom]);

        case 'photo_delete':
            if (!$post) erreur('Méthode invalide.', 405);
            $me = exigerConnecte();
            db()->prepare('UPDATE yodel_utilisateurs SET photo = NULL WHERE id = ?')->execute([$me['id']]);
            supprimerFichierPhoto($me['photo'] ?? null);
            rep(['ok' => true]);

        case 'password_save':
            if (!$post) erreur('Méthode invalide.', 405);
            $me = exigerConnecte();
            $ancien = (string)($in['ancien'] ?? ''); $nv = (string)($in['nouveau'] ?? '');
            if (!password_verify($ancien, $me['mot_de_passe'])) erreur('Mot de passe actuel incorrect.');
            if (longueur($nv) < MDP_MIN) erreur('Le nouveau mot de passe doit contenir au moins ' . MDP_MIN . ' caractères.');
            if ($nv === $ancien) erreur('Le nouveau mot de passe doit être différent de l\'ancien.');
            $nouveauHash = password_hash($nv, PASSWORD_DEFAULT);
            db()->prepare('UPDATE yodel_utilisateurs SET mot_de_passe = ? WHERE id = ?')->execute([$nouveauHash, $me['id']]);
            session_regenerate_id(true);
            $_SESSION['pw'] = empreinteMdp(['mot_de_passe' => $nouveauHash]); // cette session reste valide, les autres sont fermées
            rep(['ok' => true]);

        /* ================= SERVICES ================= */
        case 'services': // liste des noms (tous les utilisateurs connectés)
            exigerConnecte();
            $noms = db()->query('SELECT nom FROM yodel_services ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
            rep(['ok' => true, 'services' => $noms]);

        case 'service_add': // ajout d'un service — Administrateur, Responsable, Direction (renommer / supprimer : administrateur seulement)
            if (!$post) erreur('Méthode invalide.', 405);
            exigerGestionUsers();
            $nom = $str('nom');
            if ($nom === '' || longueur($nom) > 100) erreur('Nom de service obligatoire (100 caractères max).');
            if (idService($nom)) erreur('Ce service existe déjà.', 409);
            db()->prepare('INSERT INTO yodel_services (nom) VALUES (?)')->execute([$nom]);
            rep(['ok' => true, 'id' => (int)db()->lastInsertId()]);

        case 'service_rename':
            if (!$post) erreur('Méthode invalide.', 405);
            exigerAdmin();
            $ancien = $str('ancien'); $nom = $str('nom');
            if ($nom === '' || longueur($nom) > 100) erreur('Nom de service obligatoire (100 caractères max).');
            $sid = idService($ancien) ?: erreur('Service introuvable.', 404);
            $autre = idService($nom);
            if ($autre && $autre !== $sid) erreur('Ce service existe déjà.', 409);
            db()->beginTransaction();
            db()->prepare('UPDATE yodel_services SET nom = ? WHERE id = ?')->execute([$nom, $sid]);
            // les utilisateurs référencent le service par son nom
            db()->prepare('UPDATE yodel_utilisateurs SET service = ? WHERE service = ?')->execute([$nom, $ancien]);
            db()->commit();
            rep(['ok' => true]);

        case 'service_delete':
            if (!$post) erreur('Méthode invalide.', 405);
            exigerAdmin();
            $nom = $str('nom');
            $sid = idService($nom) ?: erreur('Service introuvable.', 404);
            $st = db()->prepare('SELECT (SELECT COUNT(*) FROM yodel_utilisateurs WHERE service = ?) + (SELECT COUNT(*) FROM yodel_taches WHERE service_id = ?)');
            $st->execute([$nom, $sid]);
            if ((int)$st->fetchColumn() > 0) erreur('Impossible : ce service est utilisé par des utilisateurs ou des tâches.', 409);
            db()->prepare('DELETE FROM yodel_services WHERE id = ?')->execute([$sid]);
            rep(['ok' => true]);

        /* ================= TÂCHES ================= */
        case 'taches':
            rep(['ok' => true, 'taches' => listeTaches(exigerConnecte())]);

        case 'tache_save': // création (id = 0) ou modification — Responsable uniquement
            if (!$post) erreur('Méthode invalide.', 405);
            $resp = exigerRole('Responsable');
            $id = (int)($in['id'] ?? 0);
            $titre = $str('titre'); $service = $str('service'); $prio = $str('priorite'); $ech = $str('echeance');
            $aff = array_values(array_unique(array_map('intval', is_array($in['aff'] ?? null) ? $in['aff'] : [])));
            if ($titre === '' || longueur($titre) > 190) erreur('Intitulé obligatoire (190 caractères max).');
            $sid = idService($service) ?: erreur('Service invalide.');
            if (!in_array($prio, PRIORITES, true)) erreur('Priorité invalide.');
            $dt = DateTime::createFromFormat('Y-m-d', $ech);
            if (!$dt || $dt->format('Y-m-d') !== $ech) erreur('Échéance invalide.');
            if (!$aff) erreur('Une tâche doit être attribuée à au moins un employé.');
            $chambre = $in['chambre_id'] ?? 0;
            $chambre = is_numeric($chambre) ? (int)$chambre : 0;
            if ($chambre > 0) chambreExiste($chambre); else $chambre = null; // chambre facultative
            $marq = implode(',', array_fill(0, count($aff), '?'));
            $st = db()->prepare("SELECT COUNT(*) FROM yodel_utilisateurs WHERE role = 'Employé' AND actif = 1 AND id IN ($marq)");
            $st->execute($aff);
            if ((int)$st->fetchColumn() !== count($aff)) erreur('Seuls les employés actifs peuvent être affectés à une tâche.');

            $ancienne = null; $anciensAff = [];
            db()->beginTransaction();
            if ($id === 0) {
                db()->prepare('INSERT INTO yodel_taches (titre, service_id, chambre_id, priorite, echeance, cree_par) VALUES (?, ?, ?, ?, ?, ?)')
                    ->execute([$titre, $sid, $chambre, $prio, $ech, $resp['id']]);
                $id = (int)db()->lastInsertId();
            } else {
                $ancienne = tacheExiste($id);
                $st = db()->prepare('SELECT utilisateur_id FROM yodel_taches_affectations WHERE tache_id = ?');
                $st->execute([$id]);
                $anciensAff = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
                db()->prepare('UPDATE yodel_taches SET titre = ?, service_id = ?, chambre_id = ?, priorite = ?, echeance = ? WHERE id = ?')
                    ->execute([$titre, $sid, $chambre, $prio, $ech, $id]);
                db()->prepare('DELETE FROM yodel_taches_affectations WHERE tache_id = ?')->execute([$id]);
            }
            $ins = db()->prepare('INSERT INTO yodel_taches_affectations (tache_id, utilisateur_id) VALUES (?, ?)');
            foreach ($aff as $uid) $ins->execute([$id, $uid]);
            db()->commit();
            // Notification dans l'application : chaque employé nouvellement affecté (création, ou ajout à une tâche existante)
            foreach ($aff as $uid) {
                if (in_array((int)$uid, $anciensAff, true)) continue;
                try { creerNotification((int)$uid, 'Une tâche vous a été attribuée : ' . $titre, $id); }
                catch (Throwable $e) { error_log('Notification tâche ' . $id . ' : ' . $e->getMessage()); }
            }
            // WhatsApp : création -> chaque affecté ; modification -> nouveaux affectés (« nouvelle tâche »)
            // et employés déjà affectés (« tâche modifiée »). Les employés retirés ne sont pas prévenus.
            $liensWa = [];
            foreach ($aff as $uid) {
                $uid = (int)$uid;
                $modif = $ancienne !== null && in_array($uid, $anciensAff, true);
                try { if ($r = notifierEmployeNouvelleTache($id, $uid, $titre, $ech, $modif)) $liensWa[] = $r; }
                catch (Throwable $e) { error_log('WhatsApp tâche ' . $id . ' : ' . $e->getMessage()); }
            }
            // Tâche déjà « En cours » dont la chambre change : la nouvelle chambre passe en nettoyage/maintenance, l'ancienne est libérée si rien d'autre n'y est actif
            if ($ancienne && $ancienne['statut'] === 'En cours') {
                $nouv = db()->prepare('SELECT * FROM yodel_taches WHERE id = ?'); $nouv->execute([$id]);
                majChambreTache($nouv->fetch(), false);
                if ($ancienne['chambre_id'] && (int)$ancienne['chambre_id'] !== $chambre) majChambreTache($ancienne, true);
            }
            rep(['ok' => true, 'id' => $id] + ($liensWa ? ['whatsapp' => $liensWa] : []));

        case 'tache_statut': // l'employé affecté fait avancer sa tâche
            if (!$post) erreur('Méthode invalide.', 405);
            $me = exigerRole('Employé');
            $id = (int)($in['id'] ?? 0);
            $statut = $str('statut');
            if (!in_array($statut, ['À faire', 'En cours', 'Terminée'], true)) erreur('Statut invalide.');
            $t = tacheExiste($id);
            if ($t['statut'] === 'Validée') erreur('Cette tâche est déjà validée.');
            $st = db()->prepare('SELECT 1 FROM yodel_taches_affectations WHERE tache_id = ? AND utilisateur_id = ?');
            $st->execute([$id, $me['id']]);
            if (!$st->fetch()) erreur('Cette tâche ne t\'est pas affectée.', 403);
            db()->prepare('UPDATE yodel_taches SET statut = ? WHERE id = ?')->execute([$statut, $id]);
            $chg = majChambreTache($t, $statut === 'À faire'); // « En cours » → chambre en nettoyage/maintenance ; retour à « À faire » → libérée si plus rien d'actif
            rep(['ok' => true] + ($chg ? ['chambre' => $chg] : []));

        case 'tache_valider':
            if (!$post) erreur('Méthode invalide.', 405);
            exigerRole('Responsable');
            $id = (int)($in['id'] ?? 0);
            $t = tacheExiste($id);
            if ($t['statut'] !== 'Terminée') erreur('Seule une tâche terminée peut être validée.');
            db()->prepare("UPDATE yodel_taches SET statut = 'Validée' WHERE id = ?")->execute([$id]);
            $chg = majChambreTache($t, true); // la chambre repasse « Libre » s'il ne reste aucune autre tâche active ou à valider
            rep(['ok' => true] + ($chg ? ['chambre' => $chg] : []));

        case 'tache_delete':
            if (!$post) erreur('Méthode invalide.', 405);
            exigerRole('Responsable');
            $id = (int)($in['id'] ?? 0);
            $t = tacheExiste($id);
            db()->prepare('DELETE FROM yodel_taches WHERE id = ?')->execute([$id]); // affectations supprimées en cascade
            if ($t['statut'] === 'En cours') majChambreTache($t, true);
            rep(['ok' => true]);

        /* ================= ÉMARGEMENT ================= */
        case 'emargement_me': // état de l'employé connecté
            $me = exigerRole('Employé');
            rep(['ok' => true] + emargementEmploye((int)$me['id']));

        case 'emargement_arrivee':
            if (!$post) erreur('Méthode invalide.', 405);
            $me = exigerRole('Employé');
            try {
                // L'heure vient du serveur : l'employé ne peut pas la choisir. Le retard est calculé et figé à l'arrivée.
                $retard = max(0, intdiv(time() - strtotime(date('Y-m-d') . ' ' . heureDebutService()), 60));
                db()->prepare('INSERT INTO yodel_emargements (utilisateur_id, jour, arrivee, retard_min) VALUES (?, ?, ?, ?)')
                    ->execute([$me['id'], date('Y-m-d'), date('Y-m-d H:i:s'), $retard]);
            } catch (PDOException $e) {
                if ($e->getCode() === '23000') erreur('Tu as déjà émargé ton arrivée aujourd\'hui.', 409);
                throw $e;
            }
            rep(['ok' => true] + emargementEmploye((int)$me['id']));

        case 'emargement_depart':
            if (!$post) erreur('Méthode invalide.', 405);
            $me = exigerRole('Employé');
            $st = db()->prepare('SELECT id, jour FROM yodel_emargements WHERE utilisateur_id = ? AND depart IS NULL AND arrivee >= ? ORDER BY arrivee DESC LIMIT 1');
            $st->execute([$me['id'], date('Y-m-d H:i:s', time() - EMARGE_DEPART_MAX_H * 3600)]);
            $ligne = $st->fetch();
            $eid = (int)($ligne['id'] ?? 0);
            if (!$eid) erreur('Aucune arrivée en cours : émarge d\'abord ton arrivée.', 409);
            // Départ anticipé : minutes manquantes avant l'heure de fin de service (calculé et figé au départ)
            $anticipe = max(0, intdiv(strtotime($ligne['jour'] . ' ' . heureFinService()) - time(), 60));
            db()->prepare('UPDATE yodel_emargements SET depart = ?, depart_anticipe_min = ? WHERE id = ? AND depart IS NULL')
                ->execute([date('Y-m-d H:i:s'), $anticipe, $eid]);
            rep(['ok' => true] + emargementEmploye((int)$me['id']));

        case 'emargements': // présences d'un jour — Responsable et Direction
            $me = exigerConnecte();
            if (!in_array($me['role'], ['Responsable', 'Direction'], true)) erreur('Action non autorisée pour ton profil.', 403);
            $jour = trim((string)($_GET['jour'] ?? date('Y-m-d')));
            $dt = DateTime::createFromFormat('Y-m-d', $jour);
            if (!$dt || $dt->format('Y-m-d') !== $jour) erreur('Date invalide.');
            $st = db()->prepare('SELECT u.nom, u.service, e.jour, e.arrivee, e.depart, e.retard_min, e.depart_anticipe_min
                                 FROM yodel_emargements e JOIN yodel_utilisateurs u ON u.id = e.utilisateur_id
                                 WHERE e.jour = ? ORDER BY e.arrivee');
            $st->execute([$jour]);
            $lignes = array_map(fn($r) => formaterEmargement($r) + ['nom' => $r['nom'], 'service' => $r['service']], $st->fetchAll());
            $st = db()->prepare("SELECT nom, service FROM yodel_utilisateurs
                                 WHERE role = 'Employé' AND actif = 1 AND id NOT IN (SELECT utilisateur_id FROM yodel_emargements WHERE jour = ?)
                                 ORDER BY nom");
            $st->execute([$jour]);
            rep(['ok' => true, 'jour' => $jour, 'debut' => heureDebutService(), 'fin' => heureFinService(), 'lignes' => $lignes, 'absents' => $st->fetchAll()]);

        case 'horaires_get': // horaires de service — administrateur
            exigerAdmin();
            rep(['ok' => true, 'debut' => heureDebutService(), 'fin' => heureFinService()]);

        case 'horaires_save':
            if (!$post) erreur('Méthode invalide.', 405);
            exigerAdmin();
            $debut = $str('debut'); $fin = $str('fin');
            if (!heureValide($debut) || !heureValide($fin)) erreur('Heure invalide (format HH:MM).');
            if ($fin <= $debut) erreur('L\'heure de fin doit être après l\'heure de début.');
            $up = db()->prepare('INSERT INTO yodel_parametres (cle, valeur) VALUES (?, ?) ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)');
            $up->execute(['heure_debut', $debut]);
            $up->execute(['heure_fin', $fin]);
            rep(['ok' => true, 'debut' => $debut, 'fin' => $fin]);

        /* ================= CHAMBRES ================= */
        case 'chambres': // liste (tous les utilisateurs connectés, en lecture)
            exigerConnecte();
            $rows = db()->query('SELECT * FROM yodel_chambres ORDER BY etage, numero')->fetchAll();
            rep(['ok' => true, 'chambres' => array_map('formaterChambre', $rows)]);

        case 'chambre_save': // création (id = 0) ou modification — Administrateur, Responsable et Direction
            if (!$post) erreur('Méthode invalide.', 405);
            $me = exigerGestionChambres();
            $id = (int)($in['id'] ?? 0);
            $numero = $str('numero'); $type = $str('type'); $statut = $str('statut');
            $etage = $in['etage'] ?? null;
            if ($numero === '' || longueur($numero) > 20) erreur('Numéro de chambre obligatoire (20 caractères max).');
            if (!in_array($type, TYPES_CHAMBRE, true)) erreur('Type de chambre invalide.');
            if (!in_array($statut, STATUTS_CHAMBRE, true)) erreur('Statut de chambre invalide.');
            if (!is_int($etage) || $etage < 0 || $etage > 99) erreur('Étage invalide (0 à 99).');
            $st = db()->prepare('SELECT id FROM yodel_chambres WHERE numero = ? AND id <> ?');
            $st->execute([$numero, $id]);
            if ($st->fetch()) erreur('Ce numéro de chambre existe déjà.', 409);
            if ($id === 0) {
                db()->prepare('INSERT INTO yodel_chambres (numero, type, etage, tarif, statut) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$numero, $type, $etage, 0, $statut]);
                $id = (int)db()->lastInsertId();
            } else {
                $actuelle = chambreExiste($id);
                // L'administrateur fixe le statut à la création uniquement : ensuite seul le Responsable peut le modifier
                if ($me['role'] === 'Administrateur' && $statut !== $actuelle['statut']) erreur('L\'administrateur ne peut pas modifier le statut d\'une chambre après sa création.', 403);
                db()->prepare('UPDATE yodel_chambres SET numero = ?, type = ?, etage = ?, statut = ? WHERE id = ?')
                    ->execute([$numero, $type, $etage, $statut, $id]);
            }
            rep(['ok' => true, 'id' => $id]);

        case 'chambre_statut': // changement rapide de statut
            if (!$post) erreur('Méthode invalide.', 405);
            $me = exigerGestionChambres();
            if ($me['role'] === 'Administrateur') erreur('L\'administrateur ne peut pas modifier le statut d\'une chambre après sa création.', 403);
            $id = (int)($in['id'] ?? 0);
            $statut = $str('statut');
            if (!in_array($statut, STATUTS_CHAMBRE, true)) erreur('Statut de chambre invalide.');
            chambreExiste($id);
            db()->prepare('UPDATE yodel_chambres SET statut = ? WHERE id = ?')->execute([$statut, $id]);
            rep(['ok' => true]);

        case 'chambre_delete':
            if (!$post) erreur('Méthode invalide.', 405);
            exigerGestionChambres();
            $id = (int)($in['id'] ?? 0);
            chambreExiste($id);
            $st = db()->prepare('SELECT COUNT(*) FROM yodel_taches WHERE chambre_id = ?');
            $st->execute([$id]);
            if ((int)$st->fetchColumn() > 0) erreur('Impossible : des tâches sont rattachées à cette chambre. Supprime-les ou change leur chambre d\'abord.', 409);
            db()->prepare('DELETE FROM yodel_chambres WHERE id = ?')->execute([$id]);
            rep(['ok' => true]);

        default:
            erreur('Action inconnue.', 404);
    }
} catch (PDOException $e) {
    try { if (db()->inTransaction()) db()->rollBack(); } catch (Throwable $ignore) {} // MySQL arrêté : ne pas planter ici
    error_log('Yodel DB : ' . $e->getMessage());
    erreur('Erreur base de données. Réessaie dans un instant.', 500);
} catch (Throwable $e) {
    error_log('Yodel : ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    erreur('Erreur interne du serveur.', 500);
}
