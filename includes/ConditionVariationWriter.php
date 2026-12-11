<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/**
 * Explicit, reusable creation of an empty stock-bearing condition variant.
 *
 * The caller must identify the product as a singles parent, serialize writes
 * for that parent, and provision ConditionAttribute first. This service is
 * not attached to any current import or migration path.
 */
final class ConditionVariationWriter
{
    private function __construct() {}

    public const BASE_SKU_META = '_nps_condition_base_sku';

    /** A single SKU policy, independent of which stands already exist. */
    public static function skuForCondition(string $base, string $condition): string
    {
        $slug = Condition::normalize($condition);
        if ($slug === null || $base === '' || trim($base) !== $base) {
            throw new \InvalidArgumentException('Ugyldig stand eller grundvarenummer.');
        }
        return $slug === Condition::DEFAULT ? $base : $base . '-' . strtoupper($slug);
    }

    /** Set the base once, for both new and migrated parents. */
    public static function setBaseSku(int $parentId, string $base): void
    {
        self::skuForCondition($base, Condition::DEFAULT);
        $parent = ConditionProducts::parent($parentId);
        if (!$parent->is_type('variable') || (int)$parent->get_id() !== $parentId) {
            throw new \DomainException('Grundvarenummer kræver et variabelt hovedprodukt.');
        }
        $values = get_post_meta($parentId, self::BASE_SKU_META, false);
        if ($values === [$base]) return;
        if ($values || !add_post_meta($parentId, self::BASE_SKU_META, $base, true)) {
            throw new \DomainException('Grundvarenummeret kunne ikke gemmes entydigt.');
        }
    }

    public static function newConditionSku(int $parentId, string $condition): string
    {
        $values = get_post_meta($parentId, self::BASE_SKU_META, false);
        if (count($values) !== 1 || !is_string($values[0])) {
            throw new \DomainException('Varen mangler et entydigt grundvarenummer.');
        }
        $sku = self::skuForCondition($values[0], $condition);
        if (wc_get_product_id_by_sku($sku)) {
            throw new \DomainException('Standvariantens varenummer er allerede i brug.');
        }
        return $sku;
    }

    /** Create only an absent stand, using the common SKU rule. */
    public static function createCondition(int $parentId, string $condition): \WC_Product_Variation
    {
        if (ConditionProducts::stockProduct($parentId, $condition) !== null) {
            throw new \DomainException('Standvarianten findes allerede.');
        }
        return self::ensure($parentId, $condition, self::newConditionSku($parentId, $condition));
    }

    /**
     * Create at most one variant for a condition, or return an existing match.
     * SKU is supplied by the caller; never silently alter an existing SKU.
     * No inventory transfer or price copying occurs here.
     *
     * @return \WC_Product_Variation
     */
    public static function ensure(int $parentId, string $condition, string $sku): \WC_Product_Variation
    {
        $slug = Condition::normalize($condition);
        if ($slug === null) {
            throw new \InvalidArgumentException('Ukendt kortstand.');
        }
        $sku = trim($sku);
        if ($sku === '') {
            throw new \InvalidArgumentException('Standvarianten skal have et varenummer.');
        }

        $parent = ConditionProducts::parent($parentId);
        if (!$parent->is_type('variable') || (int)$parent->get_id() !== $parentId) {
            throw new \DomainException('Standvarianten kræver et variabelt hovedprodukt.');
        }
        // Never introduce a second stock-bearing level.
        if ($parent->get_manage_stock('edit') || (float)$parent->get_stock_quantity('edit') !== 0.0) {
            throw new \DomainException('Hovedproduktet ejer stadig lagerbeholdning.');
        }

        $terms = ConditionAttribute::termIds();
        $attributeId = (int)wc_attribute_taxonomy_id_by_name(Condition::TAXONOMY);
        $attributes = $parent->get_attributes();
        $stand = null;
        foreach ($attributes as $attribute) {
            if (!$attribute instanceof \WC_Product_Attribute) {
                throw new \DomainException('Ugyldig produktattribut.');
            }
            if ($attribute->get_name() === Condition::TAXONOMY) {
                if ($stand !== null || !$attribute->get_variation() || (int)$attribute->get_id() !== $attributeId) {
                    throw new \DomainException('Hovedproduktets standattribut er ugyldig.');
                }
                $stand = $attribute;
            } elseif ($attribute->get_variation()) {
                throw new \DomainException('Stand skal være eneste variantattribut.');
            }
        }

        if ($stand === null && $parent->get_children()) {
            throw new \DomainException('Hovedproduktet har allerede varianter uden en standattribut.');
        }

        $allowedIds = array_values($terms);
        $options = $stand === null ? [] : array_map('intval', $stand->get_options());
        foreach ($options as $option) {
            if (!in_array($option, $allowedIds, true)) {
                throw new \DomainException('Hovedproduktet har en ukendt standterm.');
            }
        }

        $existing = $stand === null ? [] : ConditionProducts::stockProducts($parentId);
        foreach ($existing as $existingSlug => $child) {
            if (!$child instanceof \WC_Product_Variation || !$child->get_manage_stock('edit')
                || !in_array($terms[$existingSlug], $options, true)) {
                throw new \DomainException('En eksisterende standvariant har ugyldig lager- eller attributopsætning.');
            }
        }
        $match = $existing[$slug] ?? null;
        if ($match) {
            if ($match->get_sku('edit') !== $sku) {
                throw new \DomainException('Standvarianten findes med et andet varenummer.');
            }
            return $match;
        }

        if (wc_get_product_id_by_sku($sku)) {
            throw new \DomainException('Varenummeret er allerede i brug.');
        }

        // Preserve all non-variation attributes. Add only the requested term,
        // in canonical condition order. An interrupted write can be retried:
        // an attribute option alone does not count as an existing variation.
        $options[] = $terms[$slug];
        $ordered = array_values(array_filter($allowedIds, static fn(int $id): bool => in_array($id, $options, true)));
        if ($stand === null) {
            $stand = new \WC_Product_Attribute();
            $stand->set_id($attributeId);
            $stand->set_name(Condition::TAXONOMY);
            $stand->set_position(count($attributes));
            $stand->set_visible(true);
            $stand->set_variation(true);
        } else {
            // Avoid mutating the existing object before WC detects changes.
            $stand = clone $stand;
        }
        if ($stand->get_options() !== $ordered || !isset($attributes[Condition::TAXONOMY])) {
            $stand->set_options($ordered);
            $attributes[Condition::TAXONOMY] = $stand;
            $parent->set_attributes(array_values($attributes));
            $parent->save();
        }

        $variation = new \WC_Product_Variation();
        $variation->set_parent_id($parentId);
        $variation->set_attributes([Condition::TAXONOMY => $slug]);
        $variation->set_sku($sku);
        $variation->set_status('publish');
        $variation->set_manage_stock(true);
        $variation->set_stock_quantity(0);
        $variation->set_backorders('no');
        $variation->set_stock_status('outofstock');
        // Empty price and no own image: not purchasable until priced and stocked.
        $variation->set_regular_price('');
        $variation->set_sale_price('');
        if ((int)$variation->save() <= 0) {
            throw new \RuntimeException('Standvarianten kunne ikke gemmes.');
        }

        \WC_Product_Variable::sync($parentId);
        wc_delete_product_transients($parentId);
        return $variation;
    }
}
