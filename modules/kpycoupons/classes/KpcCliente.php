<?php
/**
 * Lo que puede usar cada cliente (3.3.0): el precio VIP de marca de su grupo, el cupón «solo para la
 * primera compra de la marca» y los usos por cliente.
 *
 * Se mira por id de cliente **y por email**: un invitado que repite con el mismo email es el mismo cliente
 * (Rafa, 11/12/2026). Una sola respuesta para todos:
 *   - la cesta (`KpcCarrito::cupones`): no pone lo que no vale y quita lo que ha dejado de valer;
 *   - la ficha (`KpcFicha::promoDeCesta`): no enseña «aplicado» un cupón que la cesta no va a aplicar;
 *   - el botón de la ficha (`controllers/front/aplicar.php`);
 *   - PrestaShop, por `hookActionValidateCartRule`: en la cesta, al escribir el código y al pagar.
 *
 * Solo lee. Los grupos los pone Julián (el alta en el grupo VIP de la marca al comprarla): el módulo no
 * mete a nadie en ningún grupo.
 */
class KpcCliente
{
    /** Precio VIP: sin sesión, invitado o fuera del grupo. */
    public const GRUPO = 'grupo';
    /** Solo para la primera compra de la marca, y ya la compró. */
    public const PRIMERA = 'primera_compra';
    /** Ya lo ha usado las veces que deja la promoción. */
    public const USOS = 'usos';

    /** @var array<string, string> caché de `motivo()` en esta petición */
    private static array $motivos = [];
    /** @var array<int, array|null> caché de `cliente()` */
    private static array $clientes = [];
    /** @var array<int, int[]> caché de `marcas()` */
    private static array $marcas = [];

    /**
     * Por qué este cliente no puede usar esta promoción en esta cesta. Vacío = sí puede.
     *
     * Sin cliente en la cesta (sin sesión y sin email de invitado todavía) no se sabe quién es: un cupón
     * entra, y se vuelve a mirar en el pago en cuanto PrestaShop lo sabe. Un precio VIP, en cambio, no.
     *
     * @param array $cupon la fila de `kpy_coupon`
     * @param int $idCliente el de la cesta (0 = aún no se sabe)
     * @param int $idCesta la cesta: sus propios pedidos no cuentan (una cesta que se parte en varios
     *                     pedidos no puede rechazarse a sí misma a mitad)
     */
    public static function motivo(array $cupon, int $idCliente, int $idCesta = 0): string
    {
        $vip = KpcElegibles::esVip($cupon);
        $primera = !$vip && !empty($cupon['primera_compra']);
        $usos = (int) ($cupon['usos_cliente'] ?? 0);
        if (!$vip && !$primera && $usos <= 0) {
            return '';
        }
        $cliente = $idCliente > 0 ? self::cliente($idCliente) : null;
        if ($cliente === null) {
            return $vip ? self::GRUPO : '';
        }
        $clave = (int) ($cupon['id_kpy_coupon'] ?? 0) . '|' . $idCliente . '|' . $idCesta;
        if (isset(self::$motivos[$clave])) {
            return self::$motivos[$clave];
        }
        $motivo = '';
        if ($vip && ($cliente['invitado'] || !in_array((int) $cupon['grupo'], $cliente['grupos'], true))) {
            $motivo = self::GRUPO;
        } elseif ($primera && self::yaCompro($cupon, $cliente['mismos'], $idCesta)) {
            $motivo = self::PRIMERA;
        } elseif ($usos > 0 && self::usos($cupon, $cliente['mismos'], $idCesta) >= $usos) {
            $motivo = self::USOS;
        }

        return self::$motivos[$clave] = $motivo;
    }

    /**
     * Los grupos de un cliente con cuenta (los de la visita, para enseñar el precio VIP). Un invitado no
     * tiene: el precio VIP es para quien inicia sesión.
     *
     * @return int[]
     */
    public static function grupos(int $idCliente): array
    {
        $cliente = $idCliente > 0 ? self::cliente($idCliente) : null;

        return $cliente === null || $cliente['invitado'] ? [] : $cliente['grupos'];
    }

    /**
     * ¿Hay algún pedido de estos clientes (los del mismo email) con un artículo de la marca de esta
     * promoción? Con o sin cupón. Un pedido en «Error de pago» o cancelado no es una compra.
     *
     * @param int[] $clientes ids de cliente con el mismo email (también el propio)
     */
    public static function yaCompro(array $cupon, array $clientes, int $idCesta = 0): bool
    {
        $marcas = self::marcas((int) ($cupon['id_kpy_coupon'] ?? 0));
        if ($marcas === [] || $clientes === []) {
            return false;
        }
        $p = _DB_PREFIX_;

        return (bool) Db::getInstance()->getValue(
            "SELECT 1 FROM {$p}orders o
             INNER JOIN {$p}order_detail od ON od.id_order = o.id_order
             INNER JOIN {$p}product pr ON pr.id_product = od.product_id
             WHERE o.id_customer IN (" . implode(',', array_map('intval', $clientes)) . ')
               AND o.id_cart <> ' . (int) $idCesta . '
               AND o.current_state NOT IN (' . (int) Configuration::get('PS_OS_ERROR') . ', ' . (int) Configuration::get('PS_OS_CANCELED') . ')
               AND pr.id_manufacturer IN (' . implode(',', $marcas) . ')',
            false
        );
    }

    /**
     * Cuántos pedidos de estos clientes llevan esta promoción: su regla de carrito o, con cupo, sus vales
     * (`kpy_coupon_cupo_pedido`: los vales se borran después del pedido). Como cuenta PrestaShop, un
     * pedido en «Error de pago» no gasta el cupón.
     *
     * @param int[] $clientes ids de cliente con el mismo email (también el propio)
     */
    public static function usos(array $cupon, array $clientes, int $idCesta = 0): int
    {
        $id = (int) ($cupon['id_kpy_coupon'] ?? 0);
        $regla = (int) ($cupon['id_cart_rule'] ?? 0);
        if ($clientes === [] || $id <= 0) {
            return 0;
        }
        $p = _DB_PREFIX_;

        return (int) Db::getInstance()->getValue(
            "SELECT COUNT(*) FROM {$p}orders o
             WHERE o.id_customer IN (" . implode(',', array_map('intval', $clientes)) . ')
               AND o.id_cart <> ' . (int) $idCesta . '
               AND o.current_state <> ' . (int) Configuration::get('PS_OS_ERROR') . '
               AND (' . ($regla > 0 ? "EXISTS (SELECT 1 FROM {$p}order_cart_rule ocr WHERE ocr.id_order = o.id_order AND ocr.deleted = 0 AND ocr.id_cart_rule = {$regla}) OR " : '')
                . "EXISTS (SELECT 1 FROM {$p}kpy_coupon_cupo_pedido cp WHERE cp.id_order = o.id_order AND cp.id_kpy_coupon = {$id}))",
            false
        );
    }

    /**
     * La marca de una promoción: los fabricantes de sus artículos en el reparto y las marcas elegidas en el
     * panel. BIENVENIDO5 es Natural Greatness; un BIENVENIDO con lista, los fabricantes de su lista.
     *
     * @return int[] id_manufacturer
     */
    public static function marcas(int $idPromo): array
    {
        if ($idPromo <= 0) {
            return [];
        }
        if (isset(self::$marcas[$idPromo])) {
            return self::$marcas[$idPromo];
        }
        $p = _DB_PREFIX_;
        $filas = Db::getInstance()->executeS(
            "SELECT DISTINCT pr.id_manufacturer AS m FROM {$p}kpy_coupon_item i
             INNER JOIN {$p}product pr ON pr.id_product = i.id_product
             WHERE i.id_kpy_coupon = {$idPromo} AND pr.id_manufacturer > 0
             UNION
             SELECT s.id_ref AS m FROM {$p}kpy_coupon_scope s
             WHERE s.id_kpy_coupon = {$idPromo} AND s.tipo = 'marca' AND s.id_ref > 0"
        ) ?: [];

        return self::$marcas[$idPromo] = array_values(array_unique(array_map('intval', array_column($filas, 'm'))));
    }

    /** Después de guardar o rehacer (las marcas) y de crear un pedido (las compras y los usos). */
    public static function olvidarCache(): void
    {
        self::$motivos = [];
        self::$clientes = [];
        self::$marcas = [];
    }

    /**
     * El cliente: si es invitado, sus grupos y los ids de cliente con su mismo email (las cuentas de
     * invitado de cada compra y la cuenta de verdad, si la abrió luego).
     *
     * @return array{invitado: bool, grupos: int[], mismos: int[]}|null
     */
    private static function cliente(int $idCliente): ?array
    {
        if (array_key_exists($idCliente, self::$clientes)) {
            return self::$clientes[$idCliente];
        }
        $p = _DB_PREFIX_;
        $fila = Db::getInstance()->getRow("SELECT email, is_guest FROM {$p}customer WHERE id_customer = " . (int) $idCliente, false);
        if (!$fila) {
            return self::$clientes[$idCliente] = null;
        }
        $mismos = [$idCliente];
        $email = trim((string) $fila['email']);
        if ($email !== '') {
            foreach (Db::getInstance()->executeS("SELECT id_customer FROM {$p}customer WHERE email = '" . pSQL($email) . "'") ?: [] as $f) {
                $mismos[] = (int) $f['id_customer'];
            }
        }

        return self::$clientes[$idCliente] = [
            'invitado' => (bool) $fila['is_guest'],
            'grupos' => array_values(array_map('intval', Customer::getGroupsStatic($idCliente))),
            'mismos' => array_values(array_unique($mismos)),
        ];
    }
}
