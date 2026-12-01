<?php

namespace NPS\Core\Admin;

if (!defined('ABSPATH')) exit;

final class SystemVersionsPanel
{
    // Match known entrypoint filenames, independently of the installation folder.
    private const PLUGINS = [
        'np-singles-core.php' => 'Singles Core',
        'pokemon-singles-woo.php' => 'Pokémon',
        'lorcana-singles-woo.php' => 'Disney Lorcana',
        'magic-singles-woo.php' => 'Magic: The Gathering',
        'star-wars-unlimited-singles-woo.php' => 'Star Wars: Unlimited',
        'one-piece-singles-woo.php' => 'One Piece',
        'np-singles-pricing.php' => 'Singles Pricing',
        'npc-media-tiering.php' => 'Media Tiering',
        'woocommerce.php' => 'WooCommerce',
    ];

    public static function renderSettingsPanel(): void
    {
        if (!current_user_can('manage_woocommerce')) return;

        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $plugins = get_plugins();
        $theme = wp_get_theme();

        echo '<div class="card nps-system-versions" style="max-width:none;margin-top:16px;">';
        echo '<h2>Installerede versioner</h2>';
        echo '<p>Versioner og aktiveringsstatus på denne WordPress-installation. Oversigten foretager ingen opdateringer eller eksterne opslag.</p>';
        printf('<p class="description">WordPress %s &middot; PHP %s</p>', esc_html(get_bloginfo('version')), esc_html(PHP_VERSION));
        echo '<table class="widefat striped" style="max-width:1000px;">';
        echo '<thead><tr><th scope="col">Komponent</th><th scope="col">Version</th><th scope="col">Status</th><th scope="col">Pluginfil / temamappe</th></tr></thead><tbody>';

        foreach (self::PLUGINS as $entrypoint => $label) {
            $found = false;
            foreach ($plugins as $file => $data) {
                if (basename($file) !== $entrypoint) continue;
                $found = true;
                self::renderRow($label, (string)($data['Version'] ?? ''), is_plugin_active($file) ? 'Aktiv' : 'Inaktiv', $file);
            }
            if (!$found) {
                self::renderRow($label, '', 'Ikke fundet', '');
            }
        }

        self::renderRow('Tema: ' . $theme->get('Name'), $theme->get('Version'), 'Aktivt', $theme->get_stylesheet());
        $parent = $theme->parent();
        if ($parent) {
            self::renderRow('Forældretema: ' . $parent->get('Name'), $parent->get('Version'), 'I brug', $parent->get_stylesheet());
        }

        echo '</tbody></table>';
        echo '<p class="description">Aktiv betyder aktiveret i WordPress, ikke at komponenten er funktionstestet. Pluginfiler genkendes på deres kendte filnavne.</p>';
        echo '</div>';
    }

    private static function renderRow(string $label, string $version, string $status, string $path): void
    {
        $active = in_array($status, ['Aktiv', 'Aktivt', 'I brug'], true);
        printf(
            '<tr><th scope="row">%s</th><td><strong>%s</strong></td><td><span style="color:%s;">%s</span></td><td><code>%s</code></td></tr>',
            esc_html($label),
            esc_html($version !== '' ? $version : '—'),
            $active ? '#008a20' : '#646970',
            esc_html($status),
            esc_html($path !== '' ? $path : '—')
        );
    }
}
