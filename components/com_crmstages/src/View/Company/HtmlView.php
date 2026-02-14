<?php

declare(strict_types=1);

namespace CrmStages\View\Company;

defined('_JEXEC') or die;

use CrmStages\Model\CompanyModel;
use CrmStages\Service\InstructionProvider;
use CrmStages\Service\Stage;
use CrmStages\Service\StagePolicy;
use CrmStages\Service\StageResolver;
use Joomla\CMS\Factory;

/**
 * Prepares data for the company card template.
 */
class HtmlView
{
    public ?object $company = null;
    public Stage $currentStage;
    public array $events = [];
    public array $eventDtos = [];
    public array $availableActions = [];
    public string $instruction = '';
    public string $demoToken = '';
    public int $companyId = 0;

    public function display(): void
    {
        $app   = Factory::getApplication();
        $input = $app->input;

        $this->companyId = $input->getInt('id', 0);
        if ($this->companyId < 1) {
            $app->enqueueMessage('ID компании не указан.', 'error');
            return;
        }

        $model    = new CompanyModel();
        $resolver = new StageResolver();
        $policy   = new StagePolicy();
        $instruc  = new InstructionProvider();

        $this->company = $model->getCompany($this->companyId);
        if (!$this->company) {
            $app->enqueueMessage('Компания не найдена.', 'error');
            return;
        }

        $this->events    = $model->getEvents($this->companyId);
        $this->eventDtos = $model->toEventDTOs($this->events);

        $this->currentStage     = $resolver->resolve($this->eventDtos);
        $this->availableActions = $policy->availableActions($this->currentStage, $this->eventDtos);
        $this->instruction      = $instruc->forStage($this->currentStage);

        // Demo token for link
        $secret = getenv('CRM_DEMO_SECRET') ?: 'default-demo-secret-change-me';
        $this->demoToken = CompanyModel::generateDemoToken($this->companyId, $secret);

        // Render template
        include __DIR__ . '/../../tmpl/company/default.php';
    }
}

