<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/**
 * Shared conservative reservation check. Woo uses database NOW() for
 * expiration. Include even orphaned/non-pending non-expired reservations:
 * false positives need review; missed live reservations are not acceptable.
 * This is a read, not an exclusion lock.
 */
final class StockReservations
{
    /** Existing reservations block a manual stock move. This is not a
     * checkout exclusion lock; callers still require coordinated writers. */
    public static function assertNone(array $ids): void
    {
        if (self::forProducts($ids)) {
            throw new \DomainException('Der er aktive lagerreservationer på varen.');
        }
    }

    /** @param int[] $productIds @return array<int,true> */
    public static function forProducts(array $productIds): array
    {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn(int $id): bool => $id > 0)));
        if (!$ids) return [];
        $result = [];
        foreach (array_chunk($ids, 100) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '%d'));
            $sql = "SELECT DISTINCT product_id FROM {$wpdb->prefix}wc_reserved_stock
                    WHERE product_id IN ($in) AND expires > NOW()";
            $found = $wpdb->get_col($wpdb->prepare($sql, $chunk));
            if ($wpdb->last_error || !is_array($found)) {
                throw new \RuntimeException('Kunne ikke kontrollere WooCommerce-lagerreservationer.');
            }
            foreach ($found as $id) $result[(int)$id] = true;
        }
        return $result;
    }
}
