<?php

declare(strict_types=1);

namespace GigTally;

final class App_Shell
{
    public function __construct(private readonly Access $access)
    {
    }

    public function register(): void
    {
        add_action('template_redirect', [$this, 'dispatch'], 0);
    }

    public function dispatch(): void
    {
        $path = trim((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
        $homePath = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($homePath && str_starts_with($path, $homePath . '/')) {
            $path = substr($path, strlen($homePath) + 1);
        }

        match ($path) {
            'gigtally/manifest.webmanifest' => $this->manifest(),
            'gigtally/sw.js' => $this->service_worker(),
            'gigtally' => $this->app(),
            default => null,
        };
    }

    private function app(): never
    {
        if (! is_user_logged_in()) {
            wp_safe_redirect(home_url('/gigtally/login/'));
            exit;
        }
        status_header(200);
        nocache_headers();
        wp_enqueue_style('gigtally-app', GIGTALLY_URL . 'assets/app.css', [], GIGTALLY_VERSION);
        wp_enqueue_script('gigtally-app', GIGTALLY_URL . 'assets/app.js', ['wp-element'], GIGTALLY_VERSION, true);
        $today = wp_date('Y-m-d');
        $organizationId = $this->access->organization_id();
        if ($organizationId) {
            global $wpdb;
            $timezone = $wpdb->get_var($wpdb->prepare(
                "SELECT timezone FROM {$wpdb->prefix}gigtally_organizations WHERE id=%d",
                $organizationId
            ));
            if (is_string($timezone) && in_array($timezone, timezone_identifiers_list(), true)) {
                $today = wp_date('Y-m-d', null, new \DateTimeZone($timezone));
            }
        }
        wp_localize_script('gigtally-app', 'GigTallyConfig', [
            'api' => esc_url_raw(rest_url('gigtally/v1/')),
            'nonce' => wp_create_nonce('wp_rest'),
            'home' => home_url('/gigtally/'),
            'manifest' => home_url('/gigtally/manifest.webmanifest'),
            'serviceWorker' => home_url('/gigtally/sw.js'),
            'logout' => wp_nonce_url(home_url('/gigtally/logout/'), 'gigtally_logout'),
            'today' => $today,
            'userId' => get_current_user_id(),
            'organizationId' => $organizationId,
            'copyright' => GIGTALLY_COPYRIGHT,
        ]);
        ?><!doctype html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php bloginfo('charset'); ?>">
            <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover,user-scalable=no">
            <meta name="theme-color" content="#f5f1e8">
            <meta name="apple-mobile-web-app-capable" content="yes">
            <meta name="apple-mobile-web-app-status-bar-style" content="default">
            <meta name="apple-mobile-web-app-title" content="GigTally">
            <link rel="manifest" href="<?php echo esc_url(home_url('/gigtally/manifest.webmanifest')); ?>">
            <link rel="icon" href="<?php echo esc_url(GIGTALLY_URL . 'assets/icon.svg'); ?>" type="image/svg+xml">
            <link rel="icon" href="<?php echo esc_url(GIGTALLY_URL . 'assets/favicon-32.png'); ?>" sizes="32x32" type="image/png">
            <link rel="icon" href="<?php echo esc_url(GIGTALLY_URL . 'assets/favicon-16.png'); ?>" sizes="16x16" type="image/png">
            <link rel="apple-touch-icon" href="<?php echo esc_url(GIGTALLY_URL . 'assets/apple-touch-icon.png'); ?>" sizes="180x180">
            <title>GigTally — Log your work. Send an invoice.</title>
            <?php wp_head(); ?>
        </head>
        <body class="gigtally-body">
            <div id="gigtally-root"><div class="sh-boot"><span class="sh-mark">S</span><p>Opening GigTally…</p></div></div>
            <noscript>GigTally needs JavaScript enabled.</noscript>
            <?php wp_footer(); ?>
        </body>
        </html><?php
        exit;
    }

    private function manifest(): never
    {
        nocache_headers();
        header('Content-Type: application/manifest+json; charset=utf-8');
        echo wp_json_encode([
            'name' => 'GigTally',
            'short_name' => 'GigTally',
            'description' => 'Time tracking and invoicing for independent work.',
            'id' => home_url('/gigtally/'),
            'start_url' => home_url('/gigtally/'),
            'scope' => home_url('/gigtally/'),
            'display' => 'standalone',
            'background_color' => '#f5f1e8',
            'theme_color' => '#f5f1e8',
            'orientation' => 'portrait-primary',
            'icons' => [
                ['src' => GIGTALLY_URL . 'assets/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => GIGTALLY_URL . 'assets/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => GIGTALLY_URL . 'assets/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
                ['src' => GIGTALLY_URL . 'assets/icon.svg', 'sizes' => 'any', 'type' => 'image/svg+xml', 'purpose' => 'any'],
            ],
        ]);
        exit;
    }

    private function service_worker(): never
    {
        nocache_headers();
        header('Content-Type: application/javascript; charset=utf-8');
        $assetCss = GIGTALLY_URL . 'assets/app.css?ver=' . rawurlencode(GIGTALLY_VERSION);
        $assetJs = GIGTALLY_URL . 'assets/app.js?ver=' . rawurlencode(GIGTALLY_VERSION);
        ?>const CACHE_PREFIX = 'gigtally-static-' + self.registration.scope + '-';
const CACHE = CACHE_PREFIX + <?php echo wp_json_encode(GIGTALLY_VERSION); ?>;
const ASSETS = <?php echo wp_json_encode([$assetCss, $assetJs]); ?>;
self.addEventListener('install', event => event.waitUntil(caches.open(CACHE).then(cache => cache.addAll(ASSETS)).then(() => self.skipWaiting())));
self.addEventListener('activate', event => event.waitUntil(caches.keys().then(keys => Promise.all(keys.filter(key => key.startsWith(CACHE_PREFIX) && key !== CACHE).map(key => caches.delete(key)))).then(() => self.clients.claim())));
self.addEventListener('fetch', event => {
  const request = event.request;
  if (request.method !== 'GET' || !ASSETS.includes(request.url)) return;
  event.respondWith(caches.open(CACHE).then(cache => cache.match(request)).then(hit => hit || fetch(request)));
});<?php
        exit;
    }
}
