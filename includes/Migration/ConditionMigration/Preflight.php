<?php
namespace NPS\Core\Migration\ConditionMigration;

use NPS\Core\Condition;
use NPS\Core\ConditionProducts;
use NPS\Core\Meta;
use NPS\Core\LegacyStockReference;
use NPS\Core\Registry;
use NPS\Core\StockReservations;

if (!defined('ABSPATH')) exit;

/**
 * Temporary, read-only inventory of migration candidates.
 * Not an authorization to migrate: global checks and live-order handling
 * must be implemented independently before any stock transfer.
 */
final class Preflight
{
    /** @return array{rows:array,next:?int} */
    public static function scan(int $after = 0, int $limit = 50): array
    {
        global $wpdb;
        $after = max(0, $after);
        $limit = max(1, min(100, $limit));
        $providers = [];
        foreach (Registry::instance()->all() as $id => $provider) {
            $providers[$id] = $provider->metaKeys();
        }
        if (!$providers) throw new \RuntimeException('Ingen Singles-spil er registreret.');

        $keys = [Meta::GAME, Meta::CARD_ID];
        foreach ($providers as $mapping) {
            if (!empty($mapping['card_id'])) $keys[] = $mapping['card_id'];
        }
        $keys = array_values(array_unique($keys));
        $placeholders = implode(',', array_fill(0, count($keys), '%s'));
        // Keyset pagination, not OFFSET. Include incomplete metadata candidates
        // and unexpected product types, not only currently published singles.
        $sql = "SELECT p.ID FROM {$wpdb->posts} p
            WHERE p.ID > %d AND p.post_type = 'product'
              AND p.post_status NOT IN ('trash','auto-draft')
              AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m
                          WHERE m.post_id = p.ID AND m.meta_key IN ($placeholders))
            ORDER BY p.ID ASC LIMIT %d";
        $ids = $wpdb->get_col($wpdb->prepare($sql, array_merge([$after], $keys, [$limit + 1])));
        if ($wpdb->last_error) throw new \RuntimeException('Kunne ikke læse produktlisten.');
        $ids = array_map('intval', $ids);
        $more = count($ids) > $limit;
        $ids = array_slice($ids, 0, $limit);
        if (!$ids) return ['rows' => [], 'next' => null];

        update_meta_cache('post', $ids);
        $in = implode(',', array_fill(0, count($ids), '%d'));
        $children = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT post_parent FROM {$wpdb->posts}
             WHERE post_type = 'product_variation' AND post_parent IN ($in)", $ids
        ));
        if ($wpdb->last_error) throw new \RuntimeException('Kunne ikke læse eksisterende varianter.');
        $children = array_fill_keys(array_map('intval', $children), true);

        $orderReferences = OrderReferences::forProducts($ids);
        $reserved = StockReservations::forProducts($ids);
        $rows = [];
        foreach ($ids as $id) {
            try {
                $rows[] = self::inspect($id, $providers, isset($children[$id]), isset($orderReferences[$id]), isset($reserved[$id]));
            } catch (\Throwable $e) {
                $rows[] = [
                    'id' => $id, 'game' => '', 'card_id' => '', 'finish' => '', 'language' => '',
                    'sku' => '', 'stock' => null, 'regular_price' => '', 'sale_price' => '',
                    'status' => 'review', 'issues' => ['READ_FAILED: ' . $e->getMessage()],
                ];
            }
        }
        $catalogConflicts = CatalogConflicts::forRows($rows, $providers);
        foreach ($rows as &$row) {
            if (isset($catalogConflicts[$row['id']])) {
                $row['issues'] = array_values(array_unique(array_merge($row['issues'], $catalogConflicts[$row['id']])));
                $row['status'] = 'review';
                $row['plan'] = null;
            }
        }
        unset($row);
        return ['rows' => $rows, 'next' => $more ? (int)end($ids) : null];
    }

    private static function inspect(int $id, array $providers, bool $hasChildren, bool $hasOrderReferences, bool $hasReservedStock): array
    {
        $identity = self::identity(get_post_meta($id), $providers);
        $product = wc_get_product($id);
        if (!$product) throw new \RuntimeException('WooCommerce-produktet kunne ikke læses.');
        $issues = $identity['issues'];
        $status = 'candidate';
        $plan = null;
        $stock = $product->get_stock_quantity('edit');

        if ($product->is_type('variable')) {
            // A variable product is never a legacy migration candidate.
            $status = 'existing_variable';
            try {
                $variants = ConditionProducts::stockProducts($id);
                if (!$variants) $issues[] = 'NO_CONDITION_VARIANTS';
                if ($product->get_manage_stock('edit') || (float)$stock !== 0.0) $issues[] = 'PARENT_OWNS_STOCK';
                $stock = 0;
                foreach ($variants as $variant) {
                    $qty = $variant->get_stock_quantity('edit');
                    if (!$variant->get_manage_stock('edit') || !self::validStock($qty)) {
                        $issues[] = 'INVALID_VARIANT_STOCK:' . $variant->get_id();
                    } else {
                        $stock += (int)$qty;
                    }
                }
            } catch (\Throwable $e) {
                $issues[] = 'INVALID_VARIATION_MODEL: ' . $e->getMessage();
            }
        } elseif ($product->is_type('simple')) {
            $attributeConflict = false;
            foreach ($product->get_attributes() as $attribute) {
                if (!$attribute instanceof \WC_Product_Attribute
                    || $attribute->get_variation()
                    || $attribute->get_name() === Condition::TAXONOMY) {
                    $attributeConflict = true;
                }
            }
            $source = ProductPlan::capture($product, $identity);
            if (get_post_meta($id, LegacyStockReference::META_NM_VARIATION_ID, false)) {
                $issues[] = 'UNEXPECTED_LEGACY_REFERENCE';
            }
            $sku = trim($product->get_sku('edit'));
            $skuOwner = $sku === '' ? 0 : (int)wc_get_product_id_by_sku($sku);
            $issues = array_merge($issues, self::simpleIssues([
                'has_children' => $hasChildren,
                'has_order_references' => $hasOrderReferences,
                'has_reserved_stock' => $hasReservedStock,
                'attribute_conflict' => $attributeConflict,
                'manage_stock' => $product->get_manage_stock('edit'),
                'stock' => $stock,
                'backorders' => $product->get_backorders('edit'),
                'sku' => $sku,
                'sku_owner' => $skuOwner,
                'id' => $id,
                'regular_price' => $product->get_regular_price('edit'),
                'sale_price' => $product->get_sale_price('edit'),
                'stock_status' => $product->get_stock_status('edit'),
            ]), ProductPlan::issues($source));
            if (!$issues) $plan = ProductPlan::build($source);
        } else {
            $issues[] = 'UNSUPPORTED_PRODUCT_TYPE:' . $product->get_type();
        }
        if ($issues) $status = 'review';

        return array_merge($identity, [
            'id' => $id,
            'sku' => $product->get_sku('edit'),
            'stock' => $stock,
            'regular_price' => $product->get_regular_price('edit'),
            'sale_price' => $product->get_sale_price('edit'),
            'status' => $status,
            'plan' => $plan,
            'issues' => array_values(array_unique($issues)),
        ]);
    }

    /**
     * Resolve both legacy provider-specific meta and newer generic meta.
     * Fail closed on conflicting ownership/identity instead of guessing.
     * Inputs are raw WP get_post_meta(id) arrays, provider ID => meta mapping.
     */
    public static function identity(array $meta, array $providers): array
    {
        $issues = [];
        $value = static function (string $key) use ($meta, &$issues): string {
            if ($key === '' || !isset($meta[$key])) return '';
            $values = $meta[$key];
            if (!is_array($values) || count($values) !== 1 || !is_scalar($values[0])) {
                $issues[] = 'AMBIGUOUS_META:' . $key;
                return '';
            }
            return trim((string)$values[0]);
        };

        $game = $value(Meta::GAME);
        $owners = [];
        foreach ($providers as $id => $mapping) {
            if ($value((string)($mapping['card_id'] ?? '')) !== '') $owners[] = $id;
        }
        if ($game === '' && count($owners) === 1) $game = $owners[0];
        if ($game === '' || !isset($providers[$game])) {
            $issues[] = 'UNKNOWN_GAME';
        }
        if (count($owners) > 1 || ($game !== '' && $owners && !in_array($game, $owners, true))) {
            $issues[] = 'CONFLICTING_GAME_META';
        }
        $mapping = $providers[$game] ?? [];
        $row = ['game' => $game];
        foreach (['card_id', 'set_id', 'finish', 'language'] as $field) {
            $generic = $value(Meta::genericKey($field));
            $legacy = $value((string)($mapping[$field] ?? ''));
            if ($field === 'language') {
                $generic = strtoupper($generic);
                $legacy = strtoupper($legacy);
                if ($game === 'pokemon') {
                    if ($generic === 'JP') $generic = 'JA';
                    if ($legacy === 'JP') $legacy = 'JA';
                }
            }
            if ($generic !== '' && $legacy !== '' && $generic !== $legacy) {
                $issues[] = 'CONFLICTING_META:' . $field;
            }
            $row[$field] = $generic !== '' ? $generic : $legacy;
            if ($row[$field] === '') $issues[] = 'MISSING_META:' . $field;
        }
        $row['issues'] = array_values(array_unique($issues));
        return $row;
    }

    /** Pure checks, also used by the standalone tests. */
    public static function simpleIssues(array $p): array
    {
        $issues = [];
        if ($p['has_children']) $issues[] = 'UNEXPECTED_CHILDREN';
        if (!empty($p['has_order_references'])) $issues[] = 'EXISTING_ORDER_REFERENCES';
        if (!empty($p['has_reserved_stock'])) $issues[] = 'RESERVED_STOCK';
        if ($p['attribute_conflict']) $issues[] = 'EXISTING_VARIATION_ATTRIBUTE';
        if (!$p['manage_stock']) $issues[] = 'STOCK_NOT_MANAGED';
        if (!self::validStock($p['stock'])) $issues[] = 'INVALID_STOCK_QUANTITY';
        if ($p['backorders'] !== 'no') $issues[] = 'BACKORDERS_ENABLED';
        if ($p['sku'] === '') $issues[] = 'MISSING_SKU';
        elseif ($p['sku_owner'] !== $p['id']) $issues[] = 'SKU_LOOKUP_CONFLICT';
        foreach (['regular_price', 'sale_price'] as $field) {
            if ($p[$field] !== '' && (!is_numeric($p[$field]) || !is_finite((float)$p[$field]) || (float)$p[$field] < 0)) {
                $issues[] = 'INVALID_PRICE:' . $field;
            }
        }
        if (self::validStock($p['stock']) &&
            $p['stock_status'] !== ((float)$p['stock'] > 0 ? 'instock' : 'outofstock')) {
            $issues[] = 'STOCK_STATUS_MISMATCH';
        }
        return $issues;
    }

    private static function validStock($qty): bool
    {
        return is_numeric($qty) && is_finite((float)$qty) && (float)$qty >= 0
            && floor((float)$qty) === (float)$qty && (float)$qty < PHP_INT_MAX;
    }
}
