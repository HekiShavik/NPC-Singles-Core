<?php
define('ABSPATH', __DIR__ . '/');
require __DIR__ . '/../includes/Migration/ConditionMigration/OrderReferences.php';

use NPS\Core\Migration\ConditionMigration\OrderReferences;

class FakeWpdb
{
    public string $prefix = 'wp_';
    public string $last_error = '';
    public array $queries = [];
    public array $responses = [];

    public function prepare(string $sql, array $args): string
    {
        if (substr_count($sql, '%s') !== count($args)) throw new RuntimeException('Placeholder mismatch.');
        if (!str_contains($sql, 'wp_woocommerce_order_itemmeta') || !str_contains($sql, 'wp_woocommerce_order_items')
            || !str_contains($sql, "'line_item'") || !str_contains($sql, "'_product_id'")) {
            throw new RuntimeException('Unexpected query.');
        }
        $this->queries[] = $args;
        return $sql;
    }

    public function get_col(string $sql): array
    {
        return array_shift($this->responses) ?? [];
    }
}

function same($actual, $expected): void
{
    if ($actual !== $expected) throw new RuntimeException(var_export($actual, true));
}

$wpdb = new FakeWpdb();
same(OrderReferences::forProducts([]), []);
same($wpdb->queries, []);
$wpdb->responses = [['2']];
same(OrderReferences::forProducts([0,2,2,3]), [2 => true]);
same($wpdb->queries, [['2','3']]);
$wpdb->queries = [];
$wpdb->responses = [['1'], ['101']];
same(OrderReferences::forProducts(range(1,101)), [1 => true,101 => true]);
same(array_map('count', $wpdb->queries), [100,1]);
$wpdb->last_error = 'DB failure';
$failed = false;
try { OrderReferences::forProducts([1]); } catch (RuntimeException $e) { $failed = true; }
same($failed, true);
echo "Condition order reference tests passed.\n";
