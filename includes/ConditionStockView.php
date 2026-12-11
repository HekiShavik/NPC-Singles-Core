<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/** Read-only stock/price representation for the shared Singles catalogue UI. */
final class ConditionStockView
{
    public static function forProduct(\WC_Product $product): array
    {
        $type = $product->get_type();
        $result = [
            'product_type' => $type,
            'conditions' => [],
            'condition_error' => null,
            'total_stock' => null,
            'legacy_editable' => $type === 'simple',
        ];
        try {
            if (!in_array($type, ['simple', 'variable'], true)) {
                throw new \DomainException('Produkttypen understøttes ikke.');
            }
            if ($type === 'variable' &&
                ($product->get_manage_stock('edit') || (float)$product->get_stock_quantity('edit') !== 0.0)) {
                throw new \DomainException('Hovedproduktet ejer stadig lager.');
            }
            $stockProducts = $type === 'simple'
                ? [Condition::DEFAULT => $product]
                : ConditionProducts::stockProducts((int)$product->get_id());
            if (!$stockProducts) throw new \DomainException('Ingen standvarianter fundet.');
            $total = 0;
            $known = true;
            foreach ($stockProducts as $slug => $child) {
                $qty = $child->get_stock_quantity('edit');
                if ($type === 'variable' && !$child->get_manage_stock('edit')) {
                    throw new \DomainException('Standvarianten ejer ikke sit lager.');
                }
                $validQty = is_numeric($qty) && is_finite((float)$qty) && (float)$qty >= 0
                    && floor((float)$qty) === (float)$qty && (float)$qty < PHP_INT_MAX;
                if ($type === 'variable' && !$validQty) {
                    throw new \DomainException('Standvarianten har et ugyldigt lagerantal.');
                }
                $stock = $validQty ? (int)$qty : null;
                if ($stock === null || !$child->get_manage_stock('edit')) {
                    $known = false;
                } elseif ($total > PHP_INT_MAX - $stock) {
                    throw new \DomainException('Samlet lager overstiger talgrænsen.');
                } else {
                    $total += $stock;
                }
                $regular = $child->get_regular_price('edit');
                $active = $child->get_price('edit');
                $result['conditions'][$slug] = [
                    'post_id' => (int)$child->get_id(),
                    'condition' => $slug,
                    'label' => Condition::label($slug),
                    'status' => $child->get_status('edit'),
                    'sku' => $child->get_sku('edit'),
                    'stock' => $stock,
                    'manage_stock' => (bool)$child->get_manage_stock('edit'),
                    'stock_status' => $child->get_stock_status('edit'),
                    'price' => $regular !== '' && is_numeric($regular) ? (float)$regular : null,
                    'active_price' => $active !== '' && is_numeric($active) ? (float)$active : null,
                ];
            }
            $result['total_stock'] = $known ? $total : null;
        } catch (\Throwable $e) {
            // No partial result may masquerade as a valid complete inventory.
            $result['conditions'] = [];
            $result['condition_error'] = $e->getMessage();
            $result['total_stock'] = null;
            $result['legacy_editable'] = false;
        }
        return $result;
    }
}
