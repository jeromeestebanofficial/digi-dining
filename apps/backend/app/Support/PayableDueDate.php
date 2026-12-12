<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Calculates supplier invoice due dates: invoice_date + payment_terms (whole days).
 */
final class PayableDueDate
{
    public static function fromInvoiceDate(string|CarbonInterface $invoiceDate, int $paymentTermsDays): string
    {
        $d = is_string($invoiceDate)
            ? \Carbon\Carbon::parse($invoiceDate)->startOfDay()
            : $invoiceDate->copy()->startOfDay();

        return $d->addDays(max(0, $paymentTermsDays))->toDateString();
    }
}
