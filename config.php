<?php
// ===================================================================================
// Configuration Yodel
//
// Les valeurs SENSIBLES (mot de passe de la base, clé de chiffrement, jeton WhatsApp, URL publique…)
// ne sont plus écrites dans ce fichier : elles viennent d'un fichier séparé qui n'est JAMAIS publié
// (pas de Git, pas de GitHub) et, idéalement, placé HORS du dossier public du site :
//   1) ../yodel-config.php        (un niveau AU-DESSUS du dossier du site : à préférer en production)
//   2) ./config.local.php         (à côté de ce fichier ; bloqué par le .htaccess fourni)
// Modèle à copier : config.local.example.php
// Sans fichier local, tout est en mode « production » sûr : pas de lien de secours, pas de chiffrement, pas de WhatsApp.
// ===================================================================================

function cfg(string $cle, mixed $defaut = null): mixed {
    static $local = null;
    if ($local === null) {
        $local = [];
        foreach ([dirname(__DIR__) . '/yodel-config.php', __DIR__ . '/config.local.php'] as $f) {
            if (is_file($f)) { $r = require $f; if (is_array($r)) $local = $r; break; }
        }
    }
    return $local[$cle] ?? $defaut;
}

define('APP_ENV', cfg('APP_ENV', 'production'));                 // 'dev' en local (XAMPP), 'production' en ligne

// ---------- Base de données ----------
define('DB_HOST', cfg('DB_HOST', '127.0.0.1'));
define('DB_NAME', cfg('DB_NAME', 'yodel'));
define('DB_USER', cfg('DB_USER', 'yodel_app'));                  // jamais « root » en production
define('DB_PASS', cfg('DB_PASS', ''));

// ---------- Site ----------
define('APP_URL', rtrim((string)cfg('APP_URL', 'http://localhost/yodel'), '/'));   // URL publique, ex. https://yodel.mondomaine.ci
define('MAIL_FROM', cfg('MAIL_FROM', 'Yodel <no-reply@yodel.com>'));                 // expéditeur des e-mails (domaine = le tien : SPF/DKIM)
define('CONTACT_TO', cfg('CONTACT_TO', ''));                                         // adresse qui reçoit les messages de la page Contact
define('FORCE_HTTPS', (bool)cfg('FORCE_HTTPS', str_starts_with(APP_URL, 'https://')));   // cookie de session « secure »
define('SESSION_IDLE', (int)cfg('SESSION_IDLE', 7200));                              // déconnexion après 2 h d'inactivité
// En-tête contenant la vraie IP du visiteur, UNIQUEMENT si le site est derrière un proxy de confiance (ex. 'HTTP_CF_CONNECTING_IP').
// Vide = on utilise REMOTE_ADDR. Ne l'active que si l'accès direct au serveur est bloqué : sinon l'IP est falsifiable.
define('PROXY_IP_HEADER', (string)cfg('PROXY_IP_HEADER', ''));

// Lien de réinitialisation affiché dans la réponse de l'API : MODE DÉVELOPPEMENT UNIQUEMENT (APP_ENV = 'dev').
define('RESET_DEV_LINK', APP_ENV === 'dev' && cfg('RESET_DEV_LINK', false) === true);

// ---------- Clé de chiffrement des numéros de pièces d'identité ----------
// À générer UNE fois : php -r "echo bin2hex(random_bytes(32));"   puis la ranger dans le fichier de config local.
// Ne JAMAIS la modifier ni la perdre ensuite (les numéros chiffrés deviendraient illisibles) ; sauvegarde-la ailleurs que sur le serveur.
$__cle = (string)cfg('CLE_CHIFFREMENT', '');
if (strlen($__cle) >= 32) define('CLE_CHIFFREMENT', $__cle);   // non définie = chiffrement refusé par api.php (pas de clé par défaut)
unset($__cle);

// ---------- Notifications WhatsApp (API WhatsApp Cloud de Meta) ----------
define('WHATSAPP_MODE',         cfg('WHATSAPP_MODE', 'lien'));          // 'lien' (wa.me, aucun compte requis) ou 'api'
define('WHATSAPP_ACTIF',        cfg('WHATSAPP_ACTIF', false) === true);
define('WHATSAPP_TOKEN',        (string)cfg('WHATSAPP_TOKEN', ''));
define('WHATSAPP_PHONE_ID',     (string)cfg('WHATSAPP_PHONE_ID', ''));
define('WHATSAPP_MODELE',       cfg('WHATSAPP_MODELE', 'nouvelle_tache'));
define('WHATSAPP_MODELE_MODIF', cfg('WHATSAPP_MODELE_MODIF', 'tache_modifiee'));
define('WHATSAPP_LANGUE',       cfg('WHATSAPP_LANGUE', 'fr'));
define('WHATSAPP_API_VERSION',  cfg('WHATSAPP_API_VERSION', 'v21.0'));
define('WHATSAPP_INDICATIF',    cfg('WHATSAPP_INDICATIF', '225'));     // ajouté aux numéros locaux à 10 chiffres (Côte d'Ivoire)

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    }
    return $pdo;
}
