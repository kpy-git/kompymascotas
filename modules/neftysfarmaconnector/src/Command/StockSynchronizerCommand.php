<?php

namespace PrestaShop\Module\NeftysFarmaConnector\Command;

use PrestaShop\Module\NeftysFarmaConnector\DTO\NeftysProduct;
use PrestaShop\Module\NeftysFarmaConnector\Exception\NeftysFarmaException;
use PrestaShop\Module\NeftysFarmaConnector\Guard\OrderGuard;
use PrestaShop\Module\NeftysFarmaConnector\Logger\NeftysFarmaLogger;
use PrestaShop\Module\NeftysFarmaConnector\Repository\NeftysFarmaOrderRepository;
use PrestaShop\Module\NeftysFarmaConnector\Repository\NeftysFarmaStockRepository;
use PrestaShop\Module\NeftysFarmaConnector\Service\FTPManager;
use PrestaShop\Module\NeftysFarmaConnector\Service\NeftysFarmaStockSynchronizer;
use PrestaShop\Module\NeftysFarmaConnector\Service\ProductFinder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'neftysfarmaconnector:stock:sync', description: 'Sincroniza el stock con el fichero del FTP de Neftys')]
class StockSynchronizerCommand extends Command
{
    use ContextInitializerTrait;

    public function __construct(
        private readonly NeftysFarmaStockSynchronizer  $stockSynchronizer,
        private readonly NeftysFarmaOrderRepository $neftysFarmaOrderRepository,
        private readonly NeftysFarmaStockRepository $neftysFarmaStockRepository,
        private readonly ProductFinder $productFinder,
    )
    {
        parent::__construct();
    }

    protected function initialize(InputInterface $input, OutputInterface $output): void
    {
        $this->initializeContext();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $module = \Module::getInstanceByName('neftysfarmaconnector');

            if (!$module->active) {
                $io->warning("El módulo neftysfarmaconnector está desactivado, se interrumpe la ejecución");
                return Command::FAILURE;
            }

            $stockFile = $module->getLocalPath() . 'stock/stock.csv';
            
            FTPManager::getNeftysFarmaConnection()->downloadStockFileAs($stockFile);

            $this->stockSynchronizer->stockSync($stockFile);

            $io->writeln($this->stockSynchronizer->getCountEansSynchronized() . ' productos sincronizados');

            if ($this->stockSynchronizer->existsMissingEans()) {
                $io->writeln('Missings EANs: ' . count($this->stockSynchronizer->getMissingEans()));

                /*foreach ($stockSynchronizer->getMissingEans() as $ean) {
                    $output .= $ean . PHP_EOL;
                }*/

            }

            $pendingOrders = $this->neftysFarmaOrderRepository->findOrdersPendingSyncWithStock();

            if (!empty($pendingOrders)) {
                $uploadOrderCommand = $this->getApplication()->find('neftysfarmaconnector:upload-order');

                foreach ($pendingOrders as $pendingOrder) {
                    $order = new \Order((int)$pendingOrder['id_order']);
                    $products = $this->productFinder->getProductsOrderWithoutPacks($order);

                    if (!OrderGuard::areAllProductsSupported($products)) {
                        continue;
                    }

                    $allProductsInStock = array_all($products, function (NeftysProduct $product): bool {
                        return $product->getQuantity() <= $this->neftysFarmaStockRepository->getStockByProduct($product->getProductId(), $product->getProductAttributeId());
                    });

                    if (!$allProductsInStock) {
                        continue;
                    }

                    $uploadOrderCommand->run(new ArrayInput([
                        'order' => $pendingOrder['id_order'],
                    ]), $output);
                }

                $this->neftysFarmaStockRepository->cleanStockOutProducts();
            }

            return Command::SUCCESS;

        } catch (NeftysFarmaException $ex) {
            NeftysFarmaLogger::log($ex->getMessage());
            $io->error($ex->getMessage());
            return Command::FAILURE;
        }
    }
}
