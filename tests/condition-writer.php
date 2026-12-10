<?php
// Isolated contract tests. Real WP/Woo integration tests remain mandatory.
define('ABSPATH', __DIR__ . '/');

class WP_Error {
    public function __construct(private string $message) {}
    public function get_error_message(): string { return $this->message; }
}
function is_wp_error($v): bool { return $v instanceof WP_Error; }
$GLOBALS['attribute'] = null;
$GLOBALS['registered'] = false;
$GLOBALS['terms'] = [];
$GLOBALS['orders'] = [];
$GLOBALS['products'] = [];
$GLOBALS['syncs'] = [];
$GLOBALS['writes'] = 0;
function taxonomy_exists($name): bool { return $GLOBALS['registered'] && $name === 'pa_condition'; }
function wc_attribute_taxonomy_id_by_name($name): int { return $GLOBALS['attribute'] ? 17 : 0; }
function wc_get_attribute($id) { return $GLOBALS['attribute']; }
function wc_create_attribute($args): int {
    $GLOBALS['attribute'] = (object)array_merge($args, ['slug' => 'pa_' . $args['slug'], 'id' => 17]);
    return 17;
}
function get_terms($args): array { return array_values($GLOBALS['terms']); }
function get_term_by($field, $slug, $taxonomy) { return $GLOBALS['terms'][$slug] ?? false; }
function wp_insert_term($name, $taxonomy, $args): array {
    $id = count($GLOBALS['terms']) + 100;
    $GLOBALS['terms'][$args['slug']] = (object)['term_id' => $id, 'slug' => $args['slug'], 'name' => $name];
    return ['term_id' => $id];
}
function get_term_meta($id, $key, $single) { return $GLOBALS['orders'][$id] ?? ''; }
function wc_set_term_order($id, $position, $tax): void { $GLOBALS['orders'][$id] = $position; }

class WC_Product_Attribute {
    private int $id = 0;
    private string $name = '';
    private bool $variation = false;
    private array $options = [];
    public function get_id(): int { return $this->id; }
    public function set_id($id): void { $this->id = $id; }
    public function get_name(): string { return $this->name; }
    public function set_name($name): void { $this->name = $name; }
    public function get_variation(): bool { return $this->variation; }
    public function set_variation($value): void { $this->variation = $value; }
    public function get_options(): array { return $this->options; }
    public function set_options($value): void { $this->options = $value; }
    public function set_position($value): void {}
    public function set_visible($value): void {}
}
class WC_Product {
    protected int $id = 0;
    protected string $type = 'simple';
    protected int $parent = 0;
    protected array $attributes = [];
    protected bool $manage = false;
    protected ?int $qty = null;
    protected string $sku = '';
    protected string $regular = '';
    protected string $sale = '';
    protected string $stockStatus = 'instock';
    protected string $status = 'publish';
    protected string $backorders = 'no';
    public function __construct($id = 0) { $this->id = $id; }
    public function get_id() { return $this->id; }
    public function is_type($type): bool { return $this->type === $type; }
    public function get_parent_id() { return $this->parent; }
    public function set_parent_id($id): void { $this->parent = $id; }
    public function get_attributes(): array { return $this->attributes; }
    public function set_attributes($attrs): void {
        $this->attributes = [];
        foreach ($attrs as $a) $this->attributes[$a->get_name()] = $a;
    }
    public function get_manage_stock($context = 'view'): bool { return $this->manage; }
    public function set_manage_stock($value): void { $this->manage = $value; }
    public function get_stock_quantity($context = 'view'): ?int { return $this->qty; }
    public function set_stock_quantity($qty): void { $this->qty = $qty; }
    public function get_sku($context = 'view'): string { return $this->sku; }
    public function set_sku($sku): void { $this->sku = $sku; }
    public function set_status($status): void { $this->status = $status; }
    public function set_backorders($value): void { $this->backorders = $value; }
    public function get_backorders(): string { return $this->backorders; }
    public function set_stock_status($value): void { $this->stockStatus = $value; }
    public function get_stock_status(): string { return $this->stockStatus; }
    public function set_regular_price($price): void { $this->regular = $price; }
    public function get_regular_price(): string { return $this->regular; }
    public function set_sale_price($price): void { $this->sale = $price; }
    public function get_sale_price(): string { return $this->sale; }
    public function get_children(): array {
        return array_keys(array_filter($GLOBALS['products'], fn($p) => $p->get_parent_id() === $this->id));
    }
    public function save(): int {
        if (!$this->id) $this->id = max([200, ...array_keys($GLOBALS['products'])]) + 1;
        $GLOBALS['products'][$this->id] = $this;
        ++$GLOBALS['writes'];
        return $this->id;
    }
}
class WC_Product_Variable extends WC_Product {
    protected string $type = 'variable';
    public static function sync($id): void { $GLOBALS['syncs'][] = $id; }
}
class WC_Product_Variation extends WC_Product {
    protected string $type = 'variation';
    public function set_attributes($attrs): void { $this->attributes = $attrs; }
    public function get_variation_attributes($prefix = true): array { return $this->attributes; }
}
function wc_get_product($id) { return $GLOBALS['products'][$id] ?? false; }
function wc_get_product_id_by_sku($sku): int {
    foreach ($GLOBALS['products'] as $id => $p) if ($p->get_sku() === $sku) return $id;
    return 0;
}
function wc_delete_product_transients($id): void {}

require __DIR__ . '/../includes/Condition.php';
require __DIR__ . '/../includes/ConditionProducts.php';
require __DIR__ . '/../includes/ConditionAttribute.php';
require __DIR__ . '/../includes/ConditionVariationWriter.php';
require __DIR__ . '/../includes/LegacyStockReference.php';

$GLOBALS['legacyRefs'] = [];
function get_post_meta($id, $key, $single = false): array {
    return $GLOBALS['legacyRefs'][$id] ?? [];
}

use NPS\Core\ConditionAttribute;
use NPS\Core\ConditionVariationWriter;
use NPS\Core\LegacyStockReference;

function check($actual, $expected, $message): void {
    if ($actual !== $expected) throw new RuntimeException($message . ': ' . var_export($actual, true));
}
function fails(callable $fn, string $class): void {
    try { $fn(); } catch (Throwable $e) { if ($e instanceof $class) return; throw $e; }
    throw new RuntimeException('Expected ' . $class);
}

check(ConditionAttribute::provision()['ready'], false, 'first request');
check(count($GLOBALS['terms']), 0, 'no term writes before registration');
$GLOBALS['registered'] = true;
$ready = ConditionAttribute::provision();
check($ready['ready'], true, 'second request');
check(array_keys($ready['terms']), ['nm','ex','gd','lp','pl','po'], 'term order');
check(array_values($GLOBALS['orders']), [0,1,2,3,4,5], 'Woo menu order');
check(ConditionAttribute::provision(), $ready, 'repeat provisioning');
$GLOBALS['terms']['extra'] = (object)['term_id' => 999, 'slug' => 'extra', 'name' => 'Extra'];
fails(fn() => ConditionAttribute::provision(), DomainException::class);
unset($GLOBALS['terms']['extra']);

$p = new WC_Product_Variable(1);
$lang = new WC_Product_Attribute();
$lang->set_name('pa_sprog');
$lang->set_options([777]);
$p->set_attributes([$lang]);
$p->save();
$lp = ConditionVariationWriter::ensure(1, 'Light Played', 'EN-FO-001-N-LP');
check($lp->get_parent_id(), 1, 'parent id');
check($lp->get_attributes(), ['pa_condition' => 'lp'], 'condition only');
check($lp->get_manage_stock(), true, 'child owns stock');
check($lp->get_stock_quantity(), 0, 'empty stock');
check($lp->get_stock_status(), 'outofstock', 'out of stock');
check($lp->get_regular_price(), '', 'no price');
check($lp->get_sale_price(), '', 'no sale price');
check($lp->get_backorders(), 'no', 'no backorders');
check($p->get_attributes()['pa_sprog']->get_options(), [777], 'preserve other attributes');
check($p->get_attributes()['pa_condition']->get_options(), [$ready['terms']['lp']], 'only requested option');

$lp->set_stock_quantity(3);
$lp->set_regular_price('15.00');
$lp->save();
$before = $GLOBALS['writes'];
check(ConditionVariationWriter::ensure(1, 'LP', 'EN-FO-001-N-LP')->get_id(), $lp->get_id(), 'reuse');
check($GLOBALS['writes'], $before, 'no writes on reuse');
check($lp->get_stock_quantity(), 3, 'stock preserved');
check($lp->get_regular_price(), '15.00', 'price preserved');
fails(fn() => ConditionVariationWriter::ensure(1, 'LP', 'different'), DomainException::class);
fails(fn() => ConditionVariationWriter::ensure(1, 'NM', 'EN-FO-001-N-LP'), DomainException::class);
fails(fn() => ConditionVariationWriter::ensure(1, 'bad', 'unique'), InvalidArgumentException::class);
fails(fn() => ConditionVariationWriter::ensure(1, 'NM', ''), InvalidArgumentException::class);
check($GLOBALS['writes'], $before, 'rejections do not write');
$nm = ConditionVariationWriter::ensure(1, 'NM', 'EN-FO-001-N');
check($p->get_attributes()['pa_condition']->get_options(), [$ready['terms']['nm'],$ready['terms']['lp']], 'canonical parent order');
check(count($p->get_children()), 2, 'two distinct variations');
check($GLOBALS['syncs'], [1,1], 'parent sync on create only');

$simple = new WC_Product(2); $simple->save();
fails(fn() => ConditionVariationWriter::ensure(2, 'NM', 'simple'), DomainException::class);
fails(fn() => ConditionVariationWriter::ensure($lp->get_id(), 'NM', 'child'), DomainException::class);
$parentStock = new WC_Product_Variable(3);
$parentStock->set_stock_quantity(5); $parentStock->save();
fails(fn() => ConditionVariationWriter::ensure(3, 'NM', 'stock'), DomainException::class);
$finish = new WC_Product_Attribute();
$finish->set_name('pa_finish'); $finish->set_variation(true);
$wrong = new WC_Product_Variable(4); $wrong->set_attributes([$finish]); $wrong->save();
fails(fn() => ConditionVariationWriter::ensure(4, 'NM', 'wrong'), DomainException::class);
check(LegacyStockReference::resolve(2)->get_id(), 2, 'legacy simple reference');
fails(fn() => LegacyStockReference::resolve(1), DomainException::class);
$GLOBALS['legacyRefs'][1] = [(string)$nm->get_id()];
check(LegacyStockReference::resolve(1)->get_id(), $nm->get_id(), 'migrated parent reference');
$GLOBALS['legacyRefs'][1] = [(string)$lp->get_id()];
fails(fn() => LegacyStockReference::resolve(1), DomainException::class);
$GLOBALS['legacyRefs'][1] = [(string)$nm->get_id(), (string)$nm->get_id()];
fails(fn() => LegacyStockReference::resolve(1), DomainException::class);
$GLOBALS['legacyRefs'][1] = ['0'];
fails(fn() => LegacyStockReference::resolve(1), DomainException::class);
$GLOBALS['legacyRefs'][1] = [(string)$nm->get_id()];
$p->set_manage_stock(true);
fails(fn() => LegacyStockReference::resolve(1), DomainException::class);
$p->set_manage_stock(false);
$nm->set_manage_stock(false);
fails(fn() => LegacyStockReference::resolve(1), DomainException::class);
$nm->set_manage_stock(true);
$GLOBALS['legacyRefs'][2] = ['999'];
fails(fn() => LegacyStockReference::resolve(2), DomainException::class);
fails(fn() => LegacyStockReference::resolve($nm->get_id()), DomainException::class);
echo "Condition writer and legacy reference tests passed.\n";
