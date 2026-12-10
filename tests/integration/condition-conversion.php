<?php
// Run with WP-CLI against a fresh disposable local WooCommerce installation.
// Core is loaded after WP initialization to avoid unrelated application hooks.
require_once dirname(__DIR__, 2) . '/np-singles-core.php';

use NPS\Core\ConditionAttribute;
use NPS\Core\GameProvider;
use NPS\Core\Registry;
use NPS\Core\LegacyStockReference;
use NPS\Core\Migration\ConditionMigration\Preflight;
use NPS\Core\Migration\ConditionMigration\TestConverter;

final class FixtureGame implements GameProvider
{
    public function id(): string { return 'fixture'; }
    public function name(): string { return 'Fixture'; }
    public function slug(): string { return 'fixture'; }
    public function skuPrefix(): string { return 'FIX'; }
    public function metaKeys(): array { return []; }
    public function capabilities(): array { return []; }
    public function config(): array { return []; }
}
Registry::instance()->register(new FixtureGame());

function verify($actual, $expected, string $label): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function fixture(string $sku, int $qty, string $status, string $price, bool $sale = false): int
{
    $p = new WC_Product_Simple();
    $p->set_name('Fixture ' . $sku);
    $p->set_status($status);
    $p->set_sku($sku);
    $p->set_manage_stock(true);
    $p->set_stock_quantity($qty);
    $p->set_stock_status($qty ? 'instock' : 'outofstock');
    $p->set_regular_price($price);
    $p->set_weight('0.002');
    if ($sale) {
        $p->set_sale_price('20');
        $p->set_date_on_sale_from(time() - 3600);
        $p->set_date_on_sale_to(time() + 86400);
    }
    $attribute = new WC_Product_Attribute();
    $attribute->set_name('Fixture language');
    $attribute->set_options(['EN']);
    $attribute->set_visible(true);
    $p->set_attributes([$attribute]);
    $id = (int)$p->save();
    foreach (['game'=>'fixture','card_id'=>$sku,'set_id'=>'set','finish'=>'normal','language'=>'EN'] as $key=>$value) {
        update_post_meta($id, '_nps_' . $key, $value);
    }
    return $id;
}

function plan(int $id): array
{
    $r = Preflight::scan($id - 1, 1)['rows'][0] ?? [];
    verify($r['id'] ?? null, $id, 'fixture located');
    if (($r['status'] ?? '') !== 'candidate') throw new RuntimeException('Unexpected preflight: ' . json_encode($r));
    return $r['plan'];
}

verify(ConditionAttribute::provision()['ready'], true, 'registered condition terms');
$id = fixture('FIX-1', 8, 'publish', '25', true);
$before = wc_get_product($id);
$oldSlug = $before->get_slug();
$oldAttributes = $before->get_attributes('edit');
$oldWeight = $before->get_weight('edit');
$old = plan($id);
$child = TestConverter::convert($id, $old['fingerprint']);
$parent = wc_get_product($id);
$nm = wc_get_product($child);
verify($parent->get_slug(), $oldSlug, 'parent slug retained');
verify($parent->get_weight('edit'), $oldWeight, 'parent weight retained');
verify($parent->get_attributes('edit')['fixture-language']->get_options(), $oldAttributes['fixture-language']->get_options(), 'non-condition attribute retained');
verify(get_post_meta($id, '_nps_card_id', true), 'FIX-1', 'identity retained');
verify($nm->get_stock_managed_by_id(), $child, 'NM owns stock');
verify($nm->get_weight(), $oldWeight, 'inherited shipping weight');
verify($nm->get_price('edit'), '20', 'active sale price');
verify($parent->get_children(), [$child], 'exactly one variation');
verify($parent->get_stock_status(), 'instock', 'parent stock synchronized');
verify(LegacyStockReference::resolve($id)->get_id(), $child, 'legacy reference');

$zero = fixture('FIX-2', 0, 'draft', '');
$zeroChild = TestConverter::convert($zero, plan($zero)['fingerprint']);
verify(wc_get_product($zero)->get_status(), 'draft', 'draft stays draft');
verify(wc_get_product($zeroChild)->get_stock_quantity(), 0, 'unpriced zero-stock variant');
verify(wc_get_product($zeroChild)->get_price(), '', 'unpriced stays unpriced');

$bad = fixture('FIX-3', 4, 'publish', '12');
$badPlan = plan($bad);
try {
    TestConverter::convert($bad, $badPlan['fingerprint'], static function (): void {
        throw new RuntimeException('injected failure');
    });
    throw new LogicException('Expected injected failure');
} catch (RuntimeException $e) {
    verify($e->getMessage(), 'injected failure', 'expected rollback trigger');
}
$restored = wc_get_product($bad);
verify($restored->is_type('simple'), true, 'rollback restores type');
verify($restored->get_sku(), 'FIX-3', 'rollback restores SKU');
verify($restored->get_stock_quantity(), 4, 'rollback restores inventory');
verify(wc_get_product_id_by_sku('FIX-3'), $bad, 'rollback restores SKU lookup');
verify(get_post_meta($bad, LegacyStockReference::META_NM_VARIATION_ID, false), [], 'rollback removes marker');
verify(plan($bad)['fingerprint'], $badPlan['fingerprint'], 'rollback removes children and restores source');
$restored->set_stock_quantity(5);
$restored->save();
try {
    TestConverter::convert($bad, $badPlan['fingerprint']);
    throw new LogicException('Expected stale plan rejection');
} catch (DomainException $e) {
    verify($e->getMessage(), 'Produktet er ændret efter planlægning.', 'stale plan rejected');
}
verify(wc_get_product($bad)->get_stock_quantity(), 5, 'stale plan does not touch stock');
echo "Real WooCommerce condition conversion tests passed (WC " . WC_VERSION . ").\n";
