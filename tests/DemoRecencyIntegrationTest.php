<?php

declare(strict_types=1);

namespace CrmStages\Tests;

use CrmStages\Service\EventDTO;
use CrmStages\Service\EventType;
use CrmStages\Service\Stage;
use CrmStages\Service\StagePolicy;
use CrmStages\Service\StageResolver;
use PHPUnit\Framework\TestCase;

/**
 * Integration test: StageResolver + StagePolicy interaction for demo recency.
 *
 * BUG SCENARIO: A company reached DemoDone stage 70 days ago.
 * No more events since. The denormalized stage field still says "demo_done",
 * but the resolver (given current time) says the real stage is "demo_planned".
 *
 * The system MUST NOT allow invoice_issued if demo is stale.
 * This test verifies that using the RESOLVER-computed stage (not denormalized)
 * is the correct approach.
 */
final class DemoRecencyIntegrationTest extends TestCase
{
    private static function event(
        EventType $type,
        string $createdAt = '2025-01-15 10:00:00',
        array $payload = [],
    ): EventDTO {
        return new EventDTO($type, new \DateTimeImmutable($createdAt), $payload);
    }

    /**
     * TEST: demo recency rule — stale demo must prevent invoice.
     *
     * 1) Build events that lead to DemoDone (demo_done on 2025-01-20).
     * 2) Set "now" to 2025-04-01 (>60 days later).
     * 3) Resolver must say: stage = DemoPlanned (not DemoDone).
     * 4) Policy with resolver-stage must NOT offer invoice_issued.
     * 5) Policy must throw if we try to add invoice_issued.
     */
    public function testStaleDemoPreventsInvoice(): void
    {
        $resolver = new StageResolver();
        $policy   = new StagePolicy();

        $now = new \DateTimeImmutable('2025-04-01 10:00:00');

        $events = [
            self::event(EventType::ContactAttempted, '2025-01-15 10:00:00'),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'ok']),
            self::event(EventType::DiscoveryFilled, '2025-01-16 10:00:00', [
                'budget' => '100k', 'needs' => 'CRM', 'decision_timeline' => 'Q2',
                'pains' => 'manual', 'competitors' => 'none',
            ]),
            self::event(EventType::DemoPlanned, '2025-01-17 10:00:00', ['datetime' => '2025-01-20 14:00']),
            self::event(EventType::DemoDone, '2025-01-20 15:00:00'),
        ];

        // 1. Resolver must detect stale demo
        $resolvedStage = $resolver->resolve($events, $now);
        self::assertSame(
            Stage::DemoPlanned,
            $resolvedStage,
            'Stale demo (>60 days) must resolve to DemoPlanned, not DemoDone.',
        );

        // 2. Policy with correct (resolved) stage must NOT offer invoice
        $actionTypes = array_map(
            static fn(array $a): string => $a['type']->value,
            $policy->availableActions($resolvedStage, $events),
        );
        self::assertNotContains(
            'invoice_issued',
            $actionTypes,
            'Invoice must NOT be available when demo is stale.',
        );
        // Instead, demo_done should be available (re-do demo)
        self::assertContains(
            'demo_done',
            $actionTypes,
            'DemoPlanned stage must offer demo_done action.',
        );

        // 3. Trying to force invoice_issued must throw
        $this->expectException(\DomainException::class);
        $policy->assertCanAddEvent(
            $resolvedStage,
            $events,
            EventType::InvoiceIssued,
            ['amount' => '50000', 'currency' => 'RUB'],
        );
    }

    /**
     * Positive test: fresh demo DOES allow invoice.
     */
    public function testFreshDemoAllowsInvoice(): void
    {
        $resolver = new StageResolver();
        $policy   = new StagePolicy();

        $now = new \DateTimeImmutable('2025-02-01 10:00:00'); // 12 days after demo

        $events = [
            self::event(EventType::ContactAttempted, '2025-01-15 10:00:00'),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'ok']),
            self::event(EventType::DiscoveryFilled, '2025-01-16 10:00:00', [
                'budget' => '100k', 'needs' => 'CRM', 'decision_timeline' => 'Q2',
                'pains' => 'manual', 'competitors' => 'none',
            ]),
            self::event(EventType::DemoPlanned, '2025-01-17 10:00:00', ['datetime' => '2025-01-20 14:00']),
            self::event(EventType::DemoDone, '2025-01-20 15:00:00'),
        ];

        $resolvedStage = $resolver->resolve($events, $now);
        self::assertSame(Stage::DemoDone, $resolvedStage);

        // Invoice should be available
        $actionTypes = array_map(
            static fn(array $a): string => $a['type']->value,
            $policy->availableActions($resolvedStage, $events),
        );
        self::assertContains('invoice_issued', $actionTypes);

        // Should NOT throw
        $policy->assertCanAddEvent(
            $resolvedStage,
            $events,
            EventType::InvoiceIssued,
            ['amount' => '50000', 'currency' => 'RUB'],
        );
        $this->addToAssertionCount(1);
    }
}

