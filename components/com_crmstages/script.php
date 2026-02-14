<?php

declare(strict_types=1);

defined('_JEXEC') or die;

use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Factory;

/**
 * Installation script for com_crmstages.
 */
class Com_CrmstagesInstallerScript
{
    /**
     * Runs after install.
     */
    public function postflight(string $type, InstallerAdapter $adapter): void
    {
        if ($type === 'install' || $type === 'update') {
            Factory::getApplication()->enqueueMessage(
                'CRM Stages component installed/updated successfully. Tables created.',
                'info'
            );
        }
    }

    /**
     * Runs before uninstall.
     */
    public function uninstall(InstallerAdapter $adapter): void
    {
        Factory::getApplication()->enqueueMessage(
            'CRM Stages component uninstalled. Tables dropped.',
            'info'
        );
    }
}

