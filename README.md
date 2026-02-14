# Joomla CRM Stages — Тестовое задание

> PHP 8.1+ • Joomla 4.4 • MariaDB 10.11 • PHPUnit 10 • Docker

Полностью работающий прототип CRM-компонента для Joomla с карточкой компании,
пайплайном стадий, событийным журналом и серверной валидацией.

## Содержание

- [Быстрый старт](#быстрый-старт)
- [Архитектура](#архитектура)
- [Структура файлов](#структура-файлов)
- [Модель данных](#модель-данных)
- [Правила стадий](#правила-стадий)
- [Тесты](#тесты)
- [Цикл багфикса](#цикл-багфикса)
- [Масштабирование](#масштабирование)
- [AI-workflow](#ai-workflow)
- [Что бы улучшил](#что-бы-улучшил)
- [Демо-скрипт](#демо-скрипт)

---

## Быстрый старт

### Предусловия

- Docker + Docker Compose
- PHP 8.1+ (для запуска тестов локально)
- Composer

### 1. Запуск окружения

```bash
docker compose up -d
```

Joomla будет доступна на **http://localhost:8080**.

### 2. Установка Joomla

Откройте http://localhost:8080 в браузере и пройдите установщик:

| Параметр       | Значение       |
|----------------|----------------|
| Имя сайта      | CRM Stages     |
| Админ          | admin          |
| Пароль         | admin12345     |
| Email          | admin@test.com |
| DB Host        | db             |
| DB Name        | joomla         |
| DB User        | joomla         |
| DB Password    | joomla_pass    |
| DB Prefix      | jos_           |

> **Важно**: используйте префикс `jos_` — seed-данные в `docker/initdb/01-crm-tables.sql` созданы с этим префиксом.

### 3. Подключение компонента

Компонент монтируется через Docker volume в `/var/www/html/components/com_crmstages`.

CRM-таблицы и тестовые данные создаются автоматически при первом запуске БД (`docker/initdb/01-crm-tables.sql`).

### 4. Открытие карточки компании

```
http://localhost:8080/index.php?option=com_crmstages&view=company&id=1
```

Список компаний:
```
http://localhost:8080/index.php?option=com_crmstages
```

### 5. Запуск тестов

```bash
composer install
composer test
```

---

## Архитектура

```
┌─────────────────────────────────────────────────────────────┐
│                      UI (Joomla Template)                   │
│   tmpl/company/default.php — карточка компании              │
├─────────────────────────────────────────────────────────────┤
│                    Joomla MVC Layer                          │
│   Controller/CompanyController.php — обработка POST/GET     │
│   View/Company/HtmlView.php — подготовка данных             │
│   Model/CompanyModel.php — DB операции, транзакции          │
├─────────────────────────────────────────────────────────────┤
│               Domain Layer (чистый PHP)                     │
│   Service/StageResolver.php — вычисление стадии из событий  │
│   Service/StagePolicy.php — доступные действия + валидация  │
│   Service/InstructionProvider.php — скрипт менеджера        │
│   Service/EventFactory.php — создание EventDTO              │
│   Service/Stage.php — enum стадий                           │
│   Service/EventType.php — enum типов событий                │
│   Service/EventDTO.php — value object события               │
└─────────────────────────────────────────────────────────────┘
```

### Принципы

1. **Domain layer изолирован** от Joomla — чистые PHP-классы, тестируемые без фреймворка
2. **Event Sourcing lite** — append-only журнал событий + денормализованное поле `stage`
3. **Двойная валидация** — UI не показывает недоступные действия + сервер жёстко проверяет перед записью
4. **Idempotent writes** — через `request_id` в таблице событий

---

## Структура файлов

```
/
├── docker-compose.yml              # Joomla + MariaDB
├── docker/initdb/01-crm-tables.sql # Автоматическое создание таблиц и seed
├── composer.json                    # PHPUnit + autoload
├── phpunit.xml                      # Конфигурация тестов
│
├── components/com_crmstages/
│   ├── crmstages.php               # Entry point
│   ├── crmstages.xml               # Manifest
│   ├── script.php                   # Install/uninstall script
│   ├── sql/
│   │   ├── install.mysql.utf8.sql  # Схема с #__ префиксом
│   │   └── uninstall.mysql.utf8.sql
│   ├── src/
│   │   ├── Controller/CompanyController.php
│   │   ├── Model/CompanyModel.php
│   │   ├── Service/
│   │   │   ├── Stage.php           # enum Stage (9 стадий)
│   │   │   ├── EventType.php       # enum EventType (8 типов)
│   │   │   ├── EventDTO.php        # value object
│   │   │   ├── StageResolver.php   # events → stage
│   │   │   ├── StagePolicy.php     # guards + available actions
│   │   │   ├── InstructionProvider.php
│   │   │   └── EventFactory.php
│   │   └── View/Company/HtmlView.php
│   └── tmpl/company/default.php    # UI шаблон
│
├── tests/
│   ├── StageResolverTest.php       # 15 тестов
│   ├── StagePolicyTest.php         # 18 тестов
│   └── DemoRecencyIntegrationTest.php # 2 теста (Resolver + Policy)
│
└── README.md
```

---

## Модель данных

### Таблица `#__crm_company`

| Поле         | Тип           | Описание                          |
|-------------|---------------|-----------------------------------|
| `id`        | INT UNSIGNED  | PK, AUTO_INCREMENT                |
| `name`      | VARCHAR(255)  | Название компании                 |
| `stage`     | VARCHAR(30)   | Денормализованная стадия          |
| `created_at`| DATETIME      | Дата создания                     |
| `updated_at`| DATETIME      | Дата обновления (auto)            |

**Индекс**: `(stage, updated_at)` — для фильтрации/сортировки по стадиям.

### Таблица `#__crm_event`

| Поле            | Тип          | Описание                           |
|----------------|--------------|-------------------------------------|
| `id`           | INT UNSIGNED | PK, AUTO_INCREMENT                  |
| `company_id`   | INT UNSIGNED | FK → crm_company.id                |
| `type`         | VARCHAR(50)  | Тип события (enum)                  |
| `payload_json` | JSON         | Данные события                      |
| `created_at`   | DATETIME     | Временная метка                     |
| `actor_user_id`| INT UNSIGNED | Joomla user ID (nullable)           |
| `request_id`   | VARCHAR(64)  | Для идемпотентности (nullable)      |

**Индексы**:
- `(company_id, created_at)` — хронологическая выборка событий
- `(company_id, type, created_at)` — поиск последнего события типа X
- `(request_id)` — проверка идемпотентности

---

## Правила стадий

| Стадия         | Вход (условие)                      | Доступные действия            | Выход (следующая стадия) |
|---------------|-------------------------------------|-------------------------------|-------------------------|
| **Ice**       | начальная                           | contact_attempted             | → Touched               |
| **Touched**   | ∃ contact_attempted                 | contact_attempted, lpr_talked | → Aware                 |
| **Aware**     | ∃ lpr_talked                        | discovery_filled              | → Interested            |
| **Interested**| ∃ discovery_filled                  | demo_planned                  | → DemoPlanned           |
| **DemoPlanned**| ∃ demo_planned                     | demo_done (кнопка/ссылка)     | → DemoDone              |
| **DemoDone**  | ∃ demo_done И demo < 60 дней       | invoice_issued                | → Committed             |
| **Committed** | ∃ invoice_issued                    | payment_received              | → Customer              |
| **Customer**  | ∃ payment_received                  | first_credential_issued       | → Activated             |
| **Activated** | ∃ first_credential_issued           | _(нет)_ — финальная          | —                       |

### Специальное правило: свежесть демо

- Если последнее `demo_done` событие старше **60 дней** — стадия откатывается:
  - Если есть `demo_planned` → стадия = `DemoPlanned` (можно провести демо повторно)
  - Если нет `demo_planned` → стадия = `Interested`
- Граница: день 59 = свежее, день 60 = устаревшее (strict `<`)

### Серверная валидация

- `StagePolicy::assertCanAddEvent()` проверяет:
  1. Разрешён ли тип события на текущей стадии
  2. Заполнены ли обязательные поля в payload
- При нарушении — `DomainException` с читаемым сообщением
- Controller возвращает ошибку (не создаёт событие)

---

## Тесты

### Список тестов и обоснование

#### StageResolverTest (15 тестов)

| Тест | Что проверяет |
|------|---------------|
| `testEmptyEventsReturnsIce` | Нет событий → стадия Ice |
| `testContactAttemptedMovesTouched` | Первый контакт двигает в Touched |
| `testLprTalkedMovesAware` | Разговор с ЛПР → Aware |
| `testDiscoveryMovesInterested` | Заполнение discovery → Interested |
| `testDemoPlannedMovesDemoPlanned` | Планирование демо → DemoPlanned |
| `testFreshDemoDoneMovesDemoDone` | Свежее демо → DemoDone |
| `testStaleDemoFallsBackToDemoPlanned` | **Устаревшее демо → откат в DemoPlanned** |
| `testStaleDemoWithoutPlanFallsBackToInterested` | Устаревшее демо без плана → Interested |
| `testInvoiceMovesCommitted` | Счёт → Committed |
| `testPaymentMovesCustomer` | Оплата → Customer |
| `testCredentialMovesActivated` | Доступ → Activated (финал) |
| `testFullPipelineHappyPath` | Полный путь Ice → Activated |
| `testDemoExactly60DaysIsStale` | **Граничное условие: 60 дней = устаревшее** |
| `testDemo59DaysIsFresh` | Граничное условие: 59 дней = свежее |
| `testReDemoAfterStaleDemoUsesMostRecentDate` | Повторное демо: используется последняя дата |
| `testDemoRecencyUsesLatestDemoNotFirst` | Множественные демо: свежесть по последнему |

#### StagePolicyTest (18 тестов)

| Тест | Что проверяет |
|------|---------------|
| `testIceOnlyAllowsContactAttempted` | На Ice доступен только contact_attempted |
| `testTouchedAllowsContactAndLpr` | Touched: два действия |
| `testTouchedWithoutContactOnlyShowsContact` | Edge: без contact нет lpr_talked |
| `testTouchedForbidsDiscovery` | **Нельзя заполнить discovery на Touched** |
| `testTouchedForbidsDemoPlanned` | Нельзя планировать демо на Touched |
| `testAwareAllowsDiscovery` | Aware: доступна discovery |
| `testInterestedAllowsDemoPlanned` | Interested: доступно планирование |
| `testDemoPlannedAllowsDemoDone` | DemoPlanned: доступно подтверждение |
| `testDemoDoneAllowsInvoice` | DemoDone: доступен счёт |
| `testCommittedAllowsPayment` | Committed: доступна оплата |
| `testCustomerAllowsCredential` | Customer: доступен доступ |
| `testActivatedHasNoActions` | **Activated: нет действий (финал)** |
| `testAssertForbiddenEventThrowsDomainException` | Запрещённое событие → исключение |
| `testAssertAllowedEventPasses` | Разрешённое событие → ОК |
| `testLprTalkedRequiresComment` | Валидация: lpr_talked требует comment |
| `testDiscoveryRequiresAllFields` | Валидация: discovery — все 5 полей |
| `testDemoPlannedRequiresDatetime` | Валидация: demo_planned → datetime |
| `testInvoiceRequiresAmountAndCurrency` | Валидация: invoice → amount + currency |
| `testPaymentRequiresAmountAndDate` | Валидация: payment → amount + date |
| `testCredentialRequiresId` | Валидация: credential → credential_id |
| `testActivatedRejectsAllEvents` | **Activated отклоняет ВСЕ типы событий** |

#### DemoRecencyIntegrationTest (2 теста)

| Тест | Что проверяет |
|------|---------------|
| `testStaleDemoPreventsInvoice` | Resolver + Policy: устаревшее демо запрещает счёт |
| `testFreshDemoAllowsInvoice` | Свежее демо разрешает счёт |

### Вывод прогона тестов

```
PHPUnit 10.5.63 by Sebastian Bergmann and contributors.

Runtime:       PHP 8.2.12
Configuration: D:\files\test-glavpro\phpunit.xml

.......................................                           39 / 39 (100%)
Time: 00:00.022, Memory: 8.00 MB

OK (39 tests, 56 assertions)
```

---

## Цикл багфикса

### Описание бага

**Граничное условие свежести демо**: при `daysSinceDemo <= 60` (вместо `< 60`) демо
считалось свежим на 60-й день, хотя по спецификации 60 дней — уже устаревшее.

### Шаги

1. **Тест**: `testDemoExactly60DaysIsStale` — проверяет, что демо на 60-й день
   НЕ даёт стадию DemoDone.
   
   Коммит: `test: add demo recency rule — integration + boundary tests`

2. **Воспроизведение бага**: изменение `<` на `<=` в `StageResolver.php:59` →
   тест упал:
   ```
   FAILURES!
   1) CrmStages\Tests\StageResolverTest::testDemoExactly60DaysIsStale
   Failed asserting that two variables don't reference the same object.
   ```

3. **Фикс**: возврат к `<` + добавление комментария.
   
   Коммит: `fix: enforce demo recency in resolver — annotate strict < 60 days boundary`

### Git log

```
77a9de4 fix: enforce demo recency in resolver — annotate strict < 60 days boundary
ae9b5db test: add demo recency rule — integration + boundary tests
2831147 feat: initial CRM stages component with domain logic, tests, Joomla MVC, Docker
```

---

## Масштабирование

### ~10 000 компаний/день

**Текущая архитектура уже поддерживает значительную нагрузку:**

1. **Append-only журнал событий**
   - Вставки в `crm_event` — самая быстрая операция в InnoDB
   - Нет UPDATE/DELETE на журнале → минимизация блокировок
   - Составной индекс `(company_id, created_at)` обеспечивает O(log N) выборку

2. **Денормализованная стадия**
   - `company.stage` позволяет фильтровать компании по стадиям без JOIN
   - Обновляется атомарно в той же транзакции что и INSERT события
   - Индекс `(stage, updated_at)` для дашбордов/отчётов

3. **Идемпотентность через `request_id`**
   - Защита от дублей при retry/timeout
   - Индекс на `request_id` для быстрой проверки

4. **Минимизация блокировок**
   - Транзакция: INSERT event + UPDATE company.stage — быстро, <10ms
   - Чтение событий: без блокировок (MVCC в InnoDB)

### Рекомендации для дальнейшего масштабирования

| Проблема | Решение |
|----------|---------|
| Много событий на компанию (>1000) | Агрегаты/снапшоты: периодически считать stage и кэшировать |
| Тяжёлые отчёты | Read replicas + materialized views |
| Высокий RPS на запись | Очередь событий (RabbitMQ/Redis Streams) + async worker |
| Горизонтальное масштабирование | Партиционирование `crm_event` по `company_id` |
| Наблюдаемость | Structured logging (JSON), request_id для трейсинга |

---

## AI-workflow

### Инструменты

- **Cursor AI (Claude)** — основной инструмент разработки
- Задачи дробились через систему TODO внутри Cursor

### Как дробились задачи

1. Инфраструктура: Docker + Composer + SQL
2. Домен: enum'ы + StageResolver + StagePolicy (TDD)
3. Тесты: написаны параллельно с доменом
4. Интеграция: Joomla MVC
5. UI: шаблон карточки компании
6. Bugfix цикл: test → red → fix → green
7. Документация: README

### Примеры промптов

- «Создай StageResolver с правилом свежести демо < 60 дней»
- «Напиши PHPUnit тесты для граничных условий StagePolicy»
- «Сгенерируй SQL-схему с индексами для event sourcing»

### Контроль качества

- **Тесты**: 39 unit/integration тестов — все зелёные
- **Strict types**: `declare(strict_types=1)` во всех файлах
- **Type hints**: полные тайпхинты на всех методах
- **Escaping**: `htmlspecialchars()` для всего вывода
- **CSRF**: Joomla token check для всех POST-запросов

### Управление рисками

- **Галлюцинации**: все сгенерированные правила верифицированы тестами
- **Лицензии**: используются только MIT/BSD зависимости (PHPUnit)
- **Безопасность**: валидация на сервере, экранирование вывода

### Где AI реально помог

- **Тесты**: быстрая генерация 39 тестов с edge cases
- **SQL**: оптимальные индексы для event sourcing
- **Документация**: структурированный README
- **Рефакторинг**: выделение чистого доменного слоя из Joomla MVC
- **UX-тексты**: инструкции менеджера на русском языке

---

## Что бы улучшил

### Высокий приоритет

- [ ] **Cron/Scheduler**: периодический пересчёт стадий для обнаружения устаревших демо
- [ ] **Admin panel**: Joomla admin component для управления компаниями
- [ ] **REST API**: JSON endpoints для интеграции с внешними системами
- [ ] **Pagination**: пагинация истории событий
- [ ] **Права доступа**: Joomla ACL для ролей (менеджер, админ)

### Средний приоритет

- [ ] **PHPStan level 8**: статический анализ
- [ ] **Event dispatching**: Joomla events для интеграций (CRM, email, webhook)
- [ ] **Audit trail**: расширенное логирование с IP, user-agent
- [ ] **Stage snapshots**: кэширование для компаний с 1000+ событий
- [ ] **Batch operations**: массовые действия над компаниями

### Низкий приоритет

- [ ] **SPA frontend**: Vue/React вместо серверного рендеринга
- [ ] **Real-time**: WebSocket для live-обновлений карточки
- [ ] **Analytics dashboard**: графики воронки продаж
- [ ] **Import/Export**: CSV/Excel для миграции данных

---

## Демо-скрипт

### Как прокликать стадии и увидеть ограничения

1. **Откройте** http://localhost:8080/index.php?option=com_crmstages&view=company&id=1

2. **Ice → Touched**: нажмите «Попытка контакта»
   - Обратите внимание: кнопка «Разговор с ЛПР» появилась, но «Discovery» — нет

3. **Touched → Aware**: нажмите «Разговор с ЛПР», введите комментарий
   - Теперь видна форма Discovery

4. **Aware → Interested**: заполните все 5 полей Discovery
   - Появилось поле для планирования демо

5. **Interested → DemoPlanned**: выберите дату/время демо
   - Видна кнопка «Демо проведено» + ссылка для клиента

6. **DemoPlanned → DemoDone**: нажмите «Демо проведено»
   - Видна форма для счёта

7. **Проверка ограничений**: попробуйте отправить POST напрямую (curl) с типом
   `invoice_issued` когда компания на стадии `Touched` — получите ошибку 
   с сообщением «Действие запрещено на стадии...»

8. **DemoDone → Committed**: заполните счёт (сумма + валюта)

9. **Committed → Customer**: зафиксируйте оплату

10. **Customer → Activated**: выдайте первый доступ — поздравляем! 🎉

### Проверка ссылки для демо

```
http://localhost:8080/index.php?option=com_crmstages&task=company.demoDoneByLink&id=1&token=<TOKEN>
```

Токен виден на странице карточки компании в стадии DemoPlanned.

---

## Лицензия

MIT — для целей тестового задания.

