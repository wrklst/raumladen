<?php

use App\Invoicing\DocumentLock;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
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

        Schema::table('invoices', function (Blueprint $table) {
            $table->char('pdf_sha256', 64)->nullable()->after('pdf_path');
        });

        // Documents issued before: from now on their files are checked against today's state.
        foreach (DB::table('invoices')->whereNotNull('pdf_path')->orderBy('id')->get(['id', 'pdf_path']) as $invoice) {
            $pdf = Storage::disk(config('shop.invoice.disk'))->get($invoice->pdf_path);

            if ($pdf !== null) {
                DB::table('invoices')->where('id', $invoice->id)->update(['pdf_sha256' => hash('sha256', $pdf)]);
            }
        }

        try {
            DocumentLock::install();
        } catch (QueryException $e) {
            // A database user without the right to create triggers must not keep the shop from
            // installing. shop:check and documents:verify name the gap until documents:lock closes it.
            report($e);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DocumentLock::remove();

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('pdf_sha256');
        });

        Schema::dropIfExists('journal_entries');
    }
};
