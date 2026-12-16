<?php
// ---------------------------------------------------------------- German Unity Core (Docker)
// Wird an config.php.sample angehängt und überschreibt die Vorlage. Werte kommen aus compose.yaml/.env.
$e = static fn(string $k, string $d = '') => (getenv($k) !== false && getenv($k) !== '') ? getenv($k) : $d;
$b = static fn(string $k, bool $d) => filter_var($e($k, $d ? '1' : '0'), FILTER_VALIDATE_BOOLEAN);

$config['baseurl']        = rtrim($e('REGISTER_BASEURL', 'http://localhost'), '/');
$config['page_title']     = $e('REGISTER_TITLE', 'Silberwacht');
$config['language']       = 'german';
$config['debug_mode']     = $b('REGISTER_DEBUG', false);
$config['realmlist']      = $e('SW_REALM_ADDRESS', '127.0.0.1');
$config['patch_location'] = '';
$config['game_version']   = '3.3.5a (12340)';
$config['expansion']      = '2';
$config['template']       = $e('REGISTER_TEMPLATE', 'icecrown');

// AzerothCore: SRP6 mit salt/verifier (32 Byte, little-endian), kein Battle.net
$config['server_core']       = 1;
$config['battlenet_support'] = false;
$config['srp6_support']      = true;
$config['srp6_version']      = 0;
$config['soap_for_register'] = false;

// Mit mod-playerbots stehen tausende Bots in "online"/"top" – deshalb standardmäßig aus
$config['disable_top_players']    = !$b('REGISTER_SHOW_TOP', false);
$config['disable_online_players'] = !$b('REGISTER_SHOW_ONLINE', false);
$config['disable_changepassword'] = false;
$config['multiple_email_use']     = $b('REGISTER_MULTI_EMAIL', true);
$config['vote_system']            = false;

// 0 = Bild-Captcha (offline, reicht im LAN); für Internet: 1/2/3 + Keys
$config['captcha_type']     = (int) $e('REGISTER_CAPTCHA_TYPE', '0');
$config['captcha_key']      = $e('REGISTER_CAPTCHA_KEY');
$config['captcha_secret']   = $e('REGISTER_CAPTCHA_SECRET');
$config['captcha_language'] = 'de';

// Passwort-Wiederherstellung per Mail nur mit SMTP
$config['smtp_host']   = $e('REGISTER_SMTP_HOST', 'localhost');
$config['smtp_port']   = (int) $e('REGISTER_SMTP_PORT', '587');
$config['smtp_auth']   = $e('REGISTER_SMTP_USER') !== '';
$config['smtp_user']   = $e('REGISTER_SMTP_USER');
$config['smtp_pass']   = $e('REGISTER_SMTP_PASS');
$config['smtp_secure'] = $e('REGISTER_SMTP_SECURE', 'tls');
$config['smtp_mail']   = $e('REGISTER_SMTP_FROM', 'no-reply@localhost');

$config['db_auth_host']   = 'db';
$config['db_auth_port']   = '3306';
$config['db_auth_user']   = 'register';
$config['db_auth_pass']   = $e('REGISTER_DB_PASS');
$config['db_auth_dbname'] = 'acore_auth';
$config['realmlists'] = [
    '1' => [
        'realmid'   => 1,
        'realmname' => $e('REGISTER_REALM_NAME', 'Silberwacht'),
        'db_host'   => 'db',
        'db_port'   => '3306',
        'db_user'   => 'register',
        'db_pass'   => $e('REGISTER_DB_PASS'),
        'db_name'   => 'acore_characters',
    ],
];
