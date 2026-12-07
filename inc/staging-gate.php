<?php
/**
 * Staging HTTP basic auth.
 *
 * Silktide detects the browser login popup (401 + WWW-Authenticate) and sends
 * a username and password. Username is matrix. Password defaults to matrix.
 * Apache checks it, because nginx on Plesk does not pass that login to PHP.
 * Off on local hosts. wp-admin, cron, REST, and Updraft POSTs are left open.
 */

function matrix_starter_is_local_environment() {
    if (function_exists('wp_get_environment_type')) {
        $type = wp_get_environment_type();
        if ($type === 'local' || $type === 'development') {
            return true;
        }
    }

    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host);

    if ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
        return true;
    }

    return (bool) preg_match('/\.(local|test|localhost)$/', $host);
}

function matrix_starter_staging_password() {
    $password = function_exists('get_field') ? get_field('staging_gate_password', 'option') : '';
    if (!is_string($password) || trim($password) === '') {
        return 'matrix';
    }
    return trim($password);
}

function matrix_starter_staging_gate_enabled() {
    if (matrix_starter_is_local_environment()) {
        return false;
    }
    if (!function_exists('get_field')) {
        return true;
    }
    $enabled = get_field('enable_staging_gate', 'option');
    if ($enabled === null || $enabled === '') {
        return true;
    }
    return (bool) $enabled;
}

function matrix_starter_htpasswd_file() {
    $outside = dirname(ABSPATH) . '/.matrix-staging-htpasswd';
    $parent = dirname(ABSPATH);
    if (is_writable($parent) || (is_file($outside) && is_writable($outside))) {
        return $outside;
    }
    return ABSPATH . '.matrix-staging-htpasswd';
}

function matrix_starter_apache_gate_block($passfile) {
    $passfile = str_replace('"', '', $passfile);
    $deny = '';
    if (strpos($passfile, ABSPATH) === 0) {
        $deny = '<Files "' . basename($passfile) . "\">\nRequire all denied\n</Files>\n";
    }

    return <<<HTA
# BEGIN Matrix Staging Gate
<IfModule mod_setenvif.c>
SetEnvIf Authorization "(.+)" HTTP_AUTHORIZATION=\$1
SetEnvIf Request_URI "(wp-admin|wp-login\\.php|wp-cron\\.php|admin-ajax\\.php|xmlrpc\\.php|wp-json)" MATRIX_STAGING_SKIP
SetEnvIf Request_Method "^(POST|OPTIONS)\$" MATRIX_STAGING_SKIP
</IfModule>
CGIPassAuth On
<IfModule mod_auth_basic.c>
AuthType Basic
AuthName "Staging"
AuthUserFile "{$passfile}"
<RequireAny>
Require env MATRIX_STAGING_SKIP
Require user matrix silktide
</RequireAny>
</IfModule>
{$deny}# END Matrix Staging Gate
HTA;
}

function matrix_starter_htaccess_without_gate($contents) {
    $stripped = preg_replace('/# BEGIN Matrix Staging Gate\r?\n.*?# END Matrix Staging Gate\r?\n?/s', '', $contents);
    return is_string($stripped) ? $stripped : $contents;
}

function matrix_starter_write_htaccess($contents) {
    $path = ABSPATH . '.htaccess';
    if ($contents === '') {
        return;
    }
    if (is_file($path)) {
        if (!is_writable($path)) {
            return;
        }
    } elseif (!is_writable(ABSPATH)) {
        return;
    }
    file_put_contents($path, $contents);
}

function matrix_starter_sync_apache_gate() {
    $passfile = matrix_starter_htpasswd_file();
    $htaccess = ABSPATH . '.htaccess';
    $current = is_file($htaccess) ? file_get_contents($htaccess) : '';
    if (!is_string($current)) {
        $current = '';
    }
    $stripped = matrix_starter_htaccess_without_gate($current);

    if (!matrix_starter_staging_gate_enabled()) {
        if ($stripped !== $current) {
            matrix_starter_write_htaccess($stripped);
        }
        if (is_file($passfile)) {
            unlink($passfile);
        }
        $inside = ABSPATH . '.matrix-staging-htpasswd';
        if ($inside !== $passfile && is_file($inside)) {
            unlink($inside);
        }
        return;
    }

    $password = matrix_starter_staging_password();
    $hash = '{SHA}' . base64_encode(sha1($password, true));
    $lines = "matrix:{$hash}\nsilktide:{$hash}\n";
    if (!is_file($passfile) || file_get_contents($passfile) !== $lines) {
        file_put_contents($passfile, $lines);
        @chmod($passfile, 0644);
    }

    $block = matrix_starter_apache_gate_block($passfile);
    $updated = $block . "\n\n" . ltrim($stripped);
    if ($updated !== $current) {
        matrix_starter_write_htaccess($updated);
    }
}

function matrix_starter_apache_already_accepted() {
    $type = $_SERVER['AUTH_TYPE'] ?? $_SERVER['REDIRECT_AUTH_TYPE'] ?? '';
    $user = $_SERVER['REMOTE_USER'] ?? $_SERVER['REDIRECT_REMOTE_USER'] ?? '';
    if (!is_string($type) || strcasecmp($type, 'Basic') !== 0 || !is_string($user)) {
        return false;
    }
    return in_array(strtolower($user), ['matrix', 'silktide'], true);
}

function matrix_starter_authorization_header() {
    $header = '';
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] as $key) {
        $value = $_SERVER[$key] ?? getenv($key);
        if (is_string($value) && $value !== '') {
            $header = $value;
            break;
        }
    }

    if ($header === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $name => $value) {
                if (strtolower((string) $name) === 'authorization' && is_string($value)) {
                    $header = $value;
                    break;
                }
            }
        }
    }

    return $header;
}

function matrix_starter_request_password() {
    if (!empty($_SERVER['PHP_AUTH_PW']) && is_string($_SERVER['PHP_AUTH_PW'])) {
        return $_SERVER['PHP_AUTH_PW'];
    }

    $header = matrix_starter_authorization_header();
    if (stripos($header, 'basic ') === 0) {
        $decoded = base64_decode(substr($header, 6), true);
        if ($decoded !== false && strpos($decoded, ':') !== false) {
            return explode(':', $decoded, 2)[1];
        }
    }

    return null;
}

function matrix_starter_is_updraft_transfer() {
    if (!empty($_REQUEST['udrpc_message'])) {
        return true;
    }

    $action = $_REQUEST['action'] ?? '';
    if (is_string($action) && strpos($action, 'updraft') === 0) {
        return true;
    }

    $page = $_REQUEST['page'] ?? '';
    return $page === 'updraftplus';
}

add_action('init', 'matrix_starter_sync_apache_gate', 0);

add_action('admin_notices', function () {
    if (!current_user_can('manage_options') || !matrix_starter_staging_gate_enabled()) {
        return;
    }
    $path = ABSPATH . '.htaccess';
    if (is_file($path) && is_writable($path)) {
        return;
    }
    echo '<div class="notice notice-error"><p>Staging login needs to update .htaccess, and that file is not writable. Silktide cannot sign in until it is.</p></div>';
});

add_action('template_redirect', function () {
    if (!matrix_starter_staging_gate_enabled()) {
        return;
    }
    if (is_user_logged_in() || is_admin() || wp_doing_ajax() || wp_doing_cron()) {
        return;
    }
    if ((defined('REST_REQUEST') && REST_REQUEST) || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)) {
        return;
    }
    if (matrix_starter_is_updraft_transfer()) {
        return;
    }

    $password = matrix_starter_staging_password();
    $given = matrix_starter_request_password();
    $valid = is_string($given) && trim($given) !== '' && hash_equals($password, trim($given));
    if ($valid) {
        return;
    }

    // Apache already checked the username and password. PHP often never sees them.
    if (($given === null || $given === '') && matrix_starter_apache_already_accepted()) {
        return;
    }

    header('WWW-Authenticate: Basic realm="Staging"');
    status_header(401);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Authentication required.';
    exit;
}, 0);
