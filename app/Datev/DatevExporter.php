<?php

namespace App\Datev;

use App\Enums\TaxTreatment;
use App\Invoicing\Journal;
use App\Models\DatevExport;
use App\Models\Invoice;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * One booking per invoice and tax group: debtor against revenue account,
 * gross amount, S for invoices and H for credit notes.
 */
class DatevExporter
{
    public function __construct(private DatevExtfWriter $writer, private Journal $journal) {}

    /**
     * What DATEV would refuse the file for before it reads a booking.
     *
     * @return list<string>
     */
    public static function problems(): array
    {
        $datev = config('shop.datev');
        $length = (int) $datev['account_length'];
        $problems = [];

        if (! preg_match('/^\d{4,7}$/', (string) $datev['consultant_number'])) {
            $problems[] = __('The consultant number is missing or not 4 to 7 digits long.');
        }

        if (! preg_match('/^\d{1,5}$/', (string) $datev['client_number'])) {
            $problems[] = __('The client number is missing or not 1 to 5 digits long.');
        }

        if ($length < 4 || $length > 8) {
            $problems[] = __('A ledger account has 4 to 8 digits.');
        }

        // The extra digit is what makes it a customer account.
        if (! preg_match('/^\d{'.($length + 1).'}$/', (string) $datev['debtor_account'])) {
            $problems[] = __('The debtor account must have :digits digits, one more than a ledger account.', ['digits' => $length + 1]);
        }

        foreach (array_unique($datev['accounts']) as $account) {
            if (! preg_match('/^\d{'.$length.'}$/', (string) $account)) {
                $problems[] = __('The revenue account :account must have :digits digits.', ['account' => $account, 'digits' => $length]);
            }
        }

        return $problems;
    }

    /**
     * With $includeExported the documents of the period that already are in an
     * export move to the new one, for when the earlier file was wrong or lost.
     */
    public function export(CarbonInterface $from, CarbonInterface $to, ?int $userId = null, bool $includeExported = false): DatevExport
    {
        if (($problems = self::problems()) !== []) {
            throw new RuntimeException(implode(' ', $problems));
        }

        return DB::transaction(function () use ($from, $to, $userId, $includeExported): DatevExport {
            $invoices = Invoice::query()
                ->bookable()
                ->whereDate('issued_at', '>=', $from->toDateString())
                ->whereDate('issued_at', '<=', $to->toDateString())
                ->when(! $includeExported, fn ($query) => $query->whereNull('datev_export_id'))
                ->orderBy('issued_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($invoices->isEmpty()) {
                throw new RuntimeException($includeExported ? __('No documents in this period.') : __('No unexported documents in this period.'));
            }

            $bookings = array_values($invoices->flatMap(fn (Invoice $invoice) => $this->bookingsFor($invoice))->all());

            $export = DatevExport::query()->create([
                'from_date' => $from->toDateString(),
                'to_date' => $to->toDateString(),
                'invoice_count' => $invoices->count(),
                'booking_count' => count($bookings),
                'path' => '',
                'sha256' => '',
                'user_id' => $userId,
            ]);

            $csv = $this->writer->write($bookings, $from, $to);
            $path = sprintf('datev/EXTF_Buchungsstapel_%s_%s_%d.csv', $from->format('Ymd'), $to->format('Ymd'), $export->id);

            // Without the file the documents must not count as exported.
            if (! Storage::disk('local')->put($path, $csv)) {
                throw new RuntimeException(__('The DATEV file could not be stored. Nothing was exported.'));
            }

            $export->update(['path' => $path, 'sha256' => hash('sha256', $csv)]);

            Invoice::query()->whereKey($invoices->modelKeys())->update(['datev_export_id' => $export->id]);

            $this->journal->record(Journal::DATEV_EXPORTED, [
                'file' => basename($path),
                'sha256' => $export->sha256,
                'documents' => $invoices->pluck('number')->all(),
            ]);

            return $export;
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function bookingsFor(Invoice $invoice): array
    {
        $s = $invoice->snapshot;
        $treatment = TaxTreatment::from($s['tax_treatment']);
        $datev = config('shop.datev');
        $text = ($invoice->isCreditNote() ? 'Gutschrift ' : 'Rechnung ').$s['order']['number'].' '.($s['buyer']['company'] ?: $s['buyer']['name']);

        $lines = [];

        foreach ($s['tax_groups'] as $group) {
            if ($group['gross'] === 0) {
                continue;
            }

            $lines[] = [
                'Umsatz (ohne Soll/Haben-Kz)' => $group['gross'] / 100,
                'Soll/Haben-Kennzeichen' => $invoice->isCreditNote() ? 'H' : 'S',
                'WKZ Umsatz' => $invoice->currency,
                'Konto' => $datev['debtor_account'],
                'Gegenkonto (ohne BU-Schlüssel)' => $this->accountFor($treatment, (float) $group['rate']),
                'BU-Schlüssel' => '',
                'Belegdatum' => $invoice->issued_at->format('dm'),
                'Belegfeld 1' => mb_substr($invoice->number, 0, 36),
                'Buchungstext' => mb_substr($text, 0, 60),
                'EU-Land u. UStID (Bestimmung)' => match ($treatment) {
                    TaxTreatment::IntraCommunity, TaxTreatment::ReverseCharge => $this->euCountry($s['buyer']['vat_id'] ?? ''),
                    // The rate is that of the destination, which need not be where the buyer lives.
                    TaxTreatment::Oss => $this->euCountry($s['shipping_address']['country'] ?? $s['buyer']['country']),
                    default => '',
                },
                'EU-Steuersatz (Bestimmung)' => $treatment === TaxTreatment::Oss && $group['rate'] > 0 ? $group['rate'] : '',
                'Auftragsnummer' => mb_substr($s['order']['number'], 0, 30),
                'Festschreibung' => $datev['festschreibung'] ? 1 : 0,
            ];
        }

        return $lines;
    }

    private function accountFor(TaxTreatment $treatment, float $rate): string
    {
        $accounts = config('shop.datev.accounts');

        $key = match ($treatment) {
            TaxTreatment::IntraCommunity => 'intra_community',
            TaxTreatment::Export => 'export',
            TaxTreatment::ReverseCharge => 'reverse_charge',
            TaxTreatment::SmallBusiness => 'small_business',
            TaxTreatment::Oss => 'oss',
            // Deliveries to other EU countries with German VAT have accounts of their own.
            TaxTreatment::DistanceHome => match ($rate) {
                19.0 => 'eu_19',
                7.0 => 'eu_7',
                0.0 => 'domestic_0',
                default => throw new RuntimeException(__('No DATEV account mapped for domestic rate :rate%.', ['rate' => $rate])),
            },
            TaxTreatment::Domestic => match ($rate) {
                19.0 => 'domestic_19',
                7.0 => 'domestic_7',
                0.0 => 'domestic_0',
                default => throw new RuntimeException(__('No DATEV account mapped for domestic rate :rate%.', ['rate' => $rate])),
            },
        };

        return (string) $accounts[$key];
    }

    /**
     * A country code or VAT ID as DATEV reads it: Greece is EL, not GR.
     */
    private function euCountry(string $value): string
    {
        return (string) preg_replace('/^GR/', 'EL', $value);
    }
}
