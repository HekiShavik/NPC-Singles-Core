<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/**
 * One database write scope for Singles. Advisory lock is shared across
 * games on this site and is connection-owned (released on disconnect).
 * This is not a lock on arbitrary WordPress or WooCommerce writers.
 *
 * The caller must own the outer DB transaction, have installed schemas
 * before entry, and avoid DDL/implicit commits and non-database side effects.
 * Until those conditions are enforced for production entry points, the
 * calling write services retain their disposable-test guards.
 */
final class InventoryWriteScope
{
    private static bool $active = false;

    public static function productTables(): array
    {
        global $wpdb;
        return [
            $wpdb->posts, $wpdb->postmeta, $wpdb->terms, $wpdb->term_taxonomy,
            $wpdb->term_relationships, $wpdb->termmeta, $wpdb->options,
            $wpdb->prefix . 'wc_product_meta_lookup',
            $wpdb->prefix . 'wc_product_attributes_lookup',
        ];
    }

    public static function lockName(): string
    {
        global $wpdb;
        return 'nps-write-' . substr(hash('sha256', DB_NAME . ':' . $wpdb->prefix), 0, 48);
    }

    private static function assertTransactionalTables(array $tables): void
    {
        global $wpdb;
        $tables = array_values(array_unique(array_merge(self::productTables(),$tables)));
        $placeholders = implode(',',array_fill(0,count($tables),'%s'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT TABLE_NAME AS table_name, ENGINE AS engine FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$placeholders})",
            ...$tables
        ), ARRAY_A);
        if ($wpdb->last_error || !is_array($rows)) {
            throw new \RuntimeException('Databasens transaktionsunderstøttelse kunne ikke kontrolleres.');
        }
        $engines = array_column($rows,'engine','table_name');
        foreach ($tables as $table) {
            if (strcasecmp((string)($engines[$table] ?? ''),'InnoDB') !== 0) {
                throw new \DomainException('Databasetabellen ' . $table . ' mangler InnoDB-transaktionsunderstøttelse.');
            }
        }
    }

    private static function assertConnection(string $lock, string $connection): void
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT CONNECTION_ID() AS connection_id, IS_USED_LOCK(%s) AS owner_id',$lock
        ),ARRAY_A);
        if ($wpdb->last_error || !$row || (string)$row['connection_id'] !== $connection ||
            (string)$row['owner_id'] !== $connection) {
            throw new \RuntimeException('Skrivelåsen eller databaseforbindelsen er mistet.');
        }
    }

    /** Serialize and atomically commit the database work performed by callback.
     * No nested scopes: START TRANSACTION would implicitly commit outer work.
     */
    public static function run(array $tables, callable $work, int $timeout = 3)
    {
        global $wpdb;
        if (self::$active) throw new \LogicException('Indlejrede Singles-skrivetransaktioner understøttes ikke.');
        if ($timeout < 0 || $timeout > 10) throw new \InvalidArgumentException('Ugyldig ventetid for skrivelås.');
        $lock = self::lockName();
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT CONNECTION_ID() AS connection_id, GET_LOCK(%s,%d) AS acquired',$lock,$timeout
        ),ARRAY_A);
        if ($wpdb->last_error || !$row || (string)$row['acquired'] !== '1') {
            throw new \RuntimeException('En anden Singles-skrivning er i gang, eller skrivelåsen er utilgængelig.');
        }
        $connection = (string)$row['connection_id'];
        self::$active = true;
        $started = false;
        try {
            self::assertConnection($lock,$connection);
            self::assertTransactionalTables($tables);
            if ($wpdb->query('START TRANSACTION') === false) throw new \RuntimeException('Databasetransaktionen kunne ikke startes.');
            $started = true;
            $result = $work();
            self::assertConnection($lock,$connection);
            if ($wpdb->query('COMMIT') === false) throw new \RuntimeException('Databasetransaktionen kunne ikke committes.');
            $started = false;
            return $result;
        } catch (\Throwable $e) {
            if ($started) {
                try {
                    self::assertConnection($lock,$connection);
                    if ($wpdb->query('ROLLBACK') === false) throw new \RuntimeException('ROLLBACK fejlede.');
                } catch (\Throwable $rollbackError) {
                    throw new \RuntimeException('Databasens resultat er usikkert. Genindlæs og kontrollér lageret før et nyt forsøg.',0,$e);
                }
            }
            throw $e;
        } finally {
            // Do not turn a successful COMMIT into an apparent failure just
            // because the lock-release response is lost. No retry on unknown result.
            $released = $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));
            self::$active = false;
            if ((string)$released !== '1') error_log('NPC Singles: database write lock release could not be confirmed.');
        }
    }
}
