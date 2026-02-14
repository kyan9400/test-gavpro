<?php

/**
 * CRM Stages — Front-end entry point (Joomla site component).
 *
 * Routes:
 *   view=company&id=N      → Company card
 *   task=company.addEvent   → POST: add event
 *   task=company.demoDoneByLink&id=N&token=T → GET: demo confirmation link
 */

declare(strict_types=1);

defined('_JEXEC') or die;

// Register autoloader for our PSR-4 namespace
spl_autoload_register(static function (string $class): void {
    $prefix = 'CrmStages\\';
    $baseDir = __DIR__ . '/src/';

    $len = strlen($prefix);
    if (strncmp($class, $prefix, $len) !== 0) {
        return;
    }

    $relativeClass = substr($class, $len);
    $file = $baseDir . str_replace('\\', '/', $relativeClass) . '.php';

    if (file_exists($file)) {
        require $file;
    }
});

$app   = \Joomla\CMS\Factory::getApplication();
$input = $app->input;
$task  = $input->getCmd('task', '');

// Handle tasks (controller actions)
if ($task === 'company.addEvent') {
    $controller = new \CrmStages\Controller\CompanyController();
    $controller->addEvent();
    return;
}

if ($task === 'company.demoDoneByLink') {
    $controller = new \CrmStages\Controller\CompanyController();
    $controller->demoDoneByLink();
    return;
}

// Default: render view
$view = $input->getCmd('view', 'company');

if ($view === 'company') {
    $htmlView = new \CrmStages\View\Company\HtmlView();
    $htmlView->display();
} else {
    // Simple list of companies (fallback)
    echo '<h2>CRM Stages — Компании</h2>';
    $db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
    $query = $db->getQuery(true)->select('*')->from($db->quoteName('#__crm_company'))->order('id ASC');
    $db->setQuery($query);
    $companies = $db->loadObjectList();
    if ($companies) {
        echo '<ul>';
        foreach ($companies as $c) {
            $url = 'index.php?option=com_crmstages&view=company&id=' . (int) $c->id;
            echo '<li><a href="' . htmlspecialchars($url) . '">'
                . htmlspecialchars($c->name) . '</a> — '
                . htmlspecialchars($c->stage) . '</li>';
        }
        echo '</ul>';
    } else {
        echo '<p>Нет компаний.</p>';
    }
}

