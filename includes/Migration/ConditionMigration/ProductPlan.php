<?php
namespace NPS\Core\Migration\ConditionMigration;

use NPS\Core\Condition;

if (!defined('ABSPATH')) exit;

/**
 * Temporary, pure conversion plan. Captures the stock-bearing fields that
 * must survive simple-to-variable conversion. Does not authorize writes.
 * A later executor must re-read and compare under an exclusive write freeze.
 */
final class ProductPlan
{
    /** Capture WooCommerce's editable values (not filtered storefront values). */
    public static function capture(\WC_Product $product, array $identity): array
    {
        $from = $product->get_date_on_sale_from('edit');
        $to = $product->get_date_on_sale_to('edit');
        return [
            'id' => (int)$product->get_id(),
            'game' => (string)$identity['game'],
            'card_id' => (string)$identity['card_id'],
            'set_id' => (string)$identity['set_id'],
            'finish' => (string)$identity['finish'],
            'language' => (string)$identity['language'],
            'product_status' => $product->get_status('edit'),
            'sku' => $product->get_sku('edit'),
            'stock' => $product->get_stock_quantity('edit'),
            'manage_stock' => $product->get_manage_stock('edit'),
            'stock_status' => $product->get_stock_status('edit'),
            'backorders' => $product->get_backorders('edit'),
            'regular_price' => $product->get_regular_price('edit'),
            'sale_price' => $product->get_sale_price('edit'),
            'active_price' => $product->get_price('edit'),
            'sale_from' => $from ? $from->getTimestamp() : null,
            'sale_to' => $to ? $to->getTimestamp() : null,
            'tax_class' => $product->get_tax_class('edit'),
            'virtual' => $product->get_virtual('edit'),
            'downloadable' => $product->get_downloadable('edit'),
        ];
    }

    /**
     * Additional checks not covered by Preflight::simpleIssues().
     * Conservative: unexpected data needs review rather than correction.
     */
    public static function issues(array $source): array
    {
        $issues = [];
        if ($source['sku'] !== trim($source['sku'])) $issues[] = 'SKU_WHITESPACE';
        if ($source['virtual'] || $source['downloadable']) $issues[] = 'NON_PHYSICAL_SINGLE';
        $regular = $source['regular_price'];
        $sale = $source['sale_price'];
        $active = $source['active_price'];
        foreach (['regular_price', 'sale_price', 'active_price'] as $field) {
            $value = $source[$field];
            if ($value !== '' && !preg_match('/^\d+(?:\.\d+)?$/D', $value)) {
                $issues[] = 'INVALID_DECIMAL:' . $field;
            }
        }
        if ($sale !== '' && ($regular === '' || (float)$sale >= (float)$regular)) {
            $issues[] = 'SALE_PRICE_MISMATCH';
        }
        if ($active !== '' && !self::samePrice($active, $regular) && !self::samePrice($active, $sale)) {
            $issues[] = 'ACTIVE_PRICE_MISMATCH';
        }
        if ($active === '' && $regular !== '') $issues[] = 'ACTIVE_PRICE_MISSING';
        if ($sale === '' && ($source['sale_from'] !== null || $source['sale_to'] !== null)) {
            $issues[] = 'SALE_DATES_WITHOUT_PRICE';
        }
        if ($source['sale_from'] !== null && $source['sale_to'] !== null && $source['sale_from'] > $source['sale_to']) {
            $issues[] = 'INVALID_SALE_PERIOD';
        }
        return $issues;
    }

    /**
     * Build only from a successfully preflighted simple product.
     * Parent catalog identity, URL, images, categories, attributes and status
     * must be retained. Parent price is derived by WC sync, not copied.
     */
    public static function build(array $source): array
    {
        if (self::issues($source)) throw new \DomainException('Produktets pris- eller varedata kræver gennemgang.');
        if ((int)$source['id'] <= 0 || !$source['manage_stock'] || $source['backorders'] !== 'no'
            || $source['sku'] === '' || !is_numeric($source['stock']) || !is_finite((float)$source['stock'])
            || (float)$source['stock'] < 0 || floor((float)$source['stock']) !== (float)$source['stock']
            || (float)$source['stock'] >= PHP_INT_MAX
            || $source['stock_status'] !== ((float)$source['stock'] > 0 ? 'instock' : 'outofstock')) {
            throw new \DomainException('Produktets lagerdata kræver gennemgang.');
        }
        foreach (['game','card_id','set_id','finish','language'] as $field) {
            if ($source[$field] === '') throw new \DomainException('Produktets identitet er ufuldstændig.');
        }

        return [
            'source' => $source,
            'parent' => [
                'id' => (int)$source['id'],
                'type' => 'variable',
                'status' => $source['product_status'],
                'sku' => '',
                'manage_stock' => false,
                'stock' => null,
                'backorders' => 'no',
            ],
            'variation' => [
                'parent_id' => (int)$source['id'],
                'condition' => Condition::DEFAULT,
                'sku' => $source['sku'],
                'manage_stock' => true,
                'stock' => (int)$source['stock'],
                'stock_status' => $source['stock_status'],
                'backorders' => 'no',
                'regular_price' => $source['regular_price'],
                'sale_price' => $source['sale_price'],
                'observed_active_price' => $source['active_price'],
                'sale_from' => $source['sale_from'],
                'sale_to' => $source['sale_to'],
                // Woo variation's parent tax class sentinel: inherit.
                'tax_class' => 'parent',
            ],
            'fingerprint' => self::fingerprint($source),
        ];
    }

    /**
     * Compare captured fields only. Other metadata, orders, duplicates and
     * reservations require fresh checks. This is not a lock or a signature.
     */
    public static function matches(array $plan, array $current): bool
    {
        return hash_equals($plan['fingerprint'], self::fingerprint($current));
    }

    private static function fingerprint(array $source): string
    {
        ksort($source);
        return hash('sha256', json_encode($source, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** Compare nonnegative decimal strings without float rounding. */
    private static function samePrice(string $a, string $b): bool
    {
        if ($a === '' || $b === '') return $a === $b;
        $normalize = static function (string $value): string {
            if (!preg_match('/^\d+(?:\.\d+)?$/D', $value)) return 'invalid:' . $value;
            $parts = explode('.', $value, 2);
            $whole = ltrim($parts[0], '0');
            $decimal = rtrim($parts[1] ?? '', '0');
            return ($whole === '' ? '0' : $whole) . '.' . $decimal;
        };
        return $normalize($a) === $normalize($b);
    }
}
