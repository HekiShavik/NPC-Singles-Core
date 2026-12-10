<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/**
 * Explicit provisioning of the global WooCommerce condition attribute.
 * No hooks: call from an authorized setup/migration action after Woo init.
 */
final class ConditionAttribute
{
    private function __construct() {}

    /**
     * WooCommerce registers attribute taxonomies on init. Creating a new
     * attribute may therefore require a second request before terms can be
     * inserted. Never register a competing taxonomy manually.
     *
     * @return array{id:int,ready:bool,terms:array<string,int>}
     */
    public static function provision(): array
    {
        $id = (int)wc_attribute_taxonomy_id_by_name(Condition::TAXONOMY);
        if (!$id) {
            if (taxonomy_exists(Condition::TAXONOMY)) {
                throw new \DomainException('pa_condition findes allerede uden en global WooCommerce-attribut.');
            }
            $result = wc_create_attribute(Condition::attributeDefinition());
            if (is_wp_error($result) || (int)$result <= 0) {
                throw new \RuntimeException('Standattributten kunne ikke oprettes: ' . (is_wp_error($result) ? $result->get_error_message() : 'Intet attribut-ID.'));
            }
            $id = (int)$result;
        }
        self::validateDefinition($id);

        if (!taxonomy_exists(Condition::TAXONOMY)) {
            return ['id' => $id, 'ready' => false, 'terms' => []];
        }

        // Check for conflicting existing term names before writing anything.
        self::existingTerms();
        foreach (Condition::labels() as $slug => $label) {
            $term = get_term_by('slug', $slug, Condition::TAXONOMY);
            if (!$term) {
                $result = wp_insert_term($label, Condition::TAXONOMY, ['slug' => $slug]);
                if (is_wp_error($result)) {
                    throw new \RuntimeException('Standen kunne ikke oprettes: ' . $result->get_error_message());
                }
            }
        }

        // Verify exact slugs before using term IDs. WP may suffix a slug on conflict.
        $terms = self::termIds();
        foreach (array_values($terms) as $position => $termId) {
            if ((string)get_term_meta($termId, 'order', true) !== (string)$position) {
                wc_set_term_order($termId, $position, Condition::TAXONOMY);
            }
        }
        return ['id' => $id, 'ready' => true, 'terms' => $terms];
    }

    /** @return array<string,int> exact six provisioned terms, best first */
    public static function termIds(): array
    {
        $id = (int)wc_attribute_taxonomy_id_by_name(Condition::TAXONOMY);
        self::validateDefinition($id);
        if (!taxonomy_exists(Condition::TAXONOMY)) {
            throw new \DomainException('Standattributten er ikke registreret endnu. Fortsæt i en ny request.');
        }
        $existing = self::existingTerms();
        $terms = [];
        foreach (Condition::labels() as $slug => $label) {
            if (!isset($existing[$slug])) {
                throw new \DomainException('Standattributten mangler termen ' . $slug . '.');
            }
            $terms[$slug] = $existing[$slug];
        }
        return $terms;
    }

    private static function validateDefinition(int $id): void
    {
        $definition = $id > 0 ? wc_get_attribute($id) : null;
        if (!$definition || $definition->slug !== Condition::TAXONOMY
            || $definition->type !== 'select' || $definition->order_by !== 'menu_order'
            || $definition->has_archives || $definition->name !== Condition::attributeDefinition()['name']) {
            throw new \DomainException('Den globale standattribut mangler eller har en afvigende definition.');
        }
    }

    /** @return array<string,int> existing exact terms; reject unrelated values */
    private static function existingTerms(): array
    {
        $found = get_terms(['taxonomy' => Condition::TAXONOMY, 'hide_empty' => false]);
        if (is_wp_error($found)) {
            throw new \RuntimeException($found->get_error_message());
        }
        $terms = [];
        foreach ($found as $term) {
            $slug = (string)$term->slug;
            if (!Condition::isSlug($slug) || Condition::label($slug) !== $term->name || isset($terms[$slug])) {
                throw new \DomainException('Standattributten indeholder en afvigende term: ' . $slug);
            }
            $terms[$slug] = (int)$term->term_id;
        }
        return $terms;
    }
}
