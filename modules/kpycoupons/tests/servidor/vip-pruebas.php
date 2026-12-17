<?php
/**
 * Pruebas del precio VIP de marca, los usos por cliente, «solo para la primera compra de la marca» y los
 * pagos sin «Error de pago» (kpycoupons 3.3.0, 12/2026), en la tienda de pruebas. Son los 9 casos del
 * encargo de kompy-promociones (`campanas/2026-vip-marcas/encargo-kpycoupons-para-web.md`), con Natural
 * Greatness (fabricante 173): páginas de verdad por HTTP (visitantes con sus cookies, llegando de Google con
 * `gclid`, iniciando sesión en «Iniciar sesión» o en el pago) y pedidos de verdad por transferencia, creados
 * como los crea la notificación del banco: `validateOrder` desde la consola, sin cookie ni sesión.
 * Desde /var/www/html/kompy, dentro del contenedor:
 *   cat vip-pruebas.php | docker exec -i -u www-data -w /var/www/html/kompy php85 php
 *
 * Crea su grupo («TEST VIP Natural Greatness»), sus clientes (…@kompy.test), sus promociones (TEST-VIP-…)
 * y sus pedidos, y al terminar lo borra todo, pase lo que pase: los pedidos con sus filas, las cestas, los
 * clientes y el grupo, y deja el stock de los artículos usados como estaba. Mientras dura, los emails de la
 * tienda van apagados y las demás promociones también (como en las otras pruebas de servidor).
 *
 * Qué hace de Julián: meter a un cliente en el grupo VIP (aquí, a mano, con `addGroups`).
 * Qué no se puede probar aquí: el pago con tarjeta de verdad (la pasarela); se crea el pedido como lo crea su
 * notificación, que es lo que importa: sin sesión y con el importe que el banco ya cobró.
 */
require_once 'autoload.php';
(new Symfony\Component\Dotenv\Dotenv())->usePutenv(false)->loadEnv(getcwd() . '/.env');
require 'config/config.inc.php';
$kernel = new FrontKernel('dev', false);
$kernel->boot();

$ctx = Context::getContext();
Shop::setContext(Shop::CONTEXT_SHOP, 1);
$ctx->shop = new Shop(1);
$ctx->language = new Language(1);
$ctx->currency = new Currency(1);
$ctx->country = new Country(6);
$ctx->customer = new Customer();
$ctx->link = new Link();
$ctx->cookie = new Cookie('kpyvip');
$ctx->currentLocale = $kernel->getContainer()->get('prestashop.core.localization.locale.repository')->getLocale($ctx->language->getLocale());
$modulo = Module::getInstanceByName('kpycoupons');

// Natural Greatness: la lata de gato (sin promo) y la lata de perro (con el Special Price de prueba).
const NG = 173; const WOODLAND = 174; const FARM = 175;
const P1 = 7151; const P1A = 90482;
const P2 = 7129; const P2A = 90444;
// Otra marca (Boske 12 kg) con su cupón de Google; Natural Woodland (sin stock en pruebas: se le dan 3 mientras dura).
const OTRA = 8299; const OTRA_A = 92467;
const W = 13101; const WA = 102568;
const DIRECCION_MODELO = 69508; const TRANSPORTISTA = 4;
const CODIGOS = ['TEST-VIP-BV5', 'TEST-VIP-NG', 'TEST-VIP-OTRA', 'TEST-VIP-SP'];
const BASE = 'http://host.docker.internal';
const HOST = 'kompy.local';
const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/143.0 Safari/537.36';
const CLAVE = 'Prueba-Vip-2026!';

$fallos = 0;
function igual(string $que, $esperado, $real): void
{
    global $fallos;
    if ($esperado === $real) {
        echo "  ok  $que\n";
        return;
    }
    ++$fallos;
    echo "  MAL $que\n      esperado: " . json_encode($esperado, JSON_UNESCAPED_UNICODE) . "\n      real:     " . json_encode($real, JSON_UNESCAPED_UNICODE) . "\n";
}
function cerca(string $que, float $esperado, float $real, float $margen = 0.011): void
{
    global $fallos;
    if (abs($esperado - $real) <= $margen) {
        echo "  ok  $que (" . number_format($real, 2) . ")\n";
        return;
    }
    ++$fallos;
    echo "  MAL $que\n      esperado: $esperado\n      real:     $real\n";
}
function precio(int $id, int $ipa): float
{
    return Tools::ps_round((float) Product::getPriceStatic($id, true, $ipa, 6), 2);
}
function db(): Db
{
    return Db::getInstance();
}

// ------------------------------------------------------------------ HTTP, como el navegador
function visitante(string $nombre): array
{
    $jar = sys_get_temp_dir() . '/kpc-vip-' . $nombre . '-' . getmypid() . '.txt';
    @unlink($jar);
    return ['jar' => $jar, 'nombre' => $nombre];
}
function http(array $v, string $ruta, ?array $post = null): array
{
    $ch = curl_init(BASE . $ruta);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => ['Host: ' . HOST, 'Accept: text/html,*/*', 'Accept-Language: es-ES,es'],
        CURLOPT_USERAGENT => UA, CURLOPT_COOKIEJAR => $v['jar'], CURLOPT_COOKIEFILE => $v['jar'],
    ]);
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $r = (string) curl_exec($ch);
    $codigo = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $tam = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $cabeceras = substr($r, 0, $tam);
    return ['codigo' => $codigo, 'cabeceras' => $cabeceras, 'cuerpo' => substr($r, $tam),
        'destino' => preg_match('/^Location:\s*(\S+)/mi', $cabeceras, $m) ? ruta($m[1]) : ''];
}
function ruta(string $url): string
{
    $p = parse_url($url);
    return ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
}
function conParametro(string $ruta, string $parametro): string
{
    return $ruta . (strpos($ruta, '?') === false ? '?' : '&') . $parametro;
}
function ficha(int $id): string
{
    global $ctx;
    return ruta($ctx->link->getProductLink($id));
}
$cestaRuta = ruta($ctx->link->getPageLink('cart'));
$pedidoRuta = ruta($ctx->link->getPageLink('order'));
$entrarRuta = ruta($ctx->link->getPageLink('authentication'));
$cuentaRuta = ruta($ctx->link->getPageLink('my-account'));
$aplicarRuta = ruta($ctx->link->getModuleLink('kpycoupons', 'aplicar'));

function token(string $html): string
{
    return preg_match('/name="token" value="([a-f0-9]+)"/', $html, $m) ? $m[1] : '';
}
function grupoDe(int $ipa): array
{
    $f = db()->getRow('SELECT a.id_attribute_group, pac.id_attribute FROM ' . _DB_PREFIX_ . 'product_attribute_combination pac
        INNER JOIN ' . _DB_PREFIX_ . 'attribute a ON a.id_attribute = pac.id_attribute WHERE pac.id_product_attribute = ' . $ipa);
    return $f ? [(int) $f['id_attribute_group'] => (int) $f['id_attribute']] : [];
}
/** El bloque de la ficha: título, subtítulo, clases y botón del cupón (si sale). */
function bloque(string $html): array
{
    return [
        'titulo' => preg_match('/kpc-cupon__titulo">([^<]+)/', $html, $m) ? trim(html_entity_decode($m[1])) : '',
        'sub' => preg_match('/kpc-cupon__sub">([^<]+)/', $html, $m) ? trim(html_entity_decode($m[1])) : '',
        'clases' => preg_match('/class="kpc-cupon([^"]*)"/', $html, $m) ? trim($m[1]) : '',
        'accion' => preg_match('/<button[^>]*data-kpc-accion="([^"]+)"/', $html, $m) ? $m[1] : '',
    ];
}
function flags(string $html): array
{
    if (!preg_match('/<ul class="product-flags js-product-flags">(.*?)<\/ul>/s', $html, $m)) {
        return [];
    }
    preg_match_all('/<li class="badge ([^"]*)"[^>]*>(.*?)<\/li>/s', $m[1], $mm, PREG_SET_ORDER);
    return array_map(static fn ($f) => trim(html_entity_decode(strip_tags($f[2]))), $mm);
}
/** Añadir desde la ficha, como el formulario del tema (ajax). */
function anadir(array $v, string $tok, int $id, int $ipa, int $qty = 1): array
{
    global $cestaRuta;
    $r = http($v, $cestaRuta, ['ajax' => 1, 'add' => 1, 'action' => 'update', 'id_product' => $id, 'id_product_attribute' => $ipa, 'qty' => $qty, 'token' => $tok, 'group' => grupoDe($ipa)]);
    return cestaDe($r['cuerpo']);
}
/** «¿Tienes un cupón?»: el tema manda `addDiscount` por ajax con `action=update`. */
function escribirCodigo(array $v, string $tok, string $codigo): array
{
    global $cestaRuta;
    return cestaDe(http($v, $cestaRuta, ['ajax' => 1, 'action' => 'update', 'addDiscount' => 1, 'discount_name' => $codigo, 'token' => $tok])['cuerpo']);
}
/** Los vales de la cesta que devuelve PrestaShop (código => importe) y sus errores. */
function cestaDe(string $json): array
{
    $j = json_decode($json, true);
    if (!is_array($j)) {
        return ['ok' => false, 'vales' => [], 'errores' => [substr(strip_tags($json), 0, 300)]];
    }
    $vales = [];
    foreach ((array) ($j['cart']['vouchers']['added'] ?? []) as $vale) {
        $vales[(string) ($vale['code'] ?? '')] = abs((float) str_replace(',', '.', (string) preg_replace('/[^\d,.-]/', '', (string) ($vale['reduction_formatted'] ?? '0'))));
    }
    ksort($vales);
    $errores = array_values(array_filter(array_map('strval', (array) ($j['errors'] ?? []))));
    return ['ok' => $errores === [], 'vales' => $vales, 'errores' => $errores];
}
/** La página de la cesta: los nombres de los vales (lo que ve el cliente), los datos del módulo y los avisos. */
function paginaCesta(array $v): array
{
    global $cestaRuta;
    $html = http($v, conParametro($cestaRuta, 'action=show'))['cuerpo'];
    preg_match_all('/cart-voucher__name[^>]*>([^<]+)/', $html, $mm);
    $datos = preg_match('/<script type="application\/json" data-kpc-datos>(.*?)<\/script>/s', $html, $d) ? json_decode(html_entity_decode($d[1]), true) : null;
    // Las líneas del resumen (Special Price, avisos), en el HTML de `carrito.tpl`: [clase, texto].
    preg_match_all('/<p class="kpc-linea kpc-linea--([a-z]+)"[^>]*>.*?<span class="kpc-linea__texto">(.*?)<\/span>/s', $html, $ll, PREG_SET_ORDER);
    $lineas = array_map(static fn ($x) => ['clase' => $x[1], 'texto' => trim(html_entity_decode(strip_tags($x[2]), ENT_QUOTES))], $ll);
    return ['vales' => array_map(static fn ($x) => trim(html_entity_decode($x)), $mm[1]), 'datos' => is_array($datos) ? $datos : [], 'lineas' => $lineas, 'html' => $html];
}
function entrar(array $v, string $email, string $desde = ''): array
{
    global $entrarRuta, $pedidoRuta;
    // Cada visita, con su cesta: al iniciar sesión con la cesta vacía, PrestaShop recupera la última cesta sin
    // pedido del cliente (la de un caso anterior). Fuera las suyas sin pedido.
    $idCliente = (int) Customer::customerExists($email, true);
    foreach (db()->executeS('SELECT id_cart FROM ' . _DB_PREFIX_ . 'cart WHERE id_customer = ' . $idCliente) ?: [] as $f) {
        $c = new Cart((int) $f['id_cart']);
        if ($idCliente > 0 && Validate::isLoadedObject($c) && !$c->orderExists()) {
            $c->delete();
        }
    }
    $r = http($v, $desde === 'pedido' ? $pedidoRuta : $entrarRuta, ['back' => '', 'submitLogin' => 1, 'email' => $email, 'password' => CLAVE]);
    // Tras iniciar sesión, la tienda redirige: se sigue la redirección como el navegador.
    $siguiente = $r['destino'] !== '' ? http($v, $r['destino']) : null;
    return ['primera' => $r, 'siguiente' => $siguiente, 'html' => $r['cuerpo'] . ($siguiente['cuerpo'] ?? '')];
}
function conSesion(array $v): bool
{
    global $cuentaRuta;
    return http($v, $cuentaRuta)['codigo'] === 200;
}

// ------------------------------------------------------------------ la base de datos
function reglasEnBd(int $idCart): array
{
    $salida = array_column(db()->executeS('SELECT cr.code FROM ' . _DB_PREFIX_ . 'cart_cart_rule ccr INNER JOIN ' . _DB_PREFIX_ . 'cart_rule cr ON cr.id_cart_rule = ccr.id_cart_rule WHERE ccr.id_cart = ' . $idCart) ?: [], 'code');
    sort($salida);
    return $salida;
}
function ultimaCesta(int $idCliente, int $desde): int
{
    return (int) db()->getValue('SELECT id_cart FROM ' . _DB_PREFIX_ . 'cart WHERE id_cart > ' . $desde . ' AND id_customer = ' . $idCliente . ' ORDER BY date_upd DESC, id_cart DESC');
}
function reglaDe(string $codigo): int
{
    return (int) db()->getValue("SELECT id_cart_rule FROM " . _DB_PREFIX_ . "kpy_coupon WHERE codigo = '" . pSQL($codigo) . "'");
}
function usosDeRegla(string $codigo): int
{
    return (int) db()->getValue('SELECT quantity_per_user FROM ' . _DB_PREFIX_ . 'cart_rule WHERE id_cart_rule = ' . reglaDe($codigo));
}

// ------------------------------------------------------------------ clientes, cestas y pedidos (PHP)
$clientes = [];
function cliente(string $nombre): array
{
    global $clientes;
    $c = new Customer();
    $c->firstname = 'Prueba';
    $c->lastname = 'Vip ' . $nombre;
    $c->email = 'test-vip-' . mb_strtolower($nombre) . '-' . getmypid() . '@kompy.test';
    $c->passwd = (new PrestaShop\PrestaShop\Core\Crypto\Hashing())->hash(CLAVE);
    $c->id_default_group = (int) Configuration::get('PS_CUSTOMER_GROUP');
    $c->active = 1;
    $c->is_guest = 0;
    $c->newsletter = 0;
    $c->optin = 0;
    $c->id_shop = 1;
    $c->id_lang = 1;
    if (!$c->add()) {
        throw new RuntimeException('no se ha podido crear el cliente ' . $nombre);
    }
    $c->updateGroup([(int) Configuration::get('PS_CUSTOMER_GROUP')]);
    $clientes[] = (int) $c->id;
    $m = new Address(DIRECCION_MODELO);
    $a = new Address();
    foreach (['id_country', 'id_state', 'address1', 'address2', 'postcode', 'city', 'phone', 'phone_mobile', 'dni', 'company', 'vat_number'] as $k) {
        $a->{$k} = $m->{$k};
    }
    $a->id_customer = (int) $c->id;
    $a->firstname = $c->firstname;
    $a->lastname = $c->lastname;
    $a->alias = 'Prueba VIP';
    if (!$a->add()) {
        throw new RuntimeException('no se ha podido crear la dirección de ' . $nombre);
    }
    return ['c' => new Customer((int) $c->id), 'dir' => (int) $a->id, 'email' => $c->email];
}
function alGrupo(array $cl, int $idGrupo): void
{
    $cl['c']->addGroups([$idGrupo]);
    Customer::resetStaticCache();
    KpcCliente::olvidarCache();
}
/** Una cesta del cliente hecha en PHP (como la de un pedido anterior), con sus artículos. */
function cestaPhp(array $cl, array $articulos): Cart
{
    global $ctx;
    $cart = new Cart();
    $cart->id_customer = (int) $cl['c']->id;
    $cart->id_address_delivery = $cl['dir'];
    $cart->id_address_invoice = $cl['dir'];
    $cart->id_lang = 1;
    $cart->id_currency = 1;
    $cart->id_shop = 1;
    $cart->id_shop_group = 1;
    $cart->id_carrier = TRANSPORTISTA;
    $cart->secure_key = $cl['c']->secure_key;
    $cart->add();
    $ctx->cart = $cart;
    $ctx->customer = $cl['c'];
    foreach ($articulos as [$id, $ipa]) {
        $cart->updateQty(1, $id, $ipa);
    }
    return new Cart((int) $cart->id);
}
/**
 * Lo que pasa cuando la tienda sabe quién es el cliente de una cesta (al escribir el email en el pago o al
 * iniciar sesión): la cesta pasa a ser suya y PrestaShop la guarda (`actionCartSave`, el repaso del módulo).
 * Y su dirección y su transporte, para poder pagar.
 */
function deCliente(int $idCart, array $cl): Cart
{
    global $ctx;
    $cart = new Cart($idCart);
    $ctx->cart = $cart;
    $ctx->customer = $cl['c'];
    $cart->id_customer = (int) $cl['c']->id;
    $cart->secure_key = $cl['c']->secure_key;
    $cart->id_address_delivery = $cl['dir'];
    $cart->id_address_invoice = $cl['dir'];
    $cart->id_carrier = TRANSPORTISTA;
    $cart->update();
    $cart->setNoMultishipping();
    $cart->setDeliveryOption([$cl['dir'] => TRANSPORTISTA . ',']);
    $cart->update();
    return new Cart($idCart);
}
/**
 * El pago, como la notificación del banco: `validateOrder` sin cookie ni sesión, con el importe que el
 * cliente vio (y el banco cobró). Devuelve los pedidos de la cesta (uno por paquete) y el importe.
 */
function pagar(Cart $cart): array
{
    global $ctx, $modulo;
    $cart = new Cart((int) $cart->id);
    $ctx->cart = $cart;
    $ctx->customer = new Customer((int) $cart->id_customer); // sin sesión: `isLogged()` es falso
    $ctx->cookie = new Cookie('kpyvip-banco');
    $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
    $pago = Module::getInstanceByName('ps_wirepayment');
    $error = '';
    try {
        $pago->validateOrder((int) $cart->id, (int) Configuration::get('PS_OS_BANKWIRE'), $total, $pago->displayName, null, [], 1, false, $cart->secure_key);
    } catch (Throwable $e) {
        $error = get_class($e) . ': ' . $e->getMessage();
    }
    $ids = array_map('intval', array_column(db()->executeS('SELECT id_order FROM ' . _DB_PREFIX_ . 'orders WHERE id_cart = ' . (int) $cart->id . ' ORDER BY id_order') ?: [], 'id_order'));
    return ['ids' => $ids, 'total' => round($total, 2), 'error' => $error];
}
/** Lo que interesa de un pedido: estado, vales (nombre => importe) y lo pagado. */
function pedido(int $idOrder): array
{
    $o = new Order($idOrder);
    $vales = [];
    foreach (db()->executeS('SELECT name, value FROM ' . _DB_PREFIX_ . 'order_cart_rule WHERE id_order = ' . $idOrder . ' ORDER BY name') ?: [] as $f) {
        $vales[(string) $f['name']] = round((float) $f['value'], 2);
    }
    // `total` es lo que el pedido dice que se cobra; con transferencia, `total_paid_real` es 0 hasta que llega.
    return ['estado' => (int) $o->current_state, 'vales' => $vales, 'total' => round((float) $o->total_paid_tax_incl, 2)];
}
function sincronizar(Cart $cart): void
{
    global $modulo, $ctx;
    $ctx->cart = $cart;
    $modulo->sincronizarCesta($cart);
}

// ------------------------------------------------------------------ promociones
function promo(array $campos, array $ambitos): KpcCupon
{
    $c = new KpcCupon();
    $base = [
        'porcentaje' => 0, 'activo' => 1, 'fecha_desde' => date('Y-m-d H:i:00', time() - 300), 'fecha_hasta' => date('Y-m-d 23:59:59', strtotime('+7 days')),
        'en_ficha' => 1, 'excluir_especial' => 1, 'incluir_packs' => 0, 'packs' => '1', 'sin_outlet' => 1, 'en_merchant' => 1, 'cupo_ficha' => 0,
    ];
    foreach ($campos + $base as $k => $v) {
        $c->{$k} = $v;
    }
    $c->id_shop = 1;
    if (!$c->add()) {
        throw new RuntimeException('no se ha podido crear la promoción ' . $campos['codigo']);
    }
    $c->guardarAmbitos($ambitos);
    rehacer();
    return new KpcCupon((int) $c->id);
}
function limpiarPromos(): void
{
    foreach (db()->executeS("SELECT id_kpy_coupon FROM " . _DB_PREFIX_ . "kpy_coupon WHERE codigo IN ('" . implode("','", CODIGOS) . "')") ?: [] as $f) {
        $c = new KpcCupon((int) $f['id_kpy_coupon']);
        if (Validate::isLoadedObject($c)) {
            $c->delete();
        }
    }
}
function rehacer(): void
{
    KpcCupon::olvidarCache();
    KpcReparto::rehacer(1);
    KpcCupon::olvidarCache();
    KpcFicha::olvidar();
    KpcFlags::olvidarCache();
    KpcCupo::olvidarCache();
    KpcCliente::olvidarCache();
}

// ================================================================== preparación
echo "Preparación\n";
$p = _DB_PREFIX_;
$maxCart = (int) db()->getValue("SELECT MAX(id_cart) FROM {$p}cart");
$maxOrder = (int) db()->getValue("SELECT MAX(id_order) FROM {$p}orders");
$correo = (string) Configuration::get('PS_MAIL_METHOD');
Configuration::updateValue('PS_MAIL_METHOD', 3);
$stockAntes = db()->executeS("SELECT * FROM {$p}stock_available WHERE id_product IN (" . implode(',', [P1, P2, OTRA, W]) . ')') ?: [];
limpiarPromos();
// Reglas sueltas con los códigos de prueba (de una vuelta anterior que no acabó): PrestaShop busca un código
// por la primera regla que lo tiene, y daría con la vieja.
foreach (db()->executeS("SELECT id_cart_rule FROM {$p}cart_rule WHERE code IN ('" . implode("','", CODIGOS) . "')") ?: [] as $f) {
    (new CartRule((int) $f['id_cart_rule']))->delete();
}
$apagadas =array_map('intval', array_column(db()->executeS("SELECT id_kpy_coupon FROM {$p}kpy_coupon WHERE activo = 1") ?: [], 'id_kpy_coupon'));
if ($apagadas !== []) {
    db()->execute("UPDATE {$p}kpy_coupon SET activo = 0 WHERE id_kpy_coupon IN (" . implode(',', $apagadas) . ')');
    echo '  apagadas mientras tanto: ' . implode(', ', $apagadas) . "\n";
}
$grupo = new Group();
foreach (Language::getIDs(false) as $idIdioma) {
    $grupo->name[$idIdioma] = 'TEST VIP Natural Greatness';
}
$grupo->reduction = 0;
$grupo->price_display_method = 0;
$grupo->show_prices = 1;
if (!$grupo->add()) {
    throw new RuntimeException('no se ha podido crear el grupo de prueba');
}
$G = (int) $grupo->id;
echo "  grupo de prueba #{$G}; correo de la tienda apagado (PS_MAIL_METHOD 3, estaba {$correo})\n";

register_shutdown_function(static function () use ($apagadas, $maxCart, $maxOrder, $correo, $stockAntes, $G): void {
    global $clientes;
    $p = _DB_PREFIX_;
    $db = Db::getInstance();
    echo "\nLimpieza\n";
    // Cada paso por su cuenta: si uno falla, los demás se hacen igual (y el correo, lo primero).
    $paso = static function (string $que, callable $hacer): void {
        try {
            echo '  ' . $que . ': ' . $hacer() . "\n";
        } catch (Throwable $e) {
            echo '  ' . $que . ': ERROR ' . get_class($e) . ' ' . strtok($e->getMessage(), "\n") . "\n";
        }
    };
    $paso('correo de la tienda', static function () use ($correo) {
        Configuration::updateValue('PS_MAIL_METHOD', $correo);
        return 'como estaba (' . Configuration::get('PS_MAIL_METHOD') . ')';
    });
    // Los pedidos de prueba, con todas sus filas (cualquier tabla con id_order) y sus pagos.
    $paso('pedidos de prueba', static function () use ($db, $p, $maxOrder, $clientes) {
        $pedidos = $clientes === [] ? [] : array_map('intval', array_column($db->executeS("SELECT id_order FROM {$p}orders WHERE id_order > {$maxOrder} AND id_customer IN (" . implode(',', $clientes) . ')') ?: [], 'id_order'));
        if ($pedidos === []) {
            return 'ninguno';
        }
        $lista = implode(',', $pedidos);
        $referencias = array_column($db->executeS("SELECT reference FROM {$p}orders WHERE id_order IN ({$lista})") ?: [], 'reference');
        if ($referencias !== []) {
            $db->execute("DELETE FROM {$p}order_payment WHERE order_reference IN ('" . implode("','", array_map('pSQL', $referencias)) . "')");
        }
        $db->execute("DELETE odt FROM {$p}order_detail_tax odt INNER JOIN {$p}order_detail od ON od.id_order_detail = odt.id_order_detail WHERE od.id_order IN ({$lista})");
        $tablas = array_column($db->executeS("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'id_order' AND TABLE_NAME LIKE '" . pSQL(str_replace('_', '\\_', $p)) . "%'") ?: [], 'TABLE_NAME');
        foreach ($tablas as $t) {
            $db->execute("DELETE FROM `{$t}` WHERE id_order IN ({$lista})");
        }
        return count($pedidos) . ' borrados (' . $lista . ')';
    });
    // Las cestas: las de los clientes de prueba y las de visitantes de estas pruebas.
    $paso('cestas', static function () use ($db, $p, $maxCart, $clientes) {
        $cestas = array_map('intval', array_column($db->executeS("SELECT id_cart FROM {$p}cart WHERE id_cart > {$maxCart} AND (id_customer = 0" . ($clientes ? ' OR id_customer IN (' . implode(',', $clientes) . ')' : '') . ')') ?: [], 'id_cart'));
        $n = 0;
        foreach ($cestas as $idCart) {
            $c = new Cart($idCart);
            if (Validate::isLoadedObject($c) && !$c->orderExists() && $c->delete()) {
                ++$n;
            }
        }
        return $n . ' borradas';
    });
    // Los clientes, con sus direcciones (las borra `Customer::delete`).
    $paso('clientes de prueba', static function () use ($clientes) {
        $n = 0;
        foreach ($clientes as $idCliente) {
            $c = new Customer($idCliente);
            if (Validate::isLoadedObject($c) && $c->delete()) {
                ++$n;
            }
        }
        return $n . ' de ' . count($clientes) . ' borrados';
    });
    $paso('promociones de prueba', static function () use ($db, $p) {
        limpiarPromos();
        // Una regla por promoción: si queda alguna con los códigos de prueba, el reparto hizo copias (es un fallo).
        $sueltas = $db->executeS("SELECT id_cart_rule FROM {$p}cart_rule WHERE code IN ('" . implode("','", CODIGOS) . "')") ?: [];
        foreach ($sueltas as $f) {
            (new CartRule((int) $f['id_cart_rule']))->delete();
        }
        return 'borradas (con sus reglas)' . ($sueltas ? '; OJO: ' . count($sueltas) . ' reglas sueltas con los mismos códigos, borradas' : '');
    });
    $paso('grupo de prueba', static function () use ($G) {
        $g = new Group($G);
        return Validate::isLoadedObject($g) && $g->delete() ? "#{$G} borrado" : "#{$G} no estaba";
    });
    $paso('promociones apagadas mientras tanto', static function () use ($db, $p, $apagadas) {
        if ($apagadas !== []) {
            $db->execute("UPDATE {$p}kpy_coupon SET activo = 1 WHERE id_kpy_coupon IN (" . implode(',', $apagadas) . ')');
        }
        KpcCupon::olvidarCache();
        KpcReparto::rehacer(1);
        KpcLimpieza::barrer();
        return 'encendidas otra vez: ' . (implode(', ', $apagadas) ?: 'ninguna');
    });
    $paso('stock', static function () use ($db, $stockAntes) {
        foreach ($stockAntes as $f) {
            $db->update('stock_available', ['quantity' => (int) $f['quantity'], 'physical_quantity' => (int) $f['physical_quantity'], 'reserved_quantity' => (int) $f['reserved_quantity']], 'id_stock_available = ' . (int) $f['id_stock_available']);
        }
        return 'como estaba (' . count($stockAntes) . ' filas)';
    });
});

// Una cesta vacía de visitante para los precios (PrestaShop la pide fuera del back office; se borra al final).
$ctx->cart = new Cart();
$ctx->cart->id_lang = 1;
$ctx->cart->id_currency = 1;
$ctx->cart->id_shop = 1;
$ctx->cart->id_shop_group = 1;
$ctx->cart->add();
$cestaPrecios = (int) $ctx->cart->id;
function ultimaCestaVisitante(): int
{
    global $maxCart, $cestaPrecios;
    return (int) db()->getValue("SELECT id_cart FROM " . _DB_PREFIX_ . "cart WHERE id_cart > {$maxCart} AND id_cart <> {$cestaPrecios} AND id_customer = 0 ORDER BY date_upd DESC, id_cart DESC");
}

// Natural Woodland sin stock en pruebas: 3 unidades mientras dura (vuelve a 0 en la limpieza).
StockAvailable::setQuantity(W, WA, 3);

// Las promociones, como las dejaría promociones en el panel:
//  - BV: el BIENVENIDO de la marca: solo quien llega de Google, ya puesto, un uso, solo la primera compra;
//  - VIP: el precio VIP de la marca, para su grupo (lo que fuerza el panel: privado, sin Merchant, Special Price fuera);
//  - OTRA: el cupón de otra marca (Boske), también de Google;
//  - SP: un Special Price de prueba en un formato de Natural Greatness.
$bv = promo(['codigo' => 'TEST-VIP-BV5', 'nombre' => 'Prueba BIENVENIDO Natural Greatness', 'tipo' => 'cupon', 'porcentaje' => 5,
    'ver_canal' => 'shopping', 'auto_canal' => 'shopping', 'auto_web' => 0, 'usos_cliente' => 1, 'primera_compra' => 1], [['tipo' => 'marca', 'id' => NG]]);
$sp = promo(['codigo' => 'TEST-VIP-SP', 'nombre' => 'Prueba Special Price Natural Greatness', 'tipo' => 'special_price', 'modo_precio' => 'pct', 'porcentaje' => 10],
    [['tipo' => 'combinacion', 'id' => P2A]]);
$vip = promo(['codigo' => 'TEST-VIP-NG', 'nombre' => 'Prueba VIP Natural Greatness −5 %', 'tipo' => 'cupon', 'porcentaje' => 5, 'grupo' => $G,
    'auto_web' => 0, 'auto_canal' => '', 'ver_canal' => '', 'en_ficha' => 0, 'en_merchant' => 0, 'excluir_especial' => 1, 'fecha_hasta' => '2027-12-31 23:59:59'],
    [['tipo' => 'marca', 'id' => NG]]);
$otra = promo(['codigo' => 'TEST-VIP-OTRA', 'nombre' => 'Prueba cupón Boske', 'tipo' => 'cupon', 'porcentaje' => 7,
    'ver_canal' => 'shopping', 'auto_canal' => 'shopping', 'auto_web' => 0], [['tipo' => 'combinacion', 'id' => OTRA_A]]);
$pP1 = precio(P1, P1A);
$pP2 = precio(P2, P2A);
$pOtra = precio(OTRA, OTRA_A);
echo "  precios: lata gato {$pP1} €, lata perro con Special Price {$pP2} €, Boske 12 kg {$pOtra} €\n";

$c1 = cliente('Uno');     // nuevo: primera compra con el BIENVENIDO; luego VIP
$c3 = cliente('Tres');    // compró Natural Greatness sin cupón; en el grupo
$c4 = cliente('Cuatro');  // compró Natural Greatness sin cupón; fuera del grupo (Julián aún no lo ha metido)
$c5 = cliente('Cinco');   // el del cupón de un uso ya usado
echo '  clientes de prueba: ' . implode(', ', array_map(static fn ($c) => '#' . (int) $c['c']->id, [$c1, $c3, $c4, $c5])) . "\n";

echo "\n0. Las reglas que hace el panel\n";
$rVip = new CartRule(reglaDe('TEST-VIP-NG'));
igual('la regla del VIP: con grupo, solo el de prueba, sin límite de usos, el nombre con «-»',
    [1, [$G], 100, 'Prueba VIP Natural Greatness -5 %'],
    [(int) $rVip->group_restriction, array_map('intval', array_column(db()->executeS("SELECT id_group FROM {$p}cart_rule_group WHERE id_cart_rule = " . (int) $rVip->id) ?: [], 'id_group')),
        (int) $rVip->quantity_per_user, (string) $rVip->name[1]]);
igual('la regla del BIENVENIDO: un uso por cliente, sin grupo', [1, 0], [usosDeRegla('TEST-VIP-BV5'), (int) (new CartRule(reglaDe('TEST-VIP-BV5')))->group_restriction]);
$itemsVip = db()->executeS("SELECT i.clave, p.id_manufacturer FROM {$p}kpy_coupon_item i INNER JOIN {$p}product p ON p.id_product = i.id_product WHERE i.id_kpy_coupon = " . (int) $vip->id) ?: [];
$itemsBv = array_map('intval', array_column(db()->executeS("SELECT clave FROM {$p}kpy_coupon_item WHERE id_kpy_coupon = " . (int) $bv->id) ?: [], 'clave'));
$clavesVip = array_map('intval', array_column($itemsVip, 'clave'));
igual('el VIP y el BIENVENIDO comparten los formatos de la marca (el reparto no se los quita el uno al otro)', [true, true, true],
    [count($clavesVip) > 0, in_array(P1A, $clavesVip, true), in_array(P1A, $itemsBv, true)]);
igual('caso 7: el VIP no lleva nada de Natural Woodland ni de Farm Nature, ni el formato con Special Price', [[], false],
    [array_values(array_unique(array_filter(array_map('intval', array_column($itemsVip, 'id_manufacturer')), static fn ($m) => $m !== NG))), in_array(P2A, $clavesVip, true)]);
igual('KpcReparto::comparten: el BIENVENIDO comparte con el VIP', true, in_array((int) $bv->id, KpcReparto::comparten((int) $vip->id), true));

echo "\n   Merchant y la landing: el VIP es privado\n";
$promosMerchant = KpcMerchant::fichero('promociones', 1);
igual('el fichero de promociones de Merchant lleva el BIENVENIDO y no el VIP', [true, false], [strpos($promosMerchant, 'TEST-VIP-BV5') !== false, strpos($promosMerchant, 'TEST-VIP-NG') !== false]);
$etiquetasMerchant = KpcMerchant::fichero('etiquetas', 1);
igual('ni las etiquetas de Merchant (ni su nombre)', false, strpos($etiquetasMerchant, 'Prueba VIP') !== false);

// ================================================================== historia: compras anteriores sin cupón
echo "\nHistoria: Tres y Cuatro compraron Natural Greatness sin cupón (pedidos por transferencia)\n";
foreach (['Tres' => $c3, 'Cuatro' => $c4] as $nombre => $cl) {
    $cart = cestaPhp($cl, [[P1, P1A]]);
    sincronizar($cart);
    $r = pagar($cart);
    $o = $r['ids'] ? pedido($r['ids'][0]) : null;
    igual("$nombre: pedido creado, sin vales, en «transferencia»", [1, [], (int) Configuration::get('PS_OS_BANKWIRE'), ''],
        [count($r['ids']), $o['vales'] ?? null, $o['estado'] ?? 0, $r['error']]);
}
alGrupo($c3, $G); // Julián mete en el grupo a Tres (segunda compra); a Cuatro aún no.

// ================================================================== caso 1
echo "\n1. Cliente nuevo, llega de Google, Natural Greatness en la cesta: BIENVENIDO −5 %; el pedido se crea bien\n";
$v = visitante('uno');
$html = http($v, conParametro(ficha(P1), 'gclid=TEST-VIP-1'))['cuerpo'];
$b = bloque($html);
igual('ficha: el bloque del BIENVENIDO, ya aplicado; nada del VIP', [true, false, false],
    [str_contains($html, 'TEST-VIP-BV5'), str_contains($html, 'TEST-VIP-NG'), str_contains($html, 'precio VIP')]);
$tok = token($html);
$cesta = anadir($v, $tok, P1, P1A);
igual('la cesta lleva solo el BIENVENIDO', ['TEST-VIP-BV5'], array_keys($cesta['vales']));
cerca('−5 % de la lata', round($pP1 * 0.05, 2), (float) ($cesta['vales']['TEST-VIP-BV5'] ?? 0));
$idCart1 = ultimaCestaVisitante();
// Se hace cliente en el pago (el formulario de la tienda lleva captcha: aquí, por PHP) y paga.
$cart = deCliente($idCart1, $c1);
igual('ya con cliente (nuevo), el BIENVENIDO sigue', ['TEST-VIP-BV5'], reglasEnBd($idCart1));
$r = pagar($cart);
$o = $r['ids'] ? pedido($r['ids'][0]) : null;
igual('pedido creado, en «transferencia», con el BIENVENIDO', [1, (int) Configuration::get('PS_OS_BANKWIRE'), ['Prueba BIENVENIDO Natural Greatness' => round($pP1 * 0.05, 2)], ''],
    [count($r['ids']), $o['estado'] ?? 0, $o['vales'] ?? null, $r['error']]);
cerca('lo pagado cuadra con lo que vio', $r['total'], (float) ($o['total'] ?? 0));
igual('el BIENVENIDO ya no le vale (primera compra hecha y su único uso gastado)', 'primera_compra', KpcCliente::motivo((array) db()->getRow("SELECT * FROM {$p}kpy_coupon WHERE id_kpy_coupon = " . (int) $bv->id), (int) $c1['c']->id));

// ================================================================== caso 2
echo "\n2. El mismo cliente, segunda compra desde Google, con sesión: sin BIENVENIDO; el VIP −5 % (Julián ya lo metió en el grupo)\n";
alGrupo($c1, $G);
$v = visitante('uno-b');
$e = entrar($v, $c1['email']);
igual('sesión iniciada', true, conSesion($v));
$html = http($v, conParametro(ficha(P1), 'gclid=TEST-VIP-2'))['cuerpo'];
$b = bloque($html);
igual('ficha: «Tu precio VIP −5 %», ya aplicado, sin botón ni BIENVENIDO', ['Tu precio VIP −5 %', true, '', false],
    [$b['titulo'], str_contains($b['clases'], 'is-vip'), $b['accion'], str_contains($html, 'TEST-VIP-BV5')]);
igual('ficha: la etiqueta «VIP −5 %» sobre la foto', true, in_array('VIP −5 %', flags($html), true));
$tok = token($html);
$cesta = anadir($v, $tok, P1, P1A);
igual('la cesta lleva solo el VIP: un solo −5 %', ['TEST-VIP-NG'], array_keys($cesta['vales']));
cerca('−5 % de la lata', round($pP1 * 0.05, 2), (float) ($cesta['vales']['TEST-VIP-NG'] ?? 0));
$pc = paginaCesta($v);
igual('en la cesta, la línea con el nombre de la promoción (con «-»)', ['Prueba VIP Natural Greatness -5 %'], $pc['vales']);
$valesDatos = array_values(array_filter((array) ($pc['datos']['vales'] ?? []), static fn ($x) => is_array($x) && ($x['tipo'] ?? '') === 'vip'));
igual('el vale va como «vip» (la cesta no le pone papelera)', 1, count($valesDatos));
$avisos = array_values(array_map(static fn ($l) => $l['texto'], array_filter($pc['lineas'], static fn ($l) => $l['clase'] === 'tope')));
igual('y le dice por qué no lleva el BIENVENIDO de Google', ['El cupón TEST-VIP-BV5 no se suma a tu precio VIP de Natural Greatness.'], $avisos);
if ($avisos === []) {
    echo '    (líneas del resumen: ' . json_encode($pc['lineas'], JSON_UNESCAPED_UNICODE) . ")\n";
}
$idCart2 = ultimaCesta((int) $c1['c']->id, $maxCart);
$r = pagar(deCliente($idCart2, $c1));
$o = $r['ids'] ? pedido($r['ids'][0]) : null;
igual('pedido creado con el VIP y nada más', [1, (int) Configuration::get('PS_OS_BANKWIRE'), ['Prueba VIP Natural Greatness -5 %' => round($pP1 * 0.05, 2)], ''],
    [count($r['ids']), $o['estado'] ?? 0, $o['vales'] ?? null, $r['error']]);

// ================================================================== caso 3
echo "\n3. Compró Natural Greatness sin cupón y vuelve desde Google, con sesión: el VIP, ningún BIENVENIDO\n";
$v = visitante('tres');
entrar($v, $c3['email']);
$html = http($v, conParametro(ficha(P1), 'gclid=TEST-VIP-3'))['cuerpo'];
$cesta = anadir($v, token($html), P1, P1A);
igual('Tres (en el grupo): solo el VIP', ['TEST-VIP-NG'], array_keys($cesta['vales']));
$v = visitante('cuatro');
entrar($v, $c4['email']);
$html = http($v, conParametro(ficha(P1), 'gclid=TEST-VIP-3b'))['cuerpo'];
igual('Cuatro (fuera del grupo): en la ficha, ni BIENVENIDO ni VIP', [false, false], [str_contains($html, 'TEST-VIP-BV5'), str_contains($html, 'precio VIP')]);
$cesta = anadir($v, token($html), P1, P1A);
igual('Cuatro: la cesta sin cupones (ya compró la marca y aún no es VIP)', [], array_keys($cesta['vales']));
$pc = paginaCesta($v);
$avisos = array_values(array_map(static fn ($l) => $l['texto'], array_filter($pc['lineas'], static fn ($l) => $l['clase'] === 'tope')));
igual('y la cesta le dice por qué', ['El cupón TEST-VIP-BV5 es solo para la primera compra de Natural Greatness, y ya la has comprado antes.'], $avisos);
if ($avisos === []) {
    echo '    (líneas del resumen: ' . json_encode($pc['lineas'], JSON_UNESCAPED_UNICODE) . ")\n";
}

// ================================================================== caso 4
echo "\n4. Ya es cliente, llega de Google sin sesión e inicia sesión en el pago: antes el BIENVENIDO, después el VIP\n";
$v = visitante('tres-pago');
$html = http($v, conParametro(ficha(P1), 'gclid=TEST-VIP-4'))['cuerpo'];
$cesta = anadir($v, token($html), P1, P1A);
igual('sin sesión: el BIENVENIDO (aún no se sabe quién es)', ['TEST-VIP-BV5'], array_keys($cesta['vales']));
$idCart4 = ultimaCestaVisitante();
http($v, $pedidoRuta);
$e = entrar($v, $c3['email'], 'pedido');
igual('inicia sesión en el pago', true, conSesion($v));
igual('la misma cesta, ya suya, con el VIP en lugar del BIENVENIDO (nunca los dos)', [(int) $c3['c']->id, ['TEST-VIP-NG']],
    [(int) db()->getValue("SELECT id_customer FROM {$p}cart WHERE id_cart = {$idCart4}"), reglasEnBd($idCart4)]);
igual('el pago se lo dice', true, str_contains(html_entity_decode($e['html']), 'El cupón TEST-VIP-BV5 no se suma a tu precio VIP de Natural Greatness.'));
$pc = paginaCesta($v);
igual('en la cesta, solo el VIP', ['Prueba VIP Natural Greatness -5 %'], $pc['vales']);
$r = pagar(deCliente($idCart4, $c3));
$o = $r['ids'] ? pedido($r['ids'][0]) : null;
igual('pedido creado con el VIP, en «transferencia»', [1, (int) Configuration::get('PS_OS_BANKWIRE'), ['Prueba VIP Natural Greatness -5 %' => round($pP1 * 0.05, 2)], ''],
    [count($r['ids']), $o['estado'] ?? 0, $o['vales'] ?? null, $r['error']]);
cerca('lo pagado cuadra con lo que vio', $r['total'], (float) ($o['total'] ?? 0));

echo "\n   4 bis. Cuatro (ya compró, fuera del grupo) llega de Google sin sesión e inicia sesión en el pago\n";
$v = visitante('cuatro-pago');
$html = http($v, conParametro(ficha(P1), 'gclid=TEST-VIP-4b'))['cuerpo'];
$cesta = anadir($v, token($html), P1, P1A);
igual('sin sesión: el BIENVENIDO', ['TEST-VIP-BV5'], array_keys($cesta['vales']));
$idCart4b = ultimaCestaVisitante();
http($v, $pedidoRuta);
$e = entrar($v, $c4['email'], 'pedido');
igual('al iniciar sesión, el BIENVENIDO sale (antes de pagar) y no entra nada', [], reglasEnBd($idCart4b));
igual('con el aviso claro en el pago', true, str_contains(html_entity_decode($e['html']), 'El cupón TEST-VIP-BV5 es solo para la primera compra de Natural Greatness, y ya la has comprado antes.'));

// ================================================================== caso 5
echo "\n5. Cupón de un uso ya usado y pago sin sesión (la notificación del banco): no sale; ningún pedido en «Error de pago»\n";
// Cinco compra con el BIENVENIDO (escrito a mano: la cookie de su visita lo lleva).
$ctx->cookie = new Cookie('kpyvip-cinco');
$ctx->cookie->kpy_cupon = 'TEST-VIP-BV5';
$cart = cestaPhp($c5, [[P1, P1A]]);
sincronizar($cart);
igual('Cinco, nuevo: el BIENVENIDO entra', ['TEST-VIP-BV5'], reglasEnBd((int) $cart->id));
$r = pagar($cart);
$o = $r['ids'] ? pedido($r['ids'][0]) : null;
igual('primer pedido de Cinco con el BIENVENIDO', [1, ['Prueba BIENVENIDO Natural Greatness' => round($pP1 * 0.05, 2)]], [count($r['ids']), $o['vales'] ?? null]);
// a) Vuelve con el código en la cookie: no sale.
$ctx->cookie = new Cookie('kpyvip-cinco-2');
$ctx->cookie->kpy_cupon = 'TEST-VIP-BV5';
$cart = cestaPhp($c5, [[P1, P1A]]);
sincronizar($cart);
igual('a) segunda cesta: el BIENVENIDO no entra', [], reglasEnBd((int) $cart->id));
$r = pagar($cart);
$o = $r['ids'] ? pedido($r['ids'][0]) : null;
igual('a) el pedido se crea bien, sin vales y sin «Error de pago»', [1, [], (int) Configuration::get('PS_OS_BANKWIRE'), ''], [count($r['ids']), $o['vales'] ?? null, $o['estado'] ?? 0, $r['error']]);
// b) Una regla que ya no vale metida en la cesta por otro lado (otra pestaña, una cesta vieja): el repaso la saca.
$cart = cestaPhp($c5, [[P1, P1A]]);
$cart->addCartRule(reglaDe('TEST-VIP-BV5'));
igual('b) la regla gastada dentro de la cesta', ['TEST-VIP-BV5'], reglasEnBd((int) $cart->id));
$ctx->cookie = new Cookie('kpyvip-cinco-3');
sincronizar(new Cart((int) $cart->id));
igual('b) el repaso de la cesta (o del pago) la saca antes de pagar', [], reglasEnBd((int) $cart->id));
$quitados = KpcCarrito::quitadosPorCliente((int) $cart->id);
igual('b) y apunta por qué, para el aviso del pago', ['primera_compra'], array_values(array_column($quitados, 'motivo')));
// c) La carrera: el cliente pagó con la regla puesta (la vio y el banco la cobró) y en ese momento ya no valía.
$cart = cestaPhp($c5, [[P1, P1A]]);
$cart->addCartRule(reglaDe('TEST-VIP-BV5'));
$cart = new Cart((int) $cart->id);
$r = pagar($cart);
$o = $r['ids'] ? pedido($r['ids'][0]) : null;
igual('c) el pedido se crea con lo que pagó: ni «Error de pago» ni sin crear', [1, (int) Configuration::get('PS_OS_BANKWIRE'), ''], [count($r['ids']), $o['estado'] ?? 0, $r['error']]);
cerca('c) lo pagado cuadra con lo cobrado', $r['total'], (float) ($o['total'] ?? 0));
igual('c) ningún pedido de prueba en «Error de pago»', 0, (int) db()->getValue("SELECT COUNT(*) FROM {$p}orders WHERE id_order > {$maxOrder} AND current_state = " . (int) Configuration::get('PS_OS_ERROR')));

// ================================================================== caso 6
echo "\n6. VIP con Natural Greatness y otra marca con su cupón: los dos, cada uno en lo suyo\n";
$v = visitante('tres-otra');
entrar($v, $c3['email']);
$html = http($v, conParametro(ficha(P1), 'gclid=TEST-VIP-6'))['cuerpo'];
$tok = token($html);
anadir($v, $tok, P1, P1A);
$cesta = anadir($v, $tok, OTRA, OTRA_A);
igual('el VIP y el cupón de Boske', ['TEST-VIP-NG', 'TEST-VIP-OTRA'], array_keys($cesta['vales']));
cerca('el VIP: −5 % de la lata', round($pP1 * 0.05, 2), (float) ($cesta['vales']['TEST-VIP-NG'] ?? 0));
cerca('Boske: −7 % del saco', round($pOtra * 0.07, 2), (float) ($cesta['vales']['TEST-VIP-OTRA'] ?? 0));

// ================================================================== caso 7
echo "\n7. Natural Woodland, Farm Nature o un Natural Greatness con Special Price: sin VIP\n";
$v = visitante('tres-fuera');
entrar($v, $c3['email']);
$html = http($v, ficha(W))['cuerpo'];
$tok = token($html);
igual('ficha de Natural Woodland: sin «Tu precio VIP»', false, str_contains($html, 'precio VIP'));
$cesta = anadir($v, $tok, W, WA);
igual('Natural Woodland en la cesta: sin VIP', [], array_keys($cesta['vales']));
$htmlSp = http($v, ficha(P2))['cuerpo'];
$cesta = anadir($v, $tok, P2, P2A);
igual('y el formato con Special Price: sin VIP', [], array_keys($cesta['vales']));
$cesta = anadir($v, $tok, P1, P1A);
igual('al añadir la lata sin Special Price, el VIP entra', ['TEST-VIP-NG'], array_keys($cesta['vales']));
cerca('y descuenta solo la lata', round($pP1 * 0.05, 2), (float) ($cesta['vales']['TEST-VIP-NG'] ?? 0));
igual('Farm Nature: ningún formato suyo en el VIP', 0, (int) db()->getValue("SELECT COUNT(*) FROM {$p}kpy_coupon_item i INNER JOIN {$p}product pr ON pr.id_product = i.id_product WHERE i.id_kpy_coupon = " . (int) $vip->id . ' AND pr.id_manufacturer = ' . FARM));

// ================================================================== caso 8
echo "\n8. Sin sesión, o fuera del grupo, tecleando el código del VIP: no vale\n";
$v = visitante('anonimo');
$html = http($v, ficha(P1))['cuerpo'];
$tok = token($html);
igual('ficha sin sesión: nada del VIP (ni bloque ni etiqueta)', [false, false], [str_contains($html, 'precio VIP'), in_array('VIP −5 %', flags($html), true)]);
anadir($v, $tok, P1, P1A);
$cesta = escribirCodigo($v, $tok, 'TEST-VIP-NG');
igual('sin sesión: no entra, con su porqué', [[], ['Este precio es solo para los clientes VIP de Natural Greatness, con la sesión iniciada.']], [array_keys($cesta['vales']), $cesta['errores']]);
$r = json_decode(http($v, $aplicarRuta, ['codigo' => 'TEST-VIP-NG', 'accion' => 'aplicar', 'id_product' => P1, 'token' => $tok])['cuerpo'], true);
igual('ni por el botón de la ficha', false, (bool) ($r['ok'] ?? true));
$v = visitante('cuatro-codigo');
entrar($v, $c4['email']);
$html = http($v, ficha(P1))['cuerpo'];
$tok = token($html);
anadir($v, $tok, P1, P1A);
$cesta = escribirCodigo($v, $tok, 'TEST-VIP-NG');
igual('con sesión pero fuera del grupo: tampoco', [[], true], [array_keys($cesta['vales']), $cesta['errores'] !== []]);
igual('y la página de la cesta tampoco lo pone', [], paginaCesta($v)['vales']);

// ================================================================== caso 9
echo "\n9. Guardar otra promoción o pulsar «Actualizar ahora»: los usos por cliente siguen como estaban\n";
igual('el BIENVENIDO con 1 uso por cliente', 1, usosDeRegla('TEST-VIP-BV5'));
KpcReparto::rehacer(1); // «Actualizar ahora»
igual('tras «Actualizar ahora», 1', 1, usosDeRegla('TEST-VIP-BV5'));
$otra->porcentaje = 8;
$otra->update();
rehacer();
igual('tras guardar otra promoción, 1', 1, usosDeRegla('TEST-VIP-BV5'));
$bvBd = new KpcCupon((int) $bv->id);
$bvBd->nombre = 'Prueba BIENVENIDO Natural Greatness (editado)';
$bvBd->update();
rehacer();
igual('tras guardar la propia promoción, 1 (y el nombre nuevo en la regla)', [1, 'Prueba BIENVENIDO Natural Greatness (editado)'],
    [usosDeRegla('TEST-VIP-BV5'), (string) (new CartRule(reglaDe('TEST-VIP-BV5')))->name[1]]);
igual('el VIP, sin límite (100, como siempre)', 100, usosDeRegla('TEST-VIP-NG'));
$porCodigo = [];
foreach (db()->executeS("SELECT code, COUNT(*) n FROM {$p}cart_rule WHERE code IN ('TEST-VIP-BV5','TEST-VIP-NG','TEST-VIP-OTRA') GROUP BY code ORDER BY code") ?: [] as $f) {
    $porCodigo[$f['code']] = (int) $f['n'];
}
igual('una sola regla por código tras todos los repartos (si no, al teclearlo PrestaShop da con una vieja)', ['TEST-VIP-BV5' => 1, 'TEST-VIP-NG' => 1, 'TEST-VIP-OTRA' => 1], $porCodigo);

echo "\n" . ($fallos === 0 ? 'TODO BIEN' : "FALLOS: $fallos") . "\n";
