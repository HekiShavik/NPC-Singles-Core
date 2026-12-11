<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/**
 * Read-only plan for reclassifying the net positive stock recorded by a
 * normal NM transaction (historical or explicit). No writes.
 */
final class ConditionReclassificationPlan
{
    /**
     * Resolve receives the original line and returns current source/target
     * stock product IDs, quantities and an observed later-movement flag.
     * A missing target variation has a null ID and zero stock.
     */
    public static function build(array $tx, array $lines, string $target, callable $resolve, bool $alreadyCorrected = false): array
    {
        $target = Condition::normalize($target);
        if ($target === null || $target === Condition::DEFAULT) {
            throw new \InvalidArgumentException('Vælg en anden gyldig stand end NM.');
        }
        if (($tx['type'] ?? '') !== 'normal' || !empty($tx['rolled_back_at']) || $alreadyCorrected) {
            throw new \DomainException('Transaktionen kan ikke omklassificeres.');
        }
        $groups = [];
        $conflicts = [];
        foreach ($lines as $line) {
            $id = (int)($line['product_id'] ?? 0);
            $lineId = (int)($line['id'] ?? 0);
            $before = self::quantity($line['qty_before'] ?? null);
            $after = self::quantity($line['qty_after'] ?? null);
            $action = $line['action'] ?? '';
            try {
                $identity = HistoryStockReference::identity($line);
                if ($identity['condition'] !== Condition::DEFAULT) {
                    $conflicts[] = ['line_id'=>$lineId,'product_id'=>$id,'issue'=>'NON_NM_HISTORY_LINE'];
                    continue;
                }
            } catch (\DomainException $e) {
                $conflicts[] = ['line_id'=>$lineId,'product_id'=>$id,'issue'=>'INVALID_HISTORY_IDENTITY'];
                continue;
            }
            if ($id <= 0 || $lineId <= 0 || $before === null || $after === null ||
                !in_array($action, ['created_product','stock_changed'], true) ||
                $after < $before || !isset($line['delta_qty']) ||
                (string)($after - $before) !== (string)$line['delta_qty'] ||
                ($action === 'created_product' && $before !== 0)) {
                $conflicts[] = ['line_id'=>$lineId,'product_id'=>$id,'issue'=>'UNSUPPORTED_HISTORY_LINE'];
                continue;
            }

            // Do not infer identity from display names or SKU. Any gap or
            // disagreement in multiple lines for one product blocks the plan.
            if (isset($groups[$id])) {
                $group = &$groups[$id];
                if ($group['after'] !== $before ||
                    $group['line']['card_id'] !== $line['card_id'] ||
                    $group['line']['finish'] !== $line['finish'] ||
                    $group['line']['lang'] !== $line['lang'] ||
                    $group['parent_id'] !== $identity['parent_id'] ||
                    $action === 'created_product') {
                    $conflicts[] = ['line_id'=>$lineId,'product_id'=>$id,'issue'=>'INCONSISTENT_HISTORY_LINES'];
                }
                $group['after'] = $after;
                $group['line_ids'][] = $lineId;
                unset($group);
            } else {
                $groups[$id] = ['line'=>$line,'parent_id'=>$identity['parent_id'],'before'=>$before,'after'=>$after,'line_ids'=>[$lineId]];
            }
        }

        $moves = [];
        $warnings = [];
        $total = 0;
        $seenSources = [];
        foreach ($groups as $id=>$group) {
            $parentId = $group['parent_id'];
            $qty = $group['after'] - $group['before'];
            if ($qty <= 0) continue;
            try {
                $current = $resolve($group['line'], $target);
                $sourceId = (int)($current['source_id'] ?? 0);
                $targetId = $current['target_id'] ?? null;
                $sourceStock = self::quantity($current['source_stock'] ?? null);
                $targetStock = self::quantity($current['target_stock'] ?? null);
                if ($sourceId <= 0 || $sourceId === $parentId ||
                    ($id !== $parentId && $sourceId !== $id) ||
                    isset($seenSources[$sourceId]) ||
                    ($targetId !== null && ((int)$targetId <= 0 || (int)$targetId === $sourceId || (int)$targetId === $parentId)) ||
                    $sourceStock === null || $targetStock === null ||
                    ($targetId === null && $targetStock !== 0) ||
                    $targetStock > PHP_INT_MAX - $qty || $total > PHP_INT_MAX - $qty) {
                    throw new \DomainException('Ugyldig variant- eller lagerreference.');
                }
                $seenSources[$sourceId] = true;
                if ($sourceStock < $qty) {
                    $conflicts[] = ['product_id'=>$id,'issue'=>'INSUFFICIENT_NM_STOCK','required'=>$qty,'available'=>$sourceStock];
                    continue;
                }
                if (!empty($current['later_history']) || $sourceStock !== $group['after']) {
                    $warnings[] = ['product_id'=>$id,'issue'=>'LATER_STOCK_MOVEMENT_OR_MISMATCH'];
                }
                $moves[] = [
                    'parent_id'=>$parentId,
                    'card_id'=>(string)$group['line']['card_id'],
                    'finish'=>(string)$group['line']['finish'],
                    'language'=>(string)$group['line']['lang'],
                    'line_ids'=>$group['line_ids'],
                    'quantity'=>$qty,
                    'source_id'=>$sourceId,
                    'source_before'=>$sourceStock,
                    'source_after'=>$sourceStock-$qty,
                    'target_id'=>$targetId === null ? null : (int)$targetId,
                    'target_before'=>$targetStock,
                    'target_after'=>$targetStock+$qty,
                ];
                $total += $qty;
            } catch (\Throwable $e) {
                $conflicts[] = ['product_id'=>$id,'issue'=>'REFERENCE_ERROR','message'=>$e->getMessage()];
            }
        }
        if (!$moves && !$conflicts) $conflicts[] = ['issue'=>'NO_POSITIVE_STOCK_LINES'];

        return [
            'transaction_id'=>(int)$tx['id'],
            'source_condition'=>Condition::DEFAULT,
            'target_condition'=>$target,
            'quantity'=>$total,
            'moves'=>$moves,
            'warnings'=>$warnings,
            'conflicts'=>$conflicts,
            'eligible'=>!$conflicts,
            'requires_confirmation'=>(bool)$warnings,
        ];
    }

    private static function quantity($value): ?int
    {
        if (!is_int($value) && (!is_string($value) || !preg_match('/^(0|[1-9][0-9]*)$/D', $value))) return null;
        $int = (int)$value;
        return $int >= 0 && (string)$int === (string)$value ? $int : null;
    }
}
