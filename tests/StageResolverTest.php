<?php

declare(strict_types=1);

namespace CrmStages\Tests;

use CrmStages\Service\EventDTO;
use CrmStages\Service\EventType;
use CrmStages\Service\Stage;
use CrmStages\Service\StageResolver;
use PHPUnit\Framework\TestCase;

/**
 * Tests for StageResolver — deterministic stage computation from event log.
 *
 * Test rationale:
 * - testEmptyEventsReturnsIce:          no events → default stage
 * - testContactAttemptedMovesTouched:    first event moves from Ice
 * - testLprTalkedMovesAware:            lpr_talked → Aware
 * - testDiscoveryMovesInterested:       discovery → Interested
 * - testDemoPlannedMovesDemoPlanned:    schedule → DemoPlanned
 * - testDemoDoneMovesDemoDone:          recent demo → DemoDone
 * - testStaleDemoFallsBackToDemoPlanned:stale demo → fallback (key business rule)
 * - testStaleDemoWithoutPlanFallsBack:  stale demo w/o plan → Interested
 * - testInvoiceMovesCommitted:          invoice → Committed
 * - testPaymentMovesCustomer:           payment → Customer
 * - testCredentialMovesActivated:       credential → Activated (terminal)
 * - testFullPipelineHappyPath:          complete journey Ice→Activated
 */
final class StageResolverTest extends TestCase
{
    private StageResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new StageResolver();
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private static function event(
        EventType $type,
        string $createdAt = '2025-01-15 10:00:00',
        array $payload = [],
    ): EventDTO {
        return new EventDTO($type, new \DateTimeImmutable($createdAt), $payload);
    }

    // ------------------------------------------------------------------
    // Individual stage tests
    // ------------------------------------------------------------------

    public function testEmptyEventsReturnsIce(): void
    {
        self::assertSame(Stage::Ice, $this->resolver->resolve([]));
    }

    public function testContactAttemptedMovesTouched(): void
    {
        $events = [
            self::event(EventType::ContactAttempted),
        ];
        self::assertSame(Stage::Touched, $this->resolver->resolve($events));
    }

    public function testLprTalkedMovesAware(): void
    {
        $events = [
            self::event(EventType::ContactAttempted, '2025-01-15 10:00:00'),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'Spoke with CEO']),
        ];
        self::assertSame(Stage::Aware, $this->resolver->resolve($events));
    }

    public function testDiscoveryMovesInterested(): void
    {
        $events = [
            self::event(EventType::ContactAttempted, '2025-01-15 10:00:00'),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'ok']),
            self::event(EventType::DiscoveryFilled, '2025-01-16 10:00:00', [
                'budget' => '100k', 'needs' => 'CRM', 'decision_timeline' => 'Q2',
                'pains' => 'manual', 'competitors' => 'none',
            ]),
        ];
        self::assertSame(Stage::Interested, $this->resolver->resolve($events));
    }

    public function testDemoPlannedMovesDemoPlanned(): void
    {
        $events = [
            self::event(EventType::ContactAttempted, '2025-01-15 10:00:00'),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'ok']),
            self::event(EventType::DiscoveryFilled, '2025-01-16 10:00:00', [
                'budget' => '100k', 'needs' => 'CRM', 'decision_timeline' => 'Q2',
                'pains' => 'manual', 'competitors' => 'none',
            ]),
            self::event(EventType::DemoPlanned, '2025-01-17 10:00:00', ['datetime' => '2025-01-20 14:00']),
        ];
        self::assertSame(Stage::DemoPlanned, $this->resolver->resolve($events));
    }

    public function testFreshDemoDoneMovesDemoDone(): void
    {
        $now = new \DateTimeImmutable('2025-02-01 10:00:00');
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
        self::assertSame(Stage::DemoDone, $this->resolver->resolve($events, $now));
    }

    /**
     * KEY TEST: demo older than 60 days → stage must NOT be DemoDone.
     * It should fall back to DemoPlanned (because demo_planned event exists).
     */
    public function testStaleDemoFallsBackToDemoPlanned(): void
    {
        $now = new \DateTimeImmutable('2025-04-01 10:00:00'); // >60 days after demo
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
        self::assertSame(Stage::DemoPlanned, $this->resolver->resolve($events, $now));
    }

    /**
     * Stale demo without demo_planned event → should fall back to Interested.
     * (Edge case: demo_done exists but no demo_planned)
     */
    public function testStaleDemoWithoutPlanFallsBackToInterested(): void
    {
        $now = new \DateTimeImmutable('2025-04-01 10:00:00');
        $events = [
            self::event(EventType::ContactAttempted, '2025-01-15 10:00:00'),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'ok']),
            self::event(EventType::DiscoveryFilled, '2025-01-16 10:00:00', [
                'budget' => '100k', 'needs' => 'CRM', 'decision_timeline' => 'Q2',
                'pains' => 'manual', 'competitors' => 'none',
            ]),
            // NOTE: no DemoPlanned event
            self::event(EventType::DemoDone, '2025-01-20 15:00:00'),
        ];
        self::assertSame(Stage::Interested, $this->resolver->resolve($events, $now));
    }

    public function testInvoiceMovesCommitted(): void
    {
        $now = new \DateTimeImmutable('2025-02-01 10:00:00');
        $events = [
            self::event(EventType::ContactAttempted, '2025-01-15 10:00:00'),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'ok']),
            self::event(EventType::DiscoveryFilled, '2025-01-16 10:00:00', [
                'budget' => '100k', 'needs' => 'CRM', 'decision_timeline' => 'Q2',
                'pains' => 'manual', 'competitors' => 'none',
            ]),
            self::event(EventType::DemoPlanned, '2025-01-17 10:00:00', ['datetime' => '2025-01-20 14:00']),
            self::event(EventType::DemoDone, '2025-01-20 15:00:00'),
            self::event(EventType::InvoiceIssued, '2025-01-21 10:00:00', ['amount' => '50000', 'currency' => 'RUB']),
        ];
        self::assertSame(Stage::Committed, $this->resolver->resolve($events, $now));
    }

    public function testPaymentMovesCustomer(): void
    {
        $now = new \DateTimeImmutable('2025-02-01 10:00:00');
        $events = [
            self::event(EventType::ContactAttempted, '2025-01-15 10:00:00'),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'ok']),
            self::event(EventType::DiscoveryFilled, '2025-01-16 10:00:00', [
                'budget' => '100k', 'needs' => 'CRM', 'decision_timeline' => 'Q2',
                'pains' => 'manual', 'competitors' => 'none',
            ]),
            self::event(EventType::DemoPlanned, '2025-01-17 10:00:00', ['datetime' => '2025-01-20 14:00']),
            self::event(EventType::DemoDone, '2025-01-20 15:00:00'),
            self::event(EventType::InvoiceIssued, '2025-01-21 10:00:00', ['amount' => '50000', 'currency' => 'RUB']),
            self::event(EventType::PaymentReceived, '2025-01-25 10:00:00', ['amount' => '50000', 'date' => '2025-01-25']),
        ];
        self::assertSame(Stage::Customer, $this->resolver->resolve($events, $now));
    }

    public function testCredentialMovesActivated(): void
    {
        $now = new \DateTimeImmutable('2025-02-01 10:00:00');
        $events = [
            self::event(EventType::ContactAttempted, '2025-01-15 10:00:00'),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'ok']),
            self::event(EventType::DiscoveryFilled, '2025-01-16 10:00:00', [
                'budget' => '100k', 'needs' => 'CRM', 'decision_timeline' => 'Q2',
                'pains' => 'manual', 'competitors' => 'none',
            ]),
            self::event(EventType::DemoPlanned, '2025-01-17 10:00:00', ['datetime' => '2025-01-20 14:00']),
            self::event(EventType::DemoDone, '2025-01-20 15:00:00'),
            self::event(EventType::InvoiceIssued, '2025-01-21 10:00:00', ['amount' => '50000', 'currency' => 'RUB']),
            self::event(EventType::PaymentReceived, '2025-01-25 10:00:00', ['amount' => '50000', 'date' => '2025-01-25']),
            self::event(EventType::FirstCredentialIssued, '2025-01-26 10:00:00', ['credential_id' => 'CRED-001']),
        ];
        self::assertSame(Stage::Activated, $this->resolver->resolve($events, $now));
    }

    /**
     * Full happy path: ensure the complete pipeline works end-to-end.
     */
    public function testFullPipelineHappyPath(): void
    {
        $now = new \DateTimeImmutable('2025-02-01 10:00:00');
        $events = [];
        $resolver = $this->resolver;

        // Ice
        self::assertSame(Stage::Ice, $resolver->resolve($events, $now));

        // → Touched
        $events[] = self::event(EventType::ContactAttempted, '2025-01-15 10:00:00');
        self::assertSame(Stage::Touched, $resolver->resolve($events, $now));

        // → Aware
        $events[] = self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'Talked to CEO']);
        self::assertSame(Stage::Aware, $resolver->resolve($events, $now));

        // → Interested
        $events[] = self::event(EventType::DiscoveryFilled, '2025-01-16 10:00:00', [
            'budget' => '200k', 'needs' => 'CRM', 'decision_timeline' => 'Q1',
            'pains' => 'chaos', 'competitors' => 'none',
        ]);
        self::assertSame(Stage::Interested, $resolver->resolve($events, $now));

        // → DemoPlanned
        $events[] = self::event(EventType::DemoPlanned, '2025-01-17 10:00:00', ['datetime' => '2025-01-20 14:00']);
        self::assertSame(Stage::DemoPlanned, $resolver->resolve($events, $now));

        // → DemoDone (fresh)
        $events[] = self::event(EventType::DemoDone, '2025-01-20 15:00:00');
        self::assertSame(Stage::DemoDone, $resolver->resolve($events, $now));

        // → Committed
        $events[] = self::event(EventType::InvoiceIssued, '2025-01-21 10:00:00', ['amount' => '50000', 'currency' => 'RUB']);
        self::assertSame(Stage::Committed, $resolver->resolve($events, $now));

        // → Customer
        $events[] = self::event(EventType::PaymentReceived, '2025-01-25 10:00:00', ['amount' => '50000', 'date' => '2025-01-25']);
        self::assertSame(Stage::Customer, $resolver->resolve($events, $now));

        // → Activated
        $events[] = self::event(EventType::FirstCredentialIssued, '2025-01-26 10:00:00', ['credential_id' => 'C-001']);
        self::assertSame(Stage::Activated, $resolver->resolve($events, $now));
    }

    /**
     * Demo recency boundary: exactly 60 days should be stale (>=60).
     */
    public function testDemoExactly60DaysIsStale(): void
    {
        $demoDate = '2025-01-20 15:00:00';
        // 60 days later
        $now = new \DateTimeImmutable('2025-03-21 15:00:00');
        $events = [
            self::event(EventType::ContactAttempted, '2025-01-15 10:00:00'),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'ok']),
            self::event(EventType::DiscoveryFilled, '2025-01-16 10:00:00', [
                'budget' => '100k', 'needs' => 'CRM', 'decision_timeline' => 'Q2',
                'pains' => 'manual', 'competitors' => 'none',
            ]),
            self::event(EventType::DemoPlanned, '2025-01-17 10:00:00', ['datetime' => '2025-01-20 14:00']),
            self::event(EventType::DemoDone, $demoDate),
        ];
        // 60 days exactly → stale, should NOT be DemoDone
        self::assertNotSame(Stage::DemoDone, $this->resolver->resolve($events, $now));
    }

    /**
     * Demo at 59 days should still be fresh.
     */
    public function testDemo59DaysIsFresh(): void
    {
        $demoDate = '2025-01-20 15:00:00';
        // 59 days later
        $now = new \DateTimeImmutable('2025-03-20 15:00:00');
        $events = [
            self::event(EventType::ContactAttempted, '2025-01-15 10:00:00'),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'ok']),
            self::event(EventType::DiscoveryFilled, '2025-01-16 10:00:00', [
                'budget' => '100k', 'needs' => 'CRM', 'decision_timeline' => 'Q2',
                'pains' => 'manual', 'competitors' => 'none',
            ]),
            self::event(EventType::DemoPlanned, '2025-01-17 10:00:00', ['datetime' => '2025-01-20 14:00']),
            self::event(EventType::DemoDone, $demoDate),
        ];
        self::assertSame(Stage::DemoDone, $this->resolver->resolve($events, $now));
    }

    /**
     * BUG TEST: Demo recency rule with re-scheduled demo.
     *
     * Scenario: first demo is stale (>60 days). Company re-planned and re-did
     * a second demo. The resolver must use the LATEST demo_done event,
     * not the first, and report DemoDone if the latest is fresh.
     */
    public function testReDemoAfterStaleDemoUsesMostRecentDate(): void
    {
        // First demo: 2025-01-20, stale by 2025-04-01
        // Second demo: 2025-03-25, fresh by 2025-04-01
        $now = new \DateTimeImmutable('2025-04-01 10:00:00');
        $events = [
            self::event(EventType::ContactAttempted, '2025-01-15 10:00:00'),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'ok']),
            self::event(EventType::DiscoveryFilled, '2025-01-16 10:00:00', [
                'budget' => '100k', 'needs' => 'CRM', 'decision_timeline' => 'Q2',
                'pains' => 'manual', 'competitors' => 'none',
            ]),
            self::event(EventType::DemoPlanned, '2025-01-17 10:00:00', ['datetime' => '2025-01-20 14:00']),
            self::event(EventType::DemoDone, '2025-01-20 15:00:00'), // stale
            // Re-plan and re-do
            self::event(EventType::DemoPlanned, '2025-03-20 10:00:00', ['datetime' => '2025-03-25 14:00']),
            self::event(EventType::DemoDone, '2025-03-25 15:00:00'), // fresh!
        ];
        self::assertSame(Stage::DemoDone, $this->resolver->resolve($events, $now));
    }

    /**
     * BUG TEST (demo_recency_boundary): boundary at 60 days from LATEST demo.
     *
     * Two demos occurred. First is ancient, second is at day-59 boundary.
     * Must be DemoDone (fresh).
     */
    public function testDemoRecencyUsesLatestDemoNotFirst(): void
    {
        $now = new \DateTimeImmutable('2025-06-01 10:00:00');
        $events = [
            self::event(EventType::ContactAttempted, '2025-01-10 10:00:00'),
            self::event(EventType::LprTalked, '2025-01-10 11:00:00', ['comment' => 'ok']),
            self::event(EventType::DiscoveryFilled, '2025-01-11 10:00:00', [
                'budget' => '100k', 'needs' => 'CRM', 'decision_timeline' => 'Q2',
                'pains' => 'manual', 'competitors' => 'none',
            ]),
            self::event(EventType::DemoPlanned, '2025-01-12 10:00:00', ['datetime' => '2025-01-15 14:00']),
            self::event(EventType::DemoDone, '2025-01-15 15:00:00'), // ancient — 137 days ago
            self::event(EventType::DemoPlanned, '2025-04-01 10:00:00', ['datetime' => '2025-04-03 14:00']),
            self::event(EventType::DemoDone, '2025-04-03 15:00:00'), // 59 days ago — fresh!
        ];
        self::assertSame(Stage::DemoDone, $this->resolver->resolve($events, $now));
    }
}

