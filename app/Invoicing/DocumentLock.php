<?php

namespace App\Invoicing;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Database triggers that refuse to change or delete issued documents, DATEV
 * exports and journal entries, whoever asks: the models refuse it too, but a
 * query or a database tool does not go through them.
 */
class DocumentLock
{
    /** @var array<literal-string, list<literal-string>> columns that never change */
    private const array FIXED = [
        'invoices' => ['id', 'type', 'number', 'order_id', 'references_invoice_id', 'issued_at', 'currency', 'total_net_cents', 'total_tax_cents', 'total_gross_cents', 'snapshot', 'created_at'],
        // user_id is left out: it empties when the member of staff is deleted.
        'datev_exports' => ['id', 'from_date', 'to_date', 'invoice_count', 'booking_count', 'created_at'],
        'journal_entries' => ['id', 'event', 'payload', 'actor', 'occurred_at', 'previous_hash', 'hash'],
    ];

    /** @var array<literal-string, list<literal-string>> columns written once, right after the row exists */
    private const array WRITTEN_ONCE = [
        'invoices' => ['pdf_path', 'pdf_sha256'],
        'datev_exports' => ['path', 'sha256'],
        'journal_entries' => [],
    ];

    public static function install(): void
    {
        self::remove();

        foreach (self::FIXED as $table => $fixed) {
            $changed = '1 = 0';

            foreach ($fixed as $column) {
                $changed .= ' OR '.self::differs($column);
            }

            foreach (self::WRITTEN_ONCE[$table] as $column) {
                $changed .= " OR (OLD.{$column} <> '' AND ".self::differs($column).')';
            }

            self::refuse($table, 'UPDATE', $changed);
            self::refuse($table, 'DELETE', '1 = 1');
        }
    }

    /**
     * @param  literal-string  $table
     * @param  literal-string  $action
     * @param  literal-string  $condition
     */
    private static function refuse(string $table, string $action, string $condition): void
    {
        $trigger = "CREATE TRIGGER {$table}_no_{$action} BEFORE {$action} ON {$table}";
        $message = "'{$table}: issued records are never changed or deleted'";

        DB::unprepared(DB::getDriverName() === 'sqlite'
            ? "{$trigger} WHEN {$condition} BEGIN SELECT RAISE(ABORT, {$message}); END"
            : "{$trigger} FOR EACH ROW BEGIN IF {$condition} THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = {$message}; END IF; END");
    }

    /**
     * Compared letter by letter: MySQL's usual collation takes "a" and "A" for the same.
     *
     * @param  literal-string  $column
     * @return literal-string
     */
    private static function differs(string $column): string
    {
        return DB::getDriverName() === 'sqlite'
            ? "NEW.{$column} IS NOT OLD.{$column}"
            : "NOT (CAST(NEW.{$column} AS CHAR) COLLATE utf8mb4_bin <=> CAST(OLD.{$column} AS CHAR) COLLATE utf8mb4_bin)";
    }

    /**
     * Documents without a hash (issued before there was one, or by the previous
     * version while an update was running) get the one of their file as it is now.
     */
    public static function hashFiles(): void
    {
        foreach (DB::table('invoices')->select(['id', 'pdf_path'])->whereNotNull('pdf_path')->whereNull('pdf_sha256')->lazyById() as $invoice) {
            $pdf = rescue(fn () => Storage::disk(config('shop.invoice.disk'))->get($invoice->pdf_path));

            if ($pdf !== null) {
                DB::table('invoices')->where('id', $invoice->id)->whereNull('pdf_sha256')->update(['pdf_sha256' => hash('sha256', $pdf)]);
            }
        }
    }

    public static function remove(): void
    {
        foreach (self::names() as $name) {
            DB::unprepared("DROP TRIGGER IF EXISTS {$name}");
        }
    }

    public static function installed(): bool
    {
        $found = DB::getDriverName() === 'sqlite'
            ? DB::table('sqlite_master')->where('type', 'trigger')->whereIn('name', self::names())->count()
            : DB::table('information_schema.triggers')->where('trigger_schema', DB::getDatabaseName())->whereIn('trigger_name', self::names())->count();

        return $found === count(self::names());
    }

    /**
     * @return list<literal-string>
     */
    private static function names(): array
    {
        $names = [];

        foreach (array_keys(self::FIXED) as $table) {
            $names[] = "{$table}_no_UPDATE";
            $names[] = "{$table}_no_DELETE";
        }

        return $names;
    }
}
