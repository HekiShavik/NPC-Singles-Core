<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

class InventoryHistory
{
    public const DB_VERSION = '1.0.0';

    private string $transactionsTable;
    private string $linesTable;
    private string $dbPrefix;
    private string $optionKey;
    private array $metaKeys;
    private string $stockMeta = '_stock';

    public function __construct(string $dbPrefix, string $optionKey, array $metaKeys)
    {
        global $wpdb;
        $this->dbPrefix = trim($dbPrefix, '_');
        $this->optionKey = $optionKey;
        $this->metaKeys = $metaKeys;
        $this->transactionsTable = $wpdb->prefix . $this->dbPrefix . '_inventory_transactions';
        $this->linesTable = $wpdb->prefix . $this->dbPrefix . '_inventory_transaction_lines';
        $this->maybeInstall();
    }

    public static function installFor(string $dbPrefix, string $optionKey): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $dbPrefix = trim($dbPrefix, '_');
        $transactionsTable = $wpdb->prefix . $dbPrefix . '_inventory_transactions';
        $linesTable = $wpdb->prefix . $dbPrefix . '_inventory_transaction_lines';
        $charset = $wpdb->get_charset_collate();

        $sqlTransactions = "CREATE TABLE {$transactionsTable} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            type varchar(32) NOT NULL DEFAULT 'normal',
            rollback_of bigint(20) unsigned DEFAULT NULL,
            set_id varchar(64) NOT NULL DEFAULT '',
            set_name text NULL,
            lang varchar(16) NOT NULL DEFAULT '',
            owner_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            owner_user_login varchar(191) NOT NULL DEFAULT '',
            owner_display_name varchar(191) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            rolled_back_at datetime DEFAULT NULL,
            rolled_back_by_user_id bigint(20) unsigned DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY owner_user_updated (owner_user_id, updated_at),
            KEY set_id_updated (set_id, updated_at),
            KEY rollback_of (rollback_of),
            KEY type_updated (type, updated_at)
        ) {$charset};";

        $sqlLines = "CREATE TABLE {$linesTable} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            transaction_id bigint(20) unsigned NOT NULL,
            product_id bigint(20) unsigned NOT NULL DEFAULT 0,
            card_id varchar(191) NOT NULL DEFAULT '',
            card_number varchar(64) NOT NULL DEFAULT '',
            card_name text NULL,
            finish varchar(64) NOT NULL DEFAULT '',
            lang varchar(16) NOT NULL DEFAULT '',
            action varchar(64) NOT NULL DEFAULT '',
            qty_before int(11) NOT NULL DEFAULT 0,
            qty_after int(11) NOT NULL DEFAULT 0,
            delta_qty int(11) NOT NULL DEFAULT 0,
            meta_json longtext NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY transaction_id (transaction_id),
            KEY product_id (product_id),
            KEY card_lookup (card_id, finish, lang)
        ) {$charset};";

        dbDelta($sqlTransactions);
        dbDelta($sqlLines);
        update_option($optionKey, self::DB_VERSION, false);
    }

    private function maybeInstall(): void
    {
        if ((string)get_option($this->optionKey, '') !== self::DB_VERSION) {
            self::installFor($this->dbPrefix, $this->optionKey);
        }
    }

    private function meta(string $logicalName, string $fallback = ''): string
    {
        return (string)($this->metaKeys[$logicalName] ?? $fallback);
    }

    /** History tables are installed before a write scope begins. */
    public function writeTables(): array
    {
        return [$this->transactionsTable,$this->linesTable];
    }

    public function recordCreatedProduct(
        string $setId,
        array $setInfo,
        int $productId,
        string $cardId,
        string $cardNumber,
        string $cardName,
        string $finish,
        string $lang,
        int $qtyBefore,
        int $qtyAfter,
        string $source = 'bulk_create'
    ): void {
        $this->appendNormalLine(
            $setId,
            (string)($setInfo['name'] ?? ''),
            strtoupper($lang),
            [
                'product_id' => $productId,
                'card_id' => $cardId,
                'card_number' => $cardNumber,
                'card_name' => $cardName,
                'finish' => $finish,
                'lang' => strtoupper($lang),
                'action' => 'created_product',
                'qty_before' => max(0, $qtyBefore),
                'qty_after' => max(0, $qtyAfter),
                'meta' => [
                    'source' => $source,
                    'set' => $this->cleanSetInfo($setInfo + ['id' => $setId]),
                ],
            ]
        );
    }

    /**
     * Record the first explicitly identified stand of a new parent.
     * Caller owns the transaction. No legacy parent-ID marker is created.
     */
    public function recordCreatedConditionProduct(int $parentId, int $variationId, string $condition, string $setId, string $cardId, string $finish, string $lang, int $quantity): int
    {
        global $wpdb;
        $snap = $this->snapshotProduct($parentId);
        if (!$snap || $snap['set_id'] !== $setId || $quantity < 0 || $quantity > 2147483647) {
            throw new \DomainException('Ny vare matcher ikke lagerhistorikken.');
        }
        $this->assertHistoricalCardIdentity($parentId, ['card_id'=>$cardId,'finish'=>$finish,'lang'=>$lang]);
        $variant = HistoryStockReference::resolve([
            'product_id'=>$variationId,'meta_json'=>wp_json_encode(['parent_id'=>$parentId,'condition'=>$condition]),
        ]);
        if (!$variant instanceof \WC_Product_Variation || (string)$variant->get_stock_quantity('edit') !== (string)$quantity) {
            throw new \DomainException('Ny standvariant matcher ikke lagerhistorikken.');
        }
        $txId = $this->getOrCreateAppendableTransaction($setId,$snap['set_name'],$snap['lang']);
        if (!$txId || !$this->insertLine($txId, [
            'product_id'=>$variationId,'card_id'=>$cardId,'card_number'=>$snap['card_number'],
            'card_name'=>$snap['card_name'],'finish'=>$finish,'lang'=>$snap['lang'],
            'action'=>'created_product','qty_before'=>0,'qty_after'=>$quantity,
            'meta'=>['parent_id'=>$parentId,'condition'=>$condition,'source'=>'condition_create'],
        ])) throw new \RuntimeException('Ny vares lagerhistorik kunne ikke gemmes.');
        $this->touchTransaction($txId);
        if ($wpdb->last_error) throw new \RuntimeException('Lagerhistorikken kunne ikke opdateres.');
        return $txId;
    }

    public function recordStockChangeForProduct(int $productId, int $qtyBefore, int $qtyAfter, string $source = 'stock_change'): void
    {
        $qtyBefore = max(0, $qtyBefore);
        $qtyAfter = max(0, $qtyAfter);
        if ($qtyBefore === $qtyAfter) return;

        $snap = $this->snapshotProduct($productId);
        if (!$snap) return;

        $this->appendNormalLine(
            (string)$snap['set_id'],
            (string)$snap['set_name'],
            (string)$snap['lang'],
            [
                'product_id' => $productId,
                'card_id' => (string)$snap['card_id'],
                'card_number' => (string)$snap['card_number'],
                'card_name' => (string)$snap['card_name'],
                'finish' => (string)$snap['finish'],
                'lang' => (string)$snap['lang'],
                'action' => 'stock_changed',
                'qty_before' => $qtyBefore,
                'qty_after' => $qtyAfter,
                'meta' => [
                    'source' => $source,
                    'post_status' => (string)$snap['post_status'],
                ],
            ]
        );
    }

    public function recordDeletedProduct(int $productId, string $source = 'delete_product'): void
    {
        $snap = $this->snapshotProduct($productId);
        if (!$snap) return;

        $qtyBefore = max(0, (int)$snap['stock']);

        $this->appendNormalLine(
            (string)$snap['set_id'],
            (string)$snap['set_name'],
            (string)$snap['lang'],
            [
                'product_id' => $productId,
                'card_id' => (string)$snap['card_id'],
                'card_number' => (string)$snap['card_number'],
                'card_name' => (string)$snap['card_name'],
                'finish' => (string)$snap['finish'],
                'lang' => (string)$snap['lang'],
                'action' => 'deleted_product',
                'qty_before' => $qtyBefore,
                'qty_after' => 0,
                'meta' => [
                    'source' => $source,
                    'rollback_note' => 'Fysisk slettede produkter kan ikke genskabes automatisk i V1.',
                    'post_title' => (string)$snap['post_title'],
                    'post_status' => (string)$snap['post_status'],
                ],
            ]
        );
    }

    public function listTransactions(string $setId = '', int $limit = 20, int $offset = 0, int $lineLimit = 12): array
    {
        global $wpdb;

        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $lineLimit = max(0, $lineLimit);
        $setId = trim($setId);

        if ($setId !== '') {
            $transactions = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$this->transactionsTable} WHERE set_id = %s ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d",
                    $setId,
                    $limit,
                    $offset
                ),
                ARRAY_A
            );
        } else {
            $transactions = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$this->transactionsTable} ORDER BY updated_at DESC, id DESC LIMIT %d OFFSET %d",
                    $limit,
                    $offset
                ),
                ARRAY_A
            );
        }

        $out = [];
        foreach ((array)$transactions as $tx) {
            $id = (int)($tx['id'] ?? 0);
            if ($id <= 0) continue;

            $conditionChangeId = (string)($tx['type'] ?? '') === 'normal' ? $this->conditionChangeId($id) : 0;
            if ((string)($tx['type'] ?? 'normal') === 'normal' && empty($tx['rolled_back_at']) && !$conditionChangeId) {
                $this->compactTransactionLines($id);
            }

            $summary = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT COUNT(*) AS line_count, COALESCE(SUM(delta_qty), 0) AS delta_total FROM {$this->linesTable} WHERE transaction_id = %d",
                    $id
                ),
                ARRAY_A
            );

            if ((int)($summary['line_count'] ?? 0) <= 0) {
                continue;
            }

            if ($lineLimit > 0) {
                $lines = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT id, product_id, card_id, card_number, card_name, finish, lang, action, qty_before, qty_after, delta_qty, meta_json
                         FROM {$this->linesTable}
                         WHERE transaction_id = %d
                         ORDER BY id ASC
                         LIMIT %d",
                        $id,
                        $lineLimit
                    ),
                    ARRAY_A
                );
            } else {
                $lines = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT id, product_id, card_id, card_number, card_name, finish, lang, action, qty_before, qty_after, delta_qty, meta_json
                         FROM {$this->linesTable}
                         WHERE transaction_id = %d
                         ORDER BY id ASC",
                        $id
                    ),
                    ARRAY_A
                );
            }

            $out[] = [
                'id' => $id,
                'type' => (string)($tx['type'] ?? 'normal'),
                'rollback_of' => isset($tx['rollback_of']) ? (int)$tx['rollback_of'] : 0,
                'condition_change_id' => $conditionChangeId,
                'set_id' => (string)($tx['set_id'] ?? ''),
                'set_name' => (string)($tx['set_name'] ?? ''),
                'lang' => (string)($tx['lang'] ?? ''),
                'owner_user_id' => (int)($tx['owner_user_id'] ?? 0),
                'owner_user_login' => (string)($tx['owner_user_login'] ?? ''),
                'owner_display_name' => (string)($tx['owner_display_name'] ?? ''),
                'created_at' => (string)($tx['created_at'] ?? ''),
                'updated_at' => (string)($tx['updated_at'] ?? ''),
                'rolled_back_at' => (string)($tx['rolled_back_at'] ?? ''),
                'rolled_back_by_user_id' => isset($tx['rolled_back_by_user_id']) ? (int)$tx['rolled_back_by_user_id'] : 0,
                'line_count' => (int)($summary['line_count'] ?? 0),
                'delta_total' => (int)($summary['delta_total'] ?? 0),
                'lines' => array_map([$this, 'formatLineForOutput'], (array)$lines),
            ];
        }

        return $out;
    }

    public function countTransactions(string $setId = ''): int
    {
        global $wpdb;

        $setId = trim($setId);
        if ($setId !== '') {
            return (int)$wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$this->transactionsTable} WHERE set_id = %s",
                    $setId
                )
            );
        }

        return (int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->transactionsTable}");
    }

    public function listSetOptions(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT set_id, MAX(set_name) AS set_name, COUNT(*) AS transaction_count, MAX(updated_at) AS latest_at
             FROM {$this->transactionsTable}
             WHERE set_id <> ''
             GROUP BY set_id
             ORDER BY latest_at DESC, set_name ASC
             LIMIT 300",
            ARRAY_A
        );

        return array_map(static function (array $row): array {
            return [
                'set_id' => (string)($row['set_id'] ?? ''),
                'set_name' => (string)($row['set_name'] ?? ''),
                'transaction_count' => (int)($row['transaction_count'] ?? 0),
                'latest_at' => (string)($row['latest_at'] ?? ''),
            ];
        }, (array)$rows);
    }

    /**
     * Preview a legacy transaction's condition reclassification. Reads the
     * original stored lines without invoking the existing compaction routine.
     * No write path: a future executor must seal the original transaction,
     * revalidate the preview and move stock/history atomically.
     */
    public function previewConditionReclassification(int $transactionId, string $target): array
    {
        global $wpdb;
        if ($transactionId <= 0) throw new \InvalidArgumentException('Ugyldig transaktion.');
        $tx = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->transactionsTable} WHERE id = %d", $transactionId
        ), ARRAY_A);
        if ($wpdb->last_error || !$tx) throw new \RuntimeException('Transaktionen kunne ikke læses.');
        $lines = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->linesTable} WHERE transaction_id = %d ORDER BY id ASC", $transactionId
        ), ARRAY_A);
        if ($wpdb->last_error || !is_array($lines)) throw new \RuntimeException('Transaktionens linjer kunne ikke læses.');

        // Conservatively block a previously linked correction, even if it
        // was reversed, until explicit repeat/reversal semantics exist.
        $linked = $this->conditionChangeId($transactionId);

        return ConditionReclassificationPlan::build($tx, $lines, $target,
            function (array $line, string $slug) use ($wpdb, $tx, $transactionId): array {
                $identity = HistoryStockReference::identity($line);
                $id = $identity['parent_id'];
                $parent = ConditionProducts::parent($id);
                if (!$parent->is_type('variable') || (int)$parent->get_id() !== $id) {
                    throw new \DomainException('Produktet er ikke migreret til standvarianter.');
                }

                $this->assertHistoricalCardIdentity($id, $line);
                $source = HistoryStockReference::resolve($line);
                $destination = ConditionProducts::stockProduct($id, $slug);
                if (!$source instanceof \WC_Product_Variation ||
                    ($destination !== null && (!$destination instanceof \WC_Product_Variation || !$destination->get_manage_stock('edit')))) {
                    throw new \DomainException('Variantlageret kan ikke identificeres entydigt.');
                }

                // Any later recorded movement (including same-second
                // ambiguity) is a warning, not proof of specimen identity.
                // Direct/manual WooCommerce changes may not be in this history.
                $later = $wpdb->get_var($wpdb->prepare(
                    "SELECT l.id FROM {$this->linesTable} l
                     INNER JOIN {$this->transactionsTable} t ON t.id = l.transaction_id
                     WHERE l.product_id IN (%d, %d)
                       AND l.transaction_id <> %d
                       AND t.updated_at >= %s LIMIT 1",
                    $id, (int)$source->get_id(), $transactionId, (string)$tx['updated_at']
                ));
                if ($wpdb->last_error) throw new \RuntimeException('Senere lagerhistorik kunne ikke læses.');
                return [
                    'source_id'=>(int)$source->get_id(),
                    'source_stock'=>$source->get_stock_quantity('edit'),
                    'target_id'=>$destination ? (int)$destination->get_id() : null,
                    'target_stock'=>$destination ? $destination->get_stock_quantity('edit') : 0,
                    'later_history'=>$later !== null,
                ];
            }, $linked > 0
        );
    }

    /**
     * A linked correction permanently seals its original transaction.
     * Even a future reversal must leave the audit record immutable.
     */
    private function conditionChangeId(int $transactionId): int
    {
        global $wpdb;
        $id = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->transactionsTable} WHERE rollback_of = %d AND type = 'condition_change' ORDER BY id ASC LIMIT 1",
            $transactionId
        ));
        if ($wpdb->last_error) throw new \RuntimeException('Relaterede transaktioner kunne ikke læses.');
        return (int)$id;
    }

    /** Authenticated history preview. The target is a canonical stand or
     * the explicit reverse operation. No mutations are performed here. */
    public function previewConditionHistoryAction(string $gameId, int $transactionId, string $target): array
    {
        ConditionRuntime::assertAdmin();
        if ($target !== 'reverse' && (Condition::normalize($target) !== $target || $target === Condition::DEFAULT)) {
            throw new \InvalidArgumentException('Ugyldig standændring.');
        }
        $plan = $target === 'reverse'
            ? $this->previewConditionReversal($transactionId)
            : $this->previewConditionReclassification($transactionId,$target);
        $this->assertConditionHistoryPermissions($gameId,$plan,$target === 'reverse');
        return $plan;
    }

    public static function conditionHistoryFingerprint(array $plan): string
    {
        $json = wp_json_encode($plan,JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) throw new \RuntimeException('Standændringens plan kunne ikke læses.');
        return hash('sha256',$json);
    }

    /** The fingerprint binds the administrator's approval to exact stock,
     * variant IDs, history rows and warning state. Internal writer rechecks
     * the complete plan and permissions again inside the database lock. */
    public function applyConditionHistoryAction(string $gameId,int $transactionId,string $target,string $fingerprint,bool $confirmed = false): int
    {
        $preview = $this->previewConditionHistoryAction($gameId,$transactionId,$target);
        if (!hash_equals(self::conditionHistoryFingerprint($preview),$fingerprint)) {
            throw new \DomainException('Forhåndsvisningen er ændret. Hent en ny plan.');
        }
        return $target === 'reverse'
            ? $this->reverseConditionReclassificationInternal($transactionId,$preview,$gameId,null)
            : $this->applyConditionReclassificationInternal($transactionId,$target,$preview,$confirmed,$gameId,null);
    }

    private function assertConditionHistoryPermissions(string $gameId,array $plan,bool $reverse): void
    {
        ConditionRuntime::assertAdmin();
        foreach ($plan['moves'] as $move) {
            if ($reverse) {
                ConditionRuntime::assertCanEdit($gameId,$move['parent_id'],$move['product_id']);
                $this->assertHistoricalCardIdentity($move['parent_id'],[
                    'card_id'=>$move['card_id'],'finish'=>$move['finish'],'lang'=>$move['language'],
                ]);
            } else {
                ConditionRuntime::assertCanEdit($gameId,$move['parent_id'],$move['source_id']);
                ConditionRuntime::assertCanEdit($gameId,$move['parent_id'],$move['target_id']);
            }
        }
    }

    private function conditionWriteTables(?string $gameId): array
    {
        global $wpdb;
        $tables = $this->writeTables();
        if ($gameId !== null) {
            $tables[] = $wpdb->prefix . 'nps_set_status';
            $tables[] = $wpdb->prefix . 'nps_set_card_presence';
        }
        return $tables;
    }

    private function assertConditionHistoryReservations(array $plan,bool $reverse): void
    {
        $ids = [];
        foreach ($plan['moves'] as $move) {
            $ids[] = $move['parent_id'];
            if ($reverse) $ids[] = $move['product_id'];
            else {
                $ids[] = $move['source_id'];
                if ($move['target_id'] !== null) $ids[] = $move['target_id'];
            }
        }
        StockReservations::assertNone($ids);
    }

    /** Disposable integration entry; shares the production-gated writer. */
    public function applyConditionReclassificationForTest(
        int $transactionId,
        string $target,
        array $expectedPreview,
        bool $confirmLaterMovements = false,
        ?callable $afterFirstMove = null
    ): int {
        global $wpdb;
        if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local'
            || !defined('NPS_CONDITION_MIGRATION_TEST_ONLY') || NPS_CONDITION_MIGRATION_TEST_ONLY !== true) {
            throw new \LogicException('Standændring er endnu kun til isoleret integrationstest.');
        }
        return $this->applyConditionReclassificationInternal($transactionId,$target,$expectedPreview,$confirmLaterMovements,null,$afterFirstMove);
    }

    private function applyConditionReclassificationInternal(int $transactionId,string $target,array $expectedPreview,bool $confirmLaterMovements,?string $gameId,?callable $afterFirstMove): int
    {
        global $wpdb;
        $touched = [];
        try {
            return InventoryWriteScope::run($this->conditionWriteTables($gameId), function () use ($wpdb,$transactionId,$target,$expectedPreview,$confirmLaterMovements,$afterFirstMove,$gameId,&$touched): int {
                $preview = $this->previewConditionReclassification($transactionId, $target);
                if (!$preview['eligible'] || $preview !== $expectedPreview) {
                    throw new \DomainException('Standændringen er ikke længere identisk med den godkendte plan.');
                }
                if ($preview['requires_confirmation'] && !$confirmLaterMovements) {
                    throw new \DomainException('Senere lagerbevægelser skal bekræftes.');
                }
                if ($gameId !== null) {
                    $this->assertConditionHistoryPermissions($gameId,$preview,false);
                    $this->assertConditionHistoryReservations($preview,false);
                }
                $tx = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM {$this->transactionsTable} WHERE id = %d", $transactionId
                ), ARRAY_A);
                if ($wpdb->last_error || !$tx) throw new \RuntimeException('Transaktionen kunne ikke læses.');
                $correctionId = $this->createTransaction(
                    (string)$tx['set_id'], (string)$tx['set_name'], (string)$tx['lang'], 'condition_change', $transactionId
                );
                if (!$correctionId) throw new \RuntimeException('Kunne ikke oprette standændringens historik.');

                foreach ($preview['moves'] as $index => $move) {
                    $parentId = $move['parent_id'];
                    $touched[] = $parentId;
                    $source = ConditionProducts::stockProduct($parentId, Condition::DEFAULT);
                    $destination = ConditionProducts::stockProduct($parentId, $preview['target_condition']);
                    if (!$source instanceof \WC_Product_Variation || (int)$source->get_id() !== $move['source_id'] ||
                        (int)$source->get_stock_quantity('edit') !== $move['source_before'] ||
                        ($destination ? (int)$destination->get_id() : null) !== $move['target_id'] ||
                        ($destination ? (int)$destination->get_stock_quantity('edit') : 0) !== $move['target_before']) {
                        throw new \DomainException('Variantlageret er ændret.');
                    }
                    if (!$destination) {
                        $destination = ConditionVariationWriter::createCondition(
                            $parentId, $preview['target_condition']
                        );
                    }
                    if (!$destination instanceof \WC_Product_Variation ||
                        !$destination->get_manage_stock('edit') || !$source->get_manage_stock('edit') ||
                        $source->get_backorders('edit') !== 'no' || $destination->get_backorders('edit') !== 'no') {
                        throw new \DomainException('Standvarianten har en lageropsætning, som ikke understøttes.');
                    }
                    $touched[] = (int)$source->get_id();
                    $touched[] = (int)$destination->get_id();
                    if ($move['source_after'] > 2147483647 || $move['target_after'] > 2147483647 ||
                        $move['source_before'] > 2147483647 || $move['target_before'] > 2147483647) {
                        throw new \DomainException('Lagerantal overstiger historiktabellens grænse.');
                    }

                    foreach ([
                        [$source, $move['source_before'], $move['source_after'], Condition::DEFAULT, 'condition_stock_out'],
                        [$destination, $move['target_before'], $move['target_after'], $preview['target_condition'], 'condition_stock_in'],
                    ] as [$product, $before, $after, $condition, $action]) {
                        $product->set_stock_quantity($after);
                        $product->set_stock_status($after > 0 ? 'instock' : 'outofstock');
                        if ((int)$product->save() <= 0 || $wpdb->last_error) {
                            throw new \RuntimeException('Variantlageret kunne ikke gemmes.');
                        }
                        if (!$this->insertLine($correctionId, [
                            'product_id'=>(int)$product->get_id(),
                            'card_id'=>$move['card_id'],
                            'finish'=>$move['finish'],
                            'lang'=>$move['language'],
                            'action'=>$action,
                            'qty_before'=>$before,
                            'qty_after'=>$after,
                            'meta'=>[
                                'parent_id'=>$parentId,
                                'condition'=>$condition,
                                'original_transaction_id'=>$transactionId,
                                'original_line_ids'=>$move['line_ids'],
                            ],
                        ])) throw new \RuntimeException('Historiklinjen kunne ikke gemmes.');
                    }
                    \WC_Product_Variable::sync($parentId);
                    wc_delete_product_transients($parentId);
                    if ($index === 0 && $afterFirstMove !== null) $afterFirstMove();
                    if ($gameId === null) wp_cache_flush();
                    else ConditionRuntime::invalidateProducts([$parentId,$source->get_id(),$destination->get_id()]);
                    $freshSource = wc_get_product($source->get_id());
                    $freshTarget = wc_get_product($destination->get_id());
                    if (!$freshSource || !$freshTarget ||
                        (int)$freshSource->get_stock_quantity('edit') !== $move['source_after'] ||
                        (int)$freshTarget->get_stock_quantity('edit') !== $move['target_after']) {
                        throw new \RuntimeException('Verifikation af lagerflytning fejlede.');
                    }
                }

                $summary = $wpdb->get_row($wpdb->prepare(
                    "SELECT COUNT(*) AS line_count, COALESCE(SUM(delta_qty), 0) AS delta_total FROM {$this->linesTable} WHERE transaction_id = %d",
                    $correctionId
                ), ARRAY_A);
                if ($wpdb->last_error || !$summary || (int)$summary['line_count'] !== 2 * count($preview['moves'])
                    || (int)$summary['delta_total'] !== 0 || $this->conditionChangeId($transactionId) !== $correctionId) {
                    throw new \RuntimeException('Verifikation af standændringens historik fejlede.');
                }
                return $correctionId;
            });
        } catch (\Throwable $e) {
            if ($gameId === null) wp_cache_flush();
            else ConditionRuntime::invalidateProducts($touched);
            throw $e;
        }
    }

    /**
     * Preview an inverse of a completed stand correction. Never infer which
     * physical specimens remain. For now require the exact recorded stock
     * and no later observed history on any affected parent or variant.
     */
    public function previewConditionReversal(int $correctionId): array
    {
        global $wpdb;
        if ($correctionId <= 0) throw new \InvalidArgumentException('Ugyldig standændring.');
        $tx = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->transactionsTable} WHERE id = %d", $correctionId
        ), ARRAY_A);
        if ($wpdb->last_error || !$tx) throw new \RuntimeException('Standændringen kunne ikke læses.');
        $originalId = (int)($tx['rollback_of'] ?? 0);
        if ($tx['type'] !== 'condition_change' || !empty($tx['rolled_back_at'])
            || $originalId <= 0 || $this->conditionChangeId($originalId) !== $correctionId) {
            throw new \DomainException('Standændringen kan ikke fortrydes.');
        }
        $original = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->transactionsTable} WHERE id = %d", $originalId
        ), ARRAY_A);
        if ($wpdb->last_error || !$original || $original['type'] !== 'normal' || !empty($original['rolled_back_at'])) {
            throw new \DomainException('Den oprindelige transaktion kan ikke identificeres.');
        }
        $alreadyReversed = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->transactionsTable} WHERE rollback_of = %d AND type = 'condition_reversal' LIMIT 1", $correctionId
        ));
        if ($wpdb->last_error) throw new \RuntimeException('Relaterede transaktioner kunne ikke læses.');
        if ($alreadyReversed !== null) throw new \DomainException('Standændringen er allerede fortrudt.');

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->linesTable} WHERE transaction_id = %d ORDER BY id ASC", $correctionId
        ), ARRAY_A);
        if ($wpdb->last_error || !$rows) throw new \RuntimeException('Standændringens linjer kunne ikke læses.');
        $pairs = [];
        $seenProducts = [];
        foreach ($rows as $line) {
            $meta = json_decode((string)($line['meta_json'] ?? ''), true);
            $parentId = (int)($meta['parent_id'] ?? 0);
            $productId = (int)$line['product_id'];
            $condition = $meta['condition'] ?? null;
            $action = $line['action'];
            $before = (int)$line['qty_before'];
            $after = (int)$line['qty_after'];
            $delta = (int)$line['delta_qty'];
            if (!is_array($meta) || $parentId <= 0 || $productId <= 0 || $productId === $parentId
                || isset($seenProducts[$productId])
                || (int)($meta['original_transaction_id'] ?? 0) !== $originalId
                || empty($meta['original_line_ids']) || !is_array($meta['original_line_ids'])
                || !is_string($condition) || Condition::normalize($condition) !== $condition
                || !in_array($action, ['condition_stock_out','condition_stock_in'], true)
                || ($action === 'condition_stock_out' && ($condition !== Condition::DEFAULT || $delta >= 0))
                || ($action === 'condition_stock_in' && ($condition === Condition::DEFAULT || $delta <= 0))
                || $before < 0 || $after < 0 || $after - $before !== $delta
                || isset($pairs[$parentId][$action])) {
                throw new \DomainException('Standændringens historiklinjer er ikke entydige.');
            }
            $seenProducts[$productId] = true;
            $pairs[$parentId][$action] = ['line'=>$line,'meta'=>$meta];
        }

        $moves = [];
        foreach ($pairs as $parentId=>$pair) {
            $out = $pair['condition_stock_out'] ?? null;
            $in = $pair['condition_stock_in'] ?? null;
            if (!$out || !$in ||
                (int)$out['line']['delta_qty'] + (int)$in['line']['delta_qty'] !== 0 ||
                $out['meta']['original_line_ids'] !== $in['meta']['original_line_ids']) {
                throw new \DomainException('Standændringen er ikke lagerneutral.');
            }
            foreach (['card_id','finish','lang'] as $field) {
                if ($out['line'][$field] !== $in['line'][$field]) {
                    throw new \DomainException('Standændringens kortidentiteter er forskellige.');
                }
            }

            // Revalidate the actual variant references. Never select by SKU
            // or fall back to another condition if a product was replaced.
            $nm = HistoryStockReference::resolve($out['line']);
            $target = HistoryStockReference::resolve($in['line']);
            if (!$nm instanceof \WC_Product_Variation || !$target instanceof \WC_Product_Variation
                || (int)$nm->get_id() !== (int)$out['line']['product_id']
                || (int)$target->get_id() !== (int)$in['line']['product_id']
                || !$nm->get_manage_stock('edit') || !$target->get_manage_stock('edit')) {
                throw new \DomainException('Standændringens variantreferencer er ændret.');
            }

            // Transaction IDs are monotonic within this game's history table.
            // Updated_at also catches older appendable transactions changed
            // after the correction. It cannot catch unrecorded stock edits.
            $later = $wpdb->get_var($wpdb->prepare(
                "SELECT l.id FROM {$this->linesTable} l
                 INNER JOIN {$this->transactionsTable} t ON t.id = l.transaction_id
                 WHERE l.product_id IN (%d, %d, %d)
                   AND t.id NOT IN (%d, %d)
                   AND (t.id > %d OR t.updated_at >= %s) LIMIT 1",
                $parentId, (int)$nm->get_id(), (int)$target->get_id(),
                $correctionId, $originalId, $correctionId, (string)$tx['updated_at']
            ));
            if ($wpdb->last_error) throw new \RuntimeException('Senere lagerhistorik kunne ikke læses.');
            if ($later !== null) throw new \DomainException('Der er senere lagerhistorik på varen. Automatisk fortrydelse er blokeret.');

            foreach ([[$target,$in],[$nm,$out]] as [$product,$entry]) {
                $line = $entry['line'];
                $qty = $product->get_stock_quantity('edit');
                if ($qty === null || (string)$qty !== (string)$line['qty_after']) {
                    throw new \DomainException('Lageret matcher ikke standændringens slutværdi.');
                }
                $moves[] = [
                    'product_id'=>(int)$product->get_id(),
                    'parent_id'=>$parentId,
                    'condition'=>$entry['meta']['condition'],
                    'correction_line_id'=>(int)$line['id'],
                    'card_id'=>(string)$line['card_id'],
                    'card_number'=>(string)$line['card_number'],
                    'card_name'=>(string)$line['card_name'],
                    'finish'=>(string)$line['finish'],
                    'language'=>(string)$line['lang'],
                    'before'=>(int)$line['qty_after'],
                    'after'=>(int)$line['qty_before'],
                ];
            }
        }
        if (!$moves) throw new \DomainException('Ingen lagerlinjer kan fortrydes.');
        return ['correction_id'=>$correctionId,'original_transaction_id'=>$originalId,'moves'=>$moves];
    }

    /**
     * Experimental inverse writer, limited to the disposable test DB.
     * Original and correction lines stay intact; a new balanced reversal
     * records the inverse and the correction receives a rollback marker.
     */
    public function reverseConditionReclassificationForTest(
        int $correctionId, array $expectedPreview, ?callable $afterFirstWrite = null
    ): int {
        global $wpdb;
        if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local'
            || !defined('NPS_CONDITION_MIGRATION_TEST_ONLY') || NPS_CONDITION_MIGRATION_TEST_ONLY !== true) {
            throw new \LogicException('Fortrydelse er endnu kun til isoleret integrationstest.');
        }
        return $this->reverseConditionReclassificationInternal($correctionId,$expectedPreview,null,$afterFirstWrite);
    }

    private function reverseConditionReclassificationInternal(int $correctionId,array $expectedPreview,?string $gameId,?callable $afterFirstWrite): int
    {
        global $wpdb;
        $touched = [];
        try {
            return InventoryWriteScope::run($this->conditionWriteTables($gameId), function () use ($wpdb,$correctionId,$expectedPreview,$afterFirstWrite,$gameId,&$touched): int {
                $preview = $this->previewConditionReversal($correctionId);
                if ($preview !== $expectedPreview) throw new \DomainException('Fortrydelsens plan er ændret.');
                if ($gameId !== null) {
                    $this->assertConditionHistoryPermissions($gameId,$preview,true);
                    $this->assertConditionHistoryReservations($preview,true);
                }
                $tx = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM {$this->transactionsTable} WHERE id = %d", $correctionId
                ), ARRAY_A);
                if ($wpdb->last_error || !$tx) throw new \RuntimeException('Standændringen kunne ikke læses.');
                $reversalId = $this->createTransaction(
                    (string)$tx['set_id'], (string)$tx['set_name'], (string)$tx['lang'], 'condition_reversal', $correctionId
                );
                if (!$reversalId) throw new \RuntimeException('Fortrydelsens historik kunne ikke oprettes.');
                $parents = [];
                foreach ($preview['moves'] as $index=>$move) {
                    $product = wc_get_product($move['product_id']);
                    $touched[] = $move['parent_id'];
                    $touched[] = $move['product_id'];
                    if (!$product instanceof \WC_Product_Variation ||
                        (int)$product->get_parent_id() !== $move['parent_id'] ||
                        !$product->get_manage_stock('edit') || $product->get_backorders('edit') !== 'no' ||
                        (string)$product->get_stock_quantity('edit') !== (string)$move['before']) {
                        throw new \DomainException('Variantlageret er ændret.');
                    }
                    $product->set_stock_quantity($move['after']);
                    $product->set_stock_status($move['after'] > 0 ? 'instock' : 'outofstock');
                    if ((int)$product->save() <= 0 || $wpdb->last_error) {
                        throw new \RuntimeException('Variantlageret kunne ikke genskabes.');
                    }
                    if (!$this->insertLine($reversalId, [
                        'product_id'=>$move['product_id'],
                        'card_id'=>$move['card_id'],
                        'card_number'=>$move['card_number'],
                        'card_name'=>$move['card_name'],
                        'finish'=>$move['finish'],
                        'lang'=>$move['language'],
                        'action'=>$move['after'] < $move['before'] ? 'condition_stock_out' : 'condition_stock_in',
                        'qty_before'=>$move['before'],
                        'qty_after'=>$move['after'],
                        'meta'=>[
                            'parent_id'=>$move['parent_id'],
                            'condition'=>$move['condition'],
                            'original_transaction_id'=>$preview['original_transaction_id'],
                            'correction_transaction_id'=>$correctionId,
                            'correction_line_id'=>$move['correction_line_id'],
                        ],
                    ])) throw new \RuntimeException('Fortrydelsens historiklinje kunne ikke gemmes.');
                    $parents[$move['parent_id']] = true;
                    if ($index === 0 && $afterFirstWrite !== null) $afterFirstWrite();
                }
                foreach (array_keys($parents) as $parentId) {
                    \WC_Product_Variable::sync($parentId);
                    wc_delete_product_transients($parentId);
                }
                if ($gameId === null) wp_cache_flush();
                else ConditionRuntime::invalidateProducts($touched);
                foreach ($preview['moves'] as $move) {
                    $fresh = wc_get_product($move['product_id']);
                    if (!$fresh || (string)$fresh->get_stock_quantity('edit') !== (string)$move['after']) {
                        throw new \RuntimeException('Verifikation af genskabt lager fejlede.');
                    }
                }
                $summary = $wpdb->get_row($wpdb->prepare(
                    "SELECT COUNT(*) AS line_count, COALESCE(SUM(delta_qty), 0) AS delta_total FROM {$this->linesTable} WHERE transaction_id = %d",
                    $reversalId
                ), ARRAY_A);
                if ($wpdb->last_error || !$summary || (int)$summary['line_count'] !== count($preview['moves'])
                    || (int)$summary['delta_total'] !== 0) throw new \RuntimeException('Fortrydelsens historik er ikke lagerneutral.');
                $now = current_time('mysql');
                $user = $this->currentUser();
                $marked = $wpdb->update($this->transactionsTable, [
                    'rolled_back_at'=>$now,'rolled_back_by_user_id'=>(int)$user['id'],'updated_at'=>$now,
                ], ['id'=>$correctionId], ['%s','%d','%s'], ['%d']);
                if ($marked !== 1) throw new \RuntimeException('Standændringen kunne ikke markeres fortrudt.');
                return $reversalId;
            });
        } catch (\Throwable $e) {
            if ($gameId === null) wp_cache_flush();
            else ConditionRuntime::invalidateProducts($touched);
            throw $e;
        }
    }

    /**
     * Record a batch of stock and optional regular-price changes on stands.
     * Each request explicitly identifies its parent, stand, variant and
     * expected stock. A null variant ID explicitly expects an absent
     * stand and permits creation when the starting quantity is zero.
     * Uses ordinary normal transactions and the same
     * same-set append grouping. The historical parent-ID format is simply
     * an implicit NM reference, not a separate history type.
     *
     * The authenticated admin entry and disposable test entry share exactly
     * the same write implementation. No activation until the remaining
     * writers, reservations and storefront have been coordinated.
     */
    public function applyConditionInventoryForTest(array $changes, ?callable $afterFirstWrite = null): int
    {
        if (!defined('WP_CLI') || !WP_CLI || wp_get_environment_type() !== 'local'
            || !defined('NPS_CONDITION_MIGRATION_TEST_ONLY') || NPS_CONDITION_MIGRATION_TEST_ONLY !== true) {
            throw new \LogicException('Standlagerregistrering er endnu kun til isoleret integrationstest.');
        }
        return $this->applyConditionInventoryInternal($changes,null,$afterFirstWrite);
    }

    /** Only the registered game's authenticated admin controller calls this. */
    public function applyConditionInventory(string $gameId, array $changes): int
    {
        ConditionRuntime::assertAdmin();
        if ($gameId === '' || count($changes) > 20) {
            throw new \InvalidArgumentException('Vælg mellem 1 og 20 standændringer pr. kald.');
        }
        return $this->applyConditionInventoryInternal($changes,$gameId,null);
    }

    private function applyConditionInventoryInternal(array $changes, ?string $gameId, ?callable $afterFirstWrite): int
    {
        global $wpdb;
        if (!$changes || count($changes) > 100) throw new \InvalidArgumentException('Vælg mellem 1 og 100 lagerændringer.');
        $touched = [];
        $tables = $this->conditionWriteTables($gameId);
        try {
            return InventoryWriteScope::run($tables, function () use ($wpdb,$changes,$afterFirstWrite,$gameId,&$touched): int {
                $lines = [];
                $seen = [];
                $plannedSkus = [];
                $parents = [];
                $group = null;
                foreach ($changes as $change) {
                    if (!is_array($change)) throw new \InvalidArgumentException('Ugyldig lagerændring.');
                    $parentId = $change['parent_id'] ?? null;
                    if (!array_key_exists('variation_id', $change)) {
                        throw new \InvalidArgumentException('Variant-ID eller eksplicit null er påkrævet.');
                    }
                    $variationId = $change['variation_id'];
                    $condition = $change['condition'] ?? null;
                    $before = $change['before'] ?? null;
                    $after = $change['after'] ?? null;
                    $hasPrice = array_key_exists('price_before',$change) || array_key_exists('price_after',$change);
                    $priceBefore = $change['price_before'] ?? null;
                    $priceAfter = $change['price_after'] ?? null;
                    if ($hasPrice && (!is_string($priceBefore) || !is_string($priceAfter))) {
                        throw new \InvalidArgumentException('Både forventet og ny pris skal angives.');
                    }
                    if ($hasPrice) {
                        $priceBefore = ConditionPrice::normalize($priceBefore);
                        $priceAfter = ConditionPrice::normalize($priceAfter);
                    }
                    $stockChanged = $before !== $after;
                    $priceChanged = $hasPrice && $priceBefore !== $priceAfter;
                    if (!is_int($parentId) || $parentId <= 0 ||
                        ($variationId !== null && (!is_int($variationId) || $variationId <= 0 || $parentId === $variationId)) ||
                        !is_string($condition) || Condition::normalize($condition) !== $condition ||
                        !is_int($before) || !is_int($after) || $before < 0 || $after < 0 ||
                        $before > 2147483647 || $after > 2147483647 ||
                        (!$stockChanged && !$priceChanged) ||
                        ($variationId === null && ($before !== 0 || !$stockChanged || ($hasPrice && $priceBefore !== '')))) {
                        throw new \InvalidArgumentException('Ugyldig standlagerændring.');
                    }
                    if ($gameId !== null) {
                        ConditionRuntime::assertCanEdit($gameId,$parentId,$variationId);
                        if ($stockChanged) StockReservations::assertNone([$parentId,$variationId ?? 0]);
                    }
                    $key = $parentId . ':' . $condition;
                    if (isset($seen[$key])) throw new \InvalidArgumentException('Standlagerændringen er gentaget.');
                    $seen[$key] = true;
                    $parent = ConditionProducts::parent($parentId);
                    if (!$parent->is_type('variable') || (int)$parent->get_id() !== $parentId) {
                        throw new \DomainException('Der kræves et variabelt hovedprodukt.');
                    }
                    $view = ConditionStockView::forProduct($parent);
                    $entry = $view['conditions'][$condition] ?? null;
                    if ($view['condition_error'] ||
                        ($variationId === null ? $entry !== null :
                            (!$entry || $entry['post_id'] !== $variationId || $entry['stock'] !== $before))) {
                        throw new \DomainException('Standvariant eller forventet lager er ændret.');
                    }
                    $variant = ConditionProducts::stockProduct($parentId, $condition);
                    $newSku = null;
                    if ($variationId === null) {
                        if ($variant !== null) throw new \DomainException('Standvarianten findes allerede.');
                        $newSku = ConditionVariationWriter::newConditionSku($parentId, $condition);
                        $skuKey = strtolower($newSku);
                        if (isset($plannedSkus[$skuKey])) {
                            throw new \DomainException('To nye standvarianter ville få samme varenummer.');
                        }
                        $plannedSkus[$skuKey] = true;
                    } elseif (!$variant instanceof \WC_Product_Variation || !$variant->get_manage_stock('edit')
                        || $variant->get_backorders('edit') !== 'no') {
                        throw new \DomainException('Standvarianten har en lageropsætning, som ikke understøttes.');
                    }
                    if ($variant !== null && $hasPrice) {
                        ConditionPrice::assertChange($variant,$priceBefore,$priceAfter);
                    }
                    // Validate actual game-specific identity; no guessed language
                    // or derived set ID is sufficient for a new history record.
                    foreach (['card_id','finish','language','set_id'] as $field) {
                        $key = $this->meta($field);
                        $values = $key !== '' ? get_post_meta($parentId, $key, false) : [];
                        if (count($values) !== 1 || !is_scalar($values[0]) || trim((string)$values[0]) === '') {
                            throw new \DomainException('Varen mangler entydig historikidentitet.');
                        }
                    }
                    $snap = $this->snapshotProduct($parentId);
                    if (!$snap) throw new \DomainException('Varen kunne ikke læses.');
                    $scope = [$snap['set_id'], $snap['lang']];
                    if ($group === null) $group = $scope;
                    if ($scope !== $group) throw new \DomainException('En lagertransaktion skal tilhøre samme sæt og sprog.');
                    $lines[] = ['product'=>$variant,'new_sku'=>$newSku,'snapshot'=>$snap,'condition'=>$condition,
                        'before'=>$before,'after'=>$after,'stock_changed'=>$stockChanged,
                        'has_price'=>$hasPrice,'price_before'=>$priceBefore,'price_after'=>$priceAfter];
                    $parents[$parentId] = true;
                }

                $first = $lines[0]['snapshot'];
                $stockLines = array_filter($lines, static fn(array $line): bool=>$line['stock_changed']);
                $txId = 0;
                $prior = null;
                if ($stockLines) {
                    $txId = $this->getOrCreateAppendableTransaction($first['set_id'], $first['set_name'], $first['lang']);
                    if (!$txId) throw new \RuntimeException('Lagertransaktionen kunne ikke oprettes.');
                    $prior = $wpdb->get_row($wpdb->prepare(
                        "SELECT COUNT(*) AS line_count, COALESCE(SUM(delta_qty), 0) AS delta_total FROM {$this->linesTable} WHERE transaction_id = %d",
                        $txId
                    ), ARRAY_A);
                    if ($wpdb->last_error || !$prior) throw new \RuntimeException('Lagerhistorikken kunne ikke læses.');
                }
                // Check the existing per-variant sequence before appending.
                // A gap must not be hidden by normal history compaction.
                foreach ($stockLines as $line) {
                    if ($line['product'] === null) continue;
                    $id = (int)$line['product']->get_id();
                    $previous = $this->findMergeableLines($txId,$id,'','','');
                    if ($wpdb->last_error) throw new \RuntimeException('Lagerhistorikken kunne ikke læses.');
                    $last = null;
                    foreach ($previous as $row) {
                        $identity = HistoryStockReference::identity($row);
                        if ($identity['parent_id'] !== $line['snapshot']['product_id'] ||
                            $identity['condition'] !== $line['condition'] ||
                            ($last !== null && (int)$row['qty_before'] !== $last)) {
                            throw new \DomainException('Standlagerets historik er ikke sammenhængende.');
                        }
                        $last = (int)$row['qty_after'];
                    }
                    if ($last !== null && $last !== $line['before']) {
                        throw new \DomainException('Standlagerets historik matcher ikke den nye ændring.');
                    }
                }
                foreach ($lines as $index=>$line) {
                    $variant = $line['product'];
                    $snap = $line['snapshot'];
                    $touched[] = $snap['product_id'];
                    if ($variant === null) {
                        $variant = ConditionVariationWriter::createCondition($snap['product_id'], $line['condition']);
                        if ($variant->get_sku('edit') !== $line['new_sku']) {
                            throw new \DomainException('Standvariantens varenummer er ændret.');
                        }
                        $lines[$index]['product'] = $variant;
                    }
                    $touched[] = (int)$variant->get_id();
                    if ((string)$variant->get_stock_quantity('edit') !== (string)$line['before']) {
                        throw new \DomainException('Standlageret er ændret siden planen.');
                    }
                    if ($line['stock_changed']) {
                        $variant->set_stock_quantity($line['after']);
                        $variant->set_stock_status($line['after'] > 0 ? 'instock' : 'outofstock');
                    }
                    if ($line['has_price']) {
                        ConditionPrice::apply($variant,$line['price_before'],$line['price_after']);
                    }
                    if ((int)$variant->save() <= 0 || $wpdb->last_error) {
                        throw new \RuntimeException('Standens lager eller pris kunne ikke gemmes.');
                    }
                    if ($line['stock_changed'] && !$this->insertLine($txId, [
                        'product_id'=>(int)$variant->get_id(),
                        'card_id'=>$snap['card_id'],
                        'card_number'=>$snap['card_number'],
                        'card_name'=>$snap['card_name'],
                        'finish'=>$snap['finish'],
                        'lang'=>$snap['lang'],
                        'action'=>'stock_changed',
                        'qty_before'=>$line['before'],
                        'qty_after'=>$line['after'],
                        'meta'=>['parent_id'=>$snap['product_id'],'condition'=>$line['condition'],'source'=>'condition_inventory'],
                    ])) throw new \RuntimeException('Lagerhistorikken kunne ikke gemmes.');
                    if ($index === 0 && $afterFirstWrite !== null) $afterFirstWrite();
                }
                foreach (array_keys($parents) as $parentId) {
                    \WC_Product_Variable::sync($parentId);
                    wc_delete_product_transients($parentId);
                }
                if ($gameId === null) wp_cache_flush();
                else ConditionRuntime::invalidateProducts($touched);
                foreach ($lines as $line) {
                    $fresh = wc_get_product($line['product']->get_id());
                    if (!$fresh instanceof \WC_Product_Variation ||
                        (string)$fresh->get_stock_quantity('edit') !== (string)$line['after'] ||
                        ($line['stock_changed'] && $fresh->get_stock_status('edit') !== ($line['after'] > 0 ? 'instock' : 'outofstock')) ||
                        ($line['has_price'] && ConditionPrice::normalize((string)$fresh->get_regular_price('edit')) !== $line['price_after'])) {
                        throw new \RuntimeException('Verifikation af standens lager eller pris fejlede.');
                    }
                }
                if ($txId) {
                    $summary = $wpdb->get_row($wpdb->prepare(
                        "SELECT COUNT(*) AS line_count, COALESCE(SUM(delta_qty), 0) AS delta_total FROM {$this->linesTable} WHERE transaction_id = %d",
                        $txId
                    ), ARRAY_A);
                    $net = array_sum(array_map(static fn(array $line): int => $line['after'] - $line['before'], $stockLines));
                    if ($wpdb->last_error || !$summary ||
                        (int)$summary['line_count'] !== (int)$prior['line_count'] + count($stockLines) ||
                        (int)$summary['delta_total'] !== (int)$prior['delta_total'] + $net) {
                        throw new \RuntimeException('Verifikation af lagerhistorikken fejlede.');
                    }
                    $this->touchTransaction($txId);
                    if ($wpdb->last_error) throw new \RuntimeException('Lagertransaktionen kunne ikke opdateres.');
                }
                return $txId;
            });
        } catch (\Throwable $e) {
            if ($gameId === null) wp_cache_flush();
            else ConditionRuntime::invalidateProducts($touched);
            throw $e;
        }
    }

    /** Both the old NM reference and the explicit variant reference use the
     * same card identity check, independent of price, SKU or display name. */
    private function assertHistoricalCardIdentity(int $id, array $line): void
    {
        foreach (['card_id'=>'card_id','finish'=>'finish','language'=>'lang'] as $field=>$historyField) {
            $key = $this->meta($field);
            $values = $key !== '' ? get_post_meta($id, $key, false) : [];
            if (count($values) !== 1 || !is_scalar($values[0])) {
                throw new \DomainException('Produktets historiske kortidentitet er ikke entydig.');
            }
            $actual = trim((string)$values[0]);
            $expected = trim((string)($line[$historyField] ?? ''));
            if ($field === 'language') {
                $actual = strtoupper($actual);
                $expected = strtoupper($expected);
                if ($this->dbPrefix === 'psw') {
                    if ($actual === 'JP') $actual = 'JA';
                    if ($expected === 'JP') $expected = 'JA';
                }
            }
            if ($actual === '' || $actual !== $expected) {
                throw new \DomainException('Produktet matcher ikke transaktionens kortidentitet.');
            }
        }
    }

    /**
     * Read-only rollback plan for ordinary inventory history. Group by the
     * resolved stock-bearing ID, not the historical row's parent/child format.
     * Preserve the raw history lines. Never delete a variable parent or child
     * merely because its old transaction originally created a simple product.
     */
    public function previewInventoryRollback(int $transactionId): array
    {
        global $wpdb;
        if ($transactionId <= 0) throw new \InvalidArgumentException('Ugyldig transaktion.');
        $tx = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->transactionsTable} WHERE id = %d", $transactionId
        ), ARRAY_A);
        if ($wpdb->last_error || !$tx) throw new \DomainException('Transaktionen findes ikke.');
        if ($tx['type'] !== 'normal' || !empty($tx['rolled_back_at']) || $this->conditionChangeId($transactionId)) {
            throw new \DomainException('Transaktionen kan ikke rulles tilbage.');
        }
        $linked = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$this->transactionsTable} WHERE rollback_of = %d AND type = 'rollback' LIMIT 1",
            $transactionId
        ));
        if ($wpdb->last_error) throw new \RuntimeException('Relateret historik kunne ikke læses.');
        if ($linked !== null) throw new \DomainException('Transaktionen har allerede en rollback.');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->linesTable} WHERE transaction_id = %d ORDER BY id ASC", $transactionId
        ), ARRAY_A);
        if ($wpdb->last_error || !$rows) throw new \DomainException('Transaktionen har ingen læsbare linjer.');
        $effective = [];
        $conflicts = [];
        foreach ($rows as $line) {
            try {
                $action = $line['action'];
                $before = (int)$line['qty_before'];
                $after = (int)$line['qty_after'];
                if (!in_array($action, ['stock_changed','created_product'], true)) {
                    throw new \DomainException('Historiklinjen kan ikke genskabes automatisk.');
                }
                if ($before < 0 || $after < 0 || (string)$before !== (string)$line['qty_before']
                    || (string)$after !== (string)$line['qty_after']
                    || (string)($after-$before) !== (string)$line['delta_qty']
                    || ($action === 'created_product' && $before !== 0)) {
                    throw new \DomainException('Historiklinjens lagerantal er ugyldigt.');
                }
                $identity = HistoryStockReference::identity($line);
                $this->assertHistoricalCardIdentity($identity['parent_id'], $line);
                $product = HistoryStockReference::resolve($line);
                $id = (int)$product->get_id();
                if (!$product->get_manage_stock('edit') || $product->get_backorders('edit') !== 'no') {
                    throw new \DomainException('Produktet ejer ikke et understøttet lager.');
                }
                if (isset($effective[$id])) {
                    $item = &$effective[$id];
                    if ($item['qty_after'] !== $before || $action === 'created_product' ||
                        $item['parent_id'] !== $identity['parent_id'] ||
                        $item['condition'] !== $identity['condition'] ||
                        $item['card_id'] !== (string)$line['card_id'] ||
                        $item['finish'] !== (string)$line['finish']) {
                        unset($item);
                        throw new \DomainException('Historiklinjerne er ikke sammenhængende.');
                    }
                    $item['qty_after'] = $after;
                    $item['line_ids'][] = (int)$line['id'];
                    unset($item);
                    continue;
                }
                $effective[$id] = [
                    'product_id'=>$id,
                    'parent_id'=>$identity['parent_id'],
                    'condition'=>$identity['condition'],
                    'card_id'=>(string)$line['card_id'],
                    'card_number'=>(string)$line['card_number'],
                    'card_name'=>(string)$line['card_name'],
                    'finish'=>(string)$line['finish'],
                    'lang'=>(string)$line['lang'],
                    'action'=>$action,
                    'qty_before'=>$before,
                    'qty_after'=>$after,
                    'line_ids'=>[(int)$line['id']],
                    'delete_product'=>$action === 'created_product' && $product->is_type('simple'),
                    'is_variation'=>$product->is_type('variation'),
                ];
            } catch (\Throwable $e) {
                $conflicts[] = [
                    'line_id'=>(int)$line['id'],'product_id'=>(int)$line['product_id'],
                    'card'=>$this->lineTitle($line),'message'=>$e->getMessage(),
                ];
            }
        }
        foreach ($effective as $item) {
            $product = wc_get_product($item['product_id']);
            $qty = $product ? $product->get_stock_quantity('edit') : null;
            if ($qty === null || (string)$qty !== (string)$item['qty_after']) {
                $conflicts[] = ['product_id'=>$item['product_id'],'card'=>$this->lineTitle($item),
                    'expected_stock'=>$item['qty_after'],'actual_stock'=>$qty,
                    'message'=>'Nuværende lager matcher ikke transaktionens forventede slutværdi.'];
                continue;
            }
            // The old parent ID only aliases NM, never another condition.
            $aliasId = $item['condition'] === Condition::DEFAULT ? $item['parent_id'] : $item['product_id'];
            $later = $wpdb->get_var($wpdb->prepare(
                "SELECT l.id FROM {$this->linesTable} l
                 INNER JOIN {$this->transactionsTable} t ON t.id = l.transaction_id
                 WHERE l.product_id IN (%d,%d) AND t.id <> %d
                   AND (t.id > %d OR t.updated_at > %s) LIMIT 1",
                $item['product_id'],$aliasId,$transactionId,$transactionId,(string)$tx['updated_at']
            ));
            if ($wpdb->last_error) throw new \RuntimeException('Senere lagerhistorik kunne ikke læses.');
            if ($later !== null) {
                $conflicts[] = ['product_id'=>$item['product_id'],'card'=>$this->lineTitle($item),
                    'message'=>'Der er senere lagerhistorik på standen.'];
            }
        }
        return ['transaction_id'=>$transactionId,'set_id'=>(string)$tx['set_id'],
            'set_name'=>(string)$tx['set_name'],'lang'=>(string)$tx['lang'],
            'moves'=>array_values($effective),'conflicts'=>$conflicts,'eligible'=>!$conflicts && (bool)$effective];
    }

    /**
     * One rollback implementation. Variant writes are still restricted to
     * the disposable integration environment until production coordination
     * is ready. Existing simple-product rollback uses the same DB scope;
     * external file/media side effects are not covered by database rollback.
     */
    public function rollbackTransaction(int $transactionId, ?callable $afterFirstWrite = null): array
    {
        global $wpdb;
        $test = defined('WP_CLI') && WP_CLI && wp_get_environment_type() === 'local'
            && defined('NPS_CONDITION_MIGRATION_TEST_ONLY') && NPS_CONDITION_MIGRATION_TEST_ONLY === true;
        try {
            if ($afterFirstWrite !== null && !$test) throw new \LogicException('Fejlinjektion er kun til test.');
            return InventoryWriteScope::run($this->writeTables(), function () use ($wpdb,$transactionId,$afterFirstWrite,$test): array {
                $plan = $this->previewInventoryRollback($transactionId);
                if (!$plan['eligible']) {
                    return ['ok'=>false,'message'=>'Rollback stoppet pga. konflikt. Ingen lagerændringer er udført.',
                        'conflicts'=>$plan['conflicts']];
                }
                foreach ($plan['moves'] as $item) {
                    if ($item['is_variation'] && !$test) {
                        return ['ok'=>false,'message'=>'Standbevidst rollback er endnu ikke aktiveret i produktion.'];
                    }
                }

                $rollbackId = $this->createTransaction($plan['set_id'],$plan['set_name'],$plan['lang'],'rollback',$transactionId);
                if (!$rollbackId) throw new \RuntimeException('Kunne ikke oprette rollback-transaktion.');
                $parents = [];
                $changed = [];
                foreach ($plan['moves'] as $index=>$item) {
                    $id = $item['product_id'];
                    $product = wc_get_product($id);
                    if (!$product || (string)$product->get_stock_quantity('edit') !== (string)$item['qty_after']) {
                        throw new \DomainException('Lageret er ændret siden rollback-planen.');
                    }
                    $target = $item['qty_before'];
                    $delete = $item['delete_product'];
                    if (!$delete) {
                        $product->set_stock_quantity($target);
                        $product->set_stock_status($target > 0 ? 'instock' : 'outofstock');
                        if ((int)$product->save() <= 0 || $wpdb->last_error) {
                            throw new \RuntimeException('Lageret kunne ikke genskabes.');
                        }
                        if ($item['is_variation']) $parents[$item['parent_id']] = true;
                    }
                    if (!$this->insertLine($rollbackId, [
                        'product_id'=>$id,'card_id'=>$item['card_id'],'card_number'=>$item['card_number'],
                        'card_name'=>$item['card_name'],'finish'=>$item['finish'],'lang'=>$item['lang'],
                        'action'=>$delete ? 'rollback_created_product' : 'rollback_stock_changed',
                        'qty_before'=>$item['qty_after'],'qty_after'=>$target,
                        'meta'=>['parent_id'=>$item['parent_id'],'condition'=>$item['condition'],
                            'rollback_of'=>$transactionId,'original_line_ids'=>$item['line_ids'],'product_deleted'=>$delete],
                    ])) throw new \RuntimeException('Rollback-linjen kunne ikke gemmes.');
                    if ($delete && !wp_delete_post($id,true)) throw new \RuntimeException('Varen kunne ikke fjernes.');
                    $changed[] = ['product_id'=>$id,'card'=>$this->lineTitle($item),
                        'condition'=>$item['condition'],'qty_before'=>$item['qty_after'],'qty_after'=>$target,'deleted'=>$delete];
                    if ($index === 0 && $afterFirstWrite !== null) $afterFirstWrite();
                }
                foreach (array_keys($parents) as $parentId) {
                    \WC_Product_Variable::sync($parentId);
                    wc_delete_product_transients($parentId);
                }
                if ($test) wp_cache_flush();
                foreach ($plan['moves'] as $item) {
                    $fresh = wc_get_product($item['product_id']);
                    if ($item['delete_product'] ? (bool)$fresh :
                        (!$fresh || (string)$fresh->get_stock_quantity('edit') !== (string)$item['qty_before'])) {
                        throw new \RuntimeException('Verifikation af rollback-lageret fejlede.');
                    }
                }
                $summary = $wpdb->get_row($wpdb->prepare(
                    "SELECT COUNT(*) AS line_count, COALESCE(SUM(delta_qty), 0) AS delta_total FROM {$this->linesTable} WHERE transaction_id = %d",
                    $rollbackId
                ), ARRAY_A);
                $net = array_sum(array_map(static fn(array $item): int=>$item['qty_before']-$item['qty_after'],$plan['moves']));
                if ($wpdb->last_error || !$summary || (int)$summary['line_count'] !== count($plan['moves'])
                    || (int)$summary['delta_total'] !== $net) throw new \RuntimeException('Rollback-historikken kunne ikke verificeres.');
                $now = current_time('mysql');
                $user = $this->currentUser();
                $marked = $wpdb->update($this->transactionsTable, [
                    'rolled_back_at'=>$now,'rolled_back_by_user_id'=>(int)$user['id'],'updated_at'=>$now,
                ], ['id'=>$transactionId], ['%s','%d','%s'], ['%d']);
                if ($marked !== 1) throw new \RuntimeException('Rollback kunne ikke markeres.');
                return ['ok'=>true,'message'=>'Transaktionen er rullet tilbage.',
                    'rollback_transaction_id'=>$rollbackId,'changed'=>$changed];
            });
        } catch (\Throwable $e) {
            if ($test) wp_cache_flush();
            return ['ok'=>false,'message'=>$e->getMessage()];
        }
    }

    private function appendNormalLine(string $setId, string $setName, string $lang, array $line): void
    {
        $setId = trim($setId);
        if ($setId === '') {
            $setId = $this->extractSetIdFromCardId((string)($line['card_id'] ?? ''));
        }

        $txId = $this->getOrCreateAppendableTransaction($setId, $setName, strtoupper($lang));
        if ($txId <= 0) return;

        $this->insertOrMergeNormalLine($txId, $line);
        $this->deleteTransactionIfEmpty($txId);
        $this->touchTransaction($txId);
    }

    private function insertOrMergeNormalLine(int $transactionId, array $line): void
    {
        global $wpdb;

        $action = (string)($line['action'] ?? 'stock_changed');
        if (!$this->isMergeableAction($action)) {
            $this->insertLine($transactionId, $line);
            return;
        }

        $productId = max(0, (int)($line['product_id'] ?? 0));
        $cardId = (string)($line['card_id'] ?? '');
        $finish = (string)($line['finish'] ?? '');
        $lang = strtoupper((string)($line['lang'] ?? ''));

        $existing = $this->findMergeableLines($transactionId, $productId, $cardId, $finish, $lang);

        if (!$existing) {
            $qtyBefore = max(0, (int)($line['qty_before'] ?? 0));
            $qtyAfter = max(0, (int)($line['qty_after'] ?? 0));

            // A pure stock +/- sequence that ends where it began should not leave history noise.
            if ($action === 'stock_changed' && $qtyBefore === $qtyAfter) {
                return;
            }

            $this->insertLine($transactionId, $line);
            return;
        }

        $first = (array)$existing[0];
        $firstId = (int)($first['id'] ?? 0);
        if ($firstId <= 0) {
            $this->insertLine($transactionId, $line);
            return;
        }

        $qtyBefore = max(0, (int)($first['qty_before'] ?? 0));
        $qtyAfter = max(0, (int)($line['qty_after'] ?? 0));

        $actions = array_map(static fn($row) => (string)($row['action'] ?? ''), (array)$existing);
        $actions[] = $action;
        $finalAction = $this->chooseMergedAction($actions);

        $lineIds = array_values(array_filter(array_map(static fn($row) => (int)($row['id'] ?? 0), (array)$existing)));
        $lineIds[] = 0; // marker for the incoming not-yet-inserted line

        $hasSideEffect = $this->actionsHaveSideEffect($actions);
        if ($qtyBefore === $qtyAfter && !$hasSideEffect) {
            $this->deleteLinesByIds(array_values(array_filter($lineIds)));
            return;
        }

        $deleteIds = array_values(array_filter(array_map(static fn($row) => (int)($row['id'] ?? 0), array_slice((array)$existing, 1))));
        if ($deleteIds) {
            $this->deleteLinesByIds($deleteIds);
        }

        $meta = $line['meta'] ?? [];
        if (!is_array($meta)) $meta = [];
        $meta['compacted'] = true;
        $meta['compacted_line_ids'] = array_values(array_filter($lineIds));

        $wpdb->update(
            $this->linesTable,
            [
                'product_id' => $productId > 0 ? $productId : (int)($first['product_id'] ?? 0),
                'card_id' => $cardId !== '' ? $cardId : (string)($first['card_id'] ?? ''),
                'card_number' => (string)($line['card_number'] ?? ($first['card_number'] ?? '')),
                'card_name' => (string)($line['card_name'] ?? ($first['card_name'] ?? '')),
                'finish' => $finish !== '' ? $finish : (string)($first['finish'] ?? ''),
                'lang' => $lang !== '' ? $lang : strtoupper((string)($first['lang'] ?? '')),
                'action' => $finalAction,
                'qty_before' => $qtyBefore,
                'qty_after' => $qtyAfter,
                'delta_qty' => $qtyAfter - $qtyBefore,
                'meta_json' => $meta ? (string)wp_json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            ],
            ['id' => $firstId],
            ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s'],
            ['%d']
        );
    }

    private function compactTransactionLines(int $transactionId): void
    {
        global $wpdb;

        if ($transactionId <= 0 || $this->conditionChangeId($transactionId)) return;

        $lines = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->linesTable} WHERE transaction_id = %d ORDER BY id ASC",
                $transactionId
            ),
            ARRAY_A
        );

        $groups = [];
        foreach ((array)$lines as $line) {
            $action = (string)($line['action'] ?? '');
            if (!$this->isMergeableAction($action)) continue;

            $key = $this->mergeKey($line);
            if ($key === '') continue;
            $groups[$key][] = $line;
        }

        foreach ($groups as $groupLines) {
            if (count($groupLines) <= 1) continue;

            $first = (array)$groupLines[0];
            $last = (array)$groupLines[count($groupLines) - 1];
            $firstId = (int)($first['id'] ?? 0);
            if ($firstId <= 0) continue;

            $storedMeta = json_decode((string)($last['meta_json'] ?? ''), true);
            $storedMeta = is_array($storedMeta) ? $storedMeta : [];
            if (array_key_exists('condition', $storedMeta) || array_key_exists('parent_id', $storedMeta)) {
                $identity = null;
                $previousAfter = null;
                $valid = true;
                foreach ($groupLines as $row) {
                    try {
                        $currentIdentity = HistoryStockReference::identity($row);
                        if (($identity !== null && $identity !== $currentIdentity) ||
                            ($previousAfter !== null && (int)$row['qty_before'] !== $previousAfter)) {
                            $valid = false;
                            break;
                        }
                        $identity = $currentIdentity;
                        $previousAfter = (int)$row['qty_after'];
                    } catch (\DomainException $e) {
                        $valid = false;
                        break;
                    }
                }
                if (!$valid) continue;
            }

            $actions = array_map(static fn($row) => (string)($row['action'] ?? ''), $groupLines);
            $qtyBefore = max(0, (int)($first['qty_before'] ?? 0));
            $qtyAfter = max(0, (int)($last['qty_after'] ?? 0));
            $hasSideEffect = $this->actionsHaveSideEffect($actions);
            $lineIds = array_values(array_filter(array_map(static fn($row) => (int)($row['id'] ?? 0), $groupLines)));

            if ($qtyBefore === $qtyAfter && !$hasSideEffect) {
                $this->deleteLinesByIds($lineIds);
                continue;
            }

            $deleteIds = array_slice($lineIds, 1);
            if ($deleteIds) {
                $this->deleteLinesByIds($deleteIds);
            }

            $meta = $storedMeta;
            $meta['compacted'] = true;
            $meta['compacted_line_ids'] = $lineIds;

            $wpdb->update(
                $this->linesTable,
                [
                    'product_id' => max((int)($last['product_id'] ?? 0), (int)($first['product_id'] ?? 0)),
                    'card_id' => (string)($last['card_id'] ?: ($first['card_id'] ?? '')),
                    'card_number' => (string)($last['card_number'] ?: ($first['card_number'] ?? '')),
                    'card_name' => (string)($last['card_name'] ?: ($first['card_name'] ?? '')),
                    'finish' => (string)($last['finish'] ?: ($first['finish'] ?? '')),
                    'lang' => strtoupper((string)($last['lang'] ?: ($first['lang'] ?? ''))),
                    'action' => $this->chooseMergedAction($actions),
                    'qty_before' => $qtyBefore,
                    'qty_after' => $qtyAfter,
                    'delta_qty' => $qtyAfter - $qtyBefore,
                    'meta_json' => (string)wp_json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
                ['id' => $firstId],
                ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s'],
                ['%d']
            );
        }

        $this->deleteTransactionIfEmpty($transactionId);
    }

    private function findMergeableLines(int $transactionId, int $productId, string $cardId, string $finish, string $lang): array
    {
        global $wpdb;

        $actionsSql = "'stock_changed','created_product','deleted_product'";

        if ($productId > 0) {
            return (array)$wpdb->get_results(
                $wpdb->prepare(
                    "SELECT * FROM {$this->linesTable}
                     WHERE transaction_id = %d
                       AND product_id = %d
                       AND action IN ({$actionsSql})
                     ORDER BY id ASC",
                    $transactionId,
                    $productId
                ),
                ARRAY_A
            );
        }

        if ($cardId === '' || $finish === '') return [];

        return (array)$wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->linesTable}
                 WHERE transaction_id = %d
                   AND product_id = 0
                   AND card_id = %s
                   AND finish = %s
                   AND lang = %s
                   AND action IN ({$actionsSql})
                 ORDER BY id ASC",
                $transactionId,
                $cardId,
                $finish,
                strtoupper($lang)
            ),
            ARRAY_A
        );
    }

    private function mergeKey(array $line): string
    {
        $productId = (int)($line['product_id'] ?? 0);
        if ($productId > 0) return 'p:' . $productId;

        $cardId = (string)($line['card_id'] ?? '');
        $finish = (string)($line['finish'] ?? '');
        $lang = strtoupper((string)($line['lang'] ?? ''));

        if ($cardId === '' || $finish === '') return '';
        return 'c:' . $cardId . '|' . $finish . '|' . $lang;
    }

    private function isMergeableAction(string $action): bool
    {
        return in_array($action, ['stock_changed', 'created_product', 'deleted_product'], true);
    }

    private function chooseMergedAction(array $actions): string
    {
        if (in_array('deleted_product', $actions, true)) return 'deleted_product';
        if (in_array('created_product', $actions, true)) return 'created_product';
        return 'stock_changed';
    }

    private function actionsHaveSideEffect(array $actions): bool
    {
        return in_array('created_product', $actions, true) || in_array('deleted_product', $actions, true);
    }

    private function deleteLinesByIds(array $ids): void
    {
        global $wpdb;

        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids) return;

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$this->linesTable} WHERE id IN ({$placeholders})",
                ...$ids
            )
        );
    }

    private function deleteTransactionIfEmpty(int $transactionId): void
    {
        global $wpdb;

        if ($transactionId <= 0) return;

        $lineCount = (int)$wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$this->linesTable} WHERE transaction_id = %d",
                $transactionId
            )
        );

        if ($lineCount > 0) return;

        $wpdb->delete($this->transactionsTable, ['id' => $transactionId], ['%d']);
    }

    private function getOrCreateAppendableTransaction(string $setId, string $setName, string $lang): int
    {
        global $wpdb;

        $user = $this->currentUser();

        $last = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id, set_id, lang
                 FROM {$this->transactionsTable}
                 WHERE owner_user_id = %d
                   AND type = 'normal'
                   AND rollback_of IS NULL
                   AND rolled_back_at IS NULL
                 ORDER BY updated_at DESC, id DESC
                 LIMIT 1",
                (int)$user['id']
            ),
            ARRAY_A
        );

        if ($last && (string)($last['set_id'] ?? '') === $setId
            && strtoupper((string)($last['lang'] ?? '')) === strtoupper($lang)
            && !$this->conditionChangeId((int)$last['id'])) {
            return (int)$last['id'];
        }

        return $this->createTransaction($setId, $setName, $lang, 'normal', 0);
    }

    private function createTransaction(string $setId, string $setName, string $lang, string $type = 'normal', int $rollbackOf = 0): int
    {
        global $wpdb;

        $user = $this->currentUser();
        $now = current_time('mysql');

        $ok = $wpdb->insert(
            $this->transactionsTable,
            [
                'type' => $type,
                'rollback_of' => $rollbackOf > 0 ? $rollbackOf : null,
                'set_id' => $setId,
                'set_name' => $setName,
                'lang' => strtoupper($lang),
                'owner_user_id' => (int)$user['id'],
                'owner_user_login' => (string)$user['login'],
                'owner_display_name' => (string)$user['display_name'],
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s']
        );

        return $ok ? (int)$wpdb->insert_id : 0;
    }

    private function insertLine(int $transactionId, array $line): bool
    {
        global $wpdb;

        $qtyBefore = max(0, (int)($line['qty_before'] ?? 0));
        $qtyAfter = max(0, (int)($line['qty_after'] ?? 0));
        $meta = $line['meta'] ?? [];

        return false !== $wpdb->insert(
            $this->linesTable,
            [
                'transaction_id' => $transactionId,
                'product_id' => max(0, (int)($line['product_id'] ?? 0)),
                'card_id' => (string)($line['card_id'] ?? ''),
                'card_number' => (string)($line['card_number'] ?? ''),
                'card_name' => $this->decodeText((string)($line['card_name'] ?? '')),
                'finish' => (string)($line['finish'] ?? ''),
                'lang' => strtoupper((string)($line['lang'] ?? '')),
                'action' => (string)($line['action'] ?? 'stock_changed'),
                'qty_before' => $qtyBefore,
                'qty_after' => $qtyAfter,
                'delta_qty' => $qtyAfter - $qtyBefore,
                'meta_json' => $meta ? (string)wp_json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
                'created_at' => current_time('mysql'),
            ],
            ['%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s']
        );
    }

    private function touchTransaction(int $transactionId): void
    {
        global $wpdb;
        if ($transactionId <= 0) return;

        $wpdb->update(
            $this->transactionsTable,
            ['updated_at' => current_time('mysql')],
            ['id' => $transactionId],
            ['%s'],
            ['%d']
        );
    }

    private function snapshotProduct(int $productId): array
    {
        if ($productId <= 0 || get_post_type($productId) !== 'product') return [];

        $cardId = (string)get_post_meta($productId, $this->meta('card_id'), true);
        $finish = (string)get_post_meta($productId, $this->meta('finish'), true);
        $lang = strtoupper((string)get_post_meta($productId, $this->meta('language'), true));
        $setId = (string)get_post_meta($productId, $this->meta('set_id'), true);
        $setName = (string)get_post_meta($productId, $this->meta('set_name'), true);
        $stock = get_post_meta($productId, $this->stockMeta, true);

        if ($setId === '') {
            $setId = $this->extractSetIdFromCardId($cardId);
        }

        $title = $this->decodeText((string)get_the_title($productId));
        $cardNumberMeta = $this->meta('card_number', '');
        $cardNameMeta = $this->meta('card_name', '');
        $cardNumber = $cardNumberMeta !== '' ? (string)get_post_meta($productId, $cardNumberMeta, true) : '';
        $cardName = $cardNameMeta !== '' ? (string)get_post_meta($productId, $cardNameMeta, true) : '';

        return [
            'product_id' => $productId,
            'post_title' => $title,
            'post_status' => (string)get_post_status($productId),
            'card_id' => $cardId,
            'card_number' => $cardNumber !== '' ? $cardNumber : $this->extractCardNumberFromCardId($cardId),
            'card_name' => $cardName !== '' ? $cardName : $this->extractCardNameFromTitle($title),
            'finish' => $finish,
            'lang' => $lang ?: 'EN',
            'set_id' => $setId,
            'set_name' => $setName,
            'stock' => is_numeric($stock) ? (int)$stock : 0,
        ];
    }

    private function currentUser(): array
    {
        $user = function_exists('wp_get_current_user') ? wp_get_current_user() : null;

        if ($user && !empty($user->ID)) {
            return [
                'id' => (int)$user->ID,
                'login' => (string)$user->user_login,
                'display_name' => (string)($user->display_name ?: $user->user_login),
            ];
        }

        return [
            'id' => 0,
            'login' => 'system',
            'display_name' => 'System',
        ];
    }

    private function cleanSetInfo(array $setInfo): array
    {
        return [
            'id' => (string)($setInfo['id'] ?? ''),
            'name' => (string)($setInfo['name'] ?? ''),
            'ptcgoCode' => (string)($setInfo['ptcgoCode'] ?? ''),
            'series' => (string)($setInfo['series'] ?? ''),
        ];
    }

    private function extractSetIdFromCardId(string $cardId): string
    {
        $pos = strrpos($cardId, '-');
        if ($pos === false || $pos <= 0) return '';
        return substr($cardId, 0, $pos);
    }

    private function extractCardNumberFromCardId(string $cardId): string
    {
        $pos = strrpos($cardId, '-');
        if ($pos === false) return '';
        return substr($cardId, $pos + 1);
    }

    private function extractCardNameFromTitle(string $title): string
    {
        $parts = array_map('trim', explode(' - ', $title));
        return (string)($parts[0] ?? $title);
    }

    private function lineTitle(array $line): string
    {
        $num = trim((string)($line['card_number'] ?? ''));
        $name = trim($this->decodeText((string)($line['card_name'] ?? '')));
        $finish = trim((string)($line['finish'] ?? ''));

        $left = trim(($num !== '' ? $num . ' ' : '') . ($name !== '' ? $name : (string)($line['card_id'] ?? '')));
        return trim($left . ($finish !== '' ? ' / ' . $finish : ''));
    }

    private function decodeText(string $text): string
    {
        if ($text === '') return '';

        if (function_exists('wp_specialchars_decode')) {
            $text = wp_specialchars_decode($text, ENT_QUOTES);
        }

        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function formatLineForOutput(array $line): array
    {
        // Missing historical condition means NM by definition; explicit
        // invalid metadata remains an error rather than silently becoming NM.
        try {
            $identity = HistoryStockReference::identity($line);
        } catch (\DomainException $e) {
            $identity = ['condition'=>null,'parent_id'=>0];
        }
        return [
            'condition' => $identity['condition'],
            'parent_id' => $identity['parent_id'],
            'id' => (int)($line['id'] ?? 0),
            'product_id' => (int)($line['product_id'] ?? 0),
            'card_id' => (string)($line['card_id'] ?? ''),
            'card_number' => (string)($line['card_number'] ?? ''),
            'card_name' => $this->decodeText((string)($line['card_name'] ?? '')),
            'finish' => (string)($line['finish'] ?? ''),
            'lang' => (string)($line['lang'] ?? ''),
            'action' => (string)($line['action'] ?? ''),
            'qty_before' => (int)($line['qty_before'] ?? 0),
            'qty_after' => (int)($line['qty_after'] ?? 0),
            'delta_qty' => (int)($line['delta_qty'] ?? 0),
        ];
    }
}
