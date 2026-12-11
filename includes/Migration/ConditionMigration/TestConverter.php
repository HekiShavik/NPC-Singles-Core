<?php
namespace NPS\Core\Migration\ConditionMigration;

use NPS\Core\Condition;
use NPS\Core\ConditionAttribute;
use NPS\Core\ConditionVariationWriter;
use NPS\Core\LegacyStockReference;
use NPS\Core\InventoryWriteScope;

if (!defined('ABSPATH')) exit;

/**
 * Experimental one-product conversion for disposable integration databases.
 * No production entry point. The environment guard is not a production lock.
 * Other plugins, hooks, external caches and competing writers are not covered.
 */
final class TestConverter
{
    /** @return int new NM variation ID */
    public static function convert(int $id, string $expectedFingerprint, ?callable $afterWrite = null): int
    {
        global $wpdb;
        if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local'
            || !defined('NPS_CONDITION_MIGRATION_TEST_ONLY') || NPS_CONDITION_MIGRATION_TEST_ONLY !== true) {
            throw new \LogicException('Konvertering er endnu kun til isoleret integrationstest.');
        }
        if ($id <= 0) throw new \InvalidArgumentException('Ugyldigt produkt-ID.');
        ConditionAttribute::termIds();

        // Disposable DB only. Uses the same write scope as ordinary inventory.
        try {
            return InventoryWriteScope::run([], function () use ($wpdb,$id,$expectedFingerprint,$afterWrite): int {
                $result = Preflight::scan($id - 1, 1);
                $row = $result['rows'][0] ?? null;
                if (!$row || $row['id'] !== $id || $row['status'] !== 'candidate' || empty($row['plan'])) {
                    throw new \DomainException('Produktet består ikke forhåndskontrollen.');
                }
                $plan = $row['plan'];
                if (!hash_equals($expectedFingerprint, $plan['fingerprint'])) {
                    throw new \DomainException('Produktet er ændret efter planlægning.');
                }
                $source = $plan['source'];

                // Change the product type through WooCommerce CRUD, retaining the
                // original post ID. A new variable object reads the existing post.
                $parent = new \WC_Product_Variable($id);
                $parent->set_sku('');
                $parent->set_manage_stock(false);
                $parent->set_stock_quantity(null);
                $parent->set_backorders('no');
                $parent->set_regular_price('');
                $parent->set_sale_price('');
                $parent->set_date_on_sale_from(null);
                $parent->set_date_on_sale_to(null);
                $parent->set_price('');
                if ((int)$parent->save() !== $id || $wpdb->last_error) {
                    throw new \RuntimeException('Hovedproduktet kunne ikke konverteres.');
                }
                wc_delete_product_transients($id);
                clean_post_cache($id);

                ConditionVariationWriter::setBaseSku($id, $source['sku']);
                $nm = ConditionVariationWriter::ensure($id, Condition::DEFAULT, $source['sku']);
                $nm->set_regular_price($source['regular_price']);
                $nm->set_sale_price($source['sale_price']);
                $nm->set_date_on_sale_from($source['sale_from']);
                $nm->set_date_on_sale_to($source['sale_to']);
                $nm->set_tax_class('parent');
                $nm->set_stock_quantity((int)$source['stock']);
                $nm->set_stock_status($source['stock_status']);
                $nm->set_backorders('no');
                $variationId = (int)$nm->save();
                if ($variationId <= 0 || $wpdb->last_error) {
                    throw new \RuntimeException('NM-variantens data kunne ikke gemmes.');
                }
                if (!add_post_meta($id, LegacyStockReference::META_NM_VARIATION_ID, $variationId, true)) {
                    throw new \RuntimeException('Historisk reference kunne ikke gemmes.');
                }
                \WC_Product_Variable::sync($id);
                wc_delete_product_transients($id);

                // Test-only fault injection exercises rollback after both writes.
                if ($afterWrite !== null) $afterWrite();
                wp_cache_flush();
                $freshParent = wc_get_product($id);
                $fresh = LegacyStockReference::resolve($id);
                $date = static fn($value): ?int => $value ? $value->getTimestamp() : null;
                if (!$freshParent || !$freshParent->is_type('variable')
                    || $freshParent->get_status('edit') !== $source['product_status']
                    || $freshParent->get_sku('edit') !== ''
                    || (int)$fresh->get_id() !== $variationId
                    || (int)$fresh->get_stock_quantity('edit') !== (int)$source['stock']
                    || $fresh->get_stock_status('edit') !== $source['stock_status']
                    || $fresh->get_sku('edit') !== $source['sku']
                    || (int)wc_get_product_id_by_sku($source['sku']) !== $variationId
                    || $fresh->get_regular_price('edit') !== $source['regular_price']
                    || $fresh->get_sale_price('edit') !== $source['sale_price']
                    || $fresh->get_price('edit') !== $source['active_price']
                    || $date($fresh->get_date_on_sale_from('edit')) !== $source['sale_from']
                    || $date($fresh->get_date_on_sale_to('edit')) !== $source['sale_to']) {
                    throw new \RuntimeException('Verifikation af konverterede lager- og prisdata fejlede.');
                }

                return $variationId;
            });
        } catch (\Throwable $e) {
            // Only allowed in this disposable environment. Production cache
            // recovery and hook side effects need a separate design.
            wp_cache_flush();
            throw $e;
        }
    }
}
