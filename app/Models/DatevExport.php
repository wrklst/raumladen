<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * @property int $id
 * @property Carbon $from_date
 * @property Carbon $to_date
 * @property int $invoice_count
 * @property int $booking_count
 * @property string $path
 * @property string $sha256
 * @property int|null $user_id
 * @property int|null $invoices_count
 */
#[Fillable(['from_date', 'to_date', 'invoice_count', 'booking_count', 'path', 'sha256', 'user_id'])]
class DatevExport extends Model
{
    protected static function booted(): void
    {
        static::updating(function (DatevExport $export): void {
            // The row comes first, because the file is named after its id.
            $fillOnce = array_filter(['path', 'sha256'], fn (string $column): bool => $export->getOriginal($column) === '');
            $illegal = array_diff(array_keys($export->getDirty()), ['updated_at'], $fillOnce);

            if ($illegal !== []) {
                throw new LogicException('DATEV exports are immutable: '.implode(', ', $illegal));
            }
        });

        static::deleting(function (): void {
            throw new LogicException('DATEV exports cannot be deleted.');
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_date' => 'date',
            'to_date' => 'date',
        ];
    }
}
