<?php

declare(strict_types=1);

namespace CrmStages\Service;

/**
 * Provides a manager "script" / instructions depending on the current stage.
 * Pure function, no dependencies.
 */
final class InstructionProvider
{
    /**
     * @return string HTML-safe instruction text for the manager
     */
    public function forStage(Stage $stage): string
    {
        return match ($stage) {
            Stage::Ice =>
                'Начните работу с компанией: позвоните контактному лицу. '
                . 'Нажмите «Попытка контакта», чтобы зафиксировать звонок.',

            Stage::Touched =>
                'Продолжайте дозваниваться. Когда удастся поговорить с ЛПР — '
                . 'нажмите «Разговор с ЛПР» и оставьте комментарий.',

            Stage::Aware =>
                'Клиент знает о нас. Заполните анкету Discovery: '
                . 'бюджет, потребности, сроки принятия решения, боли, конкуренты.',

            Stage::Interested =>
                'Клиент заинтересован. Запланируйте демонстрацию: '
                . 'укажите дату и время.',

            Stage::DemoPlanned =>
                'Демо запланировано. Проведите демонстрацию и нажмите «Демо проведено» '
                . 'или отправьте клиенту ссылку для подтверждения.',

            Stage::DemoDone =>
                'Демо проведено. Выставьте счёт клиенту: '
                . 'укажите сумму и валюту.',

            Stage::Committed =>
                'Счёт выставлен. Ожидайте оплату. '
                . 'После получения — зафиксируйте платёж.',

            Stage::Customer =>
                'Оплата получена. Выдайте первый доступ (credential) клиенту.',

            Stage::Activated =>
                'Клиент полностью активирован. Поздравляем! '
                . 'Дальнейшие действия — в рамках поддержки.',
        };
    }
}

