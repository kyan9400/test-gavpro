<?php

declare(strict_types=1);

namespace CrmStages\Model;

use CrmStages\Service\EventDTO;
use CrmStages\Service\EventType;
use CrmStages\Service\Stage;
use CrmStages\Service\StageResolver;

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;

/**
 * Company model — loads companies & events, persists new events, recalculates stage.
 */
class CompanyModel
{
    private DatabaseInterface $db;
    private StageResolver $resolver;

    public function __construct(?DatabaseInterface $db = null, ?StageResolver $resolver = null)
    {
        $this->db       = $db ?? Factory::getContainer()->get(DatabaseInterface::class);
        $this->resolver = $resolver ?? new StageResolver();
    }

    /**
     * Load a company by ID.
     *
     * @return object{id: int, name: string, stage: string, created_at: string, updated_at: string}|null
     */
    public function getCompany(int $id): ?object
    {
        $query = $this->db->getQuery(true)
            ->select('*')
            ->from($this->db->quoteName('#__crm_company'))
            ->where($this->db->quoteName('id') . ' = ' . $id);

        $this->db->setQuery($query);
        $row = $this->db->loadObject();

        return $row ?: null;
    }

    /**
     * Load all events for a company, ordered chronologically.
     *
     * @return list<object>  raw DB rows
     */
    public function getEvents(int $companyId): array
    {
        $query = $this->db->getQuery(true)
            ->select('*')
            ->from($this->db->quoteName('#__crm_event'))
            ->where($this->db->quoteName('company_id') . ' = ' . (int) $companyId)
            ->order($this->db->quoteName('created_at') . ' ASC');

        $this->db->setQuery($query);
        return $this->db->loadObjectList() ?: [];
    }

    /**
     * Convert raw DB rows to EventDTO list.
     *
     * @param list<object> $rows
     * @return list<EventDTO>
     */
    public function toEventDTOs(array $rows): array
    {
        $dtos = [];
        foreach ($rows as $row) {
            $type = EventType::tryFrom($row->type);
            if ($type === null) {
                continue; // skip unknown event types gracefully
            }
            $dtos[] = new EventDTO(
                type: $type,
                createdAt: new \DateTimeImmutable($row->created_at),
                payload: json_decode($row->payload_json ?: '{}', true) ?: [],
            );
        }
        return $dtos;
    }

    /**
     * Append a new event and recalculate the company stage.
     * Runs inside a transaction.
     *
     * @param array<string, mixed> $payload
     */
    public function addEvent(
        int $companyId,
        string $eventType,
        array $payload = [],
        ?int $actorUserId = null,
        ?string $requestId = null,
    ): void {
        $this->db->transactionStart();

        try {
            // Idempotency: if request_id already exists, skip
            if ($requestId !== null) {
                $check = $this->db->getQuery(true)
                    ->select('COUNT(*)')
                    ->from($this->db->quoteName('#__crm_event'))
                    ->where($this->db->quoteName('request_id') . ' = ' . $this->db->quote($requestId));
                $this->db->setQuery($check);
                if ((int) $this->db->loadResult() > 0) {
                    $this->db->transactionCommit();
                    return; // idempotent — already processed
                }
            }

            // Insert event
            $columns = ['company_id', 'type', 'payload_json', 'actor_user_id', 'request_id'];
            $values  = [
                (int) $companyId,
                $this->db->quote($eventType),
                $this->db->quote(json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}'),
                $actorUserId !== null ? (int) $actorUserId : 'NULL',
                $requestId !== null ? $this->db->quote($requestId) : 'NULL',
            ];

            $insert = $this->db->getQuery(true)
                ->insert($this->db->quoteName('#__crm_event'))
                ->columns(array_map([$this->db, 'quoteName'], $columns))
                ->values(implode(', ', $values));

            $this->db->setQuery($insert)->execute();

            // Recalculate stage
            $eventRows = $this->getEvents($companyId);
            $dtos      = $this->toEventDTOs($eventRows);
            $newStage  = $this->resolver->resolve($dtos);

            // Update denormalised stage
            $update = $this->db->getQuery(true)
                ->update($this->db->quoteName('#__crm_company'))
                ->set($this->db->quoteName('stage') . ' = ' . $this->db->quote($newStage->value))
                ->where($this->db->quoteName('id') . ' = ' . (int) $companyId);

            $this->db->setQuery($update)->execute();

            $this->db->transactionCommit();
        } catch (\Throwable $e) {
            $this->db->transactionRollback();
            throw $e;
        }
    }

    /**
     * Generate a demo-done link token for a company.
     */
    public static function generateDemoToken(int $companyId, string $secret): string
    {
        return sha1($companyId . ':' . $secret);
    }

    /**
     * Validate a demo-done link token.
     */
    public static function validateDemoToken(int $companyId, string $token, string $secret): bool
    {
        return hash_equals(self::generateDemoToken($companyId, $secret), $token);
    }
}

