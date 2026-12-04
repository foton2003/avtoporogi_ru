<?php

namespace App\Enums;

enum PaymentPageSectionCode: string
{
    case CashOnDelivery = 'cash_on_delivery';
    case Invoice = 'invoice';
    case TransportCompany = 'transport_company';

    public function label(): string
    {
        return match ($this) {
            self::CashOnDelivery => PaymentMethod::CashOnDelivery->label(),
            self::Invoice => PaymentMethod::Invoice->label(),
            self::TransportCompany => DeliveryMethod::TransportCompany->label(),
        };
    }

    /** @return list<array{code: string, is_active: bool}> */
    public static function defaultLayout(): array
    {
        return array_map(
            fn (self $code): array => ['code' => $code->value, 'is_active' => true],
            self::cases(),
        );
    }
}
