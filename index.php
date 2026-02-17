<?php

/**
 * CRM Stages — Standalone entrypoint (no Joomla required).
 *
 * Connects directly to MySQL/MariaDB via PDO.
 * Uses the pure-PHP domain services (StageResolver, StagePolicy, etc.).
 *
 * Env vars:
 *   DATABASE_URL  — mysql://user:pass@host:port/dbname  (Render / Railway)
 *   — or individual: MYSQL_HOST, MYSQL_PORT, MYSQL_USER, MYSQL_PASSWORD, MYSQL_DATABASE
 *   DB_PREFIX     — table prefix, default "jos_"
 *   CRM_DEMO_SECRET — secret for demo link tokens
 */

declare(strict_types=1);

// ── Autoloader for CrmStages\Service\* ─────────────────────────────
spl_autoload_register(static function (string $class): void {
    $prefix  = 'CrmStages\\';
    $baseDir = __DIR__ . '/components/com_crmstages/src/';
    $len     = strlen($prefix);
    if (strncmp($class, $prefix, $len) !== 0) {
        return;
    }
    $file = $baseDir . str_replace('\\', '/', substr($class, $len)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

use CrmStages\Service\EventDTO;
use CrmStages\Service\EventType;
use CrmStages\Service\InstructionProvider;
use CrmStages\Service\Stage;
use CrmStages\Service\StagePolicy;
use CrmStages\Service\StageResolver;

// ── Environment helper ─────────────────────────────────────────────
/**
 * Read an env var reliably across all platforms.
 * Render puts vars in $_ENV / $_SERVER; Railway uses getenv(); Docker uses both.
 */
function env(string $key, string $default = ''): string
{
    // getenv() — works when variables_order includes 'E' or putenv() was used
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return $val;
    }
    // $_ENV — populated by PHP if variables_order includes 'E'
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string) $_ENV[$key];
    }
    // $_SERVER — most reliable on Render / mod_php / FPM
    if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
        return (string) $_SERVER[$key];
    }
    return $default;
}

// ── Database connection ────────────────────────────────────────────
/** @var string|null Last DB error message (for debug page) */
$_dbError = null;

function getDbConnection(): ?PDO
{
    global $_dbError;
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $url = env('DATABASE_URL');

    if ($url !== '') {
        $p    = parse_url($url);
        $host = $p['host']          ?? '127.0.0.1';
        $port = (int) ($p['port']   ?? 3306);
        $user = $p['user']          ?? 'root';
        $pass = urldecode($p['pass'] ?? '');
        $db   = ltrim($p['path']    ?? '/railway', '/');
    } else {
        $host = env('MYSQL_HOST',     '127.0.0.1');
        $port = (int) env('MYSQL_PORT', '3306');
        $user = env('MYSQL_USER',     'root');
        $pass = env('MYSQL_PASSWORD', '');
        $db   = env('MYSQL_DATABASE', 'railway');
    }

    // Validate we actually have credentials
    if ($host === '127.0.0.1' && $pass === '' && $db === 'railway') {
        $_dbError = 'No database credentials found in environment. '
            . 'Set DATABASE_URL or MYSQL_HOST/MYSQL_PORT/MYSQL_USER/MYSQL_PASSWORD/MYSQL_DATABASE.';
        error_log('[CRM Stages] ' . $_dbError);
        return null;
    }

    try {
        $dsn = "mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4";
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 5,
        ]);
        return $pdo;
    } catch (PDOException $e) {
        $_dbError = "PDO connection failed: {$e->getMessage()} "
            . "(host={$host}, port={$port}, db={$db}, user={$user})";
        error_log('[CRM Stages] ' . $_dbError);
        return null;
    }
}

function dbPrefix(): string
{
    return env('DB_PREFIX', 'jos_');
}

function demoSecret(): string
{
    return env('CRM_DEMO_SECRET', 'default-demo-secret-change-me');
}

// ── Ensure tables exist ────────────────────────────────────────────
function ensureTables(PDO $pdo): void
{
    $pfx = dbPrefix();
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `{$pfx}crm_company` (
            `id`         INT UNSIGNED    NOT NULL AUTO_INCREMENT,
            `name`       VARCHAR(255)    NOT NULL,
            `stage`      VARCHAR(30)     NOT NULL DEFAULT 'ice',
            `created_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            INDEX `idx_company_stage_updated` (`stage`, `updated_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `{$pfx}crm_event` (
            `id`            INT UNSIGNED    NOT NULL AUTO_INCREMENT,
            `company_id`    INT UNSIGNED    NOT NULL,
            `type`          VARCHAR(50)     NOT NULL,
            `payload_json`  JSON            NULL,
            `created_at`    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `actor_user_id` INT UNSIGNED    NULL,
            `request_id`    VARCHAR(64)     NULL,
            PRIMARY KEY (`id`),
            INDEX `idx_event_company_created` (`company_id`, `created_at`),
            INDEX `idx_event_company_type_created` (`company_id`, `type`, `created_at`),
            INDEX `idx_event_request_id` (`request_id`),
            CONSTRAINT `fk_event_company_{$pfx}` FOREIGN KEY (`company_id`)
                REFERENCES `{$pfx}crm_company` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Seed if empty
    $count = (int) $pdo->query("SELECT COUNT(*) FROM `{$pfx}crm_company`")->fetchColumn();
    if ($count === 0) {
        $pdo->exec("
            INSERT INTO `{$pfx}crm_company` (`name`, `stage`) VALUES
                ('ООО «Альфа Тест»', 'ice'),
                ('ООО «Бета Технологии»', 'ice'),
                ('ООО «Гамма Решения»', 'ice')
        ");
    }
}

// ── Data helpers ───────────────────────────────────────────────────
function getCompany(PDO $pdo, int $id): ?object
{
    $pfx  = dbPrefix();
    $stmt = $pdo->prepare("SELECT * FROM `{$pfx}crm_company` WHERE id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function getCompanies(PDO $pdo): array
{
    $pfx = dbPrefix();
    return $pdo->query("SELECT * FROM `{$pfx}crm_company` ORDER BY id")->fetchAll();
}

/** @return list<object> */
function getEvents(PDO $pdo, int $companyId): array
{
    $pfx  = dbPrefix();
    $stmt = $pdo->prepare(
        "SELECT * FROM `{$pfx}crm_event` WHERE company_id = ? ORDER BY created_at ASC"
    );
    $stmt->execute([$companyId]);
    return $stmt->fetchAll();
}

/** @return list<EventDTO> */
function toEventDTOs(array $rows): array
{
    $dtos = [];
    foreach ($rows as $row) {
        $type = EventType::tryFrom($row->type);
        if ($type === null) {
            continue;
        }
        $dtos[] = new EventDTO(
            type: $type,
            createdAt: new DateTimeImmutable($row->created_at),
            payload: json_decode($row->payload_json ?: '{}', true) ?: [],
        );
    }
    return $dtos;
}

function addEvent(PDO $pdo, int $companyId, string $eventType, array $payload, ?string $requestId): void
{
    $pfx = dbPrefix();

    $pdo->beginTransaction();
    try {
        // Idempotency
        if ($requestId !== null) {
            $chk = $pdo->prepare("SELECT COUNT(*) FROM `{$pfx}crm_event` WHERE request_id = ?");
            $chk->execute([$requestId]);
            if ((int) $chk->fetchColumn() > 0) {
                $pdo->commit();
                return;
            }
        }

        $ins = $pdo->prepare("
            INSERT INTO `{$pfx}crm_event` (company_id, type, payload_json, request_id)
            VALUES (?, ?, ?, ?)
        ");
        $ins->execute([
            $companyId,
            $eventType,
            json_encode($payload, JSON_UNESCAPED_UNICODE) ?: '{}',
            $requestId,
        ]);

        // Recalculate stage
        $rows     = getEvents($pdo, $companyId);
        $dtos     = toEventDTOs($rows);
        $resolver = new StageResolver();
        $newStage = $resolver->resolve($dtos);

        $upd = $pdo->prepare("UPDATE `{$pfx}crm_company` SET stage = ? WHERE id = ?");
        $upd->execute([$newStage->value, $companyId]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

function generateDemoToken(int $companyId): string
{
    return sha1($companyId . ':' . demoSecret());
}

function validateDemoToken(int $companyId, string $token): bool
{
    return hash_equals(generateDemoToken($companyId), $token);
}

// ── CSRF ───────────────────────────────────────────────────────────
session_start();

function csrfToken(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrfField(): string
{
    return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(csrfToken()) . '">';
}

function verifyCsrf(): bool
{
    $token = $_POST['_csrf'] ?? '';
    return $token !== '' && hash_equals(csrfToken(), $token);
}

// ── Routing ────────────────────────────────────────────────────────
$task = $_GET['task'] ?? '';
$view = $_GET['view'] ?? '';
$id   = (int) ($_GET['id'] ?? ($_POST['company_id'] ?? 0));
$flash = $_SESSION['_flash'] ?? null;
unset($_SESSION['_flash']);

function flash(string $msg, string $type = 'info'): void
{
    $_SESSION['_flash'] = ['msg' => $msg, 'type' => $type];
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

// ── Connect ────────────────────────────────────────────────────────
$pdo = getDbConnection();

if ($pdo === null) {
    renderNoDb();
    exit;
}

ensureTables($pdo);

// ── Handle tasks ───────────────────────────────────────────────────

// POST: add event
if ($task === 'company.addEvent' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $companyId = (int) ($_POST['company_id'] ?? 0);
    $typeValue = trim($_POST['event_type'] ?? '');
    $reqId     = trim($_POST['request_id'] ?? '') ?: bin2hex(random_bytes(16));

    if (!verifyCsrf()) {
        flash('Недействительный токен безопасности.', 'error');
        redirect("index.php?view=company&id={$companyId}");
    }

    if ($companyId < 1 || !getCompany($pdo, $companyId)) {
        flash('Компания не найдена.', 'error');
        redirect('index.php');
    }

    $eventType = EventType::tryFrom($typeValue);
    if ($eventType === null) {
        flash('Неизвестный тип события.', 'error');
        redirect("index.php?view=company&id={$companyId}");
    }

    $payload = extractPayload($typeValue);

    $eventRows = getEvents($pdo, $companyId);
    $eventDtos = toEventDTOs($eventRows);
    $resolver  = new StageResolver();
    $policy    = new StagePolicy();
    $curStage  = $resolver->resolve($eventDtos);

    try {
        $policy->assertCanAddEvent($curStage, $eventDtos, $eventType, $payload);
    } catch (DomainException $e) {
        flash($e->getMessage(), 'error');
        redirect("index.php?view=company&id={$companyId}");
    }

    addEvent($pdo, $companyId, $typeValue, $payload, $reqId);

    flash('Событие «' . $eventType->label() . '» добавлено.', 'success');
    redirect("index.php?view=company&id={$companyId}");
}

// GET: demo done via link
if ($task === 'company.demoDoneByLink') {
    $companyId = (int) ($_GET['id'] ?? 0);
    $token     = $_GET['token'] ?? '';

    if ($companyId < 1 || !validateDemoToken($companyId, $token)) {
        flash('Недействительная ссылка для подтверждения демо.', 'error');
        redirect('index.php');
    }

    $company = getCompany($pdo, $companyId);
    if (!$company) {
        flash('Компания не найдена.', 'error');
        redirect('index.php');
    }

    $eventRows = getEvents($pdo, $companyId);
    $eventDtos = toEventDTOs($eventRows);
    $resolver  = new StageResolver();
    $policy    = new StagePolicy();
    $curStage  = $resolver->resolve($eventDtos);

    try {
        $policy->assertCanAddEvent($curStage, $eventDtos, EventType::DemoDone);
    } catch (DomainException $e) {
        flash($e->getMessage(), 'error');
        redirect("index.php?view=company&id={$companyId}");
    }

    addEvent($pdo, $companyId, EventType::DemoDone->value, ['via' => 'link'], 'demo-link-' . $companyId . '-' . time());
    flash('Демо подтверждено по ссылке!', 'success');
    redirect("index.php?view=company&id={$companyId}");
}

// ── Views ──────────────────────────────────────────────────────────

if ($view === 'company' && $id > 0) {
    $company = getCompany($pdo, $id);
    if (!$company) {
        flash('Компания не найдена.', 'error');
        redirect('index.php');
    }
    $eventRows = getEvents($pdo, $id);
    $eventDtos = toEventDTOs($eventRows);
    $resolver  = new StageResolver();
    $policy    = new StagePolicy();
    $instruc   = new InstructionProvider();
    $curStage  = $resolver->resolve($eventDtos);
    $actions   = $policy->availableActions($curStage, $eventDtos);
    $instruction = $instruc->forStage($curStage);
    $demoToken = generateDemoToken($id);

    renderCompanyCard($company, $curStage, $actions, $instruction, $eventRows, $demoToken, $id, $flash);
    exit;
}

// Default: company list
renderCompanyList($pdo, $flash);
exit;

// ── Payload extraction ─────────────────────────────────────────────
function extractPayload(string $typeValue): array
{
    $payload = [];
    switch ($typeValue) {
        case 'lpr_talked':
            $payload['comment'] = trim($_POST['comment'] ?? '');
            break;
        case 'discovery_filled':
            foreach (['budget', 'needs', 'decision_timeline', 'pains', 'competitors'] as $f) {
                $payload[$f] = trim($_POST[$f] ?? '');
            }
            break;
        case 'demo_planned':
            $payload['datetime'] = trim($_POST['datetime'] ?? '');
            break;
        case 'invoice_issued':
            $payload['amount']   = trim($_POST['amount'] ?? '');
            $payload['currency'] = trim($_POST['currency'] ?? '');
            break;
        case 'payment_received':
            $payload['amount'] = trim($_POST['amount'] ?? '');
            $payload['date']   = trim($_POST['date'] ?? '');
            break;
        case 'first_credential_issued':
            $payload['credential_id'] = trim($_POST['credential_id'] ?? '');
            break;
    }
    return $payload;
}

// ════════════════════════════════════════════════════════════════════
// RENDER FUNCTIONS
// ════════════════════════════════════════════════════════════════════

function renderNoDb(): void
{
    global $_dbError;
    http_response_code(503);

    $detail = '';
    if ($_dbError) {
        // Show error detail only in non-production or when explicitly enabled
        $showDebug = env('APP_DEBUG', '0') === '1';
        if ($showDebug) {
            $detail = '<div style="background:#f5f5f5;padding:12px;border-radius:4px;margin-top:12px;font-size:.85em">'
                . '<strong>Debug:</strong> ' . htmlspecialchars($_dbError) . '</div>';
        }
    }

    echo <<<HTML
<!DOCTYPE html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>CRM Stages — Нет подключения к БД</title>
<style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;max-width:700px;margin:60px auto;padding:0 20px;color:#333}
.box{background:#fff3cd;border:1px solid #ffc107;padding:20px;border-radius:8px}code{background:#f5f5f5;padding:2px 6px;border-radius:3px;font-size:.9em}
table{border-collapse:collapse;width:100%;margin:10px 0}td,th{text-align:left;padding:4px 8px;border-bottom:1px solid #eee}th{width:220px}
</style></head><body>
<h1>⚠️ CRM Stages</h1>
<div class="box">
<h3>Нет подключения к базе данных</h3>
<p>Установите переменные окружения в панели хостинга (Render / Railway):</p>
<table>
<tr><th><code>DATABASE_URL</code></th><td><code>mysql://user:pass@host:port/dbname</code></td></tr>
</table>
<p>— или отдельные переменные:</p>
<table>
<tr><th><code>MYSQL_HOST</code></th><td>Хост MySQL-сервера</td></tr>
<tr><th><code>MYSQL_PORT</code></th><td>Порт (по умолчанию 3306)</td></tr>
<tr><th><code>MYSQL_USER</code></th><td>Пользователь</td></tr>
<tr><th><code>MYSQL_PASSWORD</code></th><td>Пароль</td></tr>
<tr><th><code>MYSQL_DATABASE</code></th><td>Имя базы данных</td></tr>
</table>
<p>Опционально: <code>DB_PREFIX</code> (по умолчанию <code>jos_</code>), <code>APP_DEBUG=1</code> для деталей ошибки.</p>
{$detail}
</div>
</body></html>
HTML;
}

function flashHtml(?array $flash): string
{
    if (!$flash) {
        return '';
    }
    $colors = ['success' => '#d4edda;border:#28a745', 'error' => '#f8d7da;border:#dc3545', 'info' => '#d1ecf1;border:#17a2b8'];
    $c = $colors[$flash['type']] ?? $colors['info'];
    $msg = htmlspecialchars($flash['msg']);
    return "<div style=\"background:{$c};padding:10px 16px;border-radius:6px;margin-bottom:16px\">{$msg}</div>";
}

function renderCompanyList(PDO $pdo, ?array $flash): void
{
    $companies = getCompanies($pdo);
    $flashHtml = flashHtml($flash);
    echo <<<HTML
<!DOCTYPE html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>CRM Stages — Компании</title>
<style>
body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;max-width:800px;margin:40px auto;padding:0 20px;color:#333}
a{color:#007bff;text-decoration:none}a:hover{text-decoration:underline}
.card{background:#fff;border:1px solid #dee2e6;border-radius:8px;padding:16px 20px;margin-bottom:12px;display:flex;justify-content:space-between;align-items:center}
.badge{display:inline-block;padding:3px 12px;border-radius:10px;font-size:.85em;color:#fff;font-weight:600}
.badge-ice{background:#6c757d}.badge-touched{background:#17a2b8}.badge-aware{background:#007bff}
.badge-interested{background:#6f42c1}.badge-demo-planned{background:#fd7e14}.badge-demo-done{background:#e83e8c}
.badge-committed{background:#dc3545}.badge-customer{background:#28a745}.badge-activated{background:#155724}
</style></head><body>
<h1>🏢 CRM Stages — Компании</h1>
{$flashHtml}
HTML;

    if (empty($companies)) {
        echo '<p><em>Нет компаний в базе.</em></p>';
    } else {
        foreach ($companies as $c) {
            $name  = htmlspecialchars($c->name);
            $stage = Stage::tryFrom($c->stage);
            $badge = $stage ? $stage->badgeClass() : 'badge-ice';
            $label = $stage ? htmlspecialchars($stage->label()) : htmlspecialchars($c->stage);
            echo "<div class=\"card\"><div><a href=\"index.php?view=company&id={$c->id}\"><strong>{$name}</strong></a></div><span class=\"badge {$badge}\">{$label}</span></div>";
        }
    }
    echo '</body></html>';
}

function renderCompanyCard(
    object $company,
    Stage $currentStage,
    array $actions,
    string $instruction,
    array $events,
    string $demoToken,
    int $companyId,
    ?array $flash,
): void {
    $name       = htmlspecialchars($company->name);
    $badgeClass = $currentStage->badgeClass();
    $stageLabel = htmlspecialchars($currentStage->label());
    $flashHtml  = flashHtml($flash);

    // Pipeline steps
    $pipelineHtml = '';
    $stages     = Stage::pipeline();
    $currentIdx = array_search($currentStage, $stages, true);
    foreach ($stages as $idx => $s) {
        $cls = 'pipe-step';
        if ($idx < $currentIdx) {
            $cls .= ' passed';
        } elseif ($idx === $currentIdx) {
            $cls .= ' active';
        }
        $pipelineHtml .= '<div class="' . $cls . '">' . htmlspecialchars($s->label()) . '</div>';
    }

    echo <<<HTML
<!DOCTYPE html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{$name} — CRM Stages</title>
<style>
body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;max-width:900px;margin:30px auto;padding:0 20px;color:#333}
a{color:#007bff;text-decoration:none}a:hover{text-decoration:underline}
h2{margin-bottom:.3em}
.crm-badge{display:inline-block;padding:4px 14px;border-radius:12px;font-weight:600;font-size:.95em;color:#fff}
.badge-ice{background:#6c757d}.badge-touched{background:#17a2b8}.badge-aware{background:#007bff}
.badge-interested{background:#6f42c1}.badge-demo-planned{background:#fd7e14}.badge-demo-done{background:#e83e8c}
.badge-committed{background:#dc3545}.badge-customer{background:#28a745}.badge-activated{background:#155724}
.crm-instruction{background:#f0f7ff;border-left:4px solid #007bff;padding:12px 16px;margin:16px 0;border-radius:4px}
.crm-actions{margin:20px 0}
.action-block{background:#fafafa;border:1px solid #dee2e6;border-radius:6px;padding:16px;margin-bottom:12px}
.action-block h4{margin-top:0}
.crm-actions label{display:block;font-weight:500;margin:6px 0 2px}
.crm-actions input[type="text"],.crm-actions input[type="datetime-local"],.crm-actions textarea{width:100%;max-width:400px;padding:6px 10px;border:1px solid #ccc;border-radius:4px;font-size:.95em;box-sizing:border-box}
.crm-actions textarea{height:60px;resize:vertical}
.crm-actions button{margin-top:8px;padding:8px 20px;border:none;border-radius:4px;background:#007bff;color:#fff;font-size:.95em;cursor:pointer}
.crm-actions button:hover{background:#0056b3}
.crm-history{margin-top:24px}
.crm-history table{width:100%;border-collapse:collapse;font-size:.9em}
.crm-history th,.crm-history td{text-align:left;padding:8px 10px;border-bottom:1px solid #dee2e6}
.crm-history th{background:#f8f9fa}
.crm-pipeline{display:flex;gap:2px;margin:12px 0;flex-wrap:wrap}
.pipe-step{padding:4px 10px;border-radius:4px;font-size:.82em;background:#e9ecef;color:#666}
.pipe-step.active{background:#007bff;color:#fff;font-weight:600}
.pipe-step.passed{background:#28a745;color:#fff}
.demo-link-box{background:#fff3cd;border:1px solid #ffc107;padding:10px 14px;border-radius:4px;margin-top:8px;font-size:.9em;word-break:break-all}
.back{display:inline-block;margin-bottom:12px;font-size:.9em}
</style></head><body>
<a class="back" href="index.php">← Все компании</a>
{$flashHtml}
<h2>{$name}</h2>
<p>Текущая стадия: <span class="crm-badge {$badgeClass}">{$stageLabel}</span></p>
<div class="crm-pipeline">{$pipelineHtml}</div>
<div class="crm-instruction"><strong>📋 Инструкция:</strong><br>
HTML;
    echo htmlspecialchars($instruction);
    echo '</div>';

    // Actions
    echo '<div class="crm-actions"><h3>Доступные действия</h3>';
    if (empty($actions)) {
        echo '<p><em>Нет доступных действий на данной стадии.</em></p>';
    }
    foreach ($actions as $action) {
        $type   = $action['type'];
        $tLabel = htmlspecialchars($type->label());
        $tValue = htmlspecialchars($type->value);
        $csrf   = csrfField();

        echo "<div class=\"action-block\"><h4>{$tLabel}</h4>";
        echo "<form method=\"post\" action=\"index.php?task=company.addEvent\">";
        echo "<input type=\"hidden\" name=\"company_id\" value=\"{$companyId}\">";
        echo "<input type=\"hidden\" name=\"event_type\" value=\"{$tValue}\">";
        echo $csrf;

        if ($type === EventType::LprTalked) {
            echo '<label for="comment">Комментарий:</label>';
            echo '<textarea name="comment" id="comment" required placeholder="Краткое описание разговора..."></textarea>';
        }
        if ($type === EventType::DiscoveryFilled) {
            echo '<label for="budget">Бюджет:</label><input type="text" name="budget" id="budget" required placeholder="напр. 500 000 руб.">';
            echo '<label for="needs">Потребности:</label><input type="text" name="needs" id="needs" required placeholder="CRM, автоматизация...">';
            echo '<label for="decision_timeline">Срок принятия решения:</label><input type="text" name="decision_timeline" id="decision_timeline" required placeholder="Q2 2025">';
            echo '<label for="pains">Боли:</label><input type="text" name="pains" id="pains" required placeholder="Ручной учёт, потери данных...">';
            echo '<label for="competitors">Конкуренты:</label><input type="text" name="competitors" id="competitors" required placeholder="Нет / Bitrix / amoCRM">';
        }
        if ($type === EventType::DemoPlanned) {
            echo '<label for="datetime">Дата и время демо:</label>';
            echo '<input type="datetime-local" name="datetime" id="datetime" required>';
        }
        if ($type === EventType::InvoiceIssued) {
            echo '<label for="amount">Сумма:</label><input type="text" name="amount" id="amount" required placeholder="50000">';
            echo '<label for="currency">Валюта:</label><input type="text" name="currency" id="currency" required placeholder="RUB" value="RUB">';
        }
        if ($type === EventType::PaymentReceived) {
            echo '<label for="amount">Сумма:</label><input type="text" name="amount" id="amount" required placeholder="50000">';
            echo '<label for="date">Дата оплаты:</label><input type="text" name="date" id="date" required placeholder="2025-02-01">';
        }
        if ($type === EventType::FirstCredentialIssued) {
            echo '<label for="credential_id">ID удостоверения:</label>';
            echo '<input type="text" name="credential_id" id="credential_id" required placeholder="CRED-001">';
        }

        echo "<br><button type=\"submit\">{$tLabel}</button></form>";

        if ($type === EventType::DemoDone) {
            $demoUrl = htmlspecialchars("index.php?task=company.demoDoneByLink&id={$companyId}&token=" . urlencode($demoToken));
            echo "<div class=\"demo-link-box\"><strong>Ссылка для клиента (подтверждение демо):</strong><br><a href=\"{$demoUrl}\">{$demoUrl}</a></div>";
        }

        echo '</div>';
    }
    echo '</div>';

    // Event history
    echo '<div class="crm-history"><h3>История событий</h3>';
    if (empty($events)) {
        echo '<p><em>Событий пока нет.</em></p>';
    } else {
        echo '<table><thead><tr><th>Дата/время</th><th>Тип</th><th>Описание</th><th>Пользователь</th></tr></thead><tbody>';
        foreach (array_reverse($events) as $ev) {
            $evType  = EventType::tryFrom($ev->type);
            $payload = json_decode($ev->payload_json ?: '{}', true) ?: [];
            $summary = $evType ? $evType->label() : $ev->type;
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
            $date = htmlspecialchars($ev->created_at);
            $type = htmlspecialchars($ev->type);
            $sum  = htmlspecialchars($summary);
            $actor = $ev->actor_user_id ? '#' . (int) $ev->actor_user_id : '—';
            echo "<tr><td>{$date}</td><td>{$type}</td><td>{$sum}</td><td>{$actor}</td></tr>";
        }
        echo '</tbody></table>';
    }
    echo '</div></body></html>';
}

