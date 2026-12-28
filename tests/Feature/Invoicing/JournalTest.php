<?php

use App\Invoicing\DocumentLock;
use App\Invoicing\InvoiceIssuer;
use App\Invoicing\Journal;
use App\Models\DatevExport;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Order;
use App\Settings\GoLiveCheck;
use App\Settings\ShopSettings;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(fn () => Storage::fake('local'));

function lockedInvoice(): Invoice
{
    return app(InvoiceIssuer::class)->issueInvoice(Order::factory()->paid()->create());
}

function storedExport(): DatevExport
{
    $export = DatevExport::query()->create(['from_date' => '2026-06-01', 'to_date' => '2026-06-30', 'invoice_count' => 1, 'booking_count' => 1, 'path' => '', 'sha256' => '']);
    Storage::disk('local')->put('datev/a.csv', 'csv');
    $export->update(['path' => 'datev/a.csv', 'sha256' => hash('sha256', 'csv')]);

    return $export;
}

test('issuing a document records it with the hash of its PDF', function () {
    $invoice = lockedInvoice();

    expect($invoice->pdf_sha256)->toBe(hash('sha256', Storage::disk('local')->get($invoice->pdf_path)))
        ->and(JournalEntry::query()->sole())->event->toBe(Journal::DOCUMENT_ISSUED)->actor->toBe('system')
        ->and(JournalEntry::query()->sole()->data())->toMatchArray(['number' => 'RE-00001', 'total_gross_cents' => 1070, 'pdf_sha256' => $invoice->pdf_sha256]);
});

test('the database refuses to change or delete what was issued', function (string $table, array $change) {
    lockedInvoice();
    storedExport();

    expect(fn () => DB::transaction(fn () => DB::table($table)->update($change)))->toThrow(QueryException::class, 'never changed or deleted')
        ->and(fn () => DB::transaction(fn () => DB::table($table)->delete()))->toThrow(QueryException::class, 'never changed or deleted');
})->with([
    'invoice amount' => ['invoices', ['total_gross_cents' => 1]],
    'invoice number, upper and lower case' => ['invoices', ['number' => 're-00001']],
    'invoice content' => ['invoices', ['snapshot' => '{}']],
    'invoice PDF' => ['invoices', ['pdf_path' => null]],
    'invoice PDF hash' => ['invoices', ['pdf_sha256' => 'x']],
    'export period' => ['datev_exports', ['from_date' => '2026-01-01']],
    'export hash' => ['datev_exports', ['sha256' => 'x']],
    'journal' => ['journal_entries', ['payload' => '{}']],
]);

test('an invoice can still be assigned to an export', function () {
    $invoice = lockedInvoice();
    $export = storedExport();

    Invoice::query()->whereKey($invoice->id)->update(['datev_export_id' => $export->id]);

    expect($invoice->refresh()->datev_export_id)->toBe($export->id);
});

test('a DATEV export cannot be changed or deleted through its model', function () {
    $export = storedExport();

    expect(fn () => $export->update(['invoice_count' => 9]))->toThrow(LogicException::class, 'immutable')
        ->and(fn () => $export->delete())->toThrow(LogicException::class, 'cannot be deleted');
});

test('changed settings are recorded with old and new value, secrets without either', function () {
    config(['shop.invoice.due_days' => 14, 'shop.orders.unpaid_cancel_days' => 14]);

    ShopSettings::save('payment', ['mollie_key' => 'test_secret', 'invoice_due_days' => '30', 'unpaid_cancel_days' => '14']);

    expect(JournalEntry::query()->orderBy('id')->get()->map->data()->all())->toBe([
        ['setting' => 'shop.payments.mollie.api_key'],
        ['setting' => 'shop.invoice.due_days', 'old' => 14, 'new' => 30],
    ]);
});

test('the check passes for untouched documents', function () {
    lockedInvoice();
    lockedInvoice();
    storedExport();

    $this->artisan('documents:verify')->assertSuccessful();
});

test('the check finds what was changed behind the back of the shop', function (Closure $tamper, string $finding) {
    lockedInvoice();
    lockedInvoice();
    storedExport();
    DocumentLock::remove();
    $tamper();
    DocumentLock::install();

    $this->artisan('documents:verify')->expectsOutputToContain($finding)->assertFailed();
    $this->artisan('documents:verify')->assertFailed();

    // Found twice, recorded once.
    expect(JournalEntry::query()->where('event', Journal::CHECK_FAILED)->count())->toBe(1);
})->with([
    'journal entry changed' => [fn () => DB::table('journal_entries')->where('id', 1)->update(['actor' => 'user:1']), 'journal is broken at entry 1'],
    'journal entry removed' => [fn () => DB::table('journal_entries')->where('id', 1)->delete(), 'journal is broken at entry 2'],
    'amount changed' => [fn () => DB::table('invoices')->where('number', 'RE-00001')->update(['total_gross_cents' => 1]), 'RE-00001: differs'],
    'invoice removed' => [fn () => DB::table('invoices')->where('number', 'RE-00002')->delete(), 'RE-00002: missing'],
    'PDF changed' => [fn () => Storage::disk('local')->put(Invoice::query()->where('number', 'RE-00001')->value('pdf_path'), 'x'), 'RE-00001: the PDF is missing, unreadable or was changed'],
    'DATEV file lost' => [fn () => Storage::disk('local')->delete('datev/a.csv'), 'a.csv: the file is missing'],
]);

test('a database without the triggers is named until documents:lock creates them', function () {
    DocumentLock::remove();

    expect(collect(GoLiveCheck::problems())->contains(fn (string $problem) => str_contains($problem, 'documents:lock')))->toBeTrue();
    $this->artisan('documents:verify')->assertFailed();

    $this->artisan('documents:lock')->assertSuccessful();

    expect(DocumentLock::installed())->toBeTrue();
    $this->artisan('documents:verify')->assertSuccessful();
});

test('a finding that comes back after a clean check is recorded again', function () {
    $invoice = lockedInvoice();
    $pdf = Storage::disk('local')->get($invoice->pdf_path);

    foreach ([null, null, $pdf, $pdf, null] as $content) {
        $content === null ? Storage::disk('local')->delete($invoice->pdf_path) : Storage::disk('local')->put($invoice->pdf_path, $content);
        $this->artisan('documents:verify')->run();
    }

    expect(JournalEntry::query()->where('event', 'like', 'check%')->orderBy('id')->pluck('event')->all())
        ->toBe([Journal::CHECK_FAILED, Journal::CHECK_PASSED, Journal::CHECK_FAILED]);
});

test('a disk that throws on a missing file does not end the check', function () {
    $invoice = lockedInvoice();
    $second = lockedInvoice();
    config(['filesystems.disks.throwing' => ['driver' => 'local', 'root' => storage_path('framework/testing/throwing'), 'throw' => true], 'shop.invoice.disk' => 'throwing']);

    $this->artisan('documents:verify')
        ->expectsOutputToContain("{$invoice->number}: the PDF is missing")
        ->expectsOutputToContain("{$second->number}: the PDF is missing")
        ->assertFailed();
});

test('rolling the migration back keeps journal and hashes, and it can run again', function () {
    $invoice = lockedInvoice();
    $migration = require database_path('migrations/2026_12_28_160000_create_journal_and_lock_documents.php');

    $migration->down();

    expect(DocumentLock::installed())->toBeFalse()
        ->and(JournalEntry::query()->count())->toBe(1)
        ->and($invoice->refresh()->pdf_sha256)->not->toBeNull();

    $migration->up();
    $migration->up();

    expect(DocumentLock::installed())->toBeTrue()->and(JournalEntry::query()->count())->toBe(1);
});

test('a document without a hash gets it, locked or not, and one with a hash keeps it', function () {
    $invoice = lockedInvoice();
    $other = lockedInvoice();
    $hash = $invoice->pdf_sha256;
    $otherHash = $other->pdf_sha256;
    DocumentLock::remove();
    DB::table('invoices')->where('id', $invoice->id)->update(['pdf_sha256' => null]);
    DocumentLock::install();
    Storage::disk('local')->put($other->pdf_path, 'changed');

    $this->artisan('documents:lock')->assertSuccessful();

    expect($invoice->refresh()->pdf_sha256)->toBe($hash)
        ->and($other->refresh()->pdf_sha256)->toBe($otherHash);
});
