<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/** A single historical stock identity. Old lines are NM by definition. */
final class HistoryStockReference
{
    public static function identity(array $line): array
    {
        $id = (int)($line['product_id'] ?? 0);
        $raw = $line['meta_json'] ?? null;
        $meta = $raw === null || $raw === '' ? [] : json_decode((string)$raw, true);
        if (!is_array($meta)) throw new \DomainException('Ugyldige historikmetadata.');
        $condition = Condition::DEFAULT;
        if (array_key_exists('condition', $meta)) {
            $condition = is_string($meta['condition']) ? Condition::normalize($meta['condition']) : null;
            if ($condition === null) throw new \DomainException('Ugyldig historisk stand.');
        }
        $parentId = $id;
        if (array_key_exists('parent_id', $meta)) {
            $parentId = (int)$meta['parent_id'];
            if ($parentId <= 0 || !is_scalar($meta['parent_id']) ||
                (string)$parentId !== (string)$meta['parent_id']) {
                throw new \DomainException('Ugyldigt historisk hovedprodukt-ID.');
            }
        }
        if ($parentId === $id && $condition !== Condition::DEFAULT) {
            throw new \DomainException('Historisk stand mangler variant-ID.');
        }
        if ($parentId !== $id && !array_key_exists('condition', $meta)) {
            throw new \DomainException('Historisk variant mangler stand.');
        }
        return ['product_id'=>$id,'parent_id'=>$parentId,'condition'=>$condition];
    }

    /** Caller independently checks card identity and transaction eligibility. */
    public static function resolve(array $line): \WC_Product
    {
        $identity = self::identity($line);
        if ($identity['product_id'] <= 0) throw new \DomainException('Historisk produkt-ID mangler.');
        if ($identity['parent_id'] === $identity['product_id']) {
            return LegacyStockReference::resolve($identity['product_id']);
        }
        $parent = ConditionProducts::parent($identity['parent_id']);
        if (!$parent->is_type('variable') || (int)$parent->get_id() !== $identity['parent_id'] ||
            $parent->get_manage_stock('edit') || (float)$parent->get_stock_quantity('edit') !== 0.0) {
            throw new \DomainException('Historisk hovedprodukt er ugyldigt.');
        }
        $variant = ConditionProducts::stockProduct($identity['parent_id'], $identity['condition']);
        if (!$variant instanceof \WC_Product_Variation ||
            (int)$variant->get_id() !== $identity['product_id'] || !$variant->get_manage_stock('edit')) {
            throw new \DomainException('Historisk standvariant matcher ikke lagerreferencen.');
        }
        return $variant;
    }
}
