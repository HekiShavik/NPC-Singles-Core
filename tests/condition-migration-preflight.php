<?php
// Pure contract tests for the temporary migration scanner.
define('ABSPATH', __DIR__ . '/');
require __DIR__ . '/../includes/Meta.php';
require __DIR__ . '/../includes/Migration/ConditionMigration/Preflight.php';

use NPS\Core\Migration\ConditionMigration\Preflight;

function same($actual, $expected, string $test): void
{
    if ($actual !== $expected) throw new RuntimeException($test . ': ' . var_export($actual, true));
}

$providers = [
    'pokemon' => ['card_id' => '_psw_card_id', 'set_id' => '_psw_set_id', 'finish' => '_psw_finish', 'language' => '_psw_lang'],
    'magic' => ['card_id' => '_msw_card_id', 'set_id' => '_msw_set_id', 'finish' => '_msw_finish', 'language' => '_msw_lang'],
];
$legacy = [
    '_psw_card_id' => ['fo-1'], '_psw_set_id' => ['fo'], '_psw_finish' => ['holo'], '_psw_lang' => ['JP'],
];
$row = Preflight::identity($legacy, $providers);
same($row['game'], 'pokemon', 'legacy ownership');
same($row['language'], 'JA', 'legacy language alias');
same($row['issues'], [], 'valid legacy');
$generic = ['_nps_game' => ['magic'], '_nps_card_id' => ['id'], '_nps_set_id' => ['set'], '_nps_finish' => ['normal'], '_nps_language' => ['en']];
same(Preflight::identity($generic, $providers)['issues'], [], 'valid generic');
same(Preflight::identity($legacy + ['_nps_language' => ['JA']], $providers)['issues'], [], 'compatible aliases');
same(Preflight::identity($legacy + ['_nps_finish' => ['normal']], $providers)['issues'], ['CONFLICTING_META:finish'], 'conflicting identity');
same(in_array('CONFLICTING_GAME_META', Preflight::identity($legacy + ['_nps_game' => ['magic']], $providers)['issues'], true), true, 'wrong game tag');
same(in_array('CONFLICTING_GAME_META', Preflight::identity($legacy + ['_msw_card_id' => ['m']], $providers)['issues'], true), true, 'two legacy owners');
same(in_array('UNKNOWN_GAME', Preflight::identity(['_nps_card_id' => ['a']], $providers)['issues'], true), true, 'unknown owner');
same(in_array('AMBIGUOUS_META:_psw_card_id', Preflight::identity(array_replace($legacy, ['_psw_card_id' => ['a','b']]), $providers)['issues'], true), true, 'duplicate meta');
same(Preflight::identity(array_diff_key($legacy, ['_psw_set_id' => true]), $providers)['issues'], ['MISSING_META:set_id'], 'missing set');

$p = [
    'id' => 10, 'sku' => 'EN-FO-001-H', 'sku_owner' => 10, 'stock' => '3', 'manage_stock' => true,
    'backorders' => 'no', 'regular_price' => '10.00', 'sale_price' => '',
    'stock_status' => 'instock', 'has_children' => false, 'attribute_conflict' => false,
];
same(Preflight::simpleIssues($p), [], 'valid simple');
same(Preflight::simpleIssues(array_replace($p, ['stock' => 0, 'stock_status' => 'outofstock', 'regular_price' => ''])), [], 'valid unpriced zero stock');
foreach ([
    ['has_children', true, 'UNEXPECTED_CHILDREN'],
    ['has_order_references', true, 'EXISTING_ORDER_REFERENCES'],
    ['has_reserved_stock', true, 'RESERVED_STOCK'],
    ['attribute_conflict', true, 'EXISTING_VARIATION_ATTRIBUTE'],
    ['manage_stock', false, 'STOCK_NOT_MANAGED'],
    ['stock', -1, 'INVALID_STOCK_QUANTITY'],
    ['stock', 1.5, 'INVALID_STOCK_QUANTITY'],
    ['stock', null, 'INVALID_STOCK_QUANTITY'],
    ['backorders', 'yes', 'BACKORDERS_ENABLED'],
    ['sku', '', 'MISSING_SKU'],
    ['sku_owner', 11, 'SKU_LOOKUP_CONFLICT'],
    ['regular_price', '-1', 'INVALID_PRICE:regular_price'],
    ['sale_price', 'abc', 'INVALID_PRICE:sale_price'],
    ['stock_status', 'outofstock', 'STOCK_STATUS_MISMATCH'],
] as [$key, $value, $issue]) {
    same(in_array($issue, Preflight::simpleIssues(array_replace($p, [$key => $value])), true), true, $issue);
}
echo "Condition migration preflight tests passed.\n";
