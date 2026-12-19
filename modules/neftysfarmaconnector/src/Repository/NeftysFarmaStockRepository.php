<?php

namespace PrestaShop\Module\NeftysFarmaConnector\Repository;

use PrestaShop\Module\KpyAquaOrders\Db\DbMssql;
use PrestaShop\Module\NeftysFarmaConnector\Config\NeftysFarmaConfig;

class NeftysFarmaStockRepository
{
    public function save(array $stockNeftys): void
    {
        if (empty($stockNeftys)) {
            return;
        }

        \Db::getInstance()->execute("TRUNCATE TABLE " . _DB_PREFIX_ . NeftysFarmaConfig::NEFTYS_FARMA_STOCK_TABLE);

        \Db::getInstance()->insert(NeftysFarmaConfig::NEFTYS_FARMA_STOCK_TABLE, array_map(
            static function (array $product): array {
                return [
                    'id_product' => $product['id_product'],
                    'id_product_attribute' => $product['id_product_attribute'],
                    'stock' => $product['stock'],
                ];
            } ,$stockNeftys
        ));

        \Db::getInstance()->execute(
            "UPDATE " . _DB_PREFIX_ . "stock_available sa
                    INNER JOIN " . _DB_PREFIX_ . "neftys_stock ns 
                        on ns.id_product=sa.id_product 
                            and ns.id_product_attribute=sa.id_product_attribute
                    SET sa.quantity = ns.stock"
        );

        \Db::getInstance()->execute(
            "UPDATE " . _DB_PREFIX_ . "stock_available sa
                INNER JOIN (
                    SELECT id_product, SUM(stock) AS total_stock
                    FROM " . _DB_PREFIX_ . "neftys_stock
                    GROUP BY id_product
                ) ns_total ON sa.id_product = ns_total.id_product
                SET sa.quantity = ns_total.total_stock
                WHERE sa.id_product_attribute = 0"
        );

        $aqua = DbMssql::getInstance();
        $stmt = $aqua->prepare("UPDATE DATAS03 SET EXISTENCIA=? WHERE ALMACEN='NEFTYS' AND CODIGO=?");
        $stmtGeneral = $aqua->prepare("UPDATE DATIN03 SET EXISTENCIA=(SELECT SUM(EXISTENCIA) FROM DATAS03 WHERE CODIGO=?) WHERE CODIGO=?");

        foreach ($stockNeftys as $stockNefty) {
            if (isset($stockNefty['pack'])) {
                continue;
            }
            $stmt->bindValue(1, $stockNefty['stock'], \PDO::PARAM_INT);
            $stmt->bindValue(2, $stockNefty['id_product'] . '-' . $stockNefty['id_product_attribute']);
            $stmt->execute();

            $stmtGeneral->bindValue(1, $stockNefty['id_product'] . '-' . $stockNefty['id_product_attribute']);
            $stmtGeneral->bindValue(2, $stockNefty['id_product'] . '-' . $stockNefty['id_product_attribute']);
            $stmtGeneral->execute();
        }
    }

    public function findAllProductsByEan(): array
    {
        $results = \Db::getInstance()->executeS(
            "SELECT p.id_product, IFNULL(pa.id_product_attribute, 0) as attr, IFNULL(pa.ean13, p.ean13) as ean
				FROM " . _DB_PREFIX_ . "product p
				LEFT JOIN " . _DB_PREFIX_ . "product_attribute pa
					ON pa.id_product = p.id_product
				WHERE p.visibility = 'both'
	                AND p.active = 1 
	                AND NOT EXISTS (SELECT 1 
						FROM " . _DB_PREFIX_ . "kpy_packs kp 
						WHERE kp.id_product_pack = CONCAT_WS('-', p.id_product, pa.id_product_attribute))
					AND NOT EXISTS (SELECT 1 FROM " . _DB_PREFIX_ . "neftys_exclude_products ex 
					    WHERE ex.id_product = p.id_product 
					    and ex.id_product_attribute = IFNULL(pa.id_product_attribute, 0)
					    AND (ex.date_to is null or now() < ex.date_to))"
        );

        $productsByEan = [];

        foreach ($results as $product) {
            if ($product['ean'] === null || strlen($product['ean']) < 7) {
                continue;
            }

            $productsByEan[(int)$product['ean']] = [
                'id_product' => (int)$product['id_product'],
                'id_product_attribute' => (int)$product['attr']
            ];
        }

        return $productsByEan;
    }

    public function getStockByProduct(int $productId, int $productAttributeId): int
    {
        return \Db::getInstance()->getValue(
            "SELECT stock 
            FROM " . _DB_PREFIX_ . NeftysFarmaConfig::NEFTYS_FARMA_STOCK_TABLE . " 
            WHERE id_product=$productId and id_product_attribute=$productAttributeId",
        ) ?: 0;
    }

    public function saveOutOfStock(int $productId, int $productAttributeId): void
    {
        \Db::getInstance()->insert(NeftysFarmaConfig::NEFTYS_FARMA_OUT_OF_STOCK, [
            'id_product' => $productId,
            'id_product_attribute' => $productAttributeId,
        ], false, true, \Db::INSERT_IGNORE);
    }

    public function cleanStockOutProducts(): void
    {
        \Db::getInstance()->executeS(
            "delete so
            from " . _DB_PREFIX_ . "neftys_out_of_stock so
            inner join " . _DB_PREFIX_ . "neftys_stock ns 
                on ns.id_product=so.id_product
                and so.id_product_attribute = ns.id_product_attribute
                and  ns.stock > 0"
        );
    }
}