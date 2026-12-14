<?php

declare(strict_types=1);

use PrestaShop\Module\KpyCustomerGroups\Install\Installer;

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/vendor/autoload.php';

class KpyCustomerGroups extends Module
{
	public function __construct()
	{
        $this->name = 'kpycustomergroups';
        $this->tab = 'front_office_features';
        $this->version = '1.0.0';
        $this->author = 'KPY Team';
        
        $this->ps_versions_compliancy = [
            'min' => '9.1',
            'max' => _PS_VERSION_,
        ];

        parent::__construct();

        $this->displayName = $this->trans('KpyCustomerGroups', [], 'Modules.Kpycustomergroups.Admin');
        $this->description = $this->trans('Manage customer groups.', [], 'Modules.Kpycustomergroups.Admin');

        $this->confirmUninstall = $this->trans('Are you sure you want to uninstall?', [], 'Modules.Kpycustomergroups.Admin');

	}

	/**
     * @return bool
     */
    public function install()
    {
        if (!parent::install()) {
            return false;
        }

        $installer = new Installer();

        return $installer->install($this);
    }

    /**
     * @return bool
     */
    public function uninstall()
    {
        if (!parent::uninstall()) {
            return false;
        }

        $installer = new Installer();

        return $installer->uninstall($this);
    }

    /**
     * @see https://devdocs.prestashop.com/8/modules/creation/module-translation/new-system/#translating-your-module
     *
     * @return bool
     */
    public function isUsingNewTranslationSystem(): bool
    {
        return true;
    }

    public function hookActionValidateOrder(array $params): void
    {
        /** @var Order $order */
        $order = $params['order'];

        /** @var Customer $customer */
        $customer = $params['customer'];

        if (!Validate::isLoadedObject($order) || !Validate::isLoadedObject($customer)) {
            return;
        }

        if (!$this->hasNaturalGreatnessProduct($order->getProducts())) {
            return;
        }

        $groups = $customer->getGroups();

        if (in_array(8, $groups)) {
            return;
        }

        $customer->addGroups([8 ,...$groups]);
    }

    private function hasNaturalGreatnessProduct(array $products): bool
    {
        return array_any($products, static fn($product): bool => (int)$product['id_manufacturer'] === 173);
    }
}
