<?php
namespace NPS\Core\Migration\ConditionMigration;

if (!defined('ABSPATH')) exit;

/**
 * Read-only, conservative preflight check for legacy order item references.
 * WooCommerce stores line items and their meta in the same tables with
 * either HPOS or legacy order storage. Include all statuses and refunds.
 * This is not a lock: a future migration must recheck under a write freeze.
 */
final class OrderReferences
{
    /** @param int[] $productIds @return array<int,true> */
    public static function forProducts(array $productIds): array
    {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn(int $id): bool => $id > 0)));
        if (!$ids) return [];
        $result = [];
        foreach (array_chunk($ids, 100) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '%s'));
            $sql = "SELECT DISTINCT m.meta_value
                    FROM {$wpdb->prefix}woocommerce_order_itemmeta m
                    INNER JOIN {$wpdb->prefix}woocommerce_order_items i
                        ON i.order_item_id = m.order_item_id
                    WHERE i.order_item_type = 'line_item'
                      AND m.meta_key = '_product_id'
                      AND m.meta_value IN ($in)";
            $found = $wpdb->get_col($wpdb->prepare($sql, array_map('strval', $chunk)));
            if ($wpdb->last_error || !is_array($found)) {
                throw new \RuntimeException('Kunne ikke kontrollere eksisterende WooCommerce-ordrelinjer.');
            }
            foreach ($found as $id) $result[(int)$id] = true;
        }
        return $result;
    }
}
