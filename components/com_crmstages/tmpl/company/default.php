<?php

/**
 * Company card template.
 *
 * Variables injected by HtmlView:
 * @var \CrmStages\View\Company\HtmlView $this — the view instance
 *
 * We access $this-> properties set by HtmlView::display().
 */

declare(strict_types=1);

defined('_JEXEC') or die;

use CrmStages\Service\EventType;
use CrmStages\Service\Stage;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Session\Session;

/** @var \CrmStages\View\Company\HtmlView $view */
$view = $this;
$company       = $view->company;
$currentStage  = $view->currentStage;
$events        = $view->events;
$actions       = $view->availableActions;
$instruction   = $view->instruction;
$demoToken     = $view->demoToken;
$companyId     = $view->companyId;

if (!$company) {
    return;
}
?>

<style>
.crm-card { max-width: 900px; margin: 0 auto; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
.crm-card h2 { margin-bottom: 0.3em; }
.crm-badge { display: inline-block; padding: 4px 14px; border-radius: 12px; font-weight: 600; font-size: 0.95em; color: #fff; }
.badge-ice { background: #6c757d; }
.badge-touched { background: #17a2b8; }
.badge-aware { background: #007bff; }
.badge-interested { background: #6f42c1; }
.badge-demo-planned { background: #fd7e14; }
.badge-demo-done { background: #e83e8c; }
.badge-committed { background: #dc3545; }
.badge-customer { background: #28a745; }
.badge-activated { background: #155724; }

.crm-instruction { background: #f0f7ff; border-left: 4px solid #007bff; padding: 12px 16px; margin: 16px 0; border-radius: 4px; }
.crm-actions { margin: 20px 0; }
.crm-actions .action-block { background: #fafafa; border: 1px solid #dee2e6; border-radius: 6px; padding: 16px; margin-bottom: 12px; }
.crm-actions .action-block h4 { margin-top: 0; }
.crm-actions label { display: block; font-weight: 500; margin: 6px 0 2px; }
.crm-actions input[type="text"],
.crm-actions input[type="datetime-local"],
.crm-actions textarea { width: 100%; max-width: 400px; padding: 6px 10px; border: 1px solid #ccc; border-radius: 4px; font-size: 0.95em; }
.crm-actions textarea { height: 60px; resize: vertical; }
.crm-actions button { margin-top: 8px; padding: 8px 20px; border: none; border-radius: 4px; background: #007bff; color: #fff; font-size: 0.95em; cursor: pointer; }
.crm-actions button:hover { background: #0056b3; }

.crm-history { margin-top: 24px; }
.crm-history table { width: 100%; border-collapse: collapse; font-size: 0.9em; }
.crm-history th, .crm-history td { text-align: left; padding: 8px 10px; border-bottom: 1px solid #dee2e6; }
.crm-history th { background: #f8f9fa; }

.crm-pipeline { display: flex; gap: 2px; margin: 12px 0; flex-wrap: wrap; }
.crm-pipeline .pipe-step { padding: 4px 10px; border-radius: 4px; font-size: 0.82em; background: #e9ecef; color: #666; }
.crm-pipeline .pipe-step.active { background: #007bff; color: #fff; font-weight: 600; }
.crm-pipeline .pipe-step.passed { background: #28a745; color: #fff; }

.demo-link-box { background: #fff3cd; border: 1px solid #ffc107; padding: 10px 14px; border-radius: 4px; margin-top: 8px; font-size: 0.9em; word-break: break-all; }
</style>

<div class="crm-card">
    <h2><?php echo htmlspecialchars($company->name); ?></h2>

    <!-- Stage badge -->
    <p>
        Текущая стадия:
        <span class="crm-badge <?php echo $currentStage->badgeClass(); ?>">
            <?php echo htmlspecialchars($currentStage->label()); ?>
        </span>
    </p>

    <!-- Pipeline visualisation -->
    <div class="crm-pipeline">
        <?php
        $stages = Stage::pipeline();
        $currentIdx = array_search($currentStage, $stages, true);
        foreach ($stages as $idx => $s):
            $class = 'pipe-step';
            if ($idx < $currentIdx) {
                $class .= ' passed';
            } elseif ($idx === $currentIdx) {
                $class .= ' active';
            }
        ?>
            <div class="<?php echo $class; ?>"><?php echo htmlspecialchars($s->label()); ?></div>
        <?php endforeach; ?>
    </div>

    <!-- Instruction block -->
    <div class="crm-instruction">
        <strong>📋 Инструкция:</strong><br>
        <?php echo htmlspecialchars($instruction); ?>
    </div>

    <!-- Available actions -->
    <div class="crm-actions">
        <h3>Доступные действия</h3>

        <?php if (empty($actions)): ?>
            <p><em>Нет доступных действий на данной стадии.</em></p>
        <?php endif; ?>

        <?php foreach ($actions as $action):
            $type = $action['type'];
            $fields = $action['fields'];
        ?>
        <div class="action-block">
            <h4><?php echo htmlspecialchars($type->label()); ?></h4>
            <form method="post" action="index.php?option=com_crmstages&task=company.addEvent">
                <input type="hidden" name="company_id" value="<?php echo $companyId; ?>">
                <input type="hidden" name="event_type" value="<?php echo htmlspecialchars($type->value); ?>">
                <?php echo HTMLHelper::_('form.token'); ?>

                <?php if ($type === EventType::LprTalked): ?>
                    <label for="comment">Комментарий:</label>
                    <textarea name="comment" id="comment" required placeholder="Краткое описание разговора..."></textarea>
                <?php endif; ?>

                <?php if ($type === EventType::DiscoveryFilled): ?>
                    <label for="budget">Бюджет:</label>
                    <input type="text" name="budget" id="budget" required placeholder="напр. 500 000 руб.">

                    <label for="needs">Потребности:</label>
                    <input type="text" name="needs" id="needs" required placeholder="CRM, автоматизация...">

                    <label for="decision_timeline">Срок принятия решения:</label>
                    <input type="text" name="decision_timeline" id="decision_timeline" required placeholder="Q2 2025">

                    <label for="pains">Боли:</label>
                    <input type="text" name="pains" id="pains" required placeholder="Ручной учёт, потери данных...">

                    <label for="competitors">Конкуренты:</label>
                    <input type="text" name="competitors" id="competitors" required placeholder="Нет / Bitrix / amoCRM">
                <?php endif; ?>

                <?php if ($type === EventType::DemoPlanned): ?>
                    <label for="datetime">Дата и время демо:</label>
                    <input type="datetime-local" name="datetime" id="datetime" required>
                <?php endif; ?>

                <?php if ($type === EventType::InvoiceIssued): ?>
                    <label for="amount">Сумма:</label>
                    <input type="text" name="amount" id="amount" required placeholder="50000">
                    <label for="currency">Валюта:</label>
                    <input type="text" name="currency" id="currency" required placeholder="RUB" value="RUB">
                <?php endif; ?>

                <?php if ($type === EventType::PaymentReceived): ?>
                    <label for="amount">Сумма:</label>
                    <input type="text" name="amount" id="amount" required placeholder="50000">
                    <label for="date">Дата оплаты:</label>
                    <input type="text" name="date" id="date" required placeholder="2025-02-01">
                <?php endif; ?>

                <?php if ($type === EventType::FirstCredentialIssued): ?>
                    <label for="credential_id">ID удостоверения:</label>
                    <input type="text" name="credential_id" id="credential_id" required placeholder="CRED-001">
                <?php endif; ?>

                <br>
                <button type="submit"><?php echo htmlspecialchars($type->label()); ?></button>
            </form>

            <?php if ($type === EventType::DemoDone): ?>
                <div class="demo-link-box">
                    <strong>Ссылка для клиента (подтверждение демо):</strong><br>
                    <?php
                    $demoUrl = 'index.php?option=com_crmstages&task=company.demoDoneByLink&id='
                        . $companyId . '&token=' . urlencode($demoToken);
                    ?>
                    <a href="<?php echo htmlspecialchars($demoUrl); ?>">
                        <?php echo htmlspecialchars($demoUrl); ?>
                    </a>
                </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- Event history -->
    <div class="crm-history">
        <h3>История событий</h3>
        <?php if (empty($events)): ?>
            <p><em>Событий пока нет.</em></p>
        <?php else: ?>
            <table>
                <thead>
                    <tr>
                        <th>Дата/время</th>
                        <th>Тип</th>
                        <th>Описание</th>
                        <th>Пользователь</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach (array_reverse($events) as $ev):
                        $evType = EventType::tryFrom($ev->type);
                        $payload = json_decode($ev->payload_json ?: '{}', true) ?: [];
                        $summary = $evType ? $evType->label() : $ev->type;
                        // Append key payload info
                        if (!empty($payload['comment'])) {
                            $summary .= ': ' . mb_substr($payload['comment'], 0, 80);
                        }
                        if (!empty($payload['datetime'])) {
                            $summary .= ' → ' . $payload['datetime'];
                        }
                        if (!empty($payload['amount'])) {
                            $summary .= ' — ' . $payload['amount'];
                            if (!empty($payload['currency'])) {
                                $summary .= ' ' . $payload['currency'];
                            }
                        }
                    ?>
                    <tr>
                        <td><?php echo htmlspecialchars($ev->created_at); ?></td>
                        <td><?php echo htmlspecialchars($ev->type); ?></td>
                        <td><?php echo htmlspecialchars($summary); ?></td>
                        <td><?php echo $ev->actor_user_id ? '#' . (int) $ev->actor_user_id : '—'; ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>
</div>

