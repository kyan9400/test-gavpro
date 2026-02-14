<?php

declare(strict_types=1);

namespace CrmStages\Service;

/**
 * Decides which actions are available and validates whether a new event
 * may be appended for a company given its current event history.
 *
 * This is the single source of truth for pipeline constraints.
 * Both the UI (to render available buttons) and the controller (to guard
 * against illegal transitions) use this class.
 */
final class StagePolicy
{
    /**
     * Return the list of event types that may be added right now.
     *
     * @param Stage       $currentStage  denormalised company stage
     * @param list<EventDTO> $events     full event log
     * @return list<array{type: EventType, fields: list<string>}>
     */
    public function availableActions(Stage $currentStage, array $events): array
    {
        $has = self::presence($events);
        $actions = [];

        switch ($currentStage) {
            case Stage::Ice:
                $actions[] = self::action(EventType::ContactAttempted);
                break;

            case Stage::Touched:
                $actions[] = self::action(EventType::ContactAttempted);
                // lpr_talked requires at least one contact_attempted with "answered"
                if ($has[EventType::ContactAttempted->value]) {
                    $actions[] = self::action(EventType::LprTalked, ['comment']);
                }
                break;

            case Stage::Aware:
                $actions[] = self::action(EventType::DiscoveryFilled, [
                    'budget', 'needs', 'decision_timeline', 'pains', 'competitors',
                ]);
                break;

            case Stage::Interested:
                $actions[] = self::action(EventType::DemoPlanned, ['datetime']);
                break;

            case Stage::DemoPlanned:
                $actions[] = self::action(EventType::DemoDone);
                break;

            case Stage::DemoDone:
                $actions[] = self::action(EventType::InvoiceIssued, ['amount', 'currency']);
                break;

            case Stage::Committed:
                $actions[] = self::action(EventType::PaymentReceived, ['amount', 'date']);
                break;

            case Stage::Customer:
                $actions[] = self::action(EventType::FirstCredentialIssued, ['credential_id']);
                break;

            case Stage::Activated:
                // Terminal stage — no further actions.
                break;
        }

        return $actions;
    }

    /**
     * Assert that appending the given event is allowed.
     *
     * @param Stage       $currentStage
     * @param list<EventDTO> $events
     * @param EventType   $newType
     * @param array<string, mixed> $payload
     *
     * @throws \DomainException with a human-readable reason if disallowed
     */
    public function assertCanAddEvent(
        Stage $currentStage,
        array $events,
        EventType $newType,
        array $payload = [],
    ): void {
        $allowed = array_map(
            static fn(array $a): string => $a['type']->value,
            $this->availableActions($currentStage, $events),
        );

        if (!\in_array($newType->value, $allowed, true)) {
            throw new \DomainException(
                sprintf(
                    'Действие «%s» запрещено на стадии «%s». Доступны: %s.',
                    $newType->label(),
                    $currentStage->label(),
                    $allowed ? implode(', ', $allowed) : '(нет)',
                ),
            );
        }

        // Per-event payload validation
        match ($newType) {
            EventType::LprTalked => $this->requireField($payload, 'comment', 'Комментарий обязателен'),
            EventType::DiscoveryFilled => $this->requireFields($payload, ['budget', 'needs', 'decision_timeline', 'pains', 'competitors']),
            EventType::DemoPlanned => $this->requireField($payload, 'datetime', 'Дата/время демо обязательны'),
            EventType::InvoiceIssued => $this->requireFields($payload, ['amount', 'currency']),
            EventType::PaymentReceived => $this->requireFields($payload, ['amount', 'date']),
            EventType::FirstCredentialIssued => $this->requireField($payload, 'credential_id', 'ID удостоверения обязателен'),
            default => null,
        };
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @param list<string> $fields
     * @return array{type: EventType, fields: list<string>}
     */
    private static function action(EventType $type, array $fields = []): array
    {
        return ['type' => $type, 'fields' => $fields];
    }

    /**
     * @param list<EventDTO> $events
     * @return array<string, bool>
     */
    private static function presence(array $events): array
    {
        $map = [];
        foreach (EventType::cases() as $et) {
            $map[$et->value] = false;
        }
        foreach ($events as $e) {
            $map[$e->type->value] = true;
        }
        return $map;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requireField(array $payload, string $field, string $message): void
    {
        if (empty($payload[$field])) {
            throw new \DomainException($message);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $fields
     */
    private function requireFields(array $payload, array $fields): void
    {
        foreach ($fields as $f) {
            if (empty($payload[$f])) {
                throw new \DomainException(sprintf('Поле «%s» обязательно.', $f));
            }
        }
    }
}

