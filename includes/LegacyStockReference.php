<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/**
 * Permanent compatibility for history that predates condition variants.
 * A historical parent ID must not be interpreted as a stock-bearing parent
 * after conversion. Only an explicit, validated migration reference may
 * redirect it to a child.
 */
final class LegacyStockReference
{
    // Permanent data, not a temporary migration checkpoint.
    public const META_NM_VARIATION_ID = '_nps_legacy_nm_variation_id';

    private function __construct() {}

    /**
     * Resolve an old singles parent ID, not a current variation ID.
     * The caller must independently verify game/card/finish/language and the
     * historical transaction's eligibility before modifying any inventory.
     */
    public static function resolve(int $historicalProductId): \WC_Product
    {
        $product = ConditionProducts::parent($historicalProductId);
        if ((int)$product->get_id() !== $historicalProductId) {
            throw new \DomainException('Historisk hovedprodukt-ID forventet.');
        }

        $refs = get_post_meta($historicalProductId, self::META_NM_VARIATION_ID, false);
        if ($product->is_type('simple')) {
            if ($refs) throw new \DomainException('Simpelt produkt har en afvigende migreringsreference.');
            return $product;
        }

        if (count($refs) !== 1 || !is_scalar($refs[0])) {
            throw new \DomainException('Historisk produkt mangler en entydig migreringsreference.');
        }
        $ref = (string)$refs[0];
        $id = (int)$ref;
        if ($id <= 0 || (string)$id !== $ref) {
            throw new \DomainException('Historisk migreringsreference er ugyldig.');
        }

        if ($product->get_manage_stock('edit') || (float)$product->get_stock_quantity('edit') !== 0.0) {
            throw new \DomainException('Det migrerede hovedprodukt ejer stadig lager.');
        }
        $nm = ConditionProducts::stockProduct($historicalProductId, Condition::DEFAULT);
        if (!$nm instanceof \WC_Product_Variation
            || (int)$nm->get_id() !== $id || !$nm->get_manage_stock('edit')) {
            throw new \DomainException('Historisk migreringsreference matcher ikke NM-variantens lager.');
        }
        return $nm;
    }
}
