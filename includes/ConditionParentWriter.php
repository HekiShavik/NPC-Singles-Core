<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/** Initialize a newly created, empty game-builder draft. Not a migrator.
 * The caller owns the database transaction and serializes the card identity.
 */
final class ConditionParentWriter
{
    public static function initializeDraft(int $id, string $baseSku, string $condition): \WC_Product_Variation
    {
        global $wpdb;
        $sku = ConditionVariationWriter::skuForCondition($baseSku, $condition);
        $draft = wc_get_product($id);
        if (!$draft || !$draft->is_type('simple') || $draft->get_status('edit') !== 'draft' ||
            (float)$draft->get_stock_quantity('edit') !== 0.0 ||
            $draft->get_sku('edit') !== '' || $draft->get_regular_price('edit') !== '' ||
            $draft->get_sale_price('edit') !== '' || $draft->get_price('edit') !== '' ||
            get_post_meta($id, LegacyStockReference::META_NM_VARIATION_ID, false) ||
            get_post_meta($id, ConditionVariationWriter::BASE_SKU_META, false)) {
            throw new \DomainException('Kun en ny, tom og uprissat kladde kan initialiseres.');
        }
        $children = get_posts(['post_type'=>'product_variation','post_parent'=>$id,
            'post_status'=>array_values(get_post_stati()),'fields'=>'ids','numberposts'=>1]);
        if ($children) throw new \DomainException('Kladde har allerede varianter.');
        foreach ($draft->get_attributes() as $attribute) {
            if (!$attribute instanceof \WC_Product_Attribute || $attribute->get_variation() ||
                $attribute->get_name() === Condition::TAXONOMY) {
                throw new \DomainException('Kladde har en eksisterende variantattribut.');
            }
        }
        if (wc_get_product_id_by_sku($baseSku) || wc_get_product_id_by_sku($sku)) {
            throw new \DomainException('Grundvarenummer eller standvarenummer er allerede i brug.');
        }
        ConditionAttribute::termIds();
        $parent = new \WC_Product_Variable($id);
        $parent->set_sku('');
        $parent->set_manage_stock(false);
        $parent->set_stock_quantity(null);
        $parent->set_backorders('no');
        if ((int)$parent->save() !== $id || $wpdb->last_error) {
            throw new \RuntimeException('Hovedproduktet kunne ikke initialiseres.');
        }
        clean_post_cache($id);
        wc_delete_product_transients($id);
        ConditionVariationWriter::setBaseSku($id, $baseSku);
        return ConditionVariationWriter::ensure($id, $condition, $sku);
    }
}
