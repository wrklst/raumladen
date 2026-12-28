<?php

namespace App\Invoicing;

use App\Models\JournalEntry;
use App\Models\NumberSequence;
use Illuminate\Support\Facades\DB;

/**
 * What happened to the books, in order: documents issued, DATEV files written,
 * settings changed, checks failed. Each entry carries the hash of the one
 * before it, so an entry changed or removed later breaks the chain.
 */
class Journal
{
    public const string DOCUMENT_ISSUED = 'document_issued';

    public const string DATEV_EXPORTED = 'datev_exported';

    public const string SETTING_CHANGED = 'setting_changed';

    /** The first check without findings after a failed one. */
    public const string CHECK_PASSED = 'check_passed';

    public const string CHECK_FAILED = 'check_failed';

    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(string $event, array $payload): JournalEntry
    {
        return DB::transaction(function () use ($event, $payload): JournalEntry {
            // Holds back every other writer until this one is done: the chain cannot fork.
            NumberSequence::claim('journal');
            $previous = (string) JournalEntry::query()->lockForUpdate()->latest('id')->value('hash');

            $entry = new JournalEntry([
                'event' => $event,
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'actor' => auth()->id() === null ? 'system' : 'user:'.auth()->id(),
                'occurred_at' => now()->startOfSecond(),
                'previous_hash' => $previous,
            ]);
            $entry->hash = $this->hash($entry);
            $entry->save();

            return $entry;
        });
    }

    /**
     * The first entry that no longer fits the one before it, or null.
     */
    public function brokenAt(): ?int
    {
        $previous = '';

        foreach (JournalEntry::query()->orderBy('id')->lazy() as $entry) {
            if ($entry->previous_hash !== $previous || ! hash_equals($this->hash($entry), $entry->hash)) {
                return $entry->id;
            }

            $previous = $entry->hash;
        }

        return null;
    }

    private function hash(JournalEntry $entry): string
    {
        return hash('sha256', implode('|', [$entry->previous_hash, $entry->event, $entry->occurred_at->format('Y-m-d H:i:s'), $entry->actor, $entry->payload]));
    }
}
