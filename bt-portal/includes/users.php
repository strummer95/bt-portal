<?php
/**
 * BT Portal — Portal users, login gate, password setup, and identity.
 *
 * Replaces two things that used to stand in for a login:
 *   1. The WordPress page password on /employees/  -> a real login screen.
 *   2. The header "Who are you?" dropdown          -> the signed-in user.
 *
 * The dropdown wrote a free-text name into localStorage and shipped it to the
 * REST layer as user_name, which is what landed in created_by, woo_completed_by
 * and the day-note author columns. Those rows already exist and hold plain
 * strings like "Dillon" and "Boomer", so every portal account carries a
 * btp_legacy_name meta field. btp_actor_name() prefers it, which keeps new
 * rows matching the old ones instead of splitting the history in two.
 *
 * Two portal roles:
 *   bt_portal_user  — can open the portal.
 *   bt_portal_admin — can open the portal AND create/manage portal logins,
 *                     without being a WordPress administrator.
 */

if (!defined('ABSPATH')) exit;

define('BTP_ROLE', 'bt_portal_user');
define('BTP_ROLE_ADMIN', 'bt_portal_admin');
define('BTP_ROLES_VERSION', '3');
define('BTP_RP_COOKIE', 'btp-setpass-' . COOKIEHASH);

/** The names that were hardcoded in the header dropdown before v0.21.0. */
function btp_legacy_names() {
    return array('Boomer', 'Dillon', 'Alissa', 'Brock', 'Maria', 'Brenda', 'Julie');
}

/* ─────────────────────────────────────────────────────────────────────────
   ROLES + CAPABILITIES
   ───────────────────────────────────────────────────────────────────── */

function btp_register_roles() {
    if (get_option('btp_roles_version') === BTP_ROLES_VERSION) return;

    remove_role(BTP_ROLE);
    add_role(BTP_ROLE, 'Portal User', array(
        'read'             => true,
        'bt_portal_access' => true,
    ));

    remove_role(BTP_ROLE_ADMIN);
    add_role(BTP_ROLE_ADMIN, 'Portal Admin', array(
        'read'                   => true,
        'bt_portal_access'       => true,
        'bt_manage_portal_users' => true,
        'bt_portal_backups'      => true,
    ));

    if ($admin = get_role('administrator')) {
        $admin->add_cap('bt_portal_access');
        $admin->add_cap('bt_manage_portal_users');
        $admin->add_cap('bt_portal_backups');
    }

    update_option('btp_roles_version', BTP_ROLES_VERSION);
}
add_action('init', 'btp_register_roles', 1);

/** True if the current visitor may open the portal. */
function btp_user_can_access() {
    return is_user_logged_in() && current_user_can('bt_portal_access');
}

/** Both portal roles, for user queries. */
function btp_portal_roles() {
    return array(BTP_ROLE, BTP_ROLE_ADMIN);
}

/**
 * The name to stamp on jobs, day notes, exchanges and Woo completions.
 * Falls back to display_name for accounts with no legacy mapping.
 */
function btp_actor_name() {
    if (!is_user_logged_in()) return '';
    $user   = wp_get_current_user();
    $legacy = get_user_meta($user->ID, 'btp_legacy_name', true);
    return $legacy ? $legacy : $user->display_name;
}

function btp_client_ip() {
    return isset($_SERVER['REMOTE_ADDR'])
        ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))
        : '0.0.0.0';
}

function btp_current_url() {
    global $wp;
    return home_url(add_query_arg(array(), $wp->request));
}

/* ─────────────────────────────────────────────────────────────────────────
   TEMPORARY PASSWORDS

   Onboarding by emailed link kept failing in practice — links expire, mail
   lands in spam, and someone standing at a press can't deal with either. So a
   new account gets a short readable password that an admin can read out loud
   or text, and the portal asks them to replace it once they're in.

   It is generated per person rather than being one shared default: a single
   default that everyone knows, and that is optional to change, is the shared
   password we just spent the day removing.
   ───────────────────────────────────────────────────────────────────── */

/**
 * Short, unambiguous, sayable over the noise of a shop floor. No O/0 or I/1,
 * no characters that need explaining over the phone.
 */
function btp_temp_password() {
    $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ';   // no I, no O
    $digits  = '23456789';                    // no 0, no 1
    $out = '';
    for ($i = 0; $i < 3; $i++) $out .= $letters[random_int(0, strlen($letters) - 1)];
    $out .= '-';
    for ($i = 0; $i < 4; $i++) $out .= $digits[random_int(0, strlen($digits) - 1)];
    return $out;
}

/** True while this account is still on the password an admin handed them. */
function btp_must_change_password($user_id = 0) {
    $user_id = $user_id ? (int) $user_id : get_current_user_id();
    return $user_id && get_user_meta($user_id, 'btp_temp_password', true) === '1';
}

function btp_flag_temp_password($user_id) { update_user_meta($user_id, 'btp_temp_password', '1'); }
function btp_clear_temp_password($user_id) { delete_user_meta($user_id, 'btp_temp_password'); }

/**
 * Set a fresh temporary password on an account and mail it out. Returns the
 * plain text ONCE, so the admin who pressed the button can read it to the
 * person standing next to them. It is never stored in plain text anywhere.
 */
function btp_issue_temp_password($user_id) {
    $user = get_userdata($user_id);
    if (!$user) return '';

    $pass = btp_temp_password();
    wp_set_password($pass, $user_id);
    btp_flag_temp_password($user_id);

    $name = $user->display_name ? $user->display_name : $user->user_login;
    $body =
        "Hi $name,\n\n" .
        "Here's how to get into the Boomer T's employee portal.\n\n" .
        "   Web address:  " . btp_portal_base_url() . "\n" .
        "   Username:     {$user->user_login}\n" .
        "   Password:     {$pass}\n\n" .
        "The portal will ask you to pick your own password once you're in. You don't\n" .
        "have to, but the one above was handed out by someone else, so it's worth doing.\n";

    wp_mail($user->user_email, "Your Boomer T's portal login", $body);

    return $pass;
}

/* ─────────────────────────────────────────────────────────────────────────
   INVITE + RESET EMAILS — point at the portal, not wp-login.php
   ───────────────────────────────────────────────────────────────────── */

/** The portal URL that opens the "pick a password" screen for this key. */
function btp_setpass_url($user_login, $key) {
    return add_query_arg(array(
        'btp_login' => rawurlencode($user_login),
        'btp_key'   => rawurlencode($key),
    ), btp_portal_base_url());
}

/**
 * New portal account -> "set your password" email pointing at the portal.
 * Non-portal accounts keep WordPress's default email untouched.
 */
function btp_new_user_email($email, $user, $blogname) {
    if (!is_a($user, 'WP_User') || !user_can($user, 'bt_portal_access')) return $email;

    $key = get_password_reset_key($user);
    if (is_wp_error($key)) return $email;

    $url  = btp_setpass_url($user->user_login, $key);
    $name = $user->display_name ? $user->display_name : $user->user_login;

    $email['subject'] = sprintf('[%s] Set up your portal login', $blogname);
    $email['message'] =
        "Hi $name,\n\n" .
        "An account has been created for you on the Boomer T's employee portal.\n\n" .
        "Your username: {$user->user_login}\n\n" .
        "Click below to pick your password and sign in. The link is good for 24 hours:\n\n" .
        $url . "\n\n" .
        "If the link has expired, open the portal, click \"Forgot your password?\" and a fresh one will be sent.\n";

    return $email;
}
add_filter('wp_new_user_notification_email', 'btp_new_user_email', 10, 3);

/** Forgot-password and "Send reset" mails also land on the portal screen. */
function btp_reset_message($message, $key, $user_login, $user_data) {
    if (!is_a($user_data, 'WP_User') || !user_can($user_data, 'bt_portal_access')) return $message;

    $url = btp_setpass_url($user_login, $key);
    return "Hi,\n\n" .
        "Someone asked to reset the password for your Boomer T's portal account.\n\n" .
        "Your username: {$user_login}\n\n" .
        "If that wasn't you, ignore this email and nothing changes. To pick a new password:\n\n" .
        $url . "\n\n" .
        "The link is good for 24 hours.\n";
}
add_filter('retrieve_password_message', 'btp_reset_message', 10, 4);

/* ─────────────────────────────────────────────────────────────────────────
   LOGIN + SET PASSWORD
   Both run on template_redirect so cookies go out before any page output.
   ───────────────────────────────────────────────────────────────────── */

function btp_handle_login() {
    if (empty($_POST['btp_login_submit'])) return;
    if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(wp_unslash($_POST['_wpnonce']), 'btp_login')) {
        // Silently returning here made a stale form look like a rejected
        // password, which is the worst possible thing to tell someone who just
        // typed the right one.
        $GLOBALS['btp_login_error'] = 'This page had been sitting open too long. Try again.';
        return;
    }

    $login = sanitize_user(wp_unslash($_POST['btp_user'] ?? ''));
    $key   = 'btp_fail_' . md5($login . '|' . btp_client_ip());

    // Five bad tries on the same user+device buys a 15 minute cooldown.
    if ((int) get_transient($key) >= 5) {
        $GLOBALS['btp_login_error'] = 'Too many attempts. Try again in 15 minutes.';
        return;
    }

    $user = wp_signon(array(
        'user_login'    => $login,
        'user_password' => (string) ($_POST['btp_pass'] ?? ''),
        'remember'      => !empty($_POST['btp_remember']),
    ), is_ssl());

    if (is_wp_error($user)) {
        set_transient($key, (int) get_transient($key) + 1, 15 * MINUTE_IN_SECONDS);
        // Deliberately vague: don't confirm whether the username exists.
        $GLOBALS['btp_login_error'] = 'Wrong username or password.';
        return;
    }

    if (!user_can($user, 'bt_portal_access')) {
        wp_logout();
        $GLOBALS['btp_login_error'] = 'That account does not have portal access.';
        return;
    }

    delete_transient($key);
    wp_set_current_user($user->ID);
    wp_safe_redirect(btp_current_url());
    exit;
}
add_action('template_redirect', 'btp_handle_login', 5);

/* ─────────────────────────────────────────────────────────────────────────
   GOOGLE SIGN-IN

   Dillon: "google sign ins on all my projects, remember login, and a way to
   turn previous accounts into google logins." The client ID is a public OAuth
   identifier (shipped to the browser by design), not a secret — it lives in
   BTP_GOOGLE_CLIENT_ID (wp-config) or the btp_google_client_id option, set on
   BT Portal > Portal Users by a WordPress administrator.

   Verification is a live call to Google's own tokeninfo endpoint (same model
   as every other project this cycle) rather than local JWKS/signature
   checking, so there is no new dependency to ship in a WordPress zip.
   ───────────────────────────────────────────────────────────────────── */

function btp_google_client_id() {
    if (defined('BTP_GOOGLE_CLIENT_ID') && BTP_GOOGLE_CLIENT_ID) return (string) BTP_GOOGLE_CLIENT_ID;
    return (string) get_option('btp_google_client_id', '');
}

/** Verify a Google ID token against Google's own tokeninfo endpoint. Returns array(sub, email) or WP_Error. */
function btp_verify_google_id_token($credential) {
    $credential = (string) $credential;
    if ($credential === '') return new WP_Error('btp_google_empty', 'No Google credential received.');

    $client_id = btp_google_client_id();
    if ($client_id === '') return new WP_Error('btp_google_unconfigured', 'Google sign-in is not set up.');

    $resp = wp_remote_get(
        'https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($credential),
        array('timeout' => 10)
    );
    if (is_wp_error($resp)) return $resp;
    if ((int) wp_remote_retrieve_response_code($resp) !== 200) {
        return new WP_Error('btp_google_bad_token', 'That Google sign-in could not be verified.');
    }

    $body = json_decode(wp_remote_retrieve_body($resp), true);
    if (!is_array($body)) return new WP_Error('btp_google_bad_token', 'That Google sign-in could not be verified.');

    $aud      = (string) ($body['aud'] ?? '');
    $iss      = (string) ($body['iss'] ?? '');
    $sub      = (string) ($body['sub'] ?? '');
    $exp      = (int) ($body['exp'] ?? 0);
    $email    = strtolower(trim((string) ($body['email'] ?? '')));
    $verified = in_array($body['email_verified'] ?? '', array('true', true, '1', 1), true);

    if ($client_id === '' || !hash_equals($client_id, $aud)) {
        return new WP_Error('btp_google_aud', 'That sign-in was issued for a different site.');
    }
    if (!in_array($iss, array('accounts.google.com', 'https://accounts.google.com'), true)) {
        return new WP_Error('btp_google_iss', 'That sign-in did not come from Google.');
    }
    if ($exp < time()) return new WP_Error('btp_google_expired', 'That sign-in has expired. Try again.');
    if ($sub === '' || !$verified || $email === '') {
        return new WP_Error('btp_google_unverified', 'That Google account email is not verified.');
    }

    return array('sub' => $sub, 'email' => $email);
}

/* ─────────────────────────────────────────────────────────────────────────
   GOOGLE LINK TABLE

   A dedicated table instead of usermeta, because the sub -> user mapping
   needs a real uniqueness guarantee. usermeta has no unique index across
   (meta_key, meta_value), so a plain "is this sub already taken?" check
   followed by update_user_meta() leaves a check-then-write race: two
   requests claiming the same Google account concurrently (e.g. the login
   auto-link and the account-panel "Link Google account" firing at once)
   could both read "not yet linked" and both succeed, defeating the 409
   "already linked elsewhere" guard entirely. The table's PRIMARY KEY on
   google_sub makes the claim in btp_google_sub_claim() below atomic: only
   one of two racing INSERTs for the same sub can ever hold the row.
   ───────────────────────────────────────────────────────────────────── */

define('BTP_GOOGLE_LINKS_DB_VERSION', '1');

function btp_google_links_table() { global $wpdb; return $wpdb->prefix . 'btp_google_links'; }

function btp_google_links_install() {
    if (get_option('btp_google_links_db_version') === BTP_GOOGLE_LINKS_DB_VERSION) return;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $charset = $GLOBALS['wpdb']->get_charset_collate();
    dbDelta("CREATE TABLE IF NOT EXISTS " . btp_google_links_table() . " (
        google_sub VARCHAR(64) NOT NULL,
        user_id BIGINT UNSIGNED NOT NULL,
        email VARCHAR(190) NOT NULL DEFAULT '',
        linked_at DATETIME NULL,
        PRIMARY KEY (google_sub),
        KEY user_id (user_id)
    ) $charset;");
    update_option('btp_google_links_db_version', BTP_GOOGLE_LINKS_DB_VERSION);
}
add_action('init', 'btp_google_links_install', 2);

/** The portal/admin account already linked to this Google subject, if any. */
function btp_user_by_google_sub($sub) {
    $sub = (string) $sub;
    if ($sub === '') return null;
    global $wpdb;
    $user_id = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT user_id FROM " . btp_google_links_table() . " WHERE google_sub = %s", $sub
    ));
    return $user_id ? get_userdata($user_id) : null;
}

/** The Google link this user currently holds, if any: array('google_sub' => ..., 'email' => ...) or null. */
function btp_google_link_for_user($user_id) {
    global $wpdb;
    $row = $wpdb->get_row($wpdb->prepare(
        "SELECT google_sub, email FROM " . btp_google_links_table() . " WHERE user_id = %d", (int) $user_id
    ), ARRAY_A);
    return $row ?: null;
}

/**
 * Atomically claim a Google subject for a user. The PRIMARY KEY on
 * google_sub is the lock: if two requests race to INSERT the same sub, only
 * one wins and the loser's ON DUPLICATE KEY clause is a no-op (updates the
 * key to itself), so re-reading the row right after always reports the true
 * winner regardless of which request got there first.
 * Returns true if $user_id ends up owning $sub, false if someone else does.
 */
function btp_google_sub_claim($sub, $user_id, $email) {
    global $wpdb;
    $table = btp_google_links_table();
    $wpdb->query($wpdb->prepare(
        "INSERT INTO $table (google_sub, user_id, email, linked_at) VALUES (%s, %d, %s, %s)
         ON DUPLICATE KEY UPDATE google_sub = google_sub",
        $sub, (int) $user_id, $email, current_time('mysql')
    ));
    $owner = (int) $wpdb->get_var($wpdb->prepare("SELECT user_id FROM $table WHERE google_sub = %s", $sub));
    if ($owner !== (int) $user_id) return false;
    $wpdb->update($table, array('email' => $email), array('google_sub' => $sub));
    return true;
}

/** Unlinking never locks anyone out — the password still works. */
function btp_google_sub_release($user_id) {
    global $wpdb;
    $wpdb->delete(btp_google_links_table(), array('user_id' => (int) $user_id));
}

/**
 * Bump a transient failure counter atomically. get_transient()/set_transient()
 * are a plain read-then-write under the hood (not atomic), so concurrent
 * failed attempts can all read the same pre-increment value and undercount —
 * defeating a lockout. A single INSERT ... ON DUPLICATE KEY UPDATE sidesteps
 * that the same way btp_google_sub_claim() does: it's one atomic statement,
 * so there's no window between reading the current count and writing the
 * next one for two concurrent failures to both read the same value.
 */
function btp_bump_fail_counter($key, $ttl) {
    global $wpdb;
    // With a persistent object cache, transients never touch the options table, so
    // the upsert below would be invisible to get_transient() and nothing would lock.
    if (wp_using_ext_object_cache()) {
        set_transient($key, (int) get_transient($key) + 1, $ttl);
        return;
    }
    $name = '_transient_' . $key;
    $wpdb->query($wpdb->prepare(
        "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'no')
         ON DUPLICATE KEY UPDATE option_value = option_value + 1",
        $name
    ));
    // The timeout half only needs to exist once; a redundant add on a rare
    // concurrent first-failure just rewrites the same expiry, not a count.
    $timeout_name = '_transient_timeout_' . $key;
    if (get_option($timeout_name) === false) add_option($timeout_name, time() + $ttl, '', 'no');
}

// A deleted WordPress user must not keep holding a Google identity, or that
// person could never link it to a replacement account.
add_action('delete_user', 'btp_google_sub_release');

function btp_handle_google_login() {
    if (empty($_POST['btp_google_submit']) || empty($_POST['btp_google_credential'])) return;
    if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(wp_unslash($_POST['_wpnonce']), 'btp_login_google')) {
        $GLOBALS['btp_login_error'] = 'This page had been sitting open too long. Try again.';
        return;
    }

    $key = 'btp_fail_google_' . md5(btp_client_ip());
    if ((int) get_transient($key) >= 5) {
        $GLOBALS['btp_login_error'] = 'Too many attempts. Try again in 15 minutes.';
        return;
    }

    $claim = btp_verify_google_id_token(wp_unslash($_POST['btp_google_credential']));
    $user  = is_wp_error($claim) ? null : btp_user_by_google_sub($claim['sub']);

    // Auto-link only on first use, and only onto an existing portal account
    // whose own email already matches the verified Google email — never onto
    // an arbitrary account by email alone, and never create a new account.
    if (!$user && !is_wp_error($claim)) {
        $existing = get_user_by('email', $claim['email']);
        if ($existing && user_can($existing, 'bt_portal_access')
            && !btp_google_link_for_user($existing->ID)
            && btp_google_sub_claim($claim['sub'], $existing->ID, $claim['email'])) {
            $user = $existing;
        }
    }

    if (!$user || !user_can($user, 'bt_portal_access')) {
        btp_bump_fail_counter($key, 15 * MINUTE_IN_SECONDS);
        // Deliberately vague, same reasoning as the password login above.
        $GLOBALS['btp_login_error'] = 'Could not sign in with that Google account.';
        return;
    }

    delete_transient($key);
    wp_set_current_user($user->ID);
    wp_set_auth_cookie($user->ID, true, is_ssl());   // Google sign-in is always "remembered"
    do_action('wp_login', $user->user_login, $user);  // stamps btp_last_login, same as wp_signon's own login
    wp_safe_redirect(btp_current_url());
    exit;
}
add_action('template_redirect', 'btp_handle_google_login', 5);

/**
 * The set-a-password flow.
 *
 * Arriving from the email link, the key is moved straight out of the address
 * bar into a short-lived cookie — same approach core uses — so it can't leak
 * through a referrer header, a shoulder, or a shared browser history.
 */
function btp_handle_setpass() {
    // Step 1 — hand-off from the email link.
    if (isset($_GET['btp_key'], $_GET['btp_login'])) {
        // Whoever is signed in on this browser isn't necessarily the person the
        // link was mailed to — a shared shop computer usually isn't. Clear the
        // session so the screen actually shows.
        if (is_user_logged_in()) wp_logout();

        $value = sanitize_text_field(wp_unslash($_GET['btp_login'])) . ':' .
                 sanitize_text_field(wp_unslash($_GET['btp_key']));
        setcookie(BTP_RP_COOKIE, $value, 0, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
        wp_safe_redirect(add_query_arg('btp_action', 'setpass', btp_portal_base_url()));
        exit;
    }

    if (($_GET['btp_action'] ?? '') !== 'setpass') return;
    if (empty($_POST['btp_setpass_submit'])) return;
    if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(wp_unslash($_POST['_wpnonce']), 'btp_setpass')) {
        $GLOBALS['btp_setpass_error'] = 'This page had been sitting open too long. Try again.';
        return;
    }

    $user = btp_setpass_user();
    if (is_wp_error($user)) {
        $GLOBALS['btp_setpass_error'] = 'That link has expired. Request a new one below.';
        return;
    }

    $p1 = (string) ($_POST['btp_pass1'] ?? '');
    $p2 = (string) ($_POST['btp_pass2'] ?? '');

    if ($p1 !== $p2)      { $GLOBALS['btp_setpass_error'] = 'Those two passwords don\'t match.'; return; }
    if (strlen($p1) < 8)  { $GLOBALS['btp_setpass_error'] = 'Use at least 8 characters.'; return; }

    reset_password($user, $p1);
    setcookie(BTP_RP_COOKIE, ' ', time() - YEAR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);

    // Straight into the portal — no second login screen right after setting it.
    wp_set_auth_cookie($user->ID, true, is_ssl());
    wp_set_current_user($user->ID);
    wp_safe_redirect(btp_portal_base_url());
    exit;
}
add_action('template_redirect', 'btp_handle_setpass', 4);

/** Resolve the pending reset cookie to a user, or a WP_Error. */
function btp_setpass_user() {
    if (empty($_COOKIE[BTP_RP_COOKIE]) || strpos($_COOKIE[BTP_RP_COOKIE], ':') === false) {
        return new WP_Error('btp_no_key', 'No password reset in progress.');
    }
    list($login, $key) = explode(':', wp_unslash($_COOKIE[BTP_RP_COOKIE]), 2);
    return check_password_reset_key($key, $login);
}

/** True when the current request is the set-a-password screen. */
function btp_is_setpass_request() {
    return ($_GET['btp_action'] ?? '') === 'setpass';
}

/* ─────────────────────────────────────────────────────────────────────────
   FORGOT PASSWORD — request screen

   A portal-native replacement for wp-login.php?action=lostpassword so the
   person never leaves the branded screen, and so the two gaps that WP core's
   own flow leaves open are closed:

     - Core's lost-password form answers "Invalid username or email" when the
       account does not exist, which confirms or denies an account by wording
       alone. This screen says the same thing either way.
     - Core puts no limit on how many times retrieve_password() can be called.
       This adds the same per-account + per-IP cooldown used on login itself.

   The actual key — random, hashed, 1 hour TTL, single use — is still WP
   core's get_password_reset_key()/check_password_reset_key() machinery via
   retrieve_password(); btp_reset_message() above already points the mailed
   link at the portal's own set-password screen. No second token system.
   ───────────────────────────────────────────────────────────────────── */

/** True when the current request is the forgot-password screen. */
function btp_is_forgot_request() {
    return ($_GET['btp_action'] ?? '') === 'forgot';
}

/**
 * Resolve "username or email" to a user account, the same way the login form
 * already accepts either. Returns null rather than leaking which case matched.
 */
function btp_find_user_by_login_or_email($login) {
    $login = trim((string) $login);
    if ($login === '') return null;
    $user = is_email($login) ? get_user_by('email', $login) : get_user_by('login', $login);
    return $user ?: null;
}

/**
 * Per-account and per-IP cooldown on reset *requests*, separate from the
 * failed-login counter above. Same transient pattern, lower ceiling: a
 * reset email is far noisier to receive by accident than a rejected login.
 */
function btp_forgot_rate_limited($identifier) {
    $ip_key  = 'btp_rp_ip_' . md5(btp_client_ip());
    $acc_key = 'btp_rp_acc_' . md5(strtolower($identifier));

    if ((int) get_transient($ip_key) >= 10)  return true;  // per IP, any account
    if ((int) get_transient($acc_key) >= 3)  return true;  // per account, any IP

    return false;
}

function btp_forgot_rate_limit_bump($identifier) {
    $ip_key  = 'btp_rp_ip_' . md5(btp_client_ip());
    $acc_key = 'btp_rp_acc_' . md5(strtolower($identifier));

    set_transient($ip_key,  (int) get_transient($ip_key)  + 1, 15 * MINUTE_IN_SECONDS);
    set_transient($acc_key, (int) get_transient($acc_key) + 1, HOUR_IN_SECONDS);
}

/**
 * Handle the "send me a reset link" submission. Always shows the same
 * confirmation whether or not the account exists, has portal access, or the
 * mail actually went out — none of that is the requester's business, and
 * silently doing nothing is less suspicious than a different screen.
 */
function btp_handle_forgot() {
    if (!btp_is_forgot_request()) return;
    if (empty($_POST['btp_forgot_submit'])) return;
    if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(wp_unslash($_POST['_wpnonce']), 'btp_forgot')) {
        $GLOBALS['btp_forgot_error'] = 'This page had been sitting open too long. Try again.';
        return;
    }

    $identifier = sanitize_text_field(wp_unslash($_POST['btp_forgot_user'] ?? ''));
    if ($identifier === '') {
        $GLOBALS['btp_forgot_error'] = 'Enter your username or email.';
        return;
    }

    if (btp_forgot_rate_limited($identifier)) {
        // Deliberately the *same* wording as success — a rate-limit message
        // that only appears for real accounts would itself be a leak.
        $GLOBALS['btp_forgot_sent'] = true;
        return;
    }
    btp_forgot_rate_limit_bump($identifier);

    $user = btp_find_user_by_login_or_email($identifier);
    if ($user && user_can($user, 'bt_portal_access')) {
        retrieve_password($user->user_login);
    }
    // No branch on the result: wrong identifier, no portal access, and mail
    // failure all land here, and all look identical to the person asking.

    $GLOBALS['btp_forgot_sent'] = true;
}
add_action('template_redirect', 'btp_handle_forgot', 4);

/* ─────────────────────────────────────────────────────────────────────────
   THE GATE SCREENS
   ───────────────────────────────────────────────────────────────────── */

/**
 * Shown once the person is signed in but still on a password an admin gave
 * them. They can skip it — but it asks again next time, so it stays a nudge
 * rather than a wall.
 */
function btp_change_password_html() {
    $user  = wp_get_current_user();
    $error = $GLOBALS['btp_change_error'] ?? '';
    ob_start();
    ?>
<div id="btp-login">
  <form method="post" class="btp-login-card">
    <div class="btp-login-brand">EMPLOYEE <span>PORTAL</span></div>

    <p class="btp-login-help">You&rsquo;re in, <strong><?php echo esc_html($user->display_name); ?></strong>.
      You&rsquo;re using a password someone else handed you &mdash; pick your own so it&rsquo;s
      yours alone.</p>

    <?php if ($error) : ?><div class="btp-login-error"><?php echo esc_html($error); ?></div><?php endif; ?>

    <?php wp_nonce_field('btp_change'); ?>

    <label for="btp_new1">New password</label>
    <input type="password" name="btp_new1" id="btp_new1" autofocus autocomplete="new-password" minlength="8">

    <label for="btp_new2">Confirm password</label>
    <input type="password" name="btp_new2" id="btp_new2" autocomplete="new-password" minlength="8">

    <label class="btp-login-remember">
      <input type="checkbox" onclick="
        var t = this.checked ? 'text' : 'password';
        document.getElementById('btp_new1').type = t;
        document.getElementById('btp_new2').type = t;">
      Show password
    </label>

    <button type="submit" name="btp_change_submit" value="1">SAVE MY PASSWORD</button>

    <button type="submit" name="btp_change_skip" value="1"
      style="background:#fff;color:#9ca3b8;border:1px solid #e8eaf0;margin-top:8px;">
      KEEP THIS ONE FOR NOW
    </button>
    <p class="btp-login-help btp-login-fine">At least 8 characters. Skipping is fine &mdash;
      the portal will just ask again next time you sign in.</p>
  </form>
</div>
<?php echo btp_login_styles(); ?>
    <?php
    return ob_get_clean();
}

function btp_handle_change_password() {
    if (empty($_POST['btp_change_submit']) && empty($_POST['btp_change_skip'])) return;
    if (!is_user_logged_in()) return;
    if (!isset($_POST['_wpnonce']) || !wp_verify_nonce(wp_unslash($_POST['_wpnonce']), 'btp_change')) {
        $GLOBALS['btp_change_error'] = 'This page had been sitting open too long. Try again.';
        return;
    }

    $user_id = get_current_user_id();

    // "Keep this one for now" — clear the prompt for this session only, so it
    // comes back on the next sign-in rather than nagging on every page load.
    if (!empty($_POST['btp_change_skip'])) {
        $GLOBALS['btp_change_skipped'] = true;
        setcookie('btp-skip-' . COOKIEHASH, '1', 0, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
        wp_safe_redirect(btp_portal_base_url());
        exit;
    }

    $p1 = (string) ($_POST['btp_new1'] ?? '');
    $p2 = (string) ($_POST['btp_new2'] ?? '');

    if ($p1 !== $p2)     { $GLOBALS['btp_change_error'] = 'Those two passwords don\'t match.'; return; }
    if (strlen($p1) < 8) { $GLOBALS['btp_change_error'] = 'Use at least 8 characters.'; return; }

    wp_set_password($p1, $user_id);
    btp_clear_temp_password($user_id);

    // wp_set_password logs every session out, including this one.
    wp_set_current_user($user_id);
    wp_set_auth_cookie($user_id, true, is_ssl());
    wp_safe_redirect(btp_portal_base_url());
    exit;
}
add_action('template_redirect', 'btp_handle_change_password', 6);

/** True when the signed-in user should see the change-password screen. */
function btp_should_prompt_change() {
    if (!is_user_logged_in() || !btp_must_change_password()) return false;
    if (!empty($_COOKIE['btp-skip-' . COOKIEHASH])) return false;
    return true;
}

/** Entry point for the shortcode when the visitor has no portal access. */
function btp_login_form_html() {
    if (btp_is_setpass_request()) return btp_setpass_form_html();
    if (btp_is_forgot_request())  return btp_forgot_form_html();
    return btp_login_screen_html();
}

function btp_login_screen_html() {
    $error  = $GLOBALS['btp_login_error'] ?? '';
    $notice = isset($_GET['btp_reset']) ? 'Password saved. Sign in with it below.' : '';
    ob_start();
    ?>
<div id="btp-login">
  <form method="post" class="btp-login-card">
    <div class="btp-login-brand">EMPLOYEE <span>PORTAL</span></div>

    <?php if ($error) : ?><div class="btp-login-error"><?php echo esc_html($error); ?></div><?php endif; ?>
    <?php if ($notice) : ?><div class="btp-login-ok"><?php echo esc_html($notice); ?></div><?php endif; ?>

    <?php wp_nonce_field('btp_login'); ?>

    <label for="btp_user">Username or email</label>
    <input type="text" name="btp_user" id="btp_user" required autofocus
           autocapitalize="none" autocorrect="off" spellcheck="false" autocomplete="username"
           value="<?php echo esc_attr(wp_unslash($_POST['btp_user'] ?? '')); ?>">

    <label for="btp_pass">Password</label>
    <input type="password" name="btp_pass" id="btp_pass" required autocomplete="current-password">

    <label class="btp-login-remember">
      <input type="checkbox" name="btp_remember" value="1" checked>
      Keep me signed in on this device
    </label>

    <button type="submit" name="btp_login_submit" value="1">LOG IN</button>

    <a class="btp-login-forgot"
       href="<?php echo esc_url(add_query_arg('btp_action', 'forgot', btp_portal_base_url())); ?>">Forgot your password?</a>

    <?php $google_client_id = btp_google_client_id(); if ($google_client_id) : ?>
      <div class="btp-login-rule"><span>or</span></div>
      <div id="btpGoogleBtn" class="btp-login-google"></div>
    <?php endif; ?>
  </form>

  <?php if ($google_client_id) : ?>
    <form method="post" id="btpGoogleForm" style="display:none;">
      <?php wp_nonce_field('btp_login_google'); ?>
      <input type="hidden" name="btp_google_credential" id="btpGoogleCredential">
      <input type="hidden" name="btp_google_submit" value="1">
    </form>
    <script src="https://accounts.google.com/gsi/client" async defer></script>
    <script>
      function btpGoogleOnCredential(resp) {
        document.getElementById('btpGoogleCredential').value = resp.credential;
        document.getElementById('btpGoogleForm').submit();
      }
      // Google's own client library calls this automatically once loaded —
      // not window.onload, since async/defer finish at an unpredictable time.
      window.onGoogleLibraryLoad = function () {
        google.accounts.id.initialize({
          client_id: <?php echo wp_json_encode($google_client_id); ?>,
          callback: btpGoogleOnCredential
        });
        google.accounts.id.renderButton(document.getElementById('btpGoogleBtn'), {
          theme: 'outline', size: 'large', width: 280
        });
      };
    </script>
  <?php endif; ?>
</div>
<?php echo btp_login_styles(); ?>
    <?php
    return ob_get_clean();
}

function btp_forgot_form_html() {
    $error = $GLOBALS['btp_forgot_error'] ?? '';
    $sent  = $GLOBALS['btp_forgot_sent'] ?? false;
    ob_start();
    ?>
<div id="btp-login">
  <form method="post" class="btp-login-card">
    <div class="btp-login-brand">EMPLOYEE <span>PORTAL</span></div>

    <?php if ($sent) : ?>
      <p class="btp-login-help">If that account has portal access, a reset link is on its way.
        Check your email &mdash; it&rsquo;s good for 1 hour and only works once.</p>
      <a class="btp-login-btnlink"
         href="<?php echo esc_url(btp_portal_base_url()); ?>">BACK TO SIGN IN</a>
    <?php else : ?>
      <p class="btp-login-help">Enter your username or email and we&rsquo;ll send a link to pick a new
        password.</p>

      <?php if ($error) : ?><div class="btp-login-error"><?php echo esc_html($error); ?></div><?php endif; ?>

      <?php wp_nonce_field('btp_forgot'); ?>

      <label for="btp_forgot_user">Username or email</label>
      <input type="text" name="btp_forgot_user" id="btp_forgot_user" required autofocus
             autocapitalize="none" autocorrect="off" spellcheck="false" autocomplete="username"
             value="<?php echo esc_attr(wp_unslash($_POST['btp_forgot_user'] ?? '')); ?>">

      <button type="submit" name="btp_forgot_submit" value="1">SEND RESET LINK</button>

      <a class="btp-login-forgot"
         href="<?php echo esc_url(btp_portal_base_url()); ?>">Back to sign in</a>
    <?php endif; ?>
  </form>
</div>
<?php echo btp_login_styles(); ?>
    <?php
    return ob_get_clean();
}

function btp_setpass_form_html() {
    $user  = btp_setpass_user();
    $error = $GLOBALS['btp_setpass_error'] ?? '';
    $dead  = is_wp_error($user);

    ob_start();
    ?>
<div id="btp-login">
  <form method="post" class="btp-login-card">
    <div class="btp-login-brand">EMPLOYEE <span>PORTAL</span></div>

    <?php if ($dead) : ?>
      <div class="btp-login-error">That link has expired or has already been used.</div>
      <p class="btp-login-help">Password links are good for 24 hours. Ask for a fresh one and it will
        arrive by email in a minute or two.</p>
      <a class="btp-login-btnlink"
         href="<?php echo esc_url(add_query_arg('btp_action', 'forgot', btp_portal_base_url())); ?>">SEND ME A NEW LINK</a>
    <?php else : ?>
      <p class="btp-login-help">Welcome, <strong><?php echo esc_html($user->display_name); ?></strong>.
        Pick a password and you&rsquo;re in. Your username is
        <strong><?php echo esc_html($user->user_login); ?></strong>.</p>

      <?php if ($error) : ?><div class="btp-login-error"><?php echo esc_html($error); ?></div><?php endif; ?>

      <?php wp_nonce_field('btp_setpass'); ?>

      <label for="btp_pass1">New password</label>
      <input type="password" name="btp_pass1" id="btp_pass1" required autofocus
             autocomplete="new-password" minlength="8">

      <label for="btp_pass2">Confirm password</label>
      <input type="password" name="btp_pass2" id="btp_pass2" required
             autocomplete="new-password" minlength="8">

      <label class="btp-login-remember">
        <input type="checkbox" onclick="
          var t = this.checked ? 'text' : 'password';
          document.getElementById('btp_pass1').type = t;
          document.getElementById('btp_pass2').type = t;">
        Show password
      </label>

      <button type="submit" name="btp_setpass_submit" value="1">SAVE AND SIGN IN</button>
      <p class="btp-login-help btp-login-fine">At least 8 characters. Anything you&rsquo;ll actually
        remember beats something clever you won&rsquo;t.</p>
    <?php endif; ?>
  </form>
</div>
<?php echo btp_login_styles(); ?>
    <?php
    return ob_get_clean();
}

/** Shared styling for both gate screens. */
function btp_login_styles() {
    return <<<'CSS'
<style>
#btp-login { font-family:'Barlow',sans-serif; background:#f5f5f5; min-height:70vh;
  display:flex; align-items:center; justify-content:center; padding:40px 16px; }
#btp-login .btp-login-card { width:100%; max-width:340px; background:#fff; padding:32px 28px;
  border-radius:8px; box-shadow:0 4px 24px rgba(26,31,94,.12); }
#btp-login .btp-login-brand { font-family:'Oswald',sans-serif; font-size:22px; font-weight:700;
  letter-spacing:.04em; color:#1a1f5e; text-align:center; margin-bottom:22px; }
#btp-login .btp-login-brand span { color:#e91e8c; }
#btp-login .btp-login-error { background:#fdecea; border-left:3px solid #c0392b; color:#7d2018;
  padding:9px 12px; font-size:13px; margin-bottom:16px; border-radius:3px; }
#btp-login .btp-login-ok { background:#eaf7ee; border-left:3px solid #2e7d32; color:#1b5e20;
  padding:9px 12px; font-size:13px; margin-bottom:16px; border-radius:3px; }
#btp-login .btp-login-help { font-size:13px; line-height:1.5; color:#5a6380; margin:0 0 18px; }
#btp-login .btp-login-fine { margin:14px 0 0; font-size:12px; color:#9ca3b8; }
#btp-login label { display:block; font-family:'Barlow Condensed',sans-serif; font-size:12px;
  font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:#5a6380; margin:14px 0 5px; }
#btp-login input[type=text], #btp-login input[type=password] { width:100%; box-sizing:border-box;
  padding:11px 12px; font-size:16px; font-family:'Barlow',sans-serif; border:1px solid #e8eaf0;
  border-radius:5px; background:#f4f5f9; outline:none; }
#btp-login input[type=text]:focus, #btp-login input[type=password]:focus { border-color:#1a1f5e; background:#fff; }
#btp-login .btp-login-remember { display:flex; align-items:center; gap:7px; margin-top:16px;
  text-transform:none; letter-spacing:0; font-family:'Barlow',sans-serif; font-size:13px;
  font-weight:400; color:#5a6380; }
#btp-login .btp-login-remember input { margin:0; }
#btp-login button, #btp-login .btp-login-btnlink { display:block; width:100%; box-sizing:border-box;
  margin-top:20px; padding:12px; border:none; border-radius:5px; background:#1a1f5e; color:#fff;
  font-family:'Barlow Condensed',sans-serif; font-size:14px; font-weight:700; letter-spacing:.08em;
  text-align:center; text-decoration:none; cursor:pointer; transition:background .15s; }
#btp-login button:hover, #btp-login .btp-login-btnlink:hover { background:#232875; }
#btp-login .btp-login-forgot { display:block; text-align:center; margin-top:16px; font-size:12px;
  color:#9ca3b8; text-decoration:none; }
#btp-login .btp-login-forgot:hover { color:#e91e8c; }
#btp-login .btp-login-rule { display:flex; align-items:center; gap:10px; margin:18px 0 4px;
  font-family:'Barlow Condensed',sans-serif; font-size:11px; font-weight:700; letter-spacing:.07em;
  text-transform:uppercase; color:#9ca3b8; }
#btp-login .btp-login-rule:before, #btp-login .btp-login-rule:after { content:''; flex:1;
  height:1px; background:#e8eaf0; }
#btp-login .btp-login-google { display:flex; justify-content:center; margin-top:12px; }
</style>
CSS;
}

/* ─────────────────────────────────────────────────────────────────────────
   ADMIN SCREEN — Portal Users
   Under BT Portal for WordPress admins; its own top-level menu for portal
   admins, who can manage logins without seeing the rest of the settings.
   ───────────────────────────────────────────────────────────────────── */

function btp_users_menu() {
    if (current_user_can('manage_options')) {
        add_submenu_page('bt-portal', 'Portal Users', 'Portal Users',
            'bt_manage_portal_users', 'bt-portal-users', 'btp_users_page');
    } elseif (current_user_can('bt_manage_portal_users')) {
        add_menu_page('Portal Users', 'Portal Users', 'bt_manage_portal_users',
            'bt-portal-users', 'btp_users_page', 'dashicons-groups', 58);
    }
}
add_action('admin_menu', 'btp_users_menu', 20);

/**
 * Everyone who can actually open the portal — the two portal roles plus any
 * WordPress administrator, since administrator carries bt_portal_access too.
 *
 * Administrators were invisible on this screen before v0.23.0, which meant the
 * name shown in the portal header for an admin account could not be corrected
 * here — the most common way to end up signed in as yourself but stamped with
 * somebody else's name.
 */
function btp_all_portal_users() {
    $users = get_users(array(
        'role__in' => array_merge(btp_portal_roles(), array('administrator')),
        'orderby'  => 'display_name',
        'number'   => 200,
    ));
    return $users;
}

/** How this account gets its portal access. */
function btp_access_label($user) {
    if (in_array('administrator', (array) $user->roles, true)) return 'wpadmin';
    if (in_array(BTP_ROLE_ADMIN, (array) $user->roles, true))  return 'portaladmin';
    return 'portaluser';
}

function btp_users_page() {
    if (!current_user_can('bt_manage_portal_users')) {
        wp_die('You do not have permission to manage portal users.');
    }

    btp_users_handle_post();

    $users = btp_all_portal_users();

    $claimed = array();
    foreach ($users as $u) {
        $l = get_user_meta($u->ID, 'btp_legacy_name', true);
        if ($l) $claimed[] = $l;
    }
    $unclaimed = array_diff(btp_legacy_names(), $claimed);
    ?>
    <div class="wrap">
      <h1>Portal Users</h1>
      <p class="description" style="max-width:680px;">
        Each person gets their own login instead of the shared page password and the
        &ldquo;Who are you?&rdquo; dropdown. Leave the password blank and they get an email
        to pick their own on the portal login page. <strong>Old name</strong> ties the account
        to the name already stored on that person&rsquo;s jobs and notes &mdash; set it, or their
        history splits in two.
      </p>

      <?php settings_errors('btp_users'); ?>

      <?php if ($unclaimed) : ?>
        <div class="notice notice-warning inline" style="margin:16px 0;">
          <p><strong>Not set up yet:</strong> <?php echo esc_html(implode(', ', $unclaimed)); ?>.
          Anyone without an account cannot open the portal.</p>
        </div>
      <?php endif; ?>

      <?php if (current_user_can('manage_options')) :
        $google_fixed = defined('BTP_GOOGLE_CLIENT_ID') && BTP_GOOGLE_CLIENT_ID; ?>
      <h2>Google sign-in</h2>
      <form method="post">
        <?php wp_nonce_field('btp_google_settings'); ?>
        <input type="hidden" name="btp_admin_action" value="google_settings">
        <table class="form-table" role="presentation">
          <tr>
            <th scope="row"><label for="btp_google_client_id">Client ID</label></th>
            <td>
              <input name="btp_google_client_id" id="btp_google_client_id" type="text" class="regular-text"
                     value="<?php echo esc_attr(btp_google_client_id()); ?>"
                     <?php disabled($google_fixed); ?>>
              <p class="description">
                <?php if ($google_fixed) : ?>
                  Set in wp-config as <code>BTP_GOOGLE_CLIENT_ID</code>; this field is disabled while
                  that constant exists.
                <?php else : ?>
                  The OAuth 2.0 Web application Client ID from Google Cloud Console. This is not a
                  secret &mdash; it is shipped to every browser that loads the login page. JS origin
                  to register: <code><?php echo esc_html(home_url()); ?></code>. Leave blank to hide
                  the Google button everywhere.
                <?php endif; ?>
              </p>
            </td>
          </tr>
        </table>
        <?php submit_button('Save', 'secondary', 'submit', false); ?>
      </form>
      <hr>
      <?php endif; ?>

      <h2>Add a user</h2>
      <form method="post">
        <?php wp_nonce_field('btp_add_user'); ?>
        <input type="hidden" name="btp_admin_action" value="add">
        <table class="form-table" role="presentation">
          <tr>
            <th scope="row"><label for="btp_new_login">Username</label></th>
            <td><input name="btp_new_login" id="btp_new_login" type="text" class="regular-text" required autocomplete="off">
              <p class="description">What they type to log in. Cannot be changed later.</p></td>
          </tr>
          <tr>
            <th scope="row"><label for="btp_new_email">Email</label></th>
            <td><input name="btp_new_email" id="btp_new_email" type="email" class="regular-text" required autocomplete="off">
              <p class="description">The invite goes here, so it has to be an inbox they can open.</p></td>
          </tr>
          <tr>
            <th scope="row"><label for="btp_new_role">Access</label></th>
            <td>
              <select name="btp_new_role" id="btp_new_role">
                <option value="<?php echo esc_attr(BTP_ROLE); ?>">Portal user &mdash; can use the portal</option>
                <option value="<?php echo esc_attr(BTP_ROLE_ADMIN); ?>">Portal admin &mdash; can also add and remove logins</option>
              </select>
              <p class="description">A portal admin manages logins only. It is not a WordPress
                administrator and gives no access to the site, plugins or settings.</p>
            </td>
          </tr>
          <tr>
            <th scope="row"><label for="btp_new_legacy">Old name</label></th>
            <td>
              <select name="btp_new_legacy" id="btp_new_legacy">
                <option value="">&mdash; none / new employee &mdash;</option>
                <?php foreach (btp_legacy_names() as $n) : ?>
                  <option value="<?php echo esc_attr($n); ?>" <?php disabled(in_array($n, $claimed, true)); ?>>
                    <?php echo esc_html($n); ?><?php echo in_array($n, $claimed, true) ? ' (taken)' : ''; ?>
                  </option>
                <?php endforeach; ?>
              </select>
              <p class="description">The name from the old header dropdown. Their new work keeps
                landing under this name.</p>
            </td>
          </tr>
          <tr>
            <th scope="row"><label for="btp_new_name">Display name</label></th>
            <td><input name="btp_new_name" id="btp_new_name" type="text" class="regular-text">
              <p class="description">Optional. Shown in the portal header. Defaults to the username.</p></td>
          </tr>
          <tr>
            <th scope="row"><label for="btp_new_pass">Password</label></th>
            <td><input name="btp_new_pass" id="btp_new_pass" type="text" class="regular-text" autocomplete="new-password">
              <p class="description"><strong>Leave blank</strong> and they get an email link to pick
                their own on the portal &mdash; nothing readable is stored or sent. Fill it in only if
                you are handing someone a password in person.</p></td>
          </tr>
        </table>
        <?php submit_button('Create Portal User'); ?>
      </form>

      <hr>

      <h2>Who can open the portal (<?php echo count($users); ?>)</h2>
      <p class="description" style="max-width:680px;">
        <strong>Shown as</strong> is the name that appears in the portal header and gets stamped on
        jobs, day notes and completions. It uses <em>Old name</em> when one is set, otherwise the
        display name. Change either one here and hit Save.
      </p>
      <table class="wp-list-table widefat fixed striped">
        <thead><tr>
          <th style="width:12%;">Username</th>
          <th style="width:16%;">Display name</th>
          <th style="width:12%;">Old name</th>
          <th style="width:10%;">Shown as</th>
          <th style="width:12%;">Access</th>
          <th style="width:14%;">Email</th>
          <th style="width:10%;">Last login</th>
          <th>Actions</th>
        </tr></thead>
        <tbody>
        <?php if (!$users) : ?>
          <tr><td colspan="8">Nobody can open the portal yet.</td></tr>
        <?php else : foreach ($users as $u) :
          $last    = get_user_meta($u->ID, 'btp_last_login', true);
          $legacy  = get_user_meta($u->ID, 'btp_legacy_name', true);
          $access  = btp_access_label($u);
          $is_self = ((int) $u->ID === get_current_user_id());
          $fid     = 'btp-row-' . (int) $u->ID;
          $shown   = $legacy ? $legacy : $u->display_name; ?>
          <tr>
            <td><strong><?php echo esc_html($u->user_login); ?></strong></td>
            <td><input type="text" form="<?php echo esc_attr($fid); ?>" name="btp_edit_name"
                       value="<?php echo esc_attr($u->display_name); ?>" style="width:100%;"></td>
            <td>
              <select form="<?php echo esc_attr($fid); ?>" name="btp_edit_legacy" style="width:100%;">
                <option value="">&mdash; none &mdash;</option>
                <?php
                $opts = btp_legacy_names();
                if ($legacy && !in_array($legacy, $opts, true)) $opts[] = $legacy;
                foreach ($opts as $n) :
                    printf('<option value="%s"%s>%s</option>',
                        esc_attr($n), selected($legacy, $n, false), esc_html($n));
                endforeach; ?>
              </select>
            </td>
            <td><strong><?php echo esc_html($shown); ?></strong></td>
            <td>
              <?php if ($access === 'wpadmin') : ?>
                <span title="Access comes from the WordPress administrator role">WordPress admin</span>
              <?php elseif ($access === 'portaladmin') : ?>
                <span style="color:#1a1f5e;font-weight:600;">Portal admin</span>
              <?php else : ?>
                Portal user
              <?php endif; ?>
            </td>
            <td style="word-break:break-all;"><?php echo esc_html($u->user_email); ?></td>
            <td><?php echo $last ? esc_html(date_i18n('M j, g:i a', (int) $last)) : '&mdash;'; ?></td>
            <td>
              <form id="<?php echo esc_attr($fid); ?>" method="post" style="display:flex;gap:4px;flex-wrap:wrap;">
                <?php wp_nonce_field('btp_user_row_' . $u->ID); ?>
                <input type="hidden" name="btp_user_id" value="<?php echo (int) $u->ID; ?>">
                <button class="button button-primary button-small" name="btp_admin_action" value="save">Save</button>
                <button class="button button-small" name="btp_admin_action" value="reset">Send reset</button>
                <button class="button button-small" name="btp_admin_action" value="unlock"
                  title="Clear the 15 minute cooldown after too many failed logins">Unlock</button>
                <?php if ($access === 'wpadmin') : ?>
                  <span class="description" style="align-self:center;">Role managed in Users</span>
                <?php elseif ($access === 'portaladmin') : ?>
                  <button class="button button-small" name="btp_admin_action" value="demote"
                    <?php disabled($is_self); ?>>Remove admin</button>
                  <button class="button button-small" name="btp_admin_action" value="remove"
                    <?php disabled($is_self); ?>
                    onclick="return confirm('Remove portal access for <?php echo esc_js($u->user_login); ?>?')">Remove access</button>
                <?php else : ?>
                  <button class="button button-small" name="btp_admin_action" value="promote">Make admin</button>
                  <button class="button button-small" name="btp_admin_action" value="remove"
                    <?php disabled($is_self); ?>
                    onclick="return confirm('Remove portal access for <?php echo esc_js($u->user_login); ?>?')">Remove access</button>
                <?php endif; ?>
              </form>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
    <?php
}

function btp_users_handle_post() {
    if (empty($_POST['btp_admin_action'])) return;
    $action = sanitize_key(wp_unslash($_POST['btp_admin_action']));

    if ($action === 'add') {
        check_admin_referer('btp_add_user');
        btp_users_add();
        return;
    }

    if ($action === 'google_settings') {
        check_admin_referer('btp_google_settings');
        if (!current_user_can('manage_options')) return;
        if (!defined('BTP_GOOGLE_CLIENT_ID') || !BTP_GOOGLE_CLIENT_ID) {
            $cid = sanitize_text_field(wp_unslash($_POST['btp_google_client_id'] ?? ''));
            update_option('btp_google_client_id', $cid, false);
            btp_users_notice($cid
                ? 'Google client ID saved. The Google button will appear on the login page.'
                : 'Google client ID cleared. The Google button is hidden until one is set.');
        }
        return;
    }

    $user_id = isset($_POST['btp_user_id']) ? (int) $_POST['btp_user_id'] : 0;
    if (!$user_id) return;
    check_admin_referer('btp_user_row_' . $user_id);

    // Nobody talks themselves out of their own access by accident.
    if (in_array($action, array('demote', 'remove'), true) && $user_id === get_current_user_id()) {
        btp_users_notice('You cannot change your own access here.', 'error');
        return;
    }

    // An administrator's portal access comes from the administrator role. It is
    // not this screen's to give or take away — that happens under Users.
    $target = get_userdata($user_id);
    if ($target && in_array('administrator', (array) $target->roles, true)
        && in_array($action, array('promote', 'demote', 'remove'), true)) {
        btp_users_notice('That is a WordPress administrator. Change their role under Users instead.', 'error');
        return;
    }

    if ($action === 'unlock')  btp_users_unlock($user_id);
    if ($action === 'save')    btp_users_save_identity($user_id);
    if ($action === 'reset')   btp_users_send_reset($user_id);
    if ($action === 'remove')  btp_users_remove($user_id);
    if ($action === 'promote') btp_users_set_role($user_id, BTP_ROLE_ADMIN);
    if ($action === 'demote')  btp_users_set_role($user_id, BTP_ROLE);
}

function btp_users_add() {
    $login  = sanitize_user(wp_unslash($_POST['btp_new_login'] ?? ''), true);
    $email  = sanitize_email(wp_unslash($_POST['btp_new_email'] ?? ''));
    $name   = sanitize_text_field(wp_unslash($_POST['btp_new_name'] ?? ''));
    $legacy = sanitize_text_field(wp_unslash($_POST['btp_new_legacy'] ?? ''));
    $role   = sanitize_key(wp_unslash($_POST['btp_new_role'] ?? BTP_ROLE));
    $pass   = (string) ($_POST['btp_new_pass'] ?? '');   // not sanitized, on purpose

    if (!in_array($role, btp_portal_roles(), true)) $role = BTP_ROLE;

    if (!$login || !is_email($email)) {
        btp_users_notice('A valid username and email are both required.', 'error');
        return;
    }
    if (username_exists($login)) { btp_users_notice('That username is already taken.', 'error'); return; }
    if (email_exists($email))    { btp_users_notice('That email already belongs to an account.', 'error'); return; }
    if ($legacy && !in_array($legacy, btp_legacy_names(), true)) $legacy = '';

    $self_set = (trim($pass) === '');
    if ($self_set) $pass = wp_generate_password(24, true, true);

    $user_id = wp_insert_user(array(
        'user_login'   => $login,
        'user_email'   => $email,
        'user_pass'    => $pass,
        'display_name' => $name ? $name : ($legacy ? $legacy : $login),
        'role'         => $role,
    ));

    // Don't keep the plain text around any longer than the insert needs it.
    $pass = null;
    unset($_POST['btp_new_pass']);

    if (is_wp_error($user_id)) {
        btp_users_notice('Could not create user: ' . $user_id->get_error_message(), 'error');
        return;
    }

    if ($legacy) update_user_meta($user_id, 'btp_legacy_name', $legacy);

    $label = ($role === BTP_ROLE_ADMIN) ? 'Portal admin' : 'Portal user';

    if ($self_set) {
        $temp = btp_issue_temp_password($user_id);
        btp_users_notice($label . ' created. Password: <strong>' . esc_html($temp) . '</strong>' .
            ' — also emailed to ' . esc_html($email) . '. The portal will ask them to pick their own.');
    } else {
        btp_flag_temp_password($user_id);
        btp_users_notice($label . ' created with the password you typed. The portal will ask them to change it on first sign-in.');
    }
}

/**
 * Update the two fields that decide what the portal header says and what gets
 * stamped on new rows. Old name wins when it is set.
 */
function btp_users_save_identity($user_id) {
    if (!($user = get_userdata($user_id))) return;

    $name   = sanitize_text_field(wp_unslash($_POST['btp_edit_name'] ?? ''));
    $legacy = sanitize_text_field(wp_unslash($_POST['btp_edit_legacy'] ?? ''));

    if ($name !== '' && $name !== $user->display_name) {
        wp_update_user(array('ID' => $user_id, 'display_name' => $name));
    }

    $current = get_user_meta($user_id, 'btp_legacy_name', true);
    if ($legacy === '') {
        delete_user_meta($user_id, 'btp_legacy_name');
    } elseif ($legacy !== $current) {
        update_user_meta($user_id, 'btp_legacy_name', $legacy);
    }

    $shown = $legacy !== '' ? $legacy : ($name !== '' ? $name : $user->display_name);
    btp_users_notice($user->user_login . ' now shows in the portal as "' . $shown . '".');
}

/**
 * Clear the failed-login cooldown for someone. The counter is keyed on
 * username + IP, so this clears it for whichever device they are actually on
 * as well as the shop machines.
 */
function btp_users_unlock($user_id) {
    global $wpdb;
    if (!($user = get_userdata($user_id))) return;

    // Transients are keyed by a hash of login|ip, so there is nothing to look
    // up by name — clear every btp_fail_ key and let the rest re-accumulate.
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '_transient_btp_fail_%'"
               . " OR option_name LIKE '_transient_timeout_btp_fail_%'");

    btp_users_notice('Login cooldowns cleared. ' . $user->user_login . ' can try again now.');
}

function btp_users_send_reset($user_id) {
    if (!($user = get_userdata($user_id))) return;
    retrieve_password($user->user_login);
    btp_users_notice('Password link sent to ' . $user->user_email . '. Good for 24 hours.');
}

function btp_users_set_role($user_id, $role) {
    if (!($user = get_userdata($user_id))) return;
    if (!in_array($role, btp_portal_roles(), true)) return;

    foreach (btp_portal_roles() as $r) $user->remove_role($r);
    $user->add_role($role);

    btp_users_notice($role === BTP_ROLE_ADMIN
        ? $user->user_login . ' can now add and remove portal logins.'
        : $user->user_login . ' is back to a regular portal user.');
}

/**
 * Pulls portal access but leaves the account alone, so any rows tied to that
 * user ID stay intact. Deliberately not wp_delete_user().
 */
function btp_users_remove($user_id) {
    if (!($user = get_userdata($user_id))) return;
    foreach (btp_portal_roles() as $r) $user->remove_role($r);
    btp_users_notice('Portal access removed for ' . $user->user_login . '. The account still exists.');
}

function btp_users_notice($message, $type = 'success') {
    add_settings_error('btp_users', 'btp_users_notice', $message, $type);
}

/* ─────────────────────────────────────────────────────────────────────────
   REST — the in-portal account panel

   Everything here is capability-checked, same as the rest of the
   boomerts/v1 namespace (rest.php and printavo.php both gate on
   btp_rest_can_access too).
   ───────────────────────────────────────────────────────────────────── */

function btp_rest_can_access() {
    return is_user_logged_in() && current_user_can('bt_portal_access');
}

/**
 * Backup, restore and delete. Held to portal-admin level because a restore
 * silently replaces the whole board, and because backups carry every job,
 * store and contact in one download.
 */
function btp_rest_can_backup() {
    return is_user_logged_in() && current_user_can('bt_portal_backups');
}

function btp_rest_can_manage() {
    return is_user_logged_in() && current_user_can('bt_manage_portal_users');
}

add_action('rest_api_init', function() {
    $ns = 'boomerts/v1';

    register_rest_route($ns, '/account', array(
        'methods' => 'GET', 'callback' => 'btp_rest_account',
        'permission_callback' => 'btp_rest_can_access'));

    register_rest_route($ns, '/account/reset', array(
        'methods' => 'POST', 'callback' => 'btp_rest_account_reset',
        'permission_callback' => 'btp_rest_can_access'));

    register_rest_route($ns, '/account/google-link', array(
        'methods' => 'POST', 'callback' => 'btp_rest_account_google_link',
        'permission_callback' => 'btp_rest_can_access'));

    register_rest_route($ns, '/account/google-unlink', array(
        'methods' => 'POST', 'callback' => 'btp_rest_account_google_unlink',
        'permission_callback' => 'btp_rest_can_access'));

    register_rest_route($ns, '/account/users', array(
        'methods' => 'GET', 'callback' => 'btp_rest_users',
        'permission_callback' => 'btp_rest_can_manage'));

    register_rest_route($ns, '/account/users', array(
        'methods' => 'POST', 'callback' => 'btp_rest_user_create',
        'permission_callback' => 'btp_rest_can_manage'));

    register_rest_route($ns, '/account/users/(?P<id>\d+)', array(
        'methods' => 'POST', 'callback' => 'btp_rest_user_save',
        'permission_callback' => 'btp_rest_can_manage'));

    register_rest_route($ns, '/account/users/(?P<id>\d+)/role', array(
        'methods' => 'POST', 'callback' => 'btp_rest_user_role',
        'permission_callback' => 'btp_rest_can_manage'));

    register_rest_route($ns, '/account/users/(?P<id>\d+)', array(
        'methods' => 'DELETE', 'callback' => 'btp_rest_user_remove',
        'permission_callback' => 'btp_rest_can_manage'));

    register_rest_route($ns, '/account/users/(?P<id>\d+)/reset', array(
        'methods' => 'POST', 'callback' => 'btp_rest_user_reset',
        'permission_callback' => 'btp_rest_can_manage'));
});

/** Shape one user for the panel. */
function btp_rest_user_row($u) {
    $legacy = get_user_meta($u->ID, 'btp_legacy_name', true);
    $last   = get_user_meta($u->ID, 'btp_last_login', true);
    return array(
        'id'       => (int) $u->ID,
        'login'    => $u->user_login,
        'email'    => $u->user_email,
        'name'     => $u->display_name,
        'legacy'   => $legacy ? $legacy : '',
        'shown'    => $legacy ? $legacy : $u->display_name,
        'access'   => btp_access_label($u),
        'last'     => $last ? date_i18n('M j, g:i a', (int) $last) : '',
        'is_self'  => ((int) $u->ID === get_current_user_id()),
    );
}

function btp_rest_account() {
    $u = wp_get_current_user();
    $row = btp_rest_user_row($u);
    $row['can_manage']     = current_user_can('bt_manage_portal_users');
    $row['legacy_names']   = btp_legacy_names();
    $link = btp_google_link_for_user($u->ID);
    $row['google_enabled'] = (btp_google_client_id() !== '');
    $row['google_linked']  = ($link !== null);
    $row['google_email']   = $link ? (string) $link['email'] : '';
    return rest_ensure_response($row);
}

function btp_rest_account_reset() {
    $u = wp_get_current_user();
    $sent = retrieve_password($u->user_login);
    if (is_wp_error($sent)) {
        return new WP_Error('btp_reset_failed', 'Could not send the email. Try again shortly.', array('status' => 500));
    }
    return rest_ensure_response(array('ok' => true, 'email' => $u->user_email));
}

/** Link the signed-in account to a Google identity. Never steals a sub already linked elsewhere. */
function btp_rest_account_google_link($req) {
    $p = $req->get_json_params();
    $claim = btp_verify_google_id_token($p['credential'] ?? '');
    if (is_wp_error($claim)) {
        return new WP_Error('btp_google_bad', 'Could not verify that Google sign-in. Try again.', array('status' => 400));
    }

    $me = get_current_user_id();
    if (!btp_google_sub_claim($claim['sub'], $me, $claim['email'])) {
        return new WP_Error('btp_google_taken',
            'That Google account is already linked to a different portal login.', array('status' => 409));
    }

    return rest_ensure_response(array('ok' => true, 'email' => $claim['email']));
}

function btp_rest_account_google_unlink() {
    btp_google_sub_release(get_current_user_id());
    return rest_ensure_response(array('ok' => true));
}

function btp_rest_users() {
    $out = array();
    foreach (btp_all_portal_users() as $u) $out[] = btp_rest_user_row($u);
    return rest_ensure_response(array('users' => $out, 'legacy_names' => btp_legacy_names()));
}

function btp_rest_user_save($req) {
    $id = (int) $req['id'];
    if (!($user = get_userdata($id))) {
        return new WP_Error('btp_no_user', 'No such user.', array('status' => 404));
    }

    $p      = $req->get_json_params();
    $name   = sanitize_text_field($p['name'] ?? '');
    $email  = sanitize_email($p['email'] ?? '');
    $legacy = sanitize_text_field($p['legacy'] ?? '');

    if ($name === '') {
        return new WP_Error('btp_bad_name', 'A name is required.', array('status' => 400));
    }
    if ($email === '' || !is_email($email)) {
        return new WP_Error('btp_bad_email', 'That email address is not valid.', array('status' => 400));
    }

    // email_exists returns the owner's id, so an unchanged address is fine.
    $owner = email_exists($email);
    if ($owner && (int) $owner !== $id) {
        return new WP_Error('btp_email_taken', 'Another account already uses that email.', array('status' => 409));
    }

    $update = array('ID' => $id);
    if ($name !== $user->display_name)   $update['display_name'] = $name;
    if ($email !== $user->user_email)    $update['user_email']   = $email;

    if (count($update) > 1) {
        $res = wp_update_user($update);
        if (is_wp_error($res)) {
            return new WP_Error('btp_save_failed', $res->get_error_message(), array('status' => 400));
        }
    }

    $current = get_user_meta($id, 'btp_legacy_name', true);
    if ($legacy === '') {
        delete_user_meta($id, 'btp_legacy_name');
    } elseif ($legacy !== $current) {
        update_user_meta($id, 'btp_legacy_name', $legacy);
    }

    return rest_ensure_response(btp_rest_user_row(get_userdata($id)));
}

function btp_rest_user_create($req) {
    $p      = $req->get_json_params();
    $login  = sanitize_user($p['login'] ?? '', true);
    $email  = sanitize_email($p['email'] ?? '');
    $name   = sanitize_text_field($p['name'] ?? '');
    $legacy = sanitize_text_field($p['legacy'] ?? '');
    $role   = sanitize_key($p['role'] ?? BTP_ROLE);

    if (!in_array($role, btp_portal_roles(), true)) $role = BTP_ROLE;
    if ($login === '')           return new WP_Error('btp_bad', 'A username is required.', array('status'=>400));
    if (!is_email($email))       return new WP_Error('btp_bad', 'A valid email is required.', array('status'=>400));
    if (username_exists($login)) return new WP_Error('btp_bad', 'That username is taken.', array('status'=>409));
    if (email_exists($email))    return new WP_Error('btp_bad', 'That email is already on an account.', array('status'=>409));
    if ($legacy && !in_array($legacy, btp_legacy_names(), true)) $legacy = '';

    $id = wp_insert_user(array(
        'user_login'   => $login,
        'user_email'   => $email,
        'user_pass'    => wp_generate_password(24, true, true),
        'display_name' => $name ? $name : ($legacy ? $legacy : $login),
        'role'         => $role,
    ));
    if (is_wp_error($id)) return new WP_Error('btp_bad', $id->get_error_message(), array('status'=>400));

    if ($legacy) update_user_meta($id, 'btp_legacy_name', $legacy);

    $temp = btp_issue_temp_password($id);

    $row = btp_rest_user_row(get_userdata($id));
    $row['temp'] = $temp;   // shown to the admin once, never stored in plain text
    return rest_ensure_response($row);
}

function btp_rest_user_role($req) {
    $id = (int) $req['id'];
    if (!($user = get_userdata($id))) return new WP_Error('btp_no_user','No such user.',array('status'=>404));
    if ($id === get_current_user_id())
        return new WP_Error('btp_self','You cannot change your own access.',array('status'=>403));
    if (in_array('administrator', (array) $user->roles, true))
        return new WP_Error('btp_wpadmin','That is a WordPress administrator - change it under Users.',array('status'=>403));

    $p    = $req->get_json_params();
    $role = sanitize_key($p['role'] ?? BTP_ROLE);
    if (!in_array($role, btp_portal_roles(), true)) $role = BTP_ROLE;

    foreach (btp_portal_roles() as $r) $user->remove_role($r);
    $user->add_role($role);

    return rest_ensure_response(btp_rest_user_row(get_userdata($id)));
}

function btp_rest_user_remove($req) {
    $id = (int) $req['id'];
    if (!($user = get_userdata($id))) return new WP_Error('btp_no_user','No such user.',array('status'=>404));
    if ($id === get_current_user_id())
        return new WP_Error('btp_self','You cannot remove your own access.',array('status'=>403));
    if (in_array('administrator', (array) $user->roles, true))
        return new WP_Error('btp_wpadmin','That is a WordPress administrator - change it under Users.',array('status'=>403));

    // Role only. The account and everything stamped with their name survives.
    foreach (btp_portal_roles() as $r) $user->remove_role($r);
    return rest_ensure_response(array('ok' => true, 'id' => $id, 'login' => $user->user_login));
}

function btp_rest_user_reset($req) {
    $id = (int) $req['id'];
    if (!($user = get_userdata($id))) {
        return new WP_Error('btp_no_user', 'No such user.', array('status' => 404));
    }

    // A fresh temporary password rather than a link, so somebody standing at a
    // machine can be read their way back in without waiting for mail.
    $pass = btp_issue_temp_password($id);
    if ($pass === '') {
        return new WP_Error('btp_reset_failed', 'Could not reset that password.', array('status' => 500));
    }

    return rest_ensure_response(array(
        'ok' => true, 'email' => $user->user_email,
        'login' => $user->user_login, 'temp' => $pass,
    ));
}

/* ─────────────────────────────────────────────────────────────────────────
   LAST LOGIN STAMP
   ───────────────────────────────────────────────────────────────────── */

function btp_stamp_login($user_login, $user) {
    update_user_meta($user->ID, 'btp_last_login', time());
    // A new sign-in means the "keep this one for now" pass expires, which is
    // what makes the prompt a recurring nudge instead of a one-time dismissal.
    if (!headers_sent()) {
        setcookie('btp-skip-' . COOKIEHASH, ' ', time() - YEAR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true);
    }
}
add_action('wp_login', 'btp_stamp_login', 10, 2);

/* ─────────────────────────────────────────────────────────────────────────
   NO CACHING ON THE PORTAL PAGE

   Before v0.21.0 the portal rendered identically for everybody, so a page
   cache was harmless. It now carries the signed-in name in the header and in
   btUserName, so a cached copy would show one person's name to the next
   person who opened it — and stamp their work with it.
   ───────────────────────────────────────────────────────────────────── */

/* ─────────────────────────────────────────────────────────────────────────
   THE OLD PAGE PASSWORD

   /employees/ was protected by WordPress's built-in page password. The portal
   has its own login now, so that setting is a second gate in front of the
   first — staff type a shared password, then their own. Worse, the page
   password suppresses the_content entirely, so the portal never even renders
   until it is satisfied.

   Rather than depend on someone remembering to clear it, the portal page
   ignores it. The setting is left in place, untouched, and an admin notice
   points at it so it can be cleared properly.
   ───────────────────────────────────────────────────────────────────── */

function btp_bypass_page_password($required, $post) {
    $portal_id = (int) get_option('btp_portal_page_id', 0);
    if ($portal_id && isset($post->ID) && (int) $post->ID === $portal_id) return false;
    return $required;
}
add_filter('post_password_required', 'btp_bypass_page_password', 10, 2);

/** Nag until the redundant page password is actually removed. */
function btp_page_password_notice() {
    if (!current_user_can('manage_options')) return;

    $portal_id = (int) get_option('btp_portal_page_id', 0);
    if (!$portal_id) return;

    $post = get_post($portal_id);
    if (!$post || $post->post_password === '') return;

    printf(
        '<div class="notice notice-warning"><p><strong>BT Portal:</strong> the portal page still has '
      . 'a WordPress page password on it. The portal ignores it now that everyone has their own login, '
      . 'but it will keep prompting anywhere else that page is reached. '
      . '<a href="%s">Edit the page</a> and set Visibility back to Public to clear it.</p></div>',
        esc_url(get_edit_post_link($portal_id, 'raw'))
    );
}
add_action('admin_notices', 'btp_page_password_notice');

function btp_no_cache_portal() {
    $portal_id = (int) get_option('btp_portal_page_id', 0);
    if (!$portal_id || get_queried_object_id() !== $portal_id) return;

    if (!defined('DONOTCACHEPAGE'))   define('DONOTCACHEPAGE', true);
    if (!defined('DONOTCACHEOBJECT')) define('DONOTCACHEOBJECT', true);
    if (!defined('DONOTCACHEDB'))     define('DONOTCACHEDB', true);
    nocache_headers();
}
add_action('template_redirect', 'btp_no_cache_portal', 1);
