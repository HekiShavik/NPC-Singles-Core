<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/** Deployment gate only; not a second product model. Keep disabled until
 * migration, remaining writers and storefront are ready. No UI can enable it.
 */
final class ConditionRuntime
{
    public static function enabled(): bool
    {
        return defined('NPS_CONDITION_ADMIN_WRITES') && NPS_CONDITION_ADMIN_WRITES === true;
    }

    public static function assertAdmin(): void
    {
        if (!self::enabled()) throw new \LogicException('Standregistrering er endnu ikke aktiveret.');
        if (!current_user_can('manage_woocommerce')) throw new \DomainException('Ingen adgang til standregistrering.');
        // Shared external object caches and their rollback semantics have not
        // been verified. Local request cache invalidation is supported.
        if (wp_using_ext_object_cache()) throw new \DomainException('Ekstern objektcache understøttes endnu ikke ved standregistrering.');
    }

    public static function assertCanEdit(string $gameId, int $parentId, ?int $variationId): void
    {
        self::assertAdmin();
        if (!current_user_can('edit_post',$parentId) ||
            ($variationId !== null && !current_user_can('edit_post',$variationId))) {
            throw new \DomainException('Ingen adgang til at redigere varen.');
        }
        $provider = Registry::instance()->get($gameId);
        if (!$provider) throw new \DomainException('Ukendt spil.');
        $games = get_post_meta($parentId,Meta::GAME,false);
        if ($games) {
            if ($games !== [$gameId]) throw new \DomainException('Varen tilhører ikke det valgte spil.');
        } else {
            // Legacy metadata must identify exactly one registered provider.
            $owners = [];
            foreach (Registry::instance()->all() as $candidate) {
                $key = (string)($candidate->metaKeys()['card_id'] ?? '');
                if ($key === '' || $key === Meta::CARD_ID) continue;
                $values = get_post_meta($parentId,$key,false);
                if (count($values) === 1 && is_scalar($values[0]) && trim((string)$values[0]) !== '') {
                    $owners[] = $candidate->id();
                }
            }
            if ($owners !== [$gameId]) throw new \DomainException('Varens spilidentitet er ikke entydig.');
        }
    }

    /** Targeted local cache invalidation, including newly created variation IDs.
     * Never flush a site's shared object cache during an admin request.
     */
    public static function invalidateProducts(array $ids): void
    {
        foreach (array_unique($ids) as $id) {
            if ((int)$id <= 0) continue;
            clean_post_cache((int)$id);
            wp_cache_delete((int)$id,'post_meta');
            if (class_exists('\WC_Cache_Helper')) {
                \WC_Cache_Helper::invalidate_cache_group('product_' . (int)$id);
            }
            wc_delete_product_transients((int)$id);
        }
    }
}
