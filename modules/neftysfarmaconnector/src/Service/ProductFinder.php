<?php

namespace PrestaShop\Module\NeftysFarmaConnector\Service;

use PrestaShop\Module\NeftysFarmaConnector\DTO\NeftysProduct;

class ProductFinder
{
    public function getProductsOrderWithoutPacks(\Order $order): array
    {
        $products = [];

        foreach ($order->getProducts() as $productOrder) {
            // echo print_r($productOrder, true);
            $sku = $productOrder['id_product'] . '-' . $productOrder['product_attribute_id'];
            if (\Product::isPack($sku) || \Product::isChangeProductService((int)$productOrder['id_product'])) {
                foreach (\Product::getProductsInPack($sku) as $productInPack) {
                    if ($productInPack['is_gift']) {
                        continue;
                    }

                    $product = new NeftysProduct($productInPack['sku']);
                    $product
                        ->setEan(\Product::getEanBySku($productInPack['sku']))
                        ->setQuantity((int)$productOrder['product_quantity'] * (int)$productInPack['quantity']);

                    $products[] = $this->sanitizeProduct($product);
                }

                continue;
            }

            $product = new NeftysProduct($sku);
            $product
                ->setEan(\Product::getEanBySku($sku))
                ->setQuantity((int)$productOrder['product_quantity']);

            $products[] = $this->sanitizeProduct($product);
        }

        return $products;
    }

    private function sanitizeProduct(NeftysProduct $product): NeftysProduct
    {
        if ($product->getSku() !== '7214-90684') {
            return $product;
        }

        $sanitized = new NeftysProduct('7214-92895');
        $sanitized
            ->setEan('8437019628123')
            ->setQuantity($product->getQuantity() * 5);

        return $sanitized;
    }

    public function getMonoproductPacksByProduct(int $productId, int $productAttributeId): array
    {
        $sql = "SELECT pp.id_product_pack, pp.quantity
            FROM " . _DB_PREFIX_ . "kpy_packs pp
            INNER JOIN (
                SELECT pp.id_product_pack
                FROM " . _DB_PREFIX_ . "kpy_packs pp
                WHERE pp.id_product_item = {$productId} and pp.id_product_attribute_item = {$productAttributeId}
            ) AS product_packs ON pp.id_product_pack=product_packs.id_product_pack
            GROUP BY id_product_pack
            HAVING COUNT(*) = 1";

        return  \Db::getInstance()->executeS($sql);
    }
}