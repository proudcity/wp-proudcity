<?php

define('WP_DEBUG', getenv("WP_DEBUG"));
define('WP_DEBUG_LOG', getenv("WP_DEBUG"));
define('SAVEQUERIES', getenv("WP_DEBUG"));

/**
 * The base configurations of the WordPress.
 *
 * This file has the following configurations: MySQL settings, Table Prefix,
 * Secret Keys, WordPress Language, and ABSPATH. You can find more information
 * by visiting {@link http://codex.wordpress.org/Editing_wp-config.php Editing
 * wp-config.php} Codex page. You can get the MySQL settings from your web host.
 *
 * This file is used by the wp-config.php creation script during the
 * installation. You don't have to use the web site, you can just copy this file
 * to "wp-config.php" and fill in the values.
 *
 * @package WordPress
 */

// Support legacy sites without an explicit APP env variable.
define("APP", (getenv('APP') ? getenv('APP') : getenv('WORDPRESS_DB_NAME')));

// $url = parse_url($db);
define("DB_NAME", trim(getenv("WORDPRESS_DB_NAME")));
define("DB_USER", trim(getenv("WORDPRESS_DB_USER")));
define("DB_PASSWORD", trim(getenv("WORDPRESS_DB_PASSWORD")));
define("DB_HOST", trim(getenv("WORDPRESS_DB_HOST")) . ':' . trim(getenv("WORDPRESS_DB_PORT")));
define('DB_CHARSET', 'utf8');
define('DB_COLLATE', '');

// Auth keys and salts
// https://api.wordpress.org/secret-key/1.1/salt/ WordPress.org secret-key service
define('AUTH_KEY', getenv('WORDPRESS_AUTH_KEY'));
define('SECURE_AUTH_KEY', getenv('WORDPRESS_SECURE_AUTH_KEY'));
define('LOGGED_IN_KEY', getenv('WORDPRESS_LOGGED_IN_KEY'));
define('NONCE_KEY', getenv('WORDPRESS_NONCE_KEY'));
define('AUTH_SALT', getenv('WORDPRESS_AUTH_SALT'));
define('SECURE_AUTH_SALT', getenv('WORDPRESS_SECURE_AUTH_SALT'));
define('LOGGED_IN_SALT', getenv('WORDPRESS_LOGGED_IN_SALT'));
define('NONCE_SALT', getenv('WORDPRESS_NONCE_SALT'));

// Set the cookie lifetime, default to 14 days
if (!empty(getenv("COOKIE_LIFETIME"))) {
    define('COOKIE_LIFETIME', getenv("COOKIE_LIFETIME"));
} else {
    define('COOKIE_LIFETIME', 1209600); // Default: 14 days
}

// JWT token
if (! empty(getenv('JWT_KEY'))) {
    define('JWT_AUTH_SECRET_KEY', getenv('JWT_KEY'));
}

// wp-stateless
define('WP_STATELESS_MEDIA_BUCKET', getenv('STATELESS_MEDIA_BUCKET'));
define('WP_STATELESS_MEDIA_MODE', 'ephemeral');
// Uploads go to <folder>/YYYY/MM/ in the shared bucket. The folder is the
// database name unless STATELESS_MEDIA_ROOT overrides it, e.g. after a site
// is renamed and its media moved to a new folder (PCD178: sanrafaelminibetaca
// -> sanrafael). Not STATELESS_MEDIA_DIRECTORY: that older env var is set on
// many sites with a different layout (<x>/uploads/) and nothing reads it, so
// reusing it would move their uploads. Unset, empty or anything other than a
// single lowercase folder name falls back to the database name.
$pc_media_root = trim((string) getenv('STATELESS_MEDIA_ROOT'));
if (!preg_match('/^[a-z0-9_-]+$/', $pc_media_root)) {
    $pc_media_root = getenv('WORDPRESS_DB_NAME');
}
define('WP_STATELESS_MEDIA_ROOT_DIR', $pc_media_root . '/%date_year/date_month%/');
unset($pc_media_root);
define('WP_STATELESS_MEDIA_REWRITE_BODY_CONTENT_URL', 1);
define('WP_STATELESS_COMPATIBILITY_GF', 1);
// Cache-busting (hashed file names) is on unless a site explicitly sets
// STATELESS_MEDIA_CACHE_BUSTING to a false value (false/0/no/off). In
// ephemeral mode two uploads with the same name would otherwise overwrite
// the same GCS object. getenv() returns false when unset, so the old
// `?? false` default turned it off and overrode WP-Stateless's own
// ephemeral-mode default of on. Unset, empty or unrecognised values stay on.
// filter_var() maps unset (false) and '' to false, so those are handled
// before parsing.
$pc_cache_busting = getenv('STATELESS_MEDIA_CACHE_BUSTING');
$pc_cache_busting = ($pc_cache_busting === false || trim($pc_cache_busting) === '')
    ? null
    : filter_var($pc_cache_busting, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
define('WP_STATELESS_MEDIA_CACHE_BUSTING', $pc_cache_busting ?? true);
unset($pc_cache_busting);
define('WP_STATELESS_MEDIA_BODY_REWRITE', 'false');
// Chunked (resumable) uploads to GCS, wp-proudcity#3047. Without this,
// WP-Stateless reads the whole file with file_get_contents() and the Google
// client base64-encodes it, so peak memory is roughly 3-4x the file size and
// 40+ MiB uploads fatal on 128-256M sites (editors don't get the admin memory
// raise). With it, the file is read 8 MiB at a time and peak memory stays
// around 30 MiB for any size. Must be an int and a multiple of 256 KiB (GCS
// resumable upload rule); 8 MiB = 32 x 256 KiB.
define('WP_STATELESS_MEDIA_UPLOAD_CHUNK_SIZE', 8 * 1024 * 1024);
// lets files get deleted if they are deleted in the media gallery
define('WP_STATELESS_MEDIA_DELETE_REMOTE', 'true');
// Hide the setup assistant / Stateless Connect (4.5.0+). Credentials come from
// the env-pinned bucket + key file above; nobody should sign in with Google here
// (it would store a cloud-platform refresh token in the tenant DB). See #3025.
define('WP_STATELESS_MEDIA_HIDE_SETUP_ASSISTANT', true);


// For ProudCity, to fix issues related to migration
define('PROUD_WP_STATELESS_FORCE', getenv('PROUD_WP_STATELESS_FORCE'));

define('WP_STATELESS_MEDIA_KEY_FILE_PATH', getenv('STATELESS_MEDIA_KEY_FILE_PATH'));
//define( 'WP_STATELESS_MEDIA_SERVICE_ACCOUNT', 	getenv('STATELESS_MEDIA_SERVICE_ACCOUNT')); // @todo: this is only referenced in readme, not in the actual wp-stateless code

// wp-mail-smtp settings
define('WPMS_ON', true);
define('WPMS_MAIL_FROM', 'notify@proudcity.com');
define('WPMS_MAIL_FROM_NAME', 'ProudCity');
define('WPMS_MAILER', 'smtp'); // Possible values 'smtp', 'mail', or 'sendmail'
define('WPMS_SET_RETURN_PATH', 'false'); // Sets $phpmailer->Sender if true
define('WPMS_SMTP_PORT', 587); // The SMTP server port number
define('WPMS_SSL', 'tls'); // Possible values '', 'ssl', 'tls' - note TLS is not STARTTLS
define('WPMS_SMTP_AUTH', true); // True turns on SMTP authentication, false turns it off
define('WPMS_SMTP_HOST', getenv('SMTP_HOST')); // The SMTP mail host
define('WPMS_SMTP_USER', getenv('SMTP_USER')); // SMTP authentication username, only used if WPMS_SMTP_AUTH is true
define('WPMS_SMTP_PASS', getenv('SMTP_PASS')); // SMTP authentication password, only used if WPMS_SMTP_AUTH is true

// Varnish settings
define('WP_CACHE', getenv('WP_CACHE'));
define('WP_CACHE_KEY_SALT', getenv("HOST"));

// Sets up our Redis configuration
// The WP plugin is required: https://en-ca.wordpress.org/plugins/redis-cache/
//
// WP_REDIS_DATABASE must be an explicit index 0-15. Without one the client stays
// on db 0, which belongs to another site on the same letter pod, and either
// site's `wp cache flush` (FLUSHDB) wipes both caches (wp-proudcity#2979).
// bin/redis-dropin.sh applies the same rule before installing the drop-in;
// keep the two in step. "Host set" means a non-empty string, like bash's -n:
// PHP truthiness would treat "0" as unset while the entrypoint installs the drop-in.
$proud_redis_host = getenv('WP_REDIS_HOST');
$proud_redis_has_host = is_string($proud_redis_host) && $proud_redis_host !== '';
$proud_redis_db = getenv('WP_REDIS_DATABASE');
$proud_redis_db_ok = is_string($proud_redis_db) && preg_match('/^([0-9]|1[0-5])$/D', $proud_redis_db) === 1;

if ($proud_redis_has_host && $proud_redis_db_ok) {
    define('WP_REDIS_PREFIX', getenv('HOST'));
    define('WP_REDIS_HOST', $proud_redis_host);
    // In-cluster Redis answers in milliseconds; keep these short so an outage costs ~1s per request in graceful mode
    define('WP_REDIS_TIMEOUT', 1);
    define('WP_REDIS_READ_TIMEOUT', 1);
    define('WP_REDIS_DATABASE', (int) $proud_redis_db); // two sites must never share host + index
    // Fall back to an uncached request if Redis is down or still loading instead of the Redis error page
    define('WP_REDIS_GRACEFUL', true);
    define('WP_REDIS_MAXTTL', 604800); // 7 days, so keys without an expiry still age out

    // Only define this when the env is actually set. Pods on an unauthenticated
    // Redis have no WP_REDIS_PASSWORD, and defining it empty makes the client
    // send an AUTH the server will reject.
    if (getenv('WP_REDIS_PASSWORD')) {
        define('WP_REDIS_PASSWORD', getenv('WP_REDIS_PASSWORD'));
    }
} elseif ($proud_redis_has_host) {
    // Host without a valid index: run on WordPress's in-memory cache instead of
    // someone else's db 0. If a drop-in is present anyway this turns it into a
    // no-op (object-cache.php:19); without it, the drop-in would try 127.0.0.1
    // with graceful mode off and break every request. entrypoint.sh logs the
    // error once per pod start; `wp redis status` shows "Disabled (via config constant)".
    define('WP_REDIS_DISABLED', true);
}
unset($proud_redis_host, $proud_redis_has_host, $proud_redis_db, $proud_redis_db_ok);

// Elasticpress / search settings
if (getenv('ELASTICSEARCH_HOST')) {
    define('EP_HOST', 'http://' . getenv('ELASTICSEARCH_HOST') . ':9200');
}
if (getenv('ELASTICSEARCH_DOCS_HOST')) {
    define('EP_HELPER_HOST', 'http://' . getenv('ELASTICSEARCH_DOCS_HOST') . '/send-attachments');
}
if (getenv('ELASTICSEARCH_DOCS_AUTH_HOST')) {
    define('EP_HELPER_AUTH_HOST', 'http://' . getenv('ELASTICSEARCH_DOCS_AUTH_HOST') . '/send-attachments-auth');
}
if (getenv('ELASTICSEARCH_DOCS_USER')) {
    define('EP_HELPER_USER', getenv('ELASTICSEARCH_DOCS_USER'));
}
if (getenv('ELASTICSEARCH_DOCS_PASS')) {
    define('EP_HELPER_PASS', getenv('ELASTICSEARCH_DOCS_PASS'));
}

define('DISALLOW_FILE_EDIT', true);
define('DISALLOW_FILE_MODS', true);

/**
 * WordPress Database Table prefix.
 *
 * You can have multiple installations in one database if you give each a unique
 * prefix. Only numbers, letters, and underscores please!
 */
$table_prefix  = 'wp_';

/**
 * WordPress Localized Language, defaults to English.
 *
 * Change this to localize WordPress. A corresponding MO file for the chosen
 * language must be installed to wp-content/languages. For example, install
 * de_DE.mo to wp-content/languages and set WPLANG to 'de_DE' to enable German
 * language support.
 */
//define ('WPLANG', 'nb_NO');

/**
 * Defines the environment type for WordPress. This lets us run different
 * settings on different sites.
 *
 * https://make.wordpress.org/core/2020/08/27/wordpress-environment-types/
 */
$environment_type = 'production';
if (! empty(getenv('ENV_TYPE'))) {
    $environment_type = getenv('ENV_TYPE');
}
define('WP_ENVIRONMENT_TYPE', (string) $environment_type);

/**
 * Turns off page-load wp-cron where the k8s cron runner covers the site
 * (wp-proudcity#2961). An explicit DISABLE_WP_CRON env var always wins, as a
 * per-site override. Otherwise page-load cron is off only in the prod
 * namespace. The namespace comes from POD_NAMESPACE, a downward-API env var
 * (fieldRef metadata.namespace), because WP pods no longer mount a
 * service-account token (pc-dev-issues#419). The service-account namespace
 * file is kept as a fallback for pods that still have it. With neither
 * (local dev) page-load cron stays on.
 */
$proud_pod_namespace = (getenv('POD_NAMESPACE') !== false)
    ? getenv('POD_NAMESPACE')
    : (string) @file_get_contents('/var/run/secrets/kubernetes.io/serviceaccount/namespace');
$proud_disable_wp_cron = (getenv('DISABLE_WP_CRON') !== false)
    ? (getenv('DISABLE_WP_CRON') === 'true')
    : (trim($proud_pod_namespace) === 'prod');
define('DISABLE_WP_CRON', $proud_disable_wp_cron);
unset($proud_disable_wp_cron, $proud_pod_namespace);

define('FORCE_SSL_ADMIN', true);
@ini_set('session.cookie_secure', '1');
@ini_set('session.cookie_samesite', 'Lax');


$url = (getenv('TLS') === 'true' ? 'https' : 'http') . '://' . getenv('HOST');
define("WP_SITEURL", $url . '/');
define('WP_HOME', $url);


if (isset($_SERVER['HTTP_USER_AGENT']) && $_SERVER['HTTP_USER_AGENT'] === 'GoogleHC/1.0') {
    echo 'OK';
    exit;
}

if (getenv('TLS') === 'true') {
    $_SERVER['HTTPS'] = 'on';
    if (
        isset($_SERVER["HTTP_X_FORWARDED_PROTO"]) && $_SERVER["HTTP_X_FORWARDED_PROTO"] === 'http' ||
        (!empty($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] != getenv('HOST'))
    ) {
        $redirect = 'https://' . getenv('HOST') . $_SERVER['REQUEST_URI'];
        header('HTTP/1.1 301 Moved Permanently');
        header('Location: ' . $redirect);
        exit();
    }
}


require_once(ABSPATH . 'wp-settings.php');
