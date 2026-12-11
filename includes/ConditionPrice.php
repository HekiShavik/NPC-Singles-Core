<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/** A regular price belongs to the stock-bearing product. Empty and zero
 * have distinct meanings; never infer or copy another condition's price.
 */
final class ConditionPrice
{
    /** Strict unsigned decimal, canonicalized without float conversion. */
    public static function normalize(string $price): string
    {
        if ($price === '') return '';
        if (!preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $price) || strlen($price) > 32) {
            throw new \InvalidArgumentException('Ugyldig pris.');
        }
        $parts = explode('.', $price, 2);
        $whole = ltrim($parts[0], '0');
        $fraction = rtrim($parts[1] ?? '', '0');
        return ($whole === '' ? '0' : $whole) . ($fraction === '' ? '' : '.' . $fraction);
    }

    private static function lessThan(string $a, string $b): bool
    {
        [$aw,$af] = array_pad(explode('.', $a, 2), 2, '');
        [$bw,$bf] = array_pad(explode('.', $b, 2), 2, '');
        if (strlen($aw) !== strlen($bw)) return strlen($aw) < strlen($bw);
        $order = strcmp($aw,$bw);
        if ($order !== 0) return $order < 0;
        $length = max(strlen($af),strlen($bf));
        return strcmp(str_pad($af,$length,'0'),str_pad($bf,$length,'0')) < 0;
    }

    /** Validate without writing. Retain an existing sale and its schedule,
     * but reject a regular price that would invalidate that sale.
     */
    public static function assertChange(\WC_Product $product, string $expected, string $price): string
    {
        $price = self::normalize($price);
        if (self::normalize((string)$product->get_regular_price('edit')) !== self::normalize($expected)) {
            throw new \DomainException('Standens pris er ændret.');
        }
        $sale = self::normalize((string)$product->get_sale_price('edit'));
        if ($sale !== '' && ($price === '' || !self::lessThan($sale,$price))) {
            throw new \DomainException('Normalprisen skal være større end den eksisterende tilbudspris.');
        }
        return $price;
    }

    /** Prepare a WooCommerce CRUD update; caller saves in its transaction. */
    public static function apply(\WC_Product $product, string $expected, string $price): void
    {
        $price = self::assertChange($product,$expected,$price);
        $product->set_regular_price($price);
        $product->set_price($product->is_on_sale('edit') ? $product->get_sale_price('edit') : $price);
    }
}
