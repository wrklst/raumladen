<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line of the append-only journal, written by App\Invoicing\Journal. The
 * payload is kept as the exact text that was hashed.
 *
 * @property int $id
 * @property string $event
 * @property string $payload JSON
 * @property string $actor "user:ID" or "system"
 * @property Carbon $occurred_at
 * @property string $previous_hash
 * @property string $hash
 */
#[Fillable(['event', 'payload', 'actor', 'occurred_at', 'previous_hash', 'hash'])]
class JournalEntry extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, mixed>
     */
    public function data(): array
    {
        return json_decode($this->payload, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }
}
