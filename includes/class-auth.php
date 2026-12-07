<?php

declare(strict_types=1);

namespace GigTally;

use RuntimeException;
use WP_Error;

final class Auth
{
    private const SETTINGS = 'gigtally_auth_settings';
    private const STATE_COOKIE = 'gigtally_auth_state';

    public function register(): void
    {
        add_action('template_redirect', [$this, 'dispatch'], -20);
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
    }

    public function dispatch(): void
    {
        $path = $this->relative_path();
        if ($path === 'gigtally/login') {
            $this->login();
        }
        if ($path === 'gigtally/logout') {
            $this->logout();
        }
        if ($path === 'gigtally/reset') {
            $this->reset_password();
        }
    }
    private function login(): never
    {
        if (is_user_logged_in()) {
            wp_safe_redirect(home_url('/gigtally/'));
            exit;
        }

        $error = '';
        $notice = isset($_GET['logged_out']) ? 'You’re signed out. See you next time.' : '';
        $settings = $this->settings();
        $mode = sanitize_key((string) ($_POST['mode'] ?? $_GET['mode'] ?? 'login'));
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                $this->verify_state((string) ($_POST['auth_state'] ?? ''));
                if ($mode === 'register') {
                    $this->register_email_user();
                } elseif ($mode === 'google') {
                    $this->login_google();
                } elseif ($mode === 'forgot') {
                    $this->request_password_reset();
                    $notice = 'If that account exists, a GigTally reset link is on its way.';
                } else {
                    $this->login_password();
                }
                if ($mode !== 'forgot') {
                    wp_safe_redirect(home_url('/gigtally/'));
                    exit;
                }
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
            }
        }

        if ($mode === 'register' && ! $settings['allow_registration']) {
            $mode = 'login';
        }
        $state = $this->issue_state();
        status_header(200);
        nocache_headers();
        wp_enqueue_style('gigtally-app', GIGTALLY_URL . 'assets/app.css', [], GIGTALLY_VERSION);
        ?><!doctype html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php bloginfo('charset'); ?>">
            <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
            <meta name="theme-color" content="#f5f1e8">
            <?php $this->pwa_head(); ?>
            <title>Sign in — GigTally</title>
            <?php wp_head(); ?>
            <?php if (! empty($settings['google_client_id'])) : ?>
                <script src="https://accounts.google.com/gsi/client" async></script>
            <?php endif; ?>
        </head>
        <body class="gigtally-body sh-auth-body">
            <main class="sh-auth-layout">
                <section class="sh-auth-story">
                    <a class="sh-auth-brand" href="<?php echo esc_url(home_url('/gigtally/')); ?>">
                        <span class="sh-logo-mark" aria-hidden="true">G</span><strong>GigTally</strong>
                    </a>
                    <div>
                        <span class="sh-eyebrow">LOG YOUR WORK. SEND AN INVOICE.</span>
                        <h1>Talk. Track.<br>Bill.</h1>
                        <p>Turn a few words about your work into accurate time records and clean invoices.</p>
                    </div>
                    <blockquote>“I worked three and a half hours today on the Fulton house doing bathroom framing.”</blockquote>
                    <small class="sh-auth-copyright"><?php echo esc_html(GIGTALLY_COPYRIGHT); ?></small>
                </section>
                <section class="sh-auth-panel">
                    <div class="sh-auth-card">
                        <div class="sh-auth-mobile-brand"><span class="sh-logo-mark">G</span><strong>GigTally</strong></div>
                        <div class="sh-auth-tabs <?php echo $mode === 'forgot' ? 'is-hidden' : ''; ?>" role="tablist">
                            <button type="button" role="tab" aria-selected="<?php echo $mode !== 'register' ? 'true' : 'false'; ?>" data-auth-tab="login" class="<?php echo $mode !== 'register' ? 'active' : ''; ?>">Sign in</button>
                            <?php if ($settings['allow_registration']) : ?>
                                <button type="button" role="tab" aria-selected="<?php echo $mode === 'register' ? 'true' : 'false'; ?>" data-auth-tab="register" class="<?php echo $mode === 'register' ? 'active' : ''; ?>">Create account</button>
                            <?php endif; ?>
                        </div>
                        <?php if ($notice) : ?><div class="sh-auth-notice" role="status"><?php echo esc_html($notice); ?></div><?php endif; ?>
                        <?php if ($error) : ?><div class="sh-auth-error" role="alert"><?php echo esc_html($error); ?></div><?php endif; ?>

                        <?php if (! empty($settings['google_client_id']) && $mode !== 'forgot') : ?>
                            <div id="gigtally-google-button" class="sh-google-button"></div>
                            <div class="sh-auth-divider"><span>or continue with email</span></div>
                        <?php endif; ?>

                        <form method="post" class="sh-auth-form sh-auth-login <?php echo $mode !== 'login' && $mode !== 'google' ? 'is-hidden' : ''; ?>" data-auth-form="login">
                            <input type="hidden" name="mode" value="login">
                            <input type="hidden" name="auth_state" value="<?php echo esc_attr($state); ?>">
                            <label><span>Email address</span><input type="email" name="identifier" value="<?php echo esc_attr((string) ($_POST['identifier'] ?? '')); ?>" autocomplete="email" required></label>
                            <label><span>Password</span><input type="password" name="password" autocomplete="current-password" required></label>
                            <button class="sh-btn sh-btn-primary sh-full" type="submit"><span>Sign in to GigTally</span></button>
                            <a class="sh-auth-help" href="<?php echo esc_url(add_query_arg('mode', 'forgot', home_url('/gigtally/login/'))); ?>">Forgot your password?</a>
                        </form>

                        <form method="post" class="sh-auth-form sh-auth-forgot <?php echo $mode !== 'forgot' ? 'is-hidden' : ''; ?>" data-auth-form="forgot">
                            <input type="hidden" name="mode" value="forgot">
                            <input type="hidden" name="auth_state" value="<?php echo esc_attr($state); ?>">
                            <div class="sh-auth-form-heading"><span class="sh-eyebrow">PASSWORD HELP</span><h2>Reset your password.</h2><p>Enter your email and we’ll send a secure GigTally reset link.</p></div>
                            <label><span>Email address</span><input type="email" name="identifier" value="<?php echo esc_attr((string) ($_POST['identifier'] ?? '')); ?>" autocomplete="email" required></label>
                            <button class="sh-btn sh-btn-primary sh-full" type="submit"><span>Send reset link</span></button>
                            <a class="sh-auth-help" href="<?php echo esc_url(home_url('/gigtally/login/')); ?>">Back to sign in</a>
                        </form>

                        <?php if ($settings['allow_registration']) : ?>
                        <form method="post" class="sh-auth-form sh-auth-register <?php echo $mode !== 'register' ? 'is-hidden' : ''; ?>" data-auth-form="register">
                            <input type="hidden" name="mode" value="register">
                            <input type="hidden" name="auth_state" value="<?php echo esc_attr($state); ?>">
                            <label><span>Your name</span><input type="text" name="name" value="<?php echo esc_attr((string) ($_POST['name'] ?? '')); ?>" autocomplete="name" required></label>
                            <label><span>Email address</span><input type="email" name="email" value="<?php echo esc_attr((string) ($_POST['email'] ?? '')); ?>" autocomplete="email" required></label>
                            <label><span>Create a password</span><input type="password" name="password" minlength="10" autocomplete="new-password" required><small>Use at least 10 characters.</small></label>
                            <button class="sh-btn sh-btn-primary sh-full" type="submit"><span>Create my account</span></button>
                        </form>
                        <?php endif; ?>
                    </div>
                    <small class="sh-auth-copyright sh-auth-copyright-mobile"><?php echo esc_html(GIGTALLY_COPYRIGHT); ?></small>
                </section>
            </main>
            <form id="gigtally-google-form" method="post" action="<?php echo esc_url(home_url('/gigtally/login/')); ?>" hidden>
                <input type="hidden" name="mode" value="google">
                <input type="hidden" name="auth_state" value="<?php echo esc_attr($state); ?>">
                <input type="hidden" name="credential" value="">
            </form>
            <script>
            (() => {
              const tabs = document.querySelectorAll('[data-auth-tab]');
              const forms = document.querySelectorAll('[data-auth-form]');
              tabs.forEach(tab => tab.addEventListener('click', () => {
                tabs.forEach(item => {
                  item.classList.toggle('active', item === tab);
                  item.setAttribute('aria-selected', item === tab ? 'true' : 'false');
                });
                forms.forEach(form => form.classList.toggle('is-hidden', form.dataset.authForm !== tab.dataset.authTab));
              }));
              <?php if (! empty($settings['google_client_id'])) : ?>
              window.addEventListener('load', () => {
                if (!window.google) return;
                google.accounts.id.initialize({
                  client_id: <?php echo wp_json_encode($settings['google_client_id']); ?>,
                  callback: response => {
                    const form = document.getElementById('gigtally-google-form');
                    form.querySelector('[name="credential"]').value = response.credential;
                    form.submit();
                  }
                });
                google.accounts.id.renderButton(document.getElementById('gigtally-google-button'), {theme: 'outline', size: 'large', shape: 'pill', text: 'continue_with', width: 340});
              });
              <?php endif; ?>
            })();
            </script>
            <?php wp_footer(); ?>
        </body>
        </html><?php
        exit;
    }

    private function logout(): never
    {
        if (is_user_logged_in()) {
            check_admin_referer('gigtally_logout');
            wp_logout();
        }
        wp_safe_redirect(add_query_arg('logged_out', '1', home_url('/gigtally/login/')));
        exit;
    }

    private function login_password(): void
    {
        $identifier = sanitize_text_field(wp_unslash((string) ($_POST['identifier'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $user = is_email($identifier) ? get_user_by('email', $identifier) : false;
        if (! $user || $password === '') {
            throw new RuntimeException('Check your email and password, then try again.');
        }
        $signedIn = wp_signon(['user_login' => $user->user_login, 'user_password' => $password, 'remember' => true], is_ssl());
        if (is_wp_error($signedIn)) {
            throw new RuntimeException('Check your email and password, then try again.');
        }
    }

    private function request_password_reset(): void
    {
        $identifier = sanitize_text_field(wp_unslash((string) ($_POST['identifier'] ?? '')));
        if (! is_email($identifier)) {
            throw new RuntimeException('Enter a valid email address.');
        }
        add_filter('retrieve_password_notification_email', [$this, 'password_reset_email'], 10, 4);
        try {
            $result = retrieve_password($identifier);
        } finally {
            remove_filter('retrieve_password_notification_email', [$this, 'password_reset_email'], 10);
        }
        if (is_wp_error($result)) {
            $mailErrors = ['retrieve_password_email_failure'];
            if (array_intersect($result->get_error_codes(), $mailErrors)) {
                throw new RuntimeException('GigTally could not send email. Check the WordPress mail configuration.');
            }
            // Keep the response generic so the form does not reveal whether an account exists.
        }
    }

    public function password_reset_email(array $defaults, string $key, string $userLogin, \WP_User $user): array
    {
        $url = add_query_arg([
            'key' => $key,
            'login' => $userLogin,
        ], home_url('/gigtally/reset/'));
        $defaults['subject'] = 'Reset your GigTally password';
        $defaults['message'] = sprintf(
            "Hi %s,\n\nSomeone requested a password reset for your GigTally account.\n\nChoose a new password:\n%s\n\nIf you did not request this, you can ignore this email.\n\n— GigTally",
            $user->display_name ?: $userLogin,
            $url
        );
        return $defaults;
    }

    private function reset_password(): never
    {
        if (is_user_logged_in()) {
            wp_safe_redirect(home_url('/gigtally/'));
            exit;
        }
        $key = sanitize_text_field(wp_unslash((string) ($_POST['key'] ?? $_GET['key'] ?? '')));
        $login = sanitize_user(wp_unslash((string) ($_POST['login'] ?? $_GET['login'] ?? '')));
        $user = ($key && $login) ? check_password_reset_key($key, $login) : new WP_Error('invalid_key');
        $error = '';
        if (is_wp_error($user)) {
            $error = 'This reset link is invalid or has expired. Request a new one.';
        } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
            try {
                $this->verify_state((string) ($_POST['auth_state'] ?? ''));
                $password = (string) ($_POST['password'] ?? '');
                $confirmation = (string) ($_POST['password_confirmation'] ?? '');
                if (strlen($password) < 10) {
                    throw new RuntimeException('Use a password with at least 10 characters.');
                }
                if (! hash_equals($password, $confirmation)) {
                    throw new RuntimeException('The passwords do not match.');
                }
                reset_password($user, $password);
                wp_set_current_user((int) $user->ID);
                wp_set_auth_cookie((int) $user->ID, true, is_ssl());
                wp_safe_redirect(add_query_arg('password_reset', '1', home_url('/gigtally/')));
                exit;
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
            }
        }

        $state = $this->issue_state();
        status_header(is_wp_error($user) ? 400 : 200);
        nocache_headers();
        wp_enqueue_style('gigtally-app', GIGTALLY_URL . 'assets/app.css', [], GIGTALLY_VERSION);
        ?><!doctype html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php bloginfo('charset'); ?>">
            <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
            <meta name="theme-color" content="#f5f1e8">
            <?php $this->pwa_head(); ?>
            <title>Reset password — GigTally</title>
            <?php wp_head(); ?>
        </head>
        <body class="gigtally-body sh-auth-body">
            <main class="sh-auth-layout">
                <section class="sh-auth-story">
                    <a class="sh-auth-brand" href="<?php echo esc_url(home_url('/gigtally/')); ?>"><span class="sh-logo-mark">G</span><strong>GigTally</strong></a>
                    <div><span class="sh-eyebrow">LOG YOUR WORK. SEND AN INVOICE.</span><h1>Back to work<br>in a minute.</h1><p>Choose a secure new password, then GigTally will take you straight back into the app.</p></div>
                    <blockquote>Your time stays yours. Reset links are single-use and expire automatically.</blockquote>
                    <small class="sh-auth-copyright"><?php echo esc_html(GIGTALLY_COPYRIGHT); ?></small>
                </section>
                <section class="sh-auth-panel">
                    <div class="sh-auth-card">
                        <div class="sh-auth-mobile-brand"><span class="sh-logo-mark">G</span><strong>GigTally</strong></div>
                        <div class="sh-auth-form-heading"><span class="sh-eyebrow">ACCOUNT RECOVERY</span><h2>Choose a new password.</h2></div>
                        <?php if ($error) : ?><div class="sh-auth-error" role="alert"><?php echo esc_html($error); ?></div><?php endif; ?>
                        <?php if (! is_wp_error($user)) : ?>
                            <form method="post" class="sh-auth-form">
                                <input type="hidden" name="key" value="<?php echo esc_attr($key); ?>">
                                <input type="hidden" name="login" value="<?php echo esc_attr($login); ?>">
                                <input type="hidden" name="auth_state" value="<?php echo esc_attr($state); ?>">
                                <label><span>New password</span><input type="password" name="password" minlength="10" autocomplete="new-password" required><small>Use at least 10 characters.</small></label>
                                <label><span>Confirm password</span><input type="password" name="password_confirmation" minlength="10" autocomplete="new-password" required></label>
                                <button class="sh-btn sh-btn-primary sh-full" type="submit"><span>Save password and continue</span></button>
                            </form>
                        <?php else : ?>
                            <a class="sh-btn sh-btn-primary sh-full" href="<?php echo esc_url(add_query_arg('mode', 'forgot', home_url('/gigtally/login/'))); ?>"><span>Request another link</span></a>
                        <?php endif; ?>
                        <a class="sh-auth-help sh-auth-help-block" href="<?php echo esc_url(home_url('/gigtally/login/')); ?>">Back to sign in</a>
                    </div>
                    <small class="sh-auth-copyright sh-auth-copyright-mobile"><?php echo esc_html(GIGTALLY_COPYRIGHT); ?></small>
                </section>
            </main>
            <?php wp_footer(); ?>
        </body>
        </html><?php
        exit;
    }

    private function register_email_user(): void
    {
        $settings = $this->settings();
        if (isset($settings['allow_registration']) && ! $settings['allow_registration']) {
            throw new RuntimeException('New account creation is currently paused.');
        }
        $name = sanitize_text_field((string) ($_POST['name'] ?? ''));
        $email = sanitize_email((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        if ($name === '' || ! is_email($email)) {
            throw new RuntimeException('Enter your name and a valid email address.');
        }
        if (strlen($password) < 10) {
            throw new RuntimeException('Use a password with at least 10 characters.');
        }
        if (email_exists($email)) {
            throw new RuntimeException('An account already uses that email. Sign in instead.');
        }
        $this->rate_limit();
        $userId = wp_insert_user([
            'user_login' => $this->unique_login($email),
            'user_email' => $email,
            'display_name' => $name,
            'user_pass' => $password,
            'role' => 'subscriber',
        ]);
        if (is_wp_error($userId)) {
            throw new RuntimeException('GigTally could not create that account.');
        }
        wp_set_current_user((int) $userId);
        wp_set_auth_cookie((int) $userId, true, is_ssl());
    }

    private function login_google(): void
    {
        $settings = $this->settings();
        $clientId = (string) ($settings['google_client_id'] ?? '');
        if ($clientId === '') {
            throw new RuntimeException('Google sign-in is not configured.');
        }
        $claims = $this->verify_google_token((string) ($_POST['credential'] ?? ''), $clientId);
        $subject = sanitize_text_field((string) ($claims['sub'] ?? ''));
        $email = sanitize_email((string) ($claims['email'] ?? ''));
        $name = sanitize_text_field((string) ($claims['name'] ?? $email));
        if ($subject === '' || ! is_email($email) || empty($claims['email_verified'])) {
            throw new RuntimeException('Google did not provide a verified account.');
        }
        $users = get_users(['meta_key' => '_gigtally_google_sub', 'meta_value' => $subject, 'number' => 1]);
        $user = $users[0] ?? null;
        if (! $user) {
            $existing = get_user_by('email', $email);
            $authoritative = str_ends_with(strtolower($email), '@gmail.com') || ! empty($claims['hd']);
            if ($existing && ! $authoritative) {
                throw new RuntimeException('Sign in with your password once before linking this Google account.');
            }
            if ($existing) {
                $user = $existing;
            } else {
                if (! $settings['allow_registration']) {
                    throw new RuntimeException('New account registration is disabled.');
                }
                $userId = wp_insert_user([
                    'user_login' => $this->unique_login($email),
                    'user_email' => $email,
                    'display_name' => $name,
                    'user_pass' => wp_generate_password(32, true, true),
                    'role' => 'subscriber',
                ]);
                if (is_wp_error($userId)) {
                    throw new RuntimeException('GigTally could not create your Google account.');
                }
                $user = get_user_by('id', (int) $userId);
            }
            update_user_meta($user->ID, '_gigtally_google_sub', $subject);
        }
        wp_set_current_user((int) $user->ID);
        wp_set_auth_cookie((int) $user->ID, true, is_ssl());
    }

    private function verify_google_token(string $token, string $clientId): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new RuntimeException('Google returned an invalid sign-in response.');
        }
        $header = json_decode($this->base64url_decode($parts[0]), true);
        $claims = json_decode($this->base64url_decode($parts[1]), true);
        $signature = $this->base64url_decode($parts[2]);
        if (! is_array($header) || ! is_array($claims) || ($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
            throw new RuntimeException('Google returned an invalid identity token.');
        }
        $certs = get_transient('gigtally_google_certs');
        if (! is_array($certs) || empty($certs[$header['kid']])) {
            $response = wp_remote_get('https://www.googleapis.com/oauth2/v1/certs', ['timeout' => 15]);
            if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
                throw new RuntimeException('Google sign-in could not be verified right now.');
            }
            $certs = json_decode(wp_remote_retrieve_body($response), true);
            if (! is_array($certs)) {
                throw new RuntimeException('Google sign-in could not be verified right now.');
            }
            set_transient('gigtally_google_certs', $certs, 4 * HOUR_IN_SECONDS);
        }
        $certificate = $certs[$header['kid']] ?? '';
        $verified = $certificate && openssl_verify($parts[0] . '.' . $parts[1], $signature, $certificate, OPENSSL_ALGO_SHA256) === 1;
        $now = time();
        $issuer = (string) ($claims['iss'] ?? '');
        if (! $verified || ! in_array($issuer, ['accounts.google.com', 'https://accounts.google.com'], true)
            || ! hash_equals($clientId, (string) ($claims['aud'] ?? ''))
            || (int) ($claims['exp'] ?? 0) < $now
            || (int) ($claims['iat'] ?? 0) > $now + 120) {
            throw new RuntimeException('Google could not verify this sign-in.');
        }
        return $claims;
    }

    private function issue_state(): string
    {
        $state = bin2hex(random_bytes(24));
        setcookie(self::STATE_COOKIE, $state, [
            'expires' => time() + 20 * MINUTE_IN_SECONDS,
            'path' => COOKIEPATH ?: '/',
            'domain' => COOKIE_DOMAIN ?: '',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        return $state;
    }

    private function verify_state(string $submitted): void
    {
        $cookie = (string) ($_COOKIE[self::STATE_COOKIE] ?? '');
        if ($cookie === '' || $submitted === '' || ! hash_equals($cookie, $submitted)) {
            throw new RuntimeException('That sign-in page expired. Refresh and try again.');
        }
    }

    private function rate_limit(): void
    {
        $address = sanitize_text_field((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $key = 'gigtally_signup_' . md5($address);
        $attempts = (int) get_transient($key);
        if ($attempts >= 8) {
            throw new RuntimeException('Too many account attempts. Please wait a few minutes.');
        }
        set_transient($key, $attempts + 1, 15 * MINUTE_IN_SECONDS);
    }

    private function unique_login(string $email): string
    {
        $base = sanitize_user(strstr($email, '@', true) ?: 'gigtally-user', true) ?: 'gigtally-user';
        $login = $base;
        $suffix = 1;
        while (username_exists($login)) {
            $login = $base . $suffix++;
        }
        return $login;
    }

    private function base64url_decode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
    }

    private function relative_path(): string
    {
        $path = trim((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
        $homePath = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($homePath && str_starts_with($path, $homePath . '/')) {
            $path = substr($path, strlen($homePath) + 1);
        }
        return $path;
    }

    private function settings(): array
    {
        return wp_parse_args(get_option(self::SETTINGS, []), ['google_client_id' => '', 'google_client_secret' => '', 'allow_registration' => false]);
    }

    private function pwa_head(): void
    {
        ?>
        <meta name="apple-mobile-web-app-capable" content="yes">
        <meta name="apple-mobile-web-app-status-bar-style" content="default">
        <meta name="apple-mobile-web-app-title" content="GigTally">
        <link rel="manifest" href="<?php echo esc_url(home_url('/gigtally/manifest.webmanifest')); ?>">
        <link rel="icon" href="<?php echo esc_url(GIGTALLY_URL . 'assets/icon.svg'); ?>" type="image/svg+xml">
        <link rel="icon" href="<?php echo esc_url(GIGTALLY_URL . 'assets/favicon-32.png'); ?>" sizes="32x32" type="image/png">
        <link rel="icon" href="<?php echo esc_url(GIGTALLY_URL . 'assets/favicon-16.png'); ?>" sizes="16x16" type="image/png">
        <link rel="apple-touch-icon" href="<?php echo esc_url(GIGTALLY_URL . 'assets/apple-touch-icon.png'); ?>" sizes="180x180">
        <?php
    }

    public function admin_menu(): void
    {
        add_options_page('GigTally Authentication', 'GigTally Auth', 'manage_options', 'gigtally-auth', [$this, 'settings_page']);
    }

    public function register_settings(): void
    {
        register_setting('gigtally_auth', self::SETTINGS, [
            'type' => 'array',
            'sanitize_callback' => static function (array $value): array {
                $current = get_option(self::SETTINGS, []);
                $secret = sanitize_text_field((string) ($value['google_client_secret'] ?? ''));
                return [
                    'google_client_id' => sanitize_text_field((string) ($value['google_client_id'] ?? '')),
                    'google_client_secret' => ! empty($value['remove_google_client_secret'])
                        ? ''
                        : ($secret !== '' ? $secret : (string) ($current['google_client_secret'] ?? '')),
                    'allow_registration' => ! empty($value['allow_registration']),
                ];
            },
            'default' => ['google_client_id' => '', 'google_client_secret' => '', 'allow_registration' => false],
        ]);
    }

    public function settings_page(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }
        $settings = $this->settings();
        ?><div class="wrap">
            <h1>GigTally Authentication</h1>
            <p>These deployment-level settings control the branded GigTally login page.</p>
            <form method="post" action="options.php">
                <?php settings_fields('gigtally_auth'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="gigtally-google-client">Google web client ID</label></th>
                        <td><input id="gigtally-google-client" class="regular-text" name="<?php echo esc_attr(self::SETTINGS); ?>[google_client_id]" value="<?php echo esc_attr($settings['google_client_id']); ?>" placeholder="1234567890-example.apps.googleusercontent.com"><p class="description">Create a Web application client in Google Cloud and add this site’s origin. The same client supports Google sign-in and the optional Gmail/Calendar connection.</p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="gigtally-google-secret">Google web client secret</label></th>
                        <td>
                            <input id="gigtally-google-secret" type="password" autocomplete="new-password" class="regular-text" name="<?php echo esc_attr(self::SETTINGS); ?>[google_client_secret]" placeholder="<?php echo esc_attr(empty($settings['google_client_secret']) ? '' : 'Leave blank to keep the saved secret'); ?>">
                            <?php if (! empty($settings['google_client_secret'])) : ?>
                                <p><label><input type="checkbox" name="<?php echo esc_attr(self::SETTINGS); ?>[remove_google_client_secret]" value="1"> Remove saved secret</label></p>
                            <?php endif; ?>
                            <p class="description">Required only for Gmail and Calendar activity access. Prefer defining <code>GIGTALLY_GOOGLE_CLIENT_SECRET</code> in <code>wp-config.php</code> on production.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Google activity OAuth callback</th>
                        <td><code><?php echo esc_html(Google_Calendar::callback_url()); ?></code><p class="description">Add this exact URL as an authorized redirect URI for the Google web client.</p></td>
                    </tr>
                    <tr>
                        <th scope="row">Account creation</th>
                        <td><label><input type="checkbox" name="<?php echo esc_attr(self::SETTINGS); ?>[allow_registration]" value="1" <?php checked($settings['allow_registration']); ?>> Allow new GigTally accounts</label></td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
        </div><?php
    }
}
