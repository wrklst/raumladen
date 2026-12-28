<?php

namespace App\Console\Commands;

use App\Invoicing\DocumentLock;
use App\Invoicing\Journal;
use App\Models\DatevExport;
use App\Models\Invoice;
use App\Models\JournalEntry;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The daily check of the books: the journal is unbroken, every document in it
 * still exists with its amount, and every stored file is the one that was
 * issued. Findings go to the journal and by mail to the seller's address.
 */
#[Signature('documents:verify')]
#[Description('Check issued documents, DATEV files and the journal for changes and losses')]
class VerifyDocuments extends Command
{
    public function handle(Journal $journal): int
    {
        $problems = [
            ...$this->lock(),
            ...$this->journal($journal),
            ...$this->documents(),
            ...$this->exports(),
        ];

        if ($problems === []) {
            if ($this->lastCheck()?->event === Journal::CHECK_FAILED) {
                $journal->record(Journal::CHECK_PASSED, []);
            }

            $this->components->info('Documents, DATEV files and journal are unchanged.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->components->error($problem);
        }

        $this->tell($journal, $problems);

        return self::FAILURE;
    }

    /**
     * @return list<string>
     */
    private function lock(): array
    {
        return DocumentLock::installed() ? [] : [__('The database does not protect issued documents. Run php artisan documents:lock.')];
    }

    /**
     * @return list<string>
     */
    private function journal(Journal $journal): array
    {
        $brokenAt = $journal->brokenAt();
        $problems = $brokenAt === null ? [] : [__('The journal is broken at entry :id.', ['id' => $brokenAt])];

        foreach (JournalEntry::query()->where('event', Journal::DOCUMENT_ISSUED)->orderBy('id')->lazy() as $entry) {
            $issued = $entry->data();
            $invoice = Invoice::query()->where('number', $issued['number'])->first();

            if ($invoice === null) {
                $problems[] = __('Document :number: missing in the database.', ['number' => $issued['number']]);
            } elseif ($invoice->total_gross_cents !== $issued['total_gross_cents'] || $invoice->pdf_sha256 !== $issued['pdf_sha256']) {
                $problems[] = __('Document :number: differs from what was issued.', ['number' => $issued['number']]);
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function documents(): array
    {
        $problems = [];

        foreach (Invoice::query()->select(['id', 'number', 'pdf_path', 'pdf_sha256'])->orderBy('id')->lazy() as $invoice) {
            if (! $this->isUnchanged(config('shop.invoice.disk'), $invoice->pdf_path, $invoice->pdf_sha256)) {
                $problems[] = __('Document :number: the PDF is missing, unreadable or was changed.', ['number' => $invoice->number]);
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function exports(): array
    {
        $problems = [];

        foreach (DatevExport::query()->orderBy('id')->lazy() as $export) {
            if (! $this->isUnchanged('local', $export->path, $export->sha256)) {
                $problems[] = __('DATEV export :file: the file is missing, unreadable or was changed.', ['file' => basename($export->path)]);
            }
        }

        return $problems;
    }

    private function lastCheck(): ?JournalEntry
    {
        return JournalEntry::query()->whereIn('event', [Journal::CHECK_FAILED, Journal::CHECK_PASSED])->latest('id')->first();
    }

    private function isUnchanged(string $disk, ?string $path, ?string $sha256): bool
    {
        $content = $path === null ? null : rescue(fn () => Storage::disk($disk)->get($path));

        return $content !== null && $sha256 !== null && hash_equals($sha256, hash('sha256', $content));
    }

    /**
     * The journal takes a finding once, the mail repeats it every day until it is settled.
     *
     * @param  list<string>  $problems
     */
    private function tell(Journal $journal, array $problems): void
    {
        $last = $this->lastCheck();

        // One that comes back after a clean check is a new one.
        if ($last?->event !== Journal::CHECK_FAILED || $last->data()['problems'] !== $problems) {
            $journal->record(Journal::CHECK_FAILED, ['problems' => $problems]);
        }

        $address = (string) config('shop.seller.email');

        try {
            Mail::raw(implode("\n", $problems), function ($message) use ($address): void {
                $message->to($address)->subject(__('Check of the issued documents: something is wrong'));
            });
        } catch (Throwable $e) {
            report($e);
        }
    }
}
