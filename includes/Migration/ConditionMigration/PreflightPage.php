<?php
namespace NPS\Core\Migration\ConditionMigration;

if (!defined('ABSPATH')) exit;

/** Temporary admin entry point. Remove the entire module after migration. */
final class PreflightPage
{
    private const SLUG = 'nps-condition-preflight';

    public static function boot(): void
    {
        add_action('admin_menu', static function (): void {
            add_management_page(
                'Singles – standmigrering',
                'Singles – standmigrering',
                'manage_woocommerce',
                self::SLUG,
                [self::class, 'render']
            );
        });
    }

    public static function render(): void
    {
        if (!current_user_can('manage_woocommerce')) wp_die('Ingen adgang.');
        $after = isset($_GET['after']) && is_scalar($_GET['after']) ? max(0, (int)$_GET['after']) : 0;
        $scan = isset($_GET['scan']) && $_GET['scan'] === '1';

        echo '<div class="wrap"><h1>Singles – forhåndskontrol af standmigrering</h1>';
        echo '<p>Læs eksisterende produkter i blokke på 50. Ingen produkter, priser, lager eller attributter ændres. Ikke en migreringsgodkendelse.</p>';
        echo '<p>Omfatter registrerede spils historiske metadata og generiske Singles-metadata. Papirkurv og auto-kladder er udeladt.</p>';
        echo '<p><strong>Aktivering er ikke tilgængelig.</strong> Eksisterende ordrelinjer og ikke-udløbne lagerreservationer på simple varer markeres til gennemgang. Kort- og SKU-dubletter kontrolleres på tværs af produktlisten. Dette er ikke en lås; samtidige lageroperationer, historik og øvrige plugins skal stadig håndteres før aktivering.</p>';
        $start = add_query_arg(['page' => self::SLUG, 'scan' => '1'], admin_url('tools.php'));
        echo '<p><a class="button button-primary" href="' . esc_url($start) . '">Start fra begyndelsen</a></p>';

        if ($scan) {
            try {
                $result = Preflight::scan($after);
                self::renderRows($result['rows']);
                if ($result['next'] !== null) {
                    $next = add_query_arg('after', $result['next'], $start);
                    echo '<p><a class="button button-primary" href="' . esc_url($next) . '">Næste 50 produkter</a></p>';
                } else {
                    echo '<p>Slut på den aktuelle produktliste. Dette er ikke en låst snapshot.</p>';
                }
            } catch (\Throwable $e) {
                echo '<div class="notice notice-error"><p>' . esc_html($e->getMessage()) . '</p></div>';
            }
        }
        echo '</div>';
    }

    private static function renderRows(array $rows): void
    {
        $counts = ['candidate' => 0, 'existing_variable' => 0, 'review' => 0];
        foreach ($rows as $row) ++$counts[$row['status']];
        echo '<p>Denne blok: ' . esc_html((string)count($rows)) . ' produkter. '
            . esc_html((string)$counts['candidate']) . ' simple kandidater, '
            . esc_html((string)$counts['existing_variable']) . ' eksisterende variable, '
            . esc_html((string)$counts['review']) . ' til gennemgang.</p>';
        if (!$rows) return;
        echo '<table class="widefat striped"><thead><tr>';
        foreach (['Produkt-ID', 'Spil / kort', 'Finish / sprog', 'SKU', 'Lager', 'Normalpris / tilbud', 'Forhåndskontrol', 'Plan (ingen ændringer)'] as $heading) {
            echo '<th>' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $url = get_edit_post_link($id, 'raw');
            $product = $url ? '<a href="' . esc_url($url) . '">' . esc_html((string)$id) . '</a>' : esc_html((string)$id);
            echo '<tr><td>' . $product . '</td>';
            $labels = [
                'candidate' => 'Simpel kandidat (ikke godkendt)',
                'existing_variable' => 'Eksisterende variabel – ikke kandidat',
                'review' => 'Kræver gennemgang',
            ];
            $cells = [
                $row['game'] . ' / ' . $row['card_id'],
                $row['finish'] . ' / ' . $row['language'],
                $row['sku'],
                $row['stock'] === null ? '—' : (string)$row['stock'],
                $row['regular_price'] . ' / ' . $row['sale_price'],
                $labels[$row['status']] . ($row['issues'] ? ': ' . implode('; ', $row['issues']) : ''),
            ];
            foreach ($cells as $cell) echo '<td>' . esc_html((string)$cell) . '</td>';
            echo '<td>';
            if (!empty($row['plan'])) {
                $plan = $row['plan'];
                $nm = $plan['variation'];
                echo '<details><summary>NM: ' . esc_html((string)$nm['stock']) . ' stk.</summary>';
                echo '<p>Behold hovedprodukt #' . esc_html((string)$id) . ' og status '
                    . esc_html($plan['parent']['status']) . '. Flyt SKU og lager til NM.</p>';
                echo '<p>SKU: ' . esc_html($nm['sku']) . '<br>Normalpris: '
                    . esc_html($nm['regular_price']) . '<br>Tilbudspris: '
                    . esc_html($nm['sale_price']) . '<br>Aktuel pris: '
                    . esc_html($nm['observed_active_price']) . '</p>';
                echo '<p>Tilbud fra: ' . esc_html($nm['sale_from'] === null ? '—' : wp_date('Y-m-d H:i:s', $nm['sale_from']))
                    . '<br>Tilbud til: ' . esc_html($nm['sale_to'] === null ? '—' : wp_date('Y-m-d H:i:s', $nm['sale_to'])) . '</p>';
                echo '</details>';
            } else {
                echo '—';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }
}
