<?php
// Configuration LOCALE (XAMPP) : ne jamais mettre ce fichier sur un serveur en ligne ni sur GitHub.
return [
    'APP_ENV'        => 'dev',
    'DB_HOST'        => '127.0.0.1',
    'DB_NAME'        => 'yodel',
    'DB_USER'        => 'root',
    'DB_PASS'        => '',
    'APP_URL'        => 'http://localhost/yodel',
    'RESET_DEV_LINK' => true,
    'CONTACT_TO'     => 'ton.adresse@exemple.com',

    // Colle ici la clé qui était dans ton ANCIEN config.php (ligne CLE_CHIFFREMENT), entre les guillemets.
    // Sans elle, les numéros de pièces d'identité déjà enregistrés seront illisibles.
    'CLE_CHIFFREMENT' => '',
];
