<?php

declare(strict_types=1);

namespace CrmStages\Tests;

use CrmStages\Service\EventDTO;
use CrmStages\Service\EventType;
use CrmStages\Service\Stage;
use CrmStages\Service\StagePolicy;
use PHPUnit\Framework\TestCase;

/**
 * Tests for StagePolicy — available actions & server-side validation.
 *
 * Test rationale:
 * - testIceOnlyAllowsContactAttempted:     Ice → only one action
 * - testTouchedAllowsContactAndLpr:        Touched → multiple actions
 * - testTouchedForbidsDiscovery:           stage guard — blocks premature event
 * - testAwareAllowsDiscovery:              Aware → discovery form
 * - testInterestedAllowsDemoPlanned:       Interested → schedule demo
 * - testDemoPlannedAllowsDemoDone:         DemoPlanned → confirm demo
 * - testDemoDoneAllowsInvoice:             DemoDone → invoice
 * - testCommittedAllowsPayment:            Committed → payment
 * - testCustomerAllowsCredential:          Customer → credential
 * - testActivatedHasNoActions:             terminal stage
 * - testAssertForbiddenEventThrows:        server guard enforcement
 * - testAssertAllowedEventPasses:          positive guard
 * - testLprTalkedRequiresComment:          payload validation
 * - testDiscoveryRequiresAllFields:        payload validation
 * - testDemoPlannedRequiresDatetime:       payload validation
 */
final class StagePolicyTest extends TestCase
{
    private StagePolicy $policy;

    protected function setUp(): void
    {
        $this->policy = new StagePolicy();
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

    /** @return list<string> */
    private function actionTypes(Stage $stage, array $events): array
    {
        return array_map(
            static fn(array $a): string => $a['type']->value,
            $this->policy->availableActions($stage, $events),
        );
    }

    // ------------------------------------------------------------------
    // Available actions per stage
    // ------------------------------------------------------------------

    public function testIceOnlyAllowsContactAttempted(): void
    {
        $actions = $this->actionTypes(Stage::Ice, []);
        self::assertSame(['contact_attempted'], $actions);
    }

    public function testTouchedAllowsContactAndLpr(): void
    {
        $events = [self::event(EventType::ContactAttempted)];
        $actions = $this->actionTypes(Stage::Touched, $events);

        self::assertContains('contact_attempted', $actions);
        self::assertContains('lpr_talked', $actions);
    }

    public function testTouchedWithoutContactOnlyShowsContact(): void
    {
        // Edge case: no contact_attempted in events (shouldn't happen normally but tests guard)
        $actions = $this->actionTypes(Stage::Touched, []);
        self::assertContains('contact_attempted', $actions);
        self::assertNotContains('lpr_talked', $actions);
    }

    public function testTouchedForbidsDiscovery(): void
    {
        $events = [self::event(EventType::ContactAttempted)];

        $this->expectException(\DomainException::class);
        $this->policy->assertCanAddEvent(
            Stage::Touched,
            $events,
            EventType::DiscoveryFilled,
            ['budget' => '100k', 'needs' => 'x', 'decision_timeline' => 'Q1', 'pains' => 'y', 'competitors' => 'z'],
        );
    }

    public function testTouchedForbidsDemoPlanned(): void
    {
        $events = [self::event(EventType::ContactAttempted)];

        $this->expectException(\DomainException::class);
        $this->policy->assertCanAddEvent(
            Stage::Touched,
            $events,
            EventType::DemoPlanned,
            ['datetime' => '2025-02-01 10:00'],
        );
    }

    public function testAwareAllowsDiscovery(): void
    {
        $events = [
            self::event(EventType::ContactAttempted),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'ok']),
        ];
        $actions = $this->actionTypes(Stage::Aware, $events);
        self::assertContains('discovery_filled', $actions);
    }

    public function testInterestedAllowsDemoPlanned(): void
    {
        $actions = $this->actionTypes(Stage::Interested, []);
        self::assertContains('demo_planned', $actions);
    }

    public function testDemoPlannedAllowsDemoDone(): void
    {
        $actions = $this->actionTypes(Stage::DemoPlanned, []);
        self::assertContains('demo_done', $actions);
    }

    public function testDemoDoneAllowsInvoice(): void
    {
        $actions = $this->actionTypes(Stage::DemoDone, []);
        self::assertContains('invoice_issued', $actions);
    }

    public function testCommittedAllowsPayment(): void
    {
        $actions = $this->actionTypes(Stage::Committed, []);
        self::assertContains('payment_received', $actions);
    }

    public function testCustomerAllowsCredential(): void
    {
        $actions = $this->actionTypes(Stage::Customer, []);
        self::assertContains('first_credential_issued', $actions);
    }

    public function testActivatedHasNoActions(): void
    {
        $actions = $this->actionTypes(Stage::Activated, []);
        self::assertSame([], $actions);
    }

    // ------------------------------------------------------------------
    // assertCanAddEvent — positive & negative
    // ------------------------------------------------------------------

    public function testAssertForbiddenEventThrowsDomainException(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageMatches('/запрещено/ui');

        $this->policy->assertCanAddEvent(
            Stage::Ice,
            [],
            EventType::InvoiceIssued,
            ['amount' => '100', 'currency' => 'RUB'],
        );
    }

    public function testAssertAllowedEventPasses(): void
    {
        // Should NOT throw
        $this->policy->assertCanAddEvent(
            Stage::Ice,
            [],
            EventType::ContactAttempted,
        );
        $this->addToAssertionCount(1);
    }

    // ------------------------------------------------------------------
    // Payload validation
    // ------------------------------------------------------------------

    public function testLprTalkedRequiresComment(): void
    {
        $events = [self::event(EventType::ContactAttempted)];

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessageMatches('/комментарий/ui');

        $this->policy->assertCanAddEvent(
            Stage::Touched,
            $events,
            EventType::LprTalked,
            [], // missing comment
        );
    }

    public function testDiscoveryRequiresAllFields(): void
    {
        $events = [
            self::event(EventType::ContactAttempted),
            self::event(EventType::LprTalked, '2025-01-15 11:00:00', ['comment' => 'ok']),
        ];

        $this->expectException(\DomainException::class);

        $this->policy->assertCanAddEvent(
            Stage::Aware,
            $events,
            EventType::DiscoveryFilled,
            ['budget' => '100k'], // missing other fields
        );
    }

    public function testDemoPlannedRequiresDatetime(): void
    {
        $this->expectException(\DomainException::class);

        $this->policy->assertCanAddEvent(
            Stage::Interested,
            [],
            EventType::DemoPlanned,
            [], // missing datetime
        );
    }

    public function testInvoiceRequiresAmountAndCurrency(): void
    {
        $this->expectException(\DomainException::class);

        $this->policy->assertCanAddEvent(
            Stage::DemoDone,
            [],
            EventType::InvoiceIssued,
            ['amount' => '50000'], // missing currency
        );
    }

    public function testPaymentRequiresAmountAndDate(): void
    {
        $this->expectException(\DomainException::class);

        $this->policy->assertCanAddEvent(
            Stage::Committed,
            [],
            EventType::PaymentReceived,
            ['amount' => '50000'], // missing date
        );
    }

    public function testCredentialRequiresId(): void
    {
        $this->expectException(\DomainException::class);

        $this->policy->assertCanAddEvent(
            Stage::Customer,
            [],
            EventType::FirstCredentialIssued,
            [], // missing credential_id
        );
    }

    /**
     * Activated stage must reject ALL event types.
     */
    public function testActivatedRejectsAllEvents(): void
    {
        foreach (EventType::cases() as $eventType) {
            try {
                $this->policy->assertCanAddEvent(Stage::Activated, [], $eventType, [
                    'comment' => 'x', 'budget' => 'x', 'needs' => 'x',
                    'decision_timeline' => 'x', 'pains' => 'x', 'competitors' => 'x',
                    'datetime' => 'x', 'amount' => 'x', 'currency' => 'x',
                    'date' => 'x', 'credential_id' => 'x',
                ]);
                self::fail("Expected DomainException for event type {$eventType->value} on Activated stage");
            } catch (\DomainException) {
                // expected
            }
        }
        $this->addToAssertionCount(1);
    }
}

