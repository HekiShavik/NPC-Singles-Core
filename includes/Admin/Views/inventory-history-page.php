<?php if (!defined('ABSPATH')) exit; ?>
<?php
$historySlug = (string)$config['history_slug'];
$cssPrefix = (string)$config['css_prefix'];
$title = (string)$config['history_page_title'];
$rollbackAction = (string)$config['rollback_action'];
$noncePrefix = (string)$config['rollback_nonce_prefix'];
$finishLabelCallback = $config['finish_label'] ?? null;

$historyBaseUrl = $config['history_base_url'] ?? null;
$baseUrl = is_callable($historyBaseUrl)
    ? (string)$historyBaseUrl()
    : admin_url('edit.php?post_type=product&page=' . rawurlencode($historySlug));
$currentUrlArgs = [
    'setId' => $set_id,
    'perPage' => $per_page,
];

$formatDelta = static function (int $n): string {
    return $n > 0 ? '+' . $n : (string)$n;
};

$actionLabel = static function (string $action): string {
    $labels = [
        'created_product' => 'Oprettet',
        'stock_changed' => 'Lager',
        'deleted_product' => 'Slettet',
        'condition_stock_out' => 'Standændring (fra)',
        'condition_stock_in' => 'Standændring (til)',
        'rollback_created_product' => 'Rollback oprettelse',
        'rollback_stock_changed' => 'Rollback lager',
        'rollback_deleted_product' => 'Rollback sletning',
    ];
    return $labels[$action] ?? ($action !== '' ? $action : 'Ændring');
};

$finishLabel = static function (string $finish) use ($finishLabelCallback): string {
    if (is_callable($finishLabelCallback)) {
        return (string)$finishLabelCallback($finish);
    }
    return $finish;
};

$lineTitle = static function (array $line): string {
    $number = trim((string)($line['card_number'] ?? ''));
    $name = trim((string)($line['card_name'] ?? ''));
    $cardId = trim((string)($line['card_id'] ?? ''));
    $left = trim(($number !== '' ? $number . ' ' : '') . ($name !== '' ? $name : $cardId));
    return $left !== '' ? $left : 'Ukendt kort';
};
?>

<div class="wrap <?php echo esc_attr($cssPrefix); ?>-wrap <?php echo esc_attr($cssPrefix); ?>-history-page">
    <h1><?php echo esc_html($title); ?></h1>

    <?php if ($notice !== ''): ?>
        <div class="notice notice-<?php echo $notice_type === 'error' ? 'error' : 'success'; ?> is-dismissible">
            <p><?php echo esc_html($notice); ?></p>
        </div>
    <?php endif; ?>

    <div class="<?php echo esc_attr($cssPrefix); ?>-card <?php echo esc_attr($cssPrefix); ?>-history-page__filters">
        <form method="get" action="<?php echo esc_url(admin_url('edit.php')); ?>">
            <?php
            $baseQuery = wp_parse_url($baseUrl, PHP_URL_QUERY);
            $baseArgs = [];
            if (is_string($baseQuery)) {
                parse_str($baseQuery, $baseArgs);
            }
            foreach ($baseArgs as $key => $value):
                if (!is_scalar($value)) continue;
            ?>
                <input type="hidden" name="<?php echo esc_attr((string)$key); ?>" value="<?php echo esc_attr((string)$value); ?>">
            <?php endforeach; ?>

            <label for="<?php echo esc_attr($cssPrefix); ?>_history_set"><strong>Sæt</strong></label>
            <select id="<?php echo esc_attr($cssPrefix); ?>_history_set" name="setId">
                <option value="">Alle sæt</option>
                <?php foreach ($sets as $set): ?>
                    <?php
                    $sid = (string)($set['set_id'] ?? '');
                    $sname = (string)($set['set_name'] ?? '');
                    $count = (int)($set['transaction_count'] ?? 0);
                    $label = trim($sname !== '' ? $sname : $sid);
                    if ($label === '') $label = $sid;
                    ?>
                    <option value="<?php echo esc_attr($sid); ?>" <?php selected($set_id, $sid); ?>>
                        <?php echo esc_html($label . ' (' . $count . ')'); ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <label for="<?php echo esc_attr($cssPrefix); ?>_history_per_page"><strong>Pr. side</strong></label>
            <select id="<?php echo esc_attr($cssPrefix); ?>_history_per_page" name="perPage">
                <?php foreach ([10, 20, 50, 100] as $n): ?>
                    <option value="<?php echo (int)$n; ?>" <?php selected($per_page, $n); ?>><?php echo (int)$n; ?></option>
                <?php endforeach; ?>
            </select>

            <button class="button button-primary" type="submit">Filtrér</button>
            <a class="button" href="<?php echo esc_url($baseUrl); ?>">Nulstil</a>
        </form>
    </div>

    <?php if ($conditionError !== ''): ?>
        <div class="notice notice-error"><p><?php echo esc_html($conditionError); ?></p></div>
    <?php endif; ?>
    <?php if ($conditionPlan !== null): ?>
        <div class="<?php echo esc_attr($cssPrefix); ?>-card">
            <h2><?php echo esc_html($conditionTarget === 'reverse' ? 'Fortryd standændring #' . $conditionTx : 'Standændring af #' . $conditionTx . ' til ' . strtoupper($conditionTarget)); ?></h2>
            <p>Forhåndsvisning – ingen ændringer er gemt. Pris og samlet lager ændres ikke.</p>
            <?php if (!empty($conditionPlan['conflicts'])): ?>
                <div class="notice notice-error inline"><p><strong>Standændringen kan ikke udføres.</strong></p>
                    <?php
                    $issues = [
                        'NON_NM_HISTORY_LINE'=>'Historiklinjen er ikke NM.',
                        'INVALID_HISTORY_IDENTITY'=>'Historiklinjen har en ugyldig identitet.',
                        'UNSUPPORTED_HISTORY_LINE'=>'Historiklinjen kan ikke omklassificeres.',
                        'INCONSISTENT_HISTORY_LINES'=>'Historiklinjerne er ikke sammenhængende.',
                        'INSUFFICIENT_NM_STOCK'=>'Der er ikke nok NM-kort tilbage.',
                        'REFERENCE_ERROR'=>'Variantreferencen kunne ikke læses.',
                        'NO_POSITIVE_STOCK_LINES'=>'Ingen positive lagerregistreringer.',
                    ];
                    foreach ($conditionPlan['conflicts'] as $conflict):
                    ?>
                        <p><?php echo esc_html(($issues[$conflict['issue']] ?? (string)$conflict['issue']) .
                            (isset($conflict['product_id']) ? ' Vare #' . (int)$conflict['product_id'] . '.' : '') .
                            (isset($conflict['message']) ? ' ' . $conflict['message'] : '') .
                            (isset($conflict['required'],$conflict['available']) ? ' Kræver ' . (int)$conflict['required'] . ', har ' . (int)$conflict['available'] . '.' : '')); ?></p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if (!empty($conditionPlan['moves'])): ?>
                <table class="widefat striped">
                    <?php if ($conditionTarget === 'reverse'): ?>
                        <thead><tr><th>Kort</th><th>Finish</th><th>Stand</th><th>Før</th><th>Efter</th></tr></thead>
                        <tbody>
                        <?php foreach ($conditionPlan['moves'] as $move): ?>
                            <tr><td><?php echo esc_html($lineTitle($move)); ?></td><td><?php echo esc_html($finishLabel($move['finish'])); ?></td>
                                <td><?php echo esc_html(strtoupper($move['condition'])); ?></td>
                                <td><?php echo (int)$move['before']; ?></td><td><?php echo (int)$move['after']; ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    <?php else: ?>
                        <thead><tr><th>Kort</th><th>Finish</th><th>Antal</th><th>NM før → efter</th><th><?php echo esc_html(strtoupper($conditionTarget)); ?> før → efter</th></tr></thead>
                        <tbody>
                        <?php foreach ($conditionPlan['moves'] as $move): ?>
                            <tr><td><?php echo esc_html($move['card_id'] . ' (' . $move['language'] . ')'); ?></td>
                                <td><?php echo esc_html($finishLabel($move['finish'])); ?></td><td><?php echo (int)$move['quantity']; ?></td>
                                <td><?php echo esc_html($move['source_before'] . ' → ' . $move['source_after']); ?></td>
                                <td><?php echo esc_html($move['target_before'] . ' → ' . $move['target_after'] . ($move['target_id'] === null ? ' (ny variant)' : '')); ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    <?php endif; ?>
                </table>
            <?php endif; ?>
            <?php if ($conditionTarget !== 'reverse'): ?>
                <p><strong><?php echo (int)$conditionPlan['quantity']; ?> kort flyttes i alt.</strong></p>
            <?php endif; ?>
            <?php if ($conditionTarget === 'reverse' || !empty($conditionPlan['eligible'])): ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr($conditionAction); ?>">
                    <input type="hidden" name="transactionId" value="<?php echo (int)$conditionTx; ?>">
                    <input type="hidden" name="target" value="<?php echo esc_attr($conditionTarget); ?>">
                    <input type="hidden" name="fingerprint" value="<?php echo esc_attr($conditionFingerprint); ?>">
                    <input type="hidden" name="setId" value="<?php echo esc_attr($set_id); ?>">
                    <input type="hidden" name="paged" value="<?php echo (int)$paged; ?>">
                    <input type="hidden" name="perPage" value="<?php echo (int)$per_page; ?>">
                    <?php wp_nonce_field($conditionNonce); ?>
                    <?php if (!empty($conditionPlan['requires_confirmation'])): ?>
                        <div class="notice notice-warning inline">
                            <p>Senere lagerbevægelser eller ændret lager er observeret på <?php echo count($conditionPlan['warnings']); ?> varer. Systemet kan ikke afgøre, hvilke fysiske kort der er tilbage.</p>
                            <p><label><input type="checkbox" name="confirmLater" value="1" required> Jeg har kontrolleret, at de registrerede kort stadig er på lager og har den valgte stand.</label></p>
                        </div>
                    <?php endif; ?>
                    <p><button class="button button-primary" type="submit"><?php echo esc_html($conditionTarget === 'reverse' ? 'Bekræft fortrydelse' : 'Bekræft standændring'); ?></button></p>
                </form>
            <?php endif; ?>
            <p><a class="button" href="<?php echo esc_url(add_query_arg($currentUrlArgs + ['paged'=>$paged],$baseUrl)); ?>">Tilbage uden ændringer</a></p>
        </div>
    <?php endif; ?>

    <div class="<?php echo esc_attr($cssPrefix); ?>-card">
        <div class="<?php echo esc_attr($cssPrefix); ?>-history-page__summary">
            <strong><?php echo esc_html((string)$total); ?></strong> transaktioner
            <?php if ($set_id !== ''): ?> for <code><?php echo esc_html($set_id); ?></code><?php endif; ?>
            · side <?php echo esc_html((string)$paged); ?> / <?php echo esc_html((string)$total_pages); ?>
        </div>

        <?php if (!$transactions): ?>
            <p class="<?php echo esc_attr($cssPrefix); ?>-muted">Ingen transaktioner matcher filteret.</p>
        <?php else: ?>
            <div class="<?php echo esc_attr($cssPrefix); ?>-history-page__list">
                <?php foreach ($transactions as $tx): ?>
                    <?php
                    $txId = (int)($tx['id'] ?? 0);
                    $isRollback = (string)($tx['type'] ?? '') === 'rollback';
                    $rolledBack = trim((string)($tx['rolled_back_at'] ?? '')) !== '';
                    $isConditionChange = (string)($tx['type'] ?? '') === 'condition_change';
                    $isConditionReversal = (string)($tx['type'] ?? '') === 'condition_reversal';
                    $conditionChangeId = (int)($tx['condition_change_id'] ?? 0);
                    $owner = (string)($tx['owner_display_name'] ?: ($tx['owner_user_login'] ?? 'Ukendt'));
                    $lines = (array)($tx['lines'] ?? []);
                    $txTitle = $isConditionReversal ? 'Fortrydelse #' . $txId . ' af standændring #' . (int)$tx['rollback_of']
                        : ($isConditionChange ? 'Standændring #' . $txId . ' af #' . (int)$tx['rollback_of']
                        : ($isRollback ? 'Rollback #' . $txId . (!empty($tx['rollback_of']) ? ' af #' . (int)$tx['rollback_of'] : '') : 'Transaktion #' . $txId));
                    ?>
                    <article class="<?php echo esc_attr($cssPrefix); ?>-history-page__tx" id="tx-<?php echo (int)$txId; ?>">
                        <div class="<?php echo esc_attr($cssPrefix); ?>-history-page__txhead">
                            <div>
                                <h2><?php echo esc_html($txTitle); ?></h2>
                                <p class="<?php echo esc_attr($cssPrefix); ?>-muted">
                                    <?php echo esc_html((string)($tx['set_name'] ?: $tx['set_id'])); ?>
                                    · ejer: <?php echo esc_html($owner); ?>
                                    · <?php echo esc_html((string)($tx['updated_at'] ?: $tx['created_at'])); ?>
                                    · netto <?php echo esc_html($formatDelta((int)($tx['delta_total'] ?? 0))); ?>
                                    · <?php echo esc_html((string)($tx['line_count'] ?? count($lines))); ?> linjer
                                </p>
                            </div>
                            <div class="<?php echo esc_attr($cssPrefix); ?>-history-page__txactions">
                                <?php if ($rolledBack): ?>
                                    <span class="<?php echo esc_attr($cssPrefix); ?>-status <?php echo esc_attr($cssPrefix); ?>-status--muted">Rullet tilbage</span>
                                <?php elseif ($isRollback): ?>
                                    <span class="<?php echo esc_attr($cssPrefix); ?>-status <?php echo esc_attr($cssPrefix); ?>-status--muted">Rollback</span>
                                <?php elseif ($isConditionReversal): ?>
                                    <span class="<?php echo esc_attr($cssPrefix); ?>-status <?php echo esc_attr($cssPrefix); ?>-status--muted">Fortrydelse</span>
                                <?php elseif ($isConditionChange): ?>
                                    <span class="<?php echo esc_attr($cssPrefix); ?>-status">Standændring</span>
                                    <?php if ($conditionEnabled): ?>
                                        <a class="button button-secondary" href="<?php echo esc_url(add_query_arg($currentUrlArgs + ['paged'=>$paged,'conditionTx'=>$txId,'conditionTarget'=>'reverse'],$baseUrl)); ?>">Fortryd standændring</a>
                                    <?php endif; ?>
                                <?php elseif ($conditionChangeId): ?>
                                    <span class="<?php echo esc_attr($cssPrefix); ?>-status">Omklassificeret (#<?php echo (int)$conditionChangeId; ?>)</span>
                                <?php else: ?>
                                    <span class="<?php echo esc_attr($cssPrefix); ?>-status">Aktiv</span>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Rul transaktion #<?php echo (int)$txId; ?> tilbage?\n\nRollback kører kun hvis lageret stadig matcher transaktionens slutværdier.');">
                                        <input type="hidden" name="action" value="<?php echo esc_attr($rollbackAction); ?>">
                                        <input type="hidden" name="transactionId" value="<?php echo (int)$txId; ?>">
                                        <input type="hidden" name="setId" value="<?php echo esc_attr($set_id); ?>">
                                        <input type="hidden" name="paged" value="<?php echo (int)$paged; ?>">
                                        <input type="hidden" name="perPage" value="<?php echo (int)$per_page; ?>">
                                        <?php wp_nonce_field($noncePrefix . $txId); ?>
                                        <button type="submit" class="button button-secondary">Rollback</button>
                                    </form>
                                    <?php if ($conditionEnabled && ($tx['type'] ?? '') === 'normal'): ?>
                                        <form method="get" action="<?php echo esc_url(admin_url('edit.php')); ?>">
                                            <?php foreach ($baseArgs as $arg=>$value): if (!is_scalar($value)) continue; ?>
                                                <input type="hidden" name="<?php echo esc_attr((string)$arg); ?>" value="<?php echo esc_attr((string)$value); ?>">
                                            <?php endforeach; ?>
                                            <input type="hidden" name="conditionTx" value="<?php echo (int)$txId; ?>">
                                            <input type="hidden" name="setId" value="<?php echo esc_attr($set_id); ?>">
                                            <input type="hidden" name="paged" value="<?php echo (int)$paged; ?>">
                                            <input type="hidden" name="perPage" value="<?php echo (int)$per_page; ?>">
                                            <label class="screen-reader-text" for="nps-condition-<?php echo (int)$txId; ?>">Ny stand</label>
                                            <select id="nps-condition-<?php echo (int)$txId; ?>" name="conditionTarget" required>
                                                <option value="">Vælg ny stand</option>
                                                <?php foreach (\NPS\Core\Condition::labels() as $slug=>$label): if ($slug === 'nm') continue; ?>
                                                    <option value="<?php echo esc_attr($slug); ?>"><?php echo esc_html(strtoupper($slug) . ' – ' . $label); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <button type="submit" class="button button-secondary">Vis standændring</button>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </div>
                        </div>

                        <details class="<?php echo esc_attr($cssPrefix); ?>-history-page__details" <?php echo count($transactions) === 1 ? 'open' : ''; ?>>
                            <summary>Vis <?php echo esc_html((string)count($lines)); ?> linjer</summary>
                            <table class="widefat striped <?php echo esc_attr($cssPrefix); ?>-history-page__linetable">
                                <thead><tr><th>Kort</th><th>Finish</th><th>Stand</th><th>Handling</th><th class="<?php echo esc_attr($cssPrefix); ?>-history-page__num">Før</th><th class="<?php echo esc_attr($cssPrefix); ?>-history-page__num">Efter</th><th class="<?php echo esc_attr($cssPrefix); ?>-history-page__num">Netto</th></tr></thead>
                                <tbody>
                                    <?php foreach ($lines as $line): ?>
                                        <tr>
                                            <td><strong><?php echo esc_html($lineTitle($line)); ?></strong><?php if (!empty($line['card_id'])): ?><br><code><?php echo esc_html((string)$line['card_id']); ?></code><?php endif; ?></td>
                                            <td><?php echo esc_html($finishLabel((string)($line['finish'] ?? ''))); ?></td>
                                            <td><?php echo esc_html(!empty($line['condition']) ? strtoupper((string)$line['condition']) : '—'); ?></td>
                                            <td><?php echo esc_html($actionLabel((string)($line['action'] ?? ''))); ?></td>
                                            <td class="<?php echo esc_attr($cssPrefix); ?>-history-page__num"><?php echo esc_html((string)(int)($line['qty_before'] ?? 0)); ?></td>
                                            <td class="<?php echo esc_attr($cssPrefix); ?>-history-page__num"><?php echo esc_html((string)(int)($line['qty_after'] ?? 0)); ?></td>
                                            <td class="<?php echo esc_attr($cssPrefix); ?>-history-page__num"><?php echo esc_html($formatDelta((int)($line['delta_qty'] ?? 0))); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </details>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($total_pages > 1): ?>
            <div class="tablenav bottom <?php echo esc_attr($cssPrefix); ?>-history-page__pagination"><div class="tablenav-pages">
                <?php
                $prevUrl = add_query_arg($currentUrlArgs + ['paged' => max(1, $paged - 1)], $baseUrl);
                $nextUrl = add_query_arg($currentUrlArgs + ['paged' => min($total_pages, $paged + 1)], $baseUrl);
                ?>
                <span class="pagination-links">
                    <?php if ($paged > 1): ?><a class="button" href="<?php echo esc_url($prevUrl); ?>">‹ Forrige</a><?php else: ?><span class="button disabled">‹ Forrige</span><?php endif; ?>
                    <span class="paging-input"><?php echo esc_html((string)$paged); ?> af <?php echo esc_html((string)$total_pages); ?></span>
                    <?php if ($paged < $total_pages): ?><a class="button" href="<?php echo esc_url($nextUrl); ?>">Næste ›</a><?php else: ?><span class="button disabled">Næste ›</span><?php endif; ?>
                </span>
            </div></div>
        <?php endif; ?>
    </div>
</div>
