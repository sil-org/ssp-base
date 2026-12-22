<?php

/**
 * Redirects /.well-known/change-password (see the AliasMatch in vhost.conf) to the page where users change their
 * password, for use by password managers. See https://web.dev/articles/change-password-url
 */

use Sil\PhpEnv\Env;

require_once '/data/vendor/autoload.php';

$passwordChangeUrl = Env::get('PASSWORD_CHANGE_URL');

// Not every deployment has one, e.g. a hub doesn't have passwords.
if (empty($passwordChangeUrl)) {
    http_response_code(404);
    header('Content-Type: text/plain');
    exit('Not Found');
}

// The specification calls for a temporary redirect: 302, 303, or 307.
header('Location: ' . $passwordChangeUrl, true, 302);
