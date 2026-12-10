<?php
namespace NPS\Core\Migration\ConditionMigration;

use NPS\Core\Meta;

if (!defined('ABSPATH')) exit;

/**
 * Temporary cross-batch checks. The current page is compared with all
 * non-trashed product parents, not merely with its neighbours on the page.
 * Uses provider card IDs as stored, not external catalogue aliases.
 */
final class CatalogConflicts
{
    /** @return array<int,array<string>> product ID => issues */
    public static function forRows(array $rows, array $providers): array
    {
        global $wpdb;
        $sources = [];
        $cardKeys = [];
        foreach ($rows as $row) {
            if (!in_array($row['status'], ['candidate', 'existing_variable'], true)) continue;
            $id = (int)$row['id'];
            $sources[$id] = $row;
            $cardKeys[self::key($row['card_id'])] = true;
        }
        if (!$sources) return [];

        $metaKeys = [Meta::CARD_ID];
        foreach ($providers as $mapping) {
            if (!empty($mapping['card_id'])) $metaKeys[] = $mapping['card_id'];
        }
        $metaKeys = array_values(array_unique($metaKeys));
        $cardKeys = array_map('strval', array_keys($cardKeys));
        $keyIn = implode(',', array_fill(0, count($metaKeys), '%s'));
        $cardIn = implode(',', array_fill(0, count($cardKeys), '%s'));
        // Normalization is intentionally conservative about case and whitespace.
        // Match every raw card ID, even on a peer with incomplete identity.
        $sql = "SELECT DISTINCT p.ID AS product_id, LOWER(TRIM(m.meta_value)) AS card_key
                FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
                WHERE p.post_type = 'product'
                  AND p.post_status NOT IN ('trash','auto-draft')
                  AND m.meta_key IN ($keyIn)
                  AND LOWER(TRIM(m.meta_value)) IN ($cardIn)";
        $peers = $wpdb->get_results($wpdb->prepare($sql, array_merge($metaKeys, $cardKeys)), ARRAY_A);
        if ($wpdb->last_error || !is_array($peers)) {
            throw new \RuntimeException('Kunne ikke kontrollere kortdubletter.');
        }
        $peerIds = array_values(array_unique(array_map(static fn(array $p): int => (int)$p['product_id'], $peers)));
        if ($peerIds) update_meta_cache('post', $peerIds);

        $identities = [];
        $byCard = [];
        foreach ($peers as $peer) {
            $id = (int)$peer['product_id'];
            $key = self::key((string)$peer['card_key']);
            $byCard[$key][$id] = true;
            if (!isset($identities[$id])) {
                $identities[$id] = Preflight::identity(get_post_meta($id), $providers);
            }
        }

        $conflicts = [];
        foreach ($sources as $id => $row) {
            $key = self::key($row['card_id']);
            foreach (array_keys($byCard[$key] ?? []) as $peerId) {
                if ($peerId === $id) continue;
                $issue = self::peerIssue($row, $identities[$peerId]);
                if ($issue !== null) $conflicts[$id][] = $issue . ':' . $peerId;
            }
        }

        // Woo's SKU lookup can return one owner even if the raw meta contains
        // duplicates. Compare source SKUs with all products AND variations,
        // using the database's SKU collation. No change or merge is attempted.
        $ids = array_keys($sources);
        $in = implode(',', array_fill(0, count($ids), '%d'));
        $sql = "SELECT DISTINCT s.post_id AS source_id, m.post_id AS peer_id
                FROM {$wpdb->postmeta} s
                INNER JOIN {$wpdb->postmeta} m
                    ON m.meta_key = '_sku' AND m.meta_value = s.meta_value AND m.post_id <> s.post_id
                INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
                WHERE s.meta_key = '_sku' AND s.meta_value <> ''
                  AND s.post_id IN ($in)
                  AND p.post_type IN ('product','product_variation')
                  AND p.post_status NOT IN ('trash','auto-draft')";
        $skuPeers = $wpdb->get_results($wpdb->prepare($sql, $ids), ARRAY_A);
        if ($wpdb->last_error || !is_array($skuPeers)) {
            throw new \RuntimeException('Kunne ikke kontrollere SKU-dubletter.');
        }
        foreach ($skuPeers as $peer) {
            $conflicts[(int)$peer['source_id']][] = 'DUPLICATE_SKU:' . (int)$peer['peer_id'];
        }

        foreach ($conflicts as &$issues) {
            $issues = array_values(array_unique($issues));
            sort($issues, SORT_STRING);
        }
        unset($issues);
        return $conflicts;
    }

    /**
     * Called for peers whose raw card ID matched. An invalid peer identity
     * is deliberately treated as a potential collision rather than ignored.
     * A valid identity from a different game/finish/language is not a duplicate.
     */
    public static function peerIssue(array $source, array $peer): ?string
    {
        if (!empty($peer['issues'])) return 'AMBIGUOUS_CARD_PEER';
        foreach (['game', 'card_id', 'finish', 'language'] as $field) {
            if (self::key($source[$field]) !== self::key($peer[$field])) return null;
        }
        // Set disagreement is also a conflict: the current product index
        // identifies printings by card ID + finish + language within a game.
        return 'DUPLICATE_CARD_IDENTITY';
    }

    private static function key(string $value): string
    {
        return strtolower(trim($value));
    }
}
