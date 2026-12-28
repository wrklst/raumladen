<?php

use App\Invoicing\DocumentLock;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. MySQL keeps every step done before a failure, so each can be repeated.
     */
    public function up(): void
    {
        if (! Schema::hasTable('journal_entries')) {
            Schema::create('journal_entries', function (Blueprint $table) {
                $table->id();
                $table->string('event');
                // Text, not JSON: MySQL would reorder the keys, and the hash covers the exact text.
                $table->longText('payload');
                $table->string('actor');
                $table->dateTime('occurred_at');
                $table->char('previous_hash', 64)->unique();
                $table->char('hash', 64);
            });
        }

        if (! Schema::hasColumn('invoices', 'pdf_sha256')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->char('pdf_sha256', 64)->nullable()->after('pdf_path');
            });
        }

        try {
            DocumentLock::install();
        } catch (QueryException $e) {
            // A database user without the right to create triggers must not keep the shop from
            // installing. shop:check and documents:verify name the gap until documents:lock closes it.
            report($e);
        }

        // Documents issued before: from now on their files are checked against today's state.
        // After the lock, which lets a missing hash be written once.
        DocumentLock::hashFiles();
    }

    /**
     * Reverse the migrations. The journal and the hashes stay: they are records
     * that have to be kept, and up() goes on with what is there.
     */
    public function down(): void
    {
        DocumentLock::remove();
    }
};
