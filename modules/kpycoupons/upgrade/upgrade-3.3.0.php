<?php
/**
 * 3.3.0 (12/2026): el precio VIP de marca, los usos por cliente, «solo para la primera compra de la
 * marca» y ningún cupón que haga fallar un pago.
 *
 *   - Tres columnas en `kpy_coupon`: `grupo` (el grupo de clientes de un precio VIP; 0 = para todos),
 *     `usos_cliente` (pedidos por cliente con la promoción; 0 = sin límite, como hasta ahora) y
 *     `primera_compra` (solo para quien no ha comprado antes la marca).
 *   - Hasta la 3.2.0, cada vez que se guardaba la regla del carrito se le volvía a poner 100 usos por
 *     cliente: lo que se hubiera puesto a mano en el back office (1–99) se pasa ahora a `usos_cliente`,
 *     para que no se pierda.
 *   - Hook nuevo: `actionValidateCartRule` (las condiciones del cliente dentro de la validación de
 *     PrestaShop: en la cesta, en el pago y al crear el pedido).
 *
 * Se puede ejecutar más de una vez.
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

function upgrade_module_3_3_0(Module $module): bool
{
    $db = Db::getInstance();
    $p = _DB_PREFIX_;

    $columnas = [
        'grupo' => 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER excluir_especial',
        'usos_cliente' => 'INT UNSIGNED NOT NULL DEFAULT 0 AFTER grupo',
        'primera_compra' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER usos_cliente',
    ];
    foreach ($columnas as $nombre => $definicion) {
        $existe = (int) $db->getValue(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_NAME = '{$p}kpy_coupon' AND COLUMN_NAME = '" . pSQL($nombre) . "'"
        );
        if (!$existe && !$db->execute("ALTER TABLE {$p}kpy_coupon ADD COLUMN {$nombre} {$definicion}")) {
            return false;
        }
    }

    // Los usos por cliente puestos a mano en la regla (1–99), al campo nuevo. Solo donde aún no hay
    // nada: una segunda pasada no pisa lo que ya se haya cambiado desde el panel.
    if (!$db->execute(
        "UPDATE {$p}kpy_coupon k
         JOIN {$p}cart_rule cr ON cr.id_cart_rule = k.id_cart_rule
         SET k.usos_cliente = cr.quantity_per_user
         WHERE k.tipo = 'cupon' AND k.usos_cliente = 0 AND cr.quantity_per_user BETWEEN 1 AND 99"
    )) {
        return false;
    }

    if (!$module->registerHook('actionValidateCartRule')) {
        return false;
    }
    if (method_exists($module, 'asegurarHooks')) {
        $module->asegurarHooks();
    }

    return true;
}
