<?php

declare(strict_types=1);

namespace CrmStages\Service;

/**
 * Lightweight read-only DTO representing one event from the log.
 * Framework-agnostic — used by StageResolver and StagePolicy.
 */
final class EventDTO
{
    /**
     * @param array<string, mixed> $payload Decoded payload_json
     */
    public function __construct(
        public readonly EventType          $type,
        public readonly \DateTimeImmutable  $createdAt,
        public readonly array              $payload = [],
    ) {}
}

