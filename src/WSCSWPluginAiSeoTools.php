<?php

declare(strict_types=1);

/*
 * This file is part of wsc_swplugin_aiseotools.
 *
 * (c) Christian Säum <Christian.Saeum@Web-SEO-Consulting.eu> - Web-SEO-Consulting.eu
 *
 * This source file is subject to the GNU Affero General Public License v3
 * that is bundled with this source code in the file LICENSE.
 */

namespace WSC\WSCSWPluginAiSeoTools;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use WSC\WSCSWPluginAiSeoTools\Service\CustomFieldsInstaller;

class WSCSWPluginAiSeoTools extends Plugin
{
    public function install(InstallContext $installContext): void
    {
        $this->getCustomFieldsInstaller()->install($installContext->getContext());
    }

    public function activate(ActivateContext $activateContext): void
    {
        $this->getCustomFieldsInstaller()->install($activateContext->getContext());
        $this->getCustomFieldsInstaller()->addRelations($activateContext->getContext());
    }

    public function update(UpdateContext $updateContext): void
    {
        $this->getCustomFieldsInstaller()->install($updateContext->getContext());
        $this->getCustomFieldsInstaller()->addRelations($updateContext->getContext());
    }

    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);

        if ($uninstallContext->keepUserData()) {
            return;
        }

        $this->getCustomFieldsInstaller()->uninstall($uninstallContext->getContext());
    }

    public function getTemplatePriority(): int
    {
        // Höhere Priorität als Theme, damit unsere Canonical/Robots-Templates greifen
        return 100;
    }

    private function getCustomFieldsInstaller(): CustomFieldsInstaller
    {
        if ($this->requireContainer()->has(CustomFieldsInstaller::class)) {
            return $this->requireContainer()->get(CustomFieldsInstaller::class);
        }

        return new CustomFieldsInstaller(
            $this->requireContainer()->get('custom_field_set.repository'),
            $this->requireContainer()->get('custom_field_set_relation.repository'),
            $this->requireContainer()->get('custom_field.repository'),
            $this->getConnection()
        );
    }

    private function requireContainer(): ContainerInterface
    {
        if ($this->container === null) {
            throw new \RuntimeException('The service container is not available.');
        }

        return $this->container;
    }

    private function getConnection(): Connection
    {
        $connection = $this->requireContainer()->get(Connection::class);
        if (!$connection instanceof Connection) {
            throw new \RuntimeException('The database connection is not available.');
        }

        return $connection;
    }

    private function getSystemConfigService(): SystemConfigService
    {
        $service = $this->requireContainer()->get(SystemConfigService::class);
        if (!$service instanceof SystemConfigService) {
            throw new \RuntimeException('The system config service is not available.');
        }

        return $service;
    }
}
