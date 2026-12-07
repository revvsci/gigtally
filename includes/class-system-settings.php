<?php

declare(strict_types=1);

namespace GigTally;

final class System_Settings
{
    private const OPTION = 'gigtally_system_settings';
    private const LEGACY_OPTION = 'gigtally_provider_settings';

    public function register(): void
    {
        add_action('admin_menu', [$this, 'admin_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('update_option_' . self::OPTION, [self::class, 'after_update'], 10, 2);
    }

    public static function migrate_legacy(): void
    {
        $legacy = get_option(self::LEGACY_OPTION, []);
        if (! is_array($legacy) || ! $legacy) {
            return;
        }
        if (self::api_key() !== '') {
            delete_option(self::LEGACY_OPTION);
            return;
        }
        $keys = [];
        foreach ($legacy as $settings) {
            $key = is_array($settings) ? trim((string) ($settings['openai_api_key'] ?? '')) : '';
            if ($key !== '') {
                $keys[hash('sha256', $key)] = $key;
            }
        }
        if (count($keys) === 1) {
            update_option(self::OPTION, ['openai_api_key' => reset($keys)], false);
            delete_option(self::LEGACY_OPTION);
        } elseif (! $keys) {
            delete_option(self::LEGACY_OPTION);
        }
    }

    public static function api_key(): string
    {
        if (defined('GIGTALLY_OPENAI_API_KEY') && trim((string) GIGTALLY_OPENAI_API_KEY) !== '') {
            return trim((string) GIGTALLY_OPENAI_API_KEY);
        }
        $environment = getenv('OPENAI_API_KEY');
        if (is_string($environment) && trim($environment) !== '') {
            return trim($environment);
        }
        $settings = get_option(self::OPTION, []);
        return is_array($settings) ? trim((string) ($settings['openai_api_key'] ?? '')) : '';
    }

    public static function provider_config(): array
    {
        return [
            'openai_api_key' => self::api_key(),
            'transcription_model' => 'gpt-4o-mini-transcribe',
            'interpretation_model' => 'gpt-4.1-mini',
        ];
    }

    public static function configured(): bool
    {
        return self::api_key() !== '';
    }

    public static function source(): string
    {
        if (defined('GIGTALLY_OPENAI_API_KEY') && trim((string) GIGTALLY_OPENAI_API_KEY) !== '') {
            return 'wp-config.php';
        }
        $environment = getenv('OPENAI_API_KEY');
        if (is_string($environment) && trim($environment) !== '') {
            return 'server environment';
        }
        return self::configured() ? 'WordPress system settings' : 'not configured';
    }

    public static function after_update(mixed $oldValue, mixed $newValue): void
    {
        if (self::configured()) {
            delete_option(self::LEGACY_OPTION);
        }
    }

    public function admin_menu(): void
    {
        add_options_page('GigTally System', 'GigTally System', 'manage_options', 'gigtally-system', [$this, 'settings_page']);
    }

    public function register_settings(): void
    {
        register_setting('gigtally_system', self::OPTION, [
            'type' => 'array',
            'sanitize_callback' => static function (array $value): array {
                $current = get_option(self::OPTION, []);
                $currentKey = is_array($current) ? (string) ($current['openai_api_key'] ?? '') : '';
                if (! empty($value['remove_openai_api_key'])) {
                    return ['openai_api_key' => ''];
                }
                $replacement = trim(sanitize_text_field((string) ($value['openai_api_key'] ?? '')));
                return ['openai_api_key' => $replacement !== '' ? $replacement : $currentKey];
            },
            'default' => ['openai_api_key' => ''],
        ]);
    }

    public function settings_page(): void
    {
        if (! current_user_can('manage_options')) {
            return;
        }
        $external = self::source() !== 'WordPress system settings' && self::source() !== 'not configured';
        $legacy = get_option(self::LEGACY_OPTION, []);
        $legacyCount = 0;
        foreach (is_array($legacy) ? $legacy : [] as $settings) {
            if (is_array($settings) && ! empty($settings['openai_api_key'])) {
                $legacyCount++;
            }
        }
        ?>
        <div class="wrap">
            <h1>GigTally System</h1>
            <p>Deployment-wide services used by every GigTally account.</p>
            <?php settings_errors(); ?>
            <table class="widefat striped" style="max-width:760px;margin:20px 0">
                <tbody>
                    <tr><td><strong>OpenAI</strong></td><td><?php echo self::configured() ? 'Configured' : 'Not configured'; ?></td></tr>
                    <tr><td><strong>Credential source</strong></td><td><?php echo esc_html(self::source()); ?></td></tr>
                    <tr><td><strong>Availability</strong></td><td><?php echo self::configured() ? 'Voice and AI are available to every GigTally account.' : 'Typed entry remains available; voice transcription is disabled.'; ?></td></tr>
                </tbody>
            </table>
            <?php if ($legacyCount > 1 && ! self::configured()) : ?>
                <div class="notice notice-warning inline"><p>Multiple different account-level keys were found. They are ignored. Configure one deployment-wide key below; the old values will then be removed.</p></div>
            <?php endif; ?>
            <?php if ($external) : ?>
                <p>The credential is controlled by <?php echo esc_html(self::source()); ?>. Change or rotate it there.</p>
            <?php else : ?>
                <form method="post" action="options.php">
                    <?php settings_fields('gigtally_system'); ?>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="gigtally-openai-key"><?php echo self::configured() ? 'Replace OpenAI project API key' : 'OpenAI project API key'; ?></label></th>
                            <td>
                                <input id="gigtally-openai-key" class="regular-text" type="password" autocomplete="off" name="<?php echo esc_attr(self::OPTION); ?>[openai_api_key]" value="" placeholder="<?php echo self::configured() ? 'Leave blank to keep the current key' : 'sk-…'; ?>">
                                <p class="description">Use a standard project API key. The value is never returned to the GigTally application or its users.</p>
                            </td>
                        </tr>
                        <?php if (self::configured()) : ?>
                            <tr>
                                <th scope="row">Remove credential</th>
                                <td><label><input type="checkbox" name="<?php echo esc_attr(self::OPTION); ?>[remove_openai_api_key]" value="1"> Disable OpenAI for all GigTally accounts</label></td>
                            </tr>
                        <?php endif; ?>
                    </table>
                    <?php submit_button(self::configured() ? 'Save OpenAI configuration' : 'Enable OpenAI for GigTally'); ?>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }
}
