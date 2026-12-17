<?php
// MODÈLE — copie ce fichier sous le nom « config.local.php » (ou, mieux, « yodel-config.php » UN NIVEAU AU-DESSUS du dossier du site),
// puis remplis les valeurs. Ne publie JAMAIS le fichier rempli (Git, GitHub, e-mail…).
return [
    // 'dev' sur ton PC (XAMPP) ; 'production' (ou rien) sur le serveur en ligne
    'APP_ENV' => 'production',

    // Base de données : utilisateur DÉDIÉ aux droits limités (voir le guide), jamais « root »
    'DB_HOST' => '127.0.0.1',
    'DB_NAME' => 'yodel',
    'DB_USER' => 'yodel_app',
    'DB_PASS' => 'MOT_DE_PASSE_LONG_ET_UNIQUE',

    // URL publique en HTTPS, sans « / » final
    'APP_URL'    => 'https://yodel.exemple.ci',
    'MAIL_FROM'  => 'Yodel <no-reply@exemple.ci>',
    'CONTACT_TO' => 'ton.adresse@exemple.ci',

    // Clé de chiffrement (64 caractères hexadécimaux) : php -r "echo bin2hex(random_bytes(32));"
    'CLE_CHIFFREMENT' => 'GENERE_UNE_NOUVELLE_CLE_ICI',

    // Derrière Cloudflare uniquement (et si l'accès direct au serveur est bloqué) :
    // 'PROXY_IP_HEADER' => 'HTTP_CF_CONNECTING_IP',

    // WhatsApp (laisser tel quel tant que tu utilises le mode « lien »)
    // 'WHATSAPP_MODE' => 'lien',
    // 'WHATSAPP_ACTIF' => false,
    // 'WHATSAPP_TOKEN' => '',
    // 'WHATSAPP_PHONE_ID' => '',

    // En développement local uniquement (APP_ENV = 'dev') : affiche le lien de réinitialisation sur la page
    // 'RESET_DEV_LINK' => true,
];
