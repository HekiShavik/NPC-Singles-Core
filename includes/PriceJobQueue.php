<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/**
 * Durable FIFO per price provider. Pricing supplies the step handler;
 * Core owns the cursor, controls, scheduling and concurrency.
 */
final class PriceJobQueue
{
    private const PREFIX = 'price:';
    private const GROUP = 'nps-price-jobs';
    private const DISPATCH = 'nps_price_job_dispatch';
    private const STEP = 'nps_price_job_run';
    private const ACTIVE = "'pending','running','paused','waiting','failed'";

    public static function boot(): void
    {
        add_action(self::DISPATCH, [self::class, 'dispatch']);
        add_action(self::STEP, [self::class, 'run'], 10, 1);
        add_action('action_scheduler_init', [self::class, 'ensureDispatcher']);
        add_action('init', [self::class, 'ensureDispatcher'], 30);
    }

    public static function available(): bool
    {
        return function_exists('as_schedule_single_action')
            && function_exists('as_schedule_recurring_action')
            && function_exists('as_next_scheduled_action');
    }

    public static function ensureDispatcher(): void
    {
        if (!self::available()) return;
        if (false === as_next_scheduled_action(self::DISPATCH, [], self::GROUP)) {
            as_schedule_recurring_action(time() + 10, 60, self::DISPATCH, [], self::GROUP, true);
        }
    }

    /**
     * @param array<string,mixed> $context Display metadata: game_id, game_name, set_id, set_name, provider_name.
     * @param array<int,array<string,mixed>> $items Immutable snapshot of selected card references.
     * @return int Database job id.
     */
    public static function enqueue(string $providerId, array $context, array $items): int
    {
        if (!self::available()) throw new \RuntimeException('Action Scheduler er ikke tilgængelig.');
        $providerId = sanitize_key($providerId);
        $items = array_values($items);
        if ($providerId === '' || strlen($providerId) > 64 || !$items) {
            throw new \InvalidArgumentException('En prisudbyder og mindst ét kort er påkrævet.');
        }
        foreach ($items as $item) {
            if (!is_array($item)) throw new \InvalidArgumentException('Ugyldig kortreference.');
        }
        $cursor = ['items' => $items, 'wait_until' => 0, 'counts' => [], 'outcomes' => []];
        $id = (new DataProviderStore())->saveJob($providerId, self::PREFIX . wp_generate_uuid4(), [
            'status' => 'pending',
            'cursor' => $cursor,
            'progress_current' => 0,
            'progress_total' => count($items),
            'context' => $context,
        ]);
        if ($id <= 0) throw new \RuntimeException('Jobbet kunne ikke gemmes.');
        self::ensureDispatcher();
        self::kick($providerId);
        return $id;
    }

    private static function table(): string { return DataProviderStore::jobsTable(); }

    private static function head(string $providerId): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . self::table() . " WHERE provider_id = %s AND job_key LIKE 'price:%%' AND status IN (" . self::ACTIVE . ') ORDER BY id ASC LIMIT 1',
            $providerId
        ), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    private static function decode($json): array
    {
        $value = json_decode((string)$json, true);
        return is_array($value) ? $value : [];
    }

    private static function kick(string $providerId, int $when = 0, bool $fromWorker = false): void
    {
        if (!self::available()) return;
        $when = max(time() + 1, $when);
        $args = [$providerId];
        $next = as_next_scheduled_action(self::STEP, $args, self::GROUP);
        if (is_numeric($next) && (int)$next <= $when) return;
        if ($next === true && !$fromWorker) return;
        // An executing action is still visible to Action Scheduler. A successor
        // must not use unique=true, or the current action can suppress it.
        as_schedule_single_action($when, self::STEP, $args, self::GROUP, false);
    }

    public static function dispatch(): void
    {
        global $wpdb;
        $providers = $wpdb->get_col('SELECT DISTINCT provider_id FROM ' . self::table()
            . " WHERE job_key LIKE 'price:%' AND status IN (" . self::ACTIVE . ')');
        foreach ((array)$providers as $providerId) {
            $head = self::head((string)$providerId);
            if (!$head || in_array($head['status'], ['paused','failed'], true)) continue;
            $cursor = self::decode($head['cursor']);
            self::kick((string)$providerId, (int)($cursor['wait_until'] ?? 0));
        }
    }

    /**
     * Admin polling can drive a due provider lane without waiting for WP-Cron.
     * run() still owns the provider lock, FIFO, controls and checkpointing.
     */
    public static function driveReady(string $providerId): bool
    {
        if (!self::available()) return false;
        $providerId = sanitize_key($providerId);
        if ($providerId === '' || strlen($providerId) > 64) return false;
        $head = self::head($providerId);
        if (!$head || in_array($head['status'], ['paused','failed'], true)) return false;
        $cursor = self::decode($head['cursor']);
        if ((int)($cursor['wait_until'] ?? 0) > time()) return false;
        self::run($providerId);
        return true;
    }

    /**
     * Handler: apply_filters('nps_core_price_job_step', null, $providerId, $items, $context, $offset).
     * Return ['status'=>'ok', 'consumed'=>N, 'counts'=>[...], 'outcomes'=>[...], 'message'=>'...'],
     * with optional boolean outcomes indicating usable prices for each consumed item,
     * ['status'=>'wait','retry_after'=>seconds,'message'=>'...'] or
     * ['status'=>'failed','message'=>'...']. A wait/failure consumes no cards.
     * The handler must be idempotent: a worker crash before checkpoint can retry a batch.
     */
    public static function run(string $providerId): void
    {
        global $wpdb;
        $providerId = sanitize_key($providerId);
        if ($providerId === '') return;
        $lock = 'nps_price_' . substr(hash('sha256', DB_NAME . ':' . self::table() . ':' . $providerId), 0, 48);
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== '1') return;

        $scheduleNext = false;
        try {
            $row = self::head($providerId);
            if (!$row || in_array($row['status'], ['paused','failed'], true)) return;
            $id = (int)$row['id'];
            $offset = (int)$row['progress_current'];
            $total = (int)$row['progress_total'];
            $cursor = self::decode($row['cursor']);
            $context = self::decode($row['context']);
            if ((int)($cursor['wait_until'] ?? 0) > time()) {

                $scheduleNext = true;
                return;
            }
            // Do not overwrite a concurrent pause or cancellation.
            if ($row['status'] !== 'running') {
                $changed = $wpdb->query($wpdb->prepare(
                    'UPDATE ' . self::table() . " SET status='running', updated_at=%s WHERE id=%d AND status IN ('pending','waiting')",
                    gmdate('Y-m-d H:i:s'), $id
                ));
                if ($changed !== 1) return;
            }
            $items = $cursor['items'] ?? [];
            if (!is_array($items) || count($items) !== $total) {
                self::checkpoint($id, $offset, $cursor, 'failed', 'Jobbets kortliste er ugyldig.');
                return;
            }

            if ($offset >= $total) {
                self::checkpoint($id, $offset, $cursor, 'completed', '');
                $scheduleNext = true;
                return;
            }
            // One bounded unit per scheduler action. Provider-specific batch size
            // can be lowered by the consumer without changing Core.
            $size = max(1, min(20, (int)apply_filters('nps_core_price_job_batch_size', 1, $providerId, $context)));
            $batch = array_slice($items, $offset, $size);
            try {
                $result = apply_filters('nps_core_price_job_step', null, $providerId, $batch, $context, $offset);
                if (!is_array($result)) throw new \RuntimeException('Ingen prisjob-handler er tilgængelig.');
                $outcome = (string)($result['status'] ?? '');
                $message = (string)($result['message'] ?? '');
                if ($outcome === 'ok') {
                    $consumed = (int)($result['consumed'] ?? 0);
                    if ($consumed < 1 || $consumed > count($batch)) throw new \RuntimeException('Ugyldig fremdrift fra prisudbyderen.');
                    $cursor['wait_until'] = 0;
                    foreach ((array)($result['counts'] ?? []) as $key => $count) {
                        $key = sanitize_key((string)$key);
                        if ($key !== '') $cursor['counts'][$key] = (int)($cursor['counts'][$key] ?? 0) + max(0, (int)$count);
                    }
                    $outcomes = $result['outcomes'] ?? null;
                    if ($outcomes !== null) {
                        if (!is_array($outcomes) || count($outcomes) !== $consumed) throw new \RuntimeException('Ugyldige kortresultater fra prisudbyderen.');
                        foreach (array_values($outcomes) as $index => $usable) {
                            $cursor['outcomes'][$offset + $index] = (bool)$usable;
                        }
                    }
                    $offset += $consumed;
                    self::checkpoint($id, $offset, $cursor, $offset >= $total ? 'completed' : 'running', $message);
                    $scheduleNext = true;
                } elseif ($outcome === 'wait') {
                    $cursor['wait_until'] = time() + max(1, (int)($result['retry_after'] ?? 60));
                    self::checkpoint($id, $offset, $cursor, 'waiting', $message ?: 'Afventer API-kvote.');

                    $scheduleNext = true;
                } elseif ($outcome === 'failed') {
                    self::checkpoint($id, $offset, $cursor, 'failed', $message ?: 'Prisjobbet kunne ikke fortsætte.');
                } else {
                    throw new \RuntimeException('Ukendt resultat fra prisjob-handler.');
                }
            } catch (\Throwable $e) {
                self::checkpoint($id, $offset, $cursor, 'failed', $e->getMessage());
            }
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            // Re-read the head after releasing the lock: cancelling a waiting
            // job must not delay the following job until the old quota deadline.
            $head = self::head($providerId);
            if ($head && !in_array($head['status'], ['paused','failed'], true)) {
                $waitUntil = (int)(self::decode($head['cursor'])['wait_until'] ?? 0);
                if ($scheduleNext || $head['status'] === 'pending') self::kick($providerId, $waitUntil, true);
            }
        }
    }

    private static function checkpoint(int $id, int $offset, array $cursor, string $status, string $message): void
    {
        global $wpdb;
        $saved = $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . " SET progress_current=%d, `cursor`=%s, status=CASE WHEN status='running' THEN %s ELSE status END, last_error=%s, updated_at=%s WHERE id=%d",
            $offset, wp_json_encode($cursor), $status, sanitize_textarea_field($message), gmdate('Y-m-d H:i:s'), $id
        ));
        if ($saved === false) {
            throw new \RuntimeException('Kunne ikke gemme prisjobbets fremdrift: ' . $wpdb->last_error);
        }
    }

    /**
     * Pause (including a waiting/queued job), resume or cancel.
     * A paused/failed head reserves its provider's FIFO position.
     */
    public static function control(int $id, string $action): bool
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT id, provider_id, status FROM ' . self::table() . " WHERE id=%d AND job_key LIKE 'price:%%'",
            $id
        ), ARRAY_A);
        if (!$row) return false;
        $states = [
            'pause' => ['paused', ['pending','running','waiting']],
            'resume' => ['pending', ['paused','failed']],
            'cancel' => ['cancelled', ['pending','running','waiting','paused','failed']],
        ];
        if (!isset($states[$action])) return false;
        [$target, $allowed] = $states[$action];
        if (!in_array($row['status'], $allowed, true)) return false;
        $changed = $wpdb->query($wpdb->prepare(
            'UPDATE ' . self::table() . ' SET status=%s, updated_at=%s WHERE id=%d AND status=%s',
            $target, gmdate('Y-m-d H:i:s'), $id, $row['status']
        ));
        if ($changed === 1 && $action !== 'pause') self::kick((string)$row['provider_id']);
        return $changed === 1;
    }

    /**
     * Read a dependency's result for a particular card. A cancelled job has
     * no result for cards not yet processed; treat those as unavailable.
     */
    public static function itemOutcome(int $id, int $offset): array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT status, progress_current, progress_total, `cursor` FROM ' . self::table() . " WHERE id=%d AND job_key LIKE 'price:%%'",
            $id
        ), ARRAY_A);
        if ($wpdb->last_error !== '') {
            throw new \RuntimeException('Kunne ikke læse det forudgående prisjob: ' . $wpdb->last_error);
        }
        if (!$row || $offset < 0 || $offset >= (int)$row['progress_total']) {
            return ['state'=>'missing', 'usable'=>false];
        }
        if ($offset < (int)$row['progress_current']) {
            $cursor = self::decode($row['cursor']);
            return ['state'=>'ready', 'usable'=>!empty($cursor['outcomes'][$offset])];
        }
        if ($row['status'] === 'cancelled') return ['state'=>'ready', 'usable'=>false];
        if ($row['status'] === 'completed') return ['state'=>'missing', 'usable'=>false];
        return ['state'=>'waiting', 'usable'=>false];
    }

    /** Lightweight view for all game pages; never exposes the card payload. */
    public static function overview(): array
    {
        global $wpdb;
        $columns = 'id, provider_id, status, progress_current, progress_total, context, last_error, updated_at';
        $active = $wpdb->get_results('SELECT ' . $columns . ' FROM ' . self::table()
            . " WHERE job_key LIKE 'price:%' AND status IN (" . self::ACTIVE . ') ORDER BY provider_id ASC, id ASC', ARRAY_A);
        $recent = $wpdb->get_results('SELECT ' . $columns . ' FROM ' . self::table()
            . " WHERE job_key LIKE 'price:%' AND status IN ('completed','cancelled') ORDER BY updated_at DESC,id DESC LIMIT 10", ARRAY_A);
        $out = [];
        foreach (array_merge((array)$active, (array)$recent) as $row) {
            $context = self::decode($row['context']);
            $out[] = [
                'id' => (int)$row['id'],
                'provider_id' => (string)$row['provider_id'],
                'provider_name' => (string)($context['provider_name'] ?? $row['provider_id']),
                'game_id' => (string)($context['game_id'] ?? ''),
                'set_id' => (string)($context['set_id'] ?? ''),
                'game_name' => (string)($context['game_name'] ?? $context['game_id'] ?? ''),
                'set_name' => (string)($context['set_name'] ?? $context['set_id'] ?? ''),
                'status' => (string)$row['status'],
                'current' => (int)$row['progress_current'],
                'total' => (int)$row['progress_total'],
                'message' => (string)$row['last_error'],
            ];
        }
        return $out;
    }
}
