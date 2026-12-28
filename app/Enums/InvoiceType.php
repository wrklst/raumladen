<?php

namespace App\Enums;

enum InvoiceType: string
{
    case Invoice = 'invoice';
    case CreditNote = 'credit_note';

    /** Money for an order that never came about, received and sent back: no invoice, no VAT, no booking of revenue. */
    case Cancellation = 'cancellation';

    public function sequenceKey(): string
    {
        return $this->value;
    }
}
