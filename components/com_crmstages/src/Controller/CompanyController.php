<?php

declare(strict_types=1);

namespace CrmStages\Controller;

defined('_JEXEC') or die;

use CrmStages\Model\CompanyModel;
use CrmStages\Service\EventFactory;
use CrmStages\Service\EventType;
use CrmStages\Service\Stage;
use CrmStages\Service\StagePolicy;
use CrmStages\Service\StageResolver;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Session\Session;

/**
 * Front-end controller for company actions.
 */
class CompanyController
{
    private CompanyModel $model;
    private StagePolicy $policy;
    private StageResolver $resolver;

    public function __construct()
    {
        $this->model    = new CompanyModel();
        $this->policy   = new StagePolicy();
        $this->resolver = new StageResolver();
    }

    /**
     * Handle POST: add a new event to a company.
     */
    public function addEvent(): void
    {
        $app   = Factory::getApplication();
        $input = $app->input;

        // CSRF check
        if (!Session::checkToken()) {
            $app->enqueueMessage('Недействительный токен безопасности.', 'error');
            $this->redirectBack($input->getInt('company_id', 0));
            return;
        }

        $companyId = $input->getInt('company_id', 0);
        $typeValue = $input->getString('event_type', '');
        $requestId = $input->getString('request_id', '') ?: bin2hex(random_bytes(16));

        if ($companyId < 1) {
            $app->enqueueMessage('Некорректный ID компании.', 'error');
            $app->redirect(Route::_('index.php?option=com_crmstages'));
            return;
        }

        // Load company and events
        $company = $this->model->getCompany($companyId);
        if (!$company) {
            $app->enqueueMessage('Компания не найдена.', 'error');
            $app->redirect(Route::_('index.php?option=com_crmstages'));
            return;
        }

        // Build payload from POST
        $payload = $this->extractPayload($input, $typeValue);

        // Resolve current stage from events
        $eventRows = $this->model->getEvents($companyId);
        $eventDtos = $this->model->toEventDTOs($eventRows);
        $currentStage = $this->resolver->resolve($eventDtos);

        // Validate event type
        $eventType = EventType::tryFrom($typeValue);
        if ($eventType === null) {
            $app->enqueueMessage('Неизвестный тип события.', 'error');
            $this->redirectBack($companyId);
            return;
        }

        // Server-side policy check
        try {
            $this->policy->assertCanAddEvent($currentStage, $eventDtos, $eventType, $payload);
        } catch (\DomainException $e) {
            $app->enqueueMessage($e->getMessage(), 'error');
            $this->redirectBack($companyId);
            return;
        }

        // Persist
        $user = Factory::getApplication()->getIdentity();
        $this->model->addEvent(
            $companyId,
            $typeValue,
            $payload,
            $user ? (int) $user->id : null,
            $requestId,
        );

        $app->enqueueMessage('Событие «' . htmlspecialchars($eventType->label()) . '» добавлено.', 'success');
        $this->redirectBack($companyId);
    }

    /**
     * Handle GET: demo done via link with token.
     * URL: index.php?option=com_crmstages&task=company.demoDoneByLink&id=X&token=Y
     */
    public function demoDoneByLink(): void
    {
        $app   = Factory::getApplication();
        $input = $app->input;

        $companyId = $input->getInt('id', 0);
        $token     = $input->getString('token', '');

        $secret = $this->getDemoSecret();

        if ($companyId < 1 || !CompanyModel::validateDemoToken($companyId, $token, $secret)) {
            $app->enqueueMessage('Недействительная ссылка для подтверждения демо.', 'error');
            $app->redirect(Route::_('index.php?option=com_crmstages'));
            return;
        }

        $company = $this->model->getCompany($companyId);
        if (!$company) {
            $app->enqueueMessage('Компания не найдена.', 'error');
            $app->redirect(Route::_('index.php?option=com_crmstages'));
            return;
        }

        // Validate stage
        $eventRows = $this->model->getEvents($companyId);
        $eventDtos = $this->model->toEventDTOs($eventRows);
        $currentStage = $this->resolver->resolve($eventDtos);

        try {
            $this->policy->assertCanAddEvent($currentStage, $eventDtos, EventType::DemoDone);
        } catch (\DomainException $e) {
            $app->enqueueMessage($e->getMessage(), 'error');
            $this->redirectBack($companyId);
            return;
        }

        $this->model->addEvent(
            $companyId,
            EventType::DemoDone->value,
            ['via' => 'link'],
            null,
            'demo-link-' . $companyId . '-' . time(),
        );

        $app->enqueueMessage('Демо подтверждено по ссылке!', 'success');
        $this->redirectBack($companyId);
    }

    // ------------------------------------------------------------------

    /**
     * Extract payload fields from POST input based on event type.
     *
     * @return array<string, mixed>
     */
    private function extractPayload($input, string $typeValue): array
    {
        $payload = [];

        switch ($typeValue) {
            case 'lpr_talked':
                $payload['comment'] = trim($input->getString('comment', ''));
                break;
            case 'discovery_filled':
                foreach (['budget', 'needs', 'decision_timeline', 'pains', 'competitors'] as $f) {
                    $payload[$f] = trim($input->getString($f, ''));
                }
                break;
            case 'demo_planned':
                $payload['datetime'] = trim($input->getString('datetime', ''));
                break;
            case 'invoice_issued':
                $payload['amount']   = trim($input->getString('amount', ''));
                $payload['currency'] = trim($input->getString('currency', ''));
                break;
            case 'payment_received':
                $payload['amount'] = trim($input->getString('amount', ''));
                $payload['date']   = trim($input->getString('date', ''));
                break;
            case 'first_credential_issued':
                $payload['credential_id'] = trim($input->getString('credential_id', ''));
                break;
        }

        return $payload;
    }

    private function redirectBack(int $companyId): void
    {
        $app = Factory::getApplication();
        $app->redirect(
            Route::_('index.php?option=com_crmstages&view=company&id=' . $companyId, false),
        );
    }

    private function getDemoSecret(): string
    {
        return getenv('CRM_DEMO_SECRET') ?: 'default-demo-secret-change-me';
    }
}

