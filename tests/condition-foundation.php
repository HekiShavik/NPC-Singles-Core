<?php
// Standalone contract tests (no WordPress DB). WooCommerce integration tests
// are still required before enabling migration or variant-aware writes.
define('ABSPATH', __DIR__ . '/');

class WC_Product_Attribute
{
    public function __construct(private string $name, private bool $variation = true) {}
    public function get_name(): string { return $this->name; }
    public function get_variation(): bool { return $this->variation; }
}

class WC_Product
{
    public function __construct(
        private int $id,
        private string $type,
        private int $parent = 0,
        private array $attributes = [],
        private array $children = []
    ) {}
    public function get_id(): int { return $this->id; }
    public function is_type(string $type): bool { return $this->type === $type; }
    public function get_parent_id(): int { return $this->parent; }
    public function get_attributes(): array { return $this->attributes; }
    public function get_variation_attributes(bool $prefix = true): array
    {
        if ($prefix) throw new LogicException('Expected unprefixed attributes.');
        return $this->attributes;
    }
    public function get_children(): array { return $this->children; }
}

function wc_get_product(int $id): WC_Product|false
{
    return $GLOBALS['products'][$id] ?? false;
}

require __DIR__ . '/../includes/Condition.php';
require __DIR__ . '/../includes/ConditionProducts.php';

use NPS\Core\Condition;
use NPS\Core\ConditionProducts;

function same(mixed $actual, mixed $expected, string $name): void
{
    if ($actual !== $expected) {
        throw new RuntimeException('Failed: ' . $name . ' ' . var_export($actual, true));
    }
}

function rejects(callable $fn, string $exception, string $name): void
{
    try {
        $fn();
    } catch (Throwable $e) {
        if ($e instanceof $exception) return;
        throw $e;
    }
    throw new RuntimeException('Expected rejection: ' . $name);
}

same(Condition::TAXONOMY, 'pa_condition', 'taxonomy');
same(Condition::attributeDefinition()['slug'], 'condition', 'attribute slug');
same(array_keys(Condition::labels()), ['nm', 'ex', 'gd', 'lp', 'pl', 'po'], 'ordered vocabulary');
foreach (Condition::labels() as $slug => $label) {
    same(Condition::normalize(strtoupper($slug)), $slug, 'code ' . $slug);
    same(Condition::normalize(' ' . $label . ' '), $slug, 'label ' . $slug);
    same(Condition::label($slug), $label, 'display ' . $slug);
}
same(Condition::normalize(''), null, 'empty input');
same(Condition::normalize('damaged'), null, 'unknown input');
same(Condition::isSlug('NM'), false, 'storage case');

$condition = new WC_Product_Attribute('pa_condition');
$GLOBALS['products'] = [
    1 => new WC_Product(1, 'simple'),
    2 => new WC_Product(2, 'variable', 0, [$condition, new WC_Product_Attribute('pa_sprog', false)], [4, 3]),
    3 => new WC_Product(3, 'variation', 2, ['pa_condition' => 'nm']),
    4 => new WC_Product(4, 'variation', 2, ['pa_condition' => 'lp']),
    5 => new WC_Product(5, 'variable', 0, [new WC_Product_Attribute('pa_finish')], []),
    6 => new WC_Product(6, 'variable', 0, [$condition], [7, 8]),
    7 => new WC_Product(7, 'variation', 6, ['pa_condition' => 'nm']),
    8 => new WC_Product(8, 'variation', 6, ['pa_condition' => 'nm']),
    9 => new WC_Product(9, 'variable', 0, [$condition], [10]),
    10 => new WC_Product(10, 'variation', 9, ['pa_condition' => '']),
    11 => new WC_Product(11, 'variation', 999, ['pa_condition' => 'nm']),
    12 => new WC_Product(12, 'variable', 0, [$condition], [3]),
    13 => new WC_Product(13, 'variable', 0, [$condition], []),
    14 => new WC_Product(14, 'variable', 0, [$condition, new WC_Product_Attribute('pa_finish')], []),
    15 => new WC_Product(15, 'variable', 0, [$condition], [16]),
    16 => new WC_Product(16, 'variation', 15, ['pa_condition' => 'nm', 'pa_finish' => 'normal']),
];
same(ConditionProducts::parent(4)->get_id(), 2, 'child parent');
same(ConditionProducts::stockProduct(1, 'NM')->get_id(), 1, 'legacy NM');
same(ConditionProducts::stockProduct(1, 'LP'), null, 'legacy LP absent');
same(array_keys(ConditionProducts::stockProducts(2)), ['nm', 'lp'], 'canonical order');
same(ConditionProducts::stockProduct(2, 'Light Played')->get_id(), 4, 'LP lookup');
same(ConditionProducts::stockProduct(4, 'NM')->get_id(), 3, 'sibling lookup');
same(ConditionProducts::stockProduct(2, 'PO'), null, 'missing variant');
same(ConditionProducts::stockProducts(13), [], 'empty valid parent');
rejects(fn() => ConditionProducts::stockProduct(1, ''), InvalidArgumentException::class, 'unknown requested condition');
foreach ([5, 6, 9, 11, 12, 14, 15, 999] as $id) {
    rejects(fn() => ConditionProducts::stockProducts($id), DomainException::class, 'invalid model ' . $id);
}
echo "Condition foundation tests passed.\n";
