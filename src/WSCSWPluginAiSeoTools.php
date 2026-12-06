<?php declare(strict_types=1);

namespace WSC\WSCSWPluginAiSeoTools;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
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
        if ($this->container->has(CustomFieldsInstaller::class)) {
            return $this->container->get(CustomFieldsInstaller::class);
        }

        return new CustomFieldsInstaller(
            $this->container->get('custom_field_set.repository'),
            $this->container->get('custom_field_set_relation.repository'),
            $this->container->get('custom_field.repository'),
            $this->container->get(Connection::class)
        );
    }
}
