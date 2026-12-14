<?php

namespace App\Enums;

enum PaymentMethod: string
{
    case Cash = 'cash';
    case CreditCard = 'credit_card';
    case DebitCard = 'debit_card';
    case Pix = 'pix';
    case Other = 'other';
    case TableCredit = 'table_credit';

    /** @return array<string> */
    public static function values(): array
    {
        return collect(self::cases())
            ->reject(fn (self $method): bool => $method === self::TableCredit)
            ->map(fn (self $method): string => $method->value)
            ->values()
            ->all();
    }
}
