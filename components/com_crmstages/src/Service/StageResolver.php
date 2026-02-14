<?php

declare(strict_types=1);

namespace CrmStages\Service;

/**
 * Deterministically computes a company's current stage from its event log.
 *
 * The resolver walks the ordered pipeline top-down: the highest stage whose
 * entry conditions are satisfied (given the events) is the current stage.
 *
 * Special rule — Demo recency:
 *   Stage DemoDone requires that the most recent demo_done event is younger
 *   than 60 days. If it is stale the company falls back to DemoPlanned
 *   (or Interested if no demo_planned exists either).
 */
final class StageResolver
{
    /** Number of days a demo is considered "fresh". */
    public const DEMO_RECENCY_DAYS = 60;

    /**
     * Resolve the current stage from an event list.
     *
     * @param list<EventDTO> $events  chronologically ordered (oldest first)
     * @param \DateTimeImmutable|null $now  override "now" for testing
     */
    public function resolve(array $events, ?\DateTimeImmutable $now = null): Stage
    {
        $now ??= new \DateTimeImmutable('now');

        $has = $this->buildPresenceMap($events);

        // Walk backwards from the highest stage
        // Activated
        if ($has[EventType::FirstCredentialIssued->value]) {
            return Stage::Activated;
        }

        // Customer
        if ($has[EventType::PaymentReceived->value]) {
            return Stage::Customer;
        }

        // Committed
        if ($has[EventType::InvoiceIssued->value]) {
            return Stage::Committed;
        }

        // DemoDone — needs recency check
        if ($has[EventType::DemoDone->value]) {
            $lastDemoAt = $this->lastEventDate($events, EventType::DemoDone);
            assert($lastDemoAt !== null);
            $daysSinceDemo = (int) $now->diff($lastDemoAt)->days;

            // IMPORTANT: strict < (not <=). Day 60 is already stale.
            // See: testDemoExactly60DaysIsStale
            if ($daysSinceDemo < self::DEMO_RECENCY_DAYS) {
                return Stage::DemoDone;
            }
            // Demo is stale — fall through
        }

        // DemoPlanned
        if ($has[EventType::DemoPlanned->value]) {
            return Stage::DemoPlanned;
        }

        // Interested
        if ($has[EventType::DiscoveryFilled->value]) {
            return Stage::Interested;
        }

        // Aware
        if ($has[EventType::LprTalked->value]) {
            return Stage::Aware;
        }

        // Touched
        if ($has[EventType::ContactAttempted->value]) {
            return Stage::Touched;
        }

        return Stage::Ice;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Build a map: eventType → bool (has at least one such event).
     *
     * @param list<EventDTO> $events
     * @return array<string, bool>
     */
    private function buildPresenceMap(array $events): array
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
     * @param list<EventDTO> $events
     */
    private function lastEventDate(array $events, EventType $type): ?\DateTimeImmutable
    {
        $last = null;
        foreach ($events as $e) {
            if ($e->type === $type) {
                if ($last === null || $e->createdAt > $last) {
                    $last = $e->createdAt;
                }
            }
        }
        return $last;
    }
}

