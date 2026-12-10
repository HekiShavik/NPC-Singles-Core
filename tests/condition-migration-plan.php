<?php
define('ABSPATH', __DIR__ . '/');
require __DIR__ . '/../includes/Condition.php';
require __DIR__ . '/../includes/Migration/ConditionMigration/ProductPlan.php';

use NPS\Core\Migration\ConditionMigration\ProductPlan;

function same($actual, $expected, string $name): void
{
    if ($actual !== $expected) throw new RuntimeException($name . ': ' . var_export($actual, true));
}

$source = [
    'id' => 42, 'game' => 'pokemon', 'card_id' => 'fo-1', 'set_id' => 'fo',
    'finish' => 'holo', 'language' => 'EN', 'product_status' => 'publish',
    'sku' => 'EN-FO-001-H', 'stock' => 8, 'manage_stock' => true,
    'stock_status' => 'instock', 'backorders' => 'no',
    'regular_price' => '25.00', 'sale_price' => '20.00', 'active_price' => '20',
    'sale_from' => 1760000000, 'sale_to' => 1760003600,
    'tax_class' => 'reduced-rate', 'virtual' => false, 'downloadable' => false,
];
same(ProductPlan::issues($source), [], 'valid plan source');
$plan = ProductPlan::build($source);
same($plan['parent'], [
    'id' => 42, 'type' => 'variable', 'status' => 'publish', 'sku' => '',
    'manage_stock' => false, 'stock' => null, 'backorders' => 'no',
], 'parent identity and no stock');
same($plan['variation'], [
    'parent_id' => 42, 'condition' => 'nm', 'sku' => 'EN-FO-001-H',
    'manage_stock' => true, 'stock' => 8, 'stock_status' => 'instock',
    'backorders' => 'no', 'regular_price' => '25.00', 'sale_price' => '20.00',
    'observed_active_price' => '20', 'sale_from' => 1760000000, 'sale_to' => 1760003600,
    'tax_class' => 'parent',
], 'stock and exact price preservation');
same(ProductPlan::matches($plan, array_reverse($source, true)), true, 'key order independent');
foreach ($source as $field => $value) {
    $changed = $source;
    $changed[$field] = is_bool($value) ? !$value : (is_int($value) ? $value + 1 : $value . 'x');
    same(ProductPlan::matches($plan, $changed), false, 'changed ' . $field);
}
$empty = array_replace($source, [
    'product_status' => 'draft', 'stock' => 0, 'stock_status' => 'outofstock',
    'regular_price' => '', 'sale_price' => '', 'active_price' => '',
    'sale_from' => null, 'sale_to' => null,
]);
same(ProductPlan::build($empty)['variation']['stock'], 0, 'unpriced zero stock');
same(ProductPlan::build($empty)['parent']['status'], 'draft', 'draft stays draft');
same(ProductPlan::issues(array_replace($source, ['active_price' => '025.000'])), [], 'scheduled sale inactive');
foreach ([
    ['sku',' SKU','SKU_WHITESPACE'],
    ['active_price','21.00','ACTIVE_PRICE_MISMATCH'],
    ['active_price','','ACTIVE_PRICE_MISSING'],
    ['sale_price','30','SALE_PRICE_MISMATCH'],
    ['sale_from',1760003601,'INVALID_SALE_PERIOD'],
    ['sale_price','','SALE_DATES_WITHOUT_PRICE'],
    ['regular_price','1e3','INVALID_DECIMAL:regular_price'],
    ['virtual',true,'NON_PHYSICAL_SINGLE'],
    ['downloadable',true,'NON_PHYSICAL_SINGLE'],
] as [$key,$value,$issue]) {
    same(in_array($issue, ProductPlan::issues(array_replace($source, [$key=>$value])), true), true, $issue);
}
foreach ([
    ['stock', -1], ['stock', 1.5], ['manage_stock', false], ['backorders','yes'],
    ['stock_status','outofstock'], ['sku',''], ['card_id',''], ['active_price','21.00'],
] as [$key,$value]) {
    $failed = false;
    try { ProductPlan::build(array_replace($source, [$key=>$value])); } catch (DomainException $e) { $failed = true; }
    same($failed, true, 'blocked ' . $key);
}
echo "Condition migration plan tests passed.\n";
