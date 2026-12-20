<?php

namespace PanelAlpha\ClientArea\Projects;

/**
 * A password in the form WordPress checks it at `wp-login.php`: the sign-in
 * reads the POSTed password with the slashes `wp_magic_quotes()` added
 * (`wp_signon()` never unslashes it), as `edit_user()` stores one set in
 * wp-admin, while WP-CLI hashes what it is given. So a password with a quote
 * or a backslash is handed to WP-CLI slashed, or its user cannot sign in.
 */
final class WordPressPassword
{
    public static function asSignInChecksIt(string $password): string
    {
        return addslashes($password);
    }
}
