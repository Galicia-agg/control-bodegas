<?php

namespace App\Enums;

enum VoucherStatus: string
{
    case Pending = 'pendiente';
    case Partial = 'abonado';
    case Paid = 'pagado';
    case Voided = 'anulado';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pendiente de pago',
            self::Partial => 'Abonado',
            self::Paid => 'Pagado',
            self::Voided => 'Anulado',
        };
    }

    /**
     * Statuses that still have a balance to collect.
     *
     * @return list<self>
     */
    public static function outstanding(): array
    {
        return [self::Pending, self::Partial];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $s) => ['value' => $s->value, 'label' => $s->label()], self::cases());
    }
}
