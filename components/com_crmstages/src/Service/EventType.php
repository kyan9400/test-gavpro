<?php

declare(strict_types=1);

namespace CrmStages\Service;

/**
 * All recognised CRM event types.
 */
enum EventType: string
{
    case ContactAttempted     = 'contact_attempted';
    case LprTalked            = 'lpr_talked';
    case DiscoveryFilled      = 'discovery_filled';
    case DemoPlanned          = 'demo_planned';
    case DemoDone             = 'demo_done';
    case InvoiceIssued        = 'invoice_issued';
    case PaymentReceived      = 'payment_received';
    case FirstCredentialIssued = 'first_credential_issued';

    /** Human-readable label (RU) */
    public function label(): string
    {
        return match ($this) {
            self::ContactAttempted      => 'Попытка контакта',
            self::LprTalked             => 'Разговор с ЛПР',
            self::DiscoveryFilled       => 'Заполнена анкета Discovery',
            self::DemoPlanned           => 'Запланировано демо',
            self::DemoDone              => 'Демо проведено',
            self::InvoiceIssued         => 'Выставлен счёт',
            self::PaymentReceived       => 'Оплата получена',
            self::FirstCredentialIssued => 'Выдан первый доступ',
        };
    }
}

