<?php

declare(strict_types=1);

namespace CrmStages\Service;

/**
 * Ordered CRM pipeline stages.
 *
 * The enum order matches the business pipeline:
 * Ice → Touched → Aware → Interested → DemoPlanned → DemoDone → Committed → Customer → Activated
 */
enum Stage: string
{
    case Ice          = 'ice';
    case Touched      = 'touched';
    case Aware        = 'aware';
    case Interested   = 'interested';
    case DemoPlanned  = 'demo_planned';
    case DemoDone     = 'demo_done';
    case Committed    = 'committed';
    case Customer     = 'customer';
    case Activated    = 'activated';

    /** @return list<self> ordered pipeline */
    public static function pipeline(): array
    {
        return [
            self::Ice,
            self::Touched,
            self::Aware,
            self::Interested,
            self::DemoPlanned,
            self::DemoDone,
            self::Committed,
            self::Customer,
            self::Activated,
        ];
    }

    /** Human-readable label (RU) */
    public function label(): string
    {
        return match ($this) {
            self::Ice         => 'Холодный',
            self::Touched     => 'Контакт',
            self::Aware       => 'Осведомлён',
            self::Interested  => 'Заинтересован',
            self::DemoPlanned => 'Демо запланировано',
            self::DemoDone    => 'Демо проведено',
            self::Committed   => 'Обязательство',
            self::Customer    => 'Клиент',
            self::Activated   => 'Активирован',
        };
    }

    /** CSS-friendly badge colour class */
    public function badgeClass(): string
    {
        return match ($this) {
            self::Ice         => 'badge-ice',
            self::Touched     => 'badge-touched',
            self::Aware       => 'badge-aware',
            self::Interested  => 'badge-interested',
            self::DemoPlanned => 'badge-demo-planned',
            self::DemoDone    => 'badge-demo-done',
            self::Committed   => 'badge-committed',
            self::Customer    => 'badge-customer',
            self::Activated   => 'badge-activated',
        };
    }
}

