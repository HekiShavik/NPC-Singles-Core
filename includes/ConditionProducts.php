<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/**
 * Read-only product model for callers that have already identified a singles
 * product. No product creation, stock mutation, or automatic migration.
 *
 * Identity (game/card/language/finish) belongs to the parent product.
 * A stock-bearing variant belongs to exactly one condition.
 */
final class ConditionProducts
{
    private function __construct() {}

    /** Resolve either a parent or a child ID to its singles identity product. */
    public static function parent(int $productId): \WC_Product
    {
        $product = wc_get_product($productId);
        if (!$product) {
            throw new \DomainException('Singles-produktet findes ikke.');
        }

        if ($product->is_type('variation')) {
            $product = wc_get_product($product->get_parent_id());
            if (!$product || !$product->is_type('variable')) {
                throw new \DomainException('Standvarianten har ikke et gyldigt hovedprodukt.');
            }
        }

        if (!$product->is_type('simple') && !$product->is_type('variable')) {
            throw new \DomainException('Produkttypen understøttes ikke for singles.');
        }
        return $product;
    }

    /**
     * Return existing stock-bearing products, keyed by condition, best first.
     * Legacy simple singles are assumed NM until explicitly migrated.
     *
     * Includes existing zero-stock/disabled variants; existence is not the
     * same as availability. Invalid/duplicate/wildcard variations are errors,
     * never silently chosen or treated as NM.
     *
     * @return array<string,\WC_Product>
     */
    public static function stockProducts(int $productId): array
    {
        $parent = self::parent($productId);
        if ($parent->is_type('simple')) {
            return [Condition::DEFAULT => $parent];
        }

        $variationAttributes = [];
        foreach ($parent->get_attributes() as $attribute) {
            if ($attribute instanceof \WC_Product_Attribute && $attribute->get_variation()) {
                $variationAttributes[] = $attribute->get_name();
            }
        }
        if ($variationAttributes !== [Condition::TAXONOMY]) {
            throw new \DomainException('Singles skal have stand som eneste variantattribut.');
        }

        $byCondition = [];
        foreach ($parent->get_children() as $childId) {
            $child = wc_get_product($childId);
            if (!$child || !$child->is_type('variation') || (int)$child->get_parent_id() !== (int)$parent->get_id()) {
                throw new \DomainException('Ugyldig standvariant på singles-produkt.');
            }

            // WC_Product_Variation::get_variation_attributes(false) returns
            // taxonomy keys without the attribute_ prefix and term slugs.
            $attributes = $child->get_variation_attributes(false);
            $slug = (string)($attributes[Condition::TAXONOMY] ?? '');
            if (count($attributes) !== 1 || !Condition::isSlug($slug)) {
                throw new \DomainException('Standvariant mangler en entydig gyldig stand.');
            }
            if (isset($byCondition[$slug])) {
                throw new \DomainException('Der findes flere varianter med samme stand.');
            }
            $byCondition[$slug] = $child;
        }

        $ordered = [];
        foreach (Condition::labels() as $slug => $label) {
            if (isset($byCondition[$slug])) $ordered[$slug] = $byCondition[$slug];
        }
        return $ordered;
    }

    /**
     * Missing variant => null. Unknown condition => error.
     * Never fall back to a different condition or create anything.
     */
    public static function stockProduct(int $productId, string $condition): ?\WC_Product
    {
        $slug = Condition::normalize($condition);
        if ($slug === null) {
            throw new \InvalidArgumentException('Ukendt kortstand.');
        }
        return self::stockProducts($productId)[$slug] ?? null;
    }
}
