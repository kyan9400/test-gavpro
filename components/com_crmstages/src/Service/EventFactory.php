<?php

declare(strict_types=1);

namespace CrmStages\Service;

/**
 * Creates EventDTO instances with validation.
 * Useful for controller → domain boundary.
 */
final class EventFactory
{
    /**
     * Build an EventDTO from raw input.
     *
     * @param string               $typeValue  raw event type string
     * @param array<string, mixed> $payload    validated payload
     * @param \DateTimeImmutable|null $createdAt  defaults to "now"
     *
     * @throws \InvalidArgumentException on unknown event type
     */
    public static function create(
        string $typeValue,
        array $payload = [],
        ?\DateTimeImmutable $createdAt = null,
    ): EventDTO {
        $type = EventType::tryFrom($typeValue);
        if ($type === null) {
            throw new \InvalidArgumentException(
                sprintf('Неизвестный тип события: «%s».', $typeValue),
            );
        }

        return new EventDTO(
            type: $type,
            createdAt: $createdAt ?? new \DateTimeImmutable('now'),
            payload: $payload,
        );
    }
}

