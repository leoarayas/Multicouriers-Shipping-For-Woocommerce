<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Emisión del envío a partir de un pedido de WooCommerce.
 *
 * Arma el payload desde el pedido, decide si se puede emitir, llama a la API y
 * guarda el resultado en metas del pedido. No cambia el estado del pedido
 * nunca: un pedido pagado sigue pagado aunque la emisión falle.
 *
 * Se usa desde dos lados y con el mismo código:
 *   - el hook `woocommerce_order_status_changed` (emisión automática), y
 *   - el panel del pedido (emitir, reintentar, sincronizar).
 *
 * HPOS: todas las metas se escriben con `$order->update_meta_data()` +
 * `$order->save()`. Nunca `update_post_meta()` sobre el pedido, que con HPOS
 * escribe en una tabla que el pedido no lee.
 *
 * Diseño: `docs/envios-etiquetas-y-tracking.md` §5 y §7 (repo Multicouriers).
 */
class MCWS_Shipment_Service
{
    /** Id del envío en Multicouriers. Su presencia es el candado anti-duplicado. */
    public const META_SHIPMENT_ID = '_mcws_shipment_id';

    public const META_STATUS = '_mcws_shipment_status';

    public const META_PROVIDER_STATUS = '_mcws_shipment_provider_status';

    public const META_TRACKING_NUMBER = '_mcws_shipment_tracking_number';

    public const META_LABEL_URL = '_mcws_shipment_label_url';

    public const META_LABEL_EXPIRES_AT = '_mcws_shipment_label_expires_at';

    public const META_COURIER = '_mcws_shipment_courier';

    public const META_ERROR = '_mcws_shipment_error';

    public const META_ERROR_CODE = '_mcws_shipment_error_code';

    public const META_UPDATED_AT = '_mcws_shipment_updated_at';

    /** Código de comuna del courier (Starken), el que exige la emisión. */
    public const META_COMMUNE_CODE = '_mcws_commune_code';

    public const META_COMMUNE_NAME = '_mcws_commune_name';

    /** Ciudad del pedido traducida al código del courier (cache del panel). */
    public const META_CITY_CODE = '_mcws_city_code';

    /** Estados terminales: ya no tiene sentido sincronizar ni reintentar. */
    private const TERMINAL_STATUSES = array('delivered', 'cancelled');

    public static function init(): void
    {
        // Después de WooCommerce: el pedido ya tiene sus metas de checkout y la
        // tarifa elegida escrita en el envío del pedido.
        add_action('woocommerce_order_status_changed', array(__CLASS__, 'on_status_changed'), 20, 4);
    }

    /**
     * Disparo automático al entrar al estado configurado.
     *
     * Sólo se emite una vez por pedido y sólo en la transición pedida. No se
     * emite en cada `save` ni en cada `update_checkout`: esos son los bugs del
     * plugin oficial de Starken que no queremos repetir.
     *
     * @param mixed $order_id
     * @param mixed $status_from
     * @param mixed $status_to
     * @param mixed $order
     */
    public static function on_status_changed($order_id, $status_from = '', $status_to = '', $order = null): void
    {
        $order = self::resolve_order($order_id, $order);
        if (!$order instanceof WC_Order) {
            return;
        }

        $settings = MCWS_Admin_Settings::get_shipment_settings();
        if (($settings['enabled'] ?? 'no') !== 'yes') {
            return;
        }

        if (self::normalize_status((string) $status_to) !== self::normalize_status((string) ($settings['trigger_status'] ?? 'wc-processing'))) {
            return;
        }

        // Ya hay un envío (o ya se intentó y quedó registrado): no se duplica.
        if (self::get_shipment_id($order) > 0) {
            return;
        }

        if (self::resolve_delivery_type($order) === 'agency') {
            self::store_error(
                $order,
                __('Pickup at a courier branch is not available for labels yet. Emit with home delivery for now.', 'clevers-shipping-for-multicouriers'),
                'branch_not_supported'
            );
            return;
        }

        self::create_for_order($order);
    }

    /**
     * Crea el envío del pedido y guarda el resultado en metas.
     *
     * No lanza excepciones ni cambia el estado del pedido: devuelve un array
     * con el motivo cuando no se pudo, para que el panel lo muestre tal cual.
     *
     * @return array{ok: bool, status: int, shipment_id: int, message: string, error: string, error_code: string, conflict: bool}
     */
    public static function create_for_order(WC_Order $order): array
    {
        if (self::get_shipment_id($order) > 0) {
            return self::result(false, 0, self::get_shipment_id($order), __('This order already has a shipment in Multicouriers.', 'clevers-shipping-for-multicouriers'), 'shipment_exists', false);
        }

        if (self::resolve_delivery_type($order) === 'agency') {
            $message = __('Pickup at a courier branch is not available for labels yet. Emit with home delivery for now.', 'clevers-shipping-for-multicouriers');
            self::store_error($order, $message, 'branch_not_supported');

            return self::result(false, 0, 0, $message, 'branch_not_supported', false);
        }

        $built = self::build_payload($order);
        if (!empty($built['missing'])) {
            $message = sprintf(
                /* translators: %s: comma separated list of the missing receiver fields. */
                __('The shipment was not created. Missing: %s.', 'clevers-shipping-for-multicouriers'),
                implode(', ', $built['missing'])
            );
            self::store_error($order, $message, 'missing_data');
            MCWS_Logger::warning('Emision de envio omitida por datos incompletos', array(
                'order_id' => $order->get_id(),
                'missing' => $built['missing'],
            ));

            return self::result(false, 0, 0, $message, 'missing_data', false);
        }

        $client = self::client();
        if ($client === null) {
            $message = __('The Multicouriers API key is not configured. Set it on WooCommerce > Multicouriers Premium.', 'clevers-shipping-for-multicouriers');
            self::store_error($order, $message, 'missing_api_key');

            return self::result(false, 0, 0, $message, 'missing_api_key', false);
        }

        $response = $client->create_shipment($built['payload']);
        $shipment_id = (int) ($response['shipment']['id'] ?? 0);

        if ($response['ok']) {
            $shipment = is_array($response['shipment']) ? $response['shipment'] : array();
            self::save_shipment_meta($order, $shipment);

            $message = $response['status'] === 200
                ? __('Multicouriers already had this shipment; it was reused instead of creating a second one.', 'clevers-shipping-for-multicouriers')
                : __('Shipment created in Multicouriers.', 'clevers-shipping-for-multicouriers');

            return self::result(true, (int) $response['status'], $shipment_id, $message, '', false);
        }

        if ($response['conflict']) {
            // Conflicto de referencia: el envío existe con otros datos. Se
            // guarda el id igual, porque es el único que permite sincronizar en
            // vez de seguir intentando crear un segundo envío.
            if ($shipment_id > 0) {
                $order->update_meta_data(self::META_SHIPMENT_ID, $shipment_id);
                $order->update_meta_data(self::META_COURIER, (string) ($response['shipment']['courier'] ?? self::resolve_courier($order)));
            }
            $message = __('Multicouriers already has a shipment for this order with different data. Open it, check it and sync instead of creating another one.', 'clevers-shipping-for-multicouriers');
            self::store_error($order, $message, $response['error_code'] !== '' ? $response['error_code'] : 'reference_conflict');

            return self::result(false, (int) $response['status'], $shipment_id, $message, $response['error_code'], true);
        }

        self::store_error($order, $response['error'], $response['error_code']);
        MCWS_Logger::warning('Emision de envio fallida', array(
            'order_id' => $order->get_id(),
            'status' => $response['status'],
            'error_code' => $response['error_code'],
            'correlation_id' => $response['correlation_id'],
        ));

        return self::result(false, (int) $response['status'], 0, $response['error'], $response['error_code'], false);
    }

    /**
     * Relee el envío desde Multicouriers y refresca las metas del pedido.
     *
     * No dispara tracking: `GET /shipments/{id}` ya devuelve estado, número de
     * orden de flete y etiqueta persistidos, que es lo que muestra el panel.
     *
     * @return array{ok: bool, status: int, shipment_id: int, message: string, error: string, error_code: string, conflict: bool}
     */
    public static function sync_order(WC_Order $order): array
    {
        $shipment_id = self::get_shipment_id($order);
        if ($shipment_id <= 0) {
            return self::result(false, 0, 0, __('This order has no shipment to sync yet.', 'clevers-shipping-for-multicouriers'), 'no_shipment', false);
        }

        $client = self::client();
        if ($client === null) {
            return self::result(false, 0, $shipment_id, __('The Multicouriers API key is not configured.', 'clevers-shipping-for-multicouriers'), 'missing_api_key', false);
        }

        $response = $client->get_shipment($shipment_id);
        if (!$response['ok']) {
            self::store_error($order, $response['error'], $response['error_code']);

            return self::result(false, (int) $response['status'], $shipment_id, $response['error'], $response['error_code'], (bool) $response['conflict']);
        }

        self::save_shipment_meta($order, is_array($response['shipment']) ? $response['shipment'] : array());

        return self::result(true, (int) $response['status'], $shipment_id, __('Shipment synced with Multicouriers.', 'clevers-shipping-for-multicouriers'), '', false);
    }

    /**
     * Reintenta un envío `failed` (`POST /shipments/{id}/resubmit`).
     *
     * @return array{ok: bool, status: int, shipment_id: int, message: string, error: string, error_code: string, conflict: bool}
     */
    public static function resubmit_order(WC_Order $order): array
    {
        $shipment_id = self::get_shipment_id($order);
        if ($shipment_id <= 0) {
            return self::result(false, 0, 0, __('This order has no shipment to retry yet.', 'clevers-shipping-for-multicouriers'), 'no_shipment', false);
        }

        $client = self::client();
        if ($client === null) {
            return self::result(false, 0, $shipment_id, __('The Multicouriers API key is not configured.', 'clevers-shipping-for-multicouriers'), 'missing_api_key', false);
        }

        $built = self::build_payload($order);
        if (!empty($built['missing'])) {
            $message = sprintf(
                /* translators: %s: comma separated list of the missing receiver fields. */
                __('The shipment was not retried. Missing: %s.', 'clevers-shipping-for-multicouriers'),
                implode(', ', $built['missing'])
            );
            self::store_error($order, $message, 'missing_data');

            return self::result(false, 0, $shipment_id, $message, 'missing_data', false);
        }

        // `/resubmit` replays the payload stored on the server, so corrected data
        // has to travel in a create: on a failed shipment the server updates that
        // same shipment and queues it again. If nothing changed it only answers
        // with the failed shipment (200), and then a plain resubmit is needed.
        $response = $client->create_shipment($built['payload']);
        $remote_status = is_array($response['shipment']) ? strtolower((string) ($response['shipment']['status'] ?? '')) : '';
        if ($response['ok'] && (int) $response['status'] === 200 && $remote_status === 'failed') {
            $response = $client->resubmit_shipment($shipment_id);
        }

        if (!$response['ok']) {
            self::store_error($order, $response['error'], $response['error_code']);

            return self::result(false, (int) $response['status'], $shipment_id, $response['error'], $response['error_code'], (bool) $response['conflict']);
        }

        self::save_shipment_meta($order, is_array($response['shipment']) ? $response['shipment'] : array());

        return self::result(true, (int) $response['status'], $shipment_id, __('Shipment queued again in Multicouriers.', 'clevers-shipping-for-multicouriers'), '', false);
    }

    /**
     * Arma el payload de emisión desde el pedido.
     *
     * `missing` trae las etiquetas de los datos obligatorios que faltan: si no
     * está vacío, no se llama a la API. Es la única validación que el plugin
     * hace antes de gastar un POST.
     *
     * @return array{payload: array<string, mixed>, missing: array<int, string>}
     */
    public static function build_payload(WC_Order $order): array
    {
        /** @var array<int, string> $missing */
        $missing = array();
        $settings = MCWS_Admin_Settings::get_shipment_settings();
        $payment_type = ($settings['payment_type'] ?? 'account') === 'on_delivery' ? 'on_delivery' : 'account';

        $receiver = self::build_receiver($order, $missing);

        return array(
            'payload' => array(
                'reference' => (string) $order->get_id(),
                'courier' => self::resolve_courier($order),
                // Sólo domicilio en esta etapa: la agencia de destino es Fase B.
                'delivery_type' => 'home',
                'payment_type' => $payment_type,
                'declared_value' => (float) $order->get_subtotal(),
                'receiver' => $receiver,
                'package' => self::build_package($order),
                'items' => self::build_items($order),
            ),
            'missing' => $missing,
        );
    }

    /**
     * Destinatario del envío. Se prefiere la dirección de envío del pedido y se
     * cae a la de facturación, que es lo que el cliente escribió en el checkout
     * cuando marcó "enviar a otra dirección".
     *
     * @param array<int, string> $missing
     * @return array<string, mixed>
     */
    private static function build_receiver(WC_Order $order, array &$missing): array
    {
        $first_name = self::pick($order->get_shipping_first_name(), $order->get_billing_first_name());
        $last_name = self::pick($order->get_shipping_last_name(), $order->get_billing_last_name());
        $email = self::pick($order->get_billing_email());
        $shipping_phone = method_exists($order, 'get_shipping_phone') ? (string) $order->get_shipping_phone() : '';
        $phone = self::pick($shipping_phone, $order->get_billing_phone());
        $address_1 = self::pick($order->get_shipping_address_1(), $order->get_billing_address_1());

        // Si el pedido se envía a otra dirección, el depto de facturación no
        // aplica: se toma el de la dirección de envío aunque venga vacío.
        $shipping_address_1 = trim((string) $order->get_shipping_address_1());
        $address_2 = $shipping_address_1 !== ''
            ? (string) $order->get_shipping_address_2()
            : self::pick($order->get_billing_address_2());
        $rut = self::pick((string) $order->get_meta('_billing_rut'));
        $commune_code = self::pick((string) $order->get_meta(self::META_COMMUNE_CODE));

        list($street, $number, $apartment) = self::split_address($address_1, $address_2);

        if ($rut === '') {
            $missing[] = __('RUT', 'clevers-shipping-for-multicouriers');
        }
        if ($first_name === '') {
            $missing[] = __('first name', 'clevers-shipping-for-multicouriers');
        }
        if ($last_name === '') {
            $missing[] = __('last name', 'clevers-shipping-for-multicouriers');
        }
        if ($email === '' || !is_email($email)) {
            $missing[] = __('email', 'clevers-shipping-for-multicouriers');
        }
        if ($phone === '') {
            $missing[] = __('phone', 'clevers-shipping-for-multicouriers');
        }
        if ($street === '') {
            $missing[] = __('address', 'clevers-shipping-for-multicouriers');
        }
        if ($commune_code === '') {
            $missing[] = __('commune', 'clevers-shipping-for-multicouriers');
        }

        return array(
            'rut' => $rut,
            'first_name' => $first_name,
            'last_name' => $last_name,
            'second_last_name' => null,
            'email' => $email,
            'phone' => $phone,
            'address' => $street,
            'number' => $number,
            'apartment' => $apartment,
            'commune_code' => $commune_code,
        );
    }

    /**
     * Bulto consolidado del pedido, con los mismos fallbacks que la cotización
     * (`class-mcws-dynamic-method.php`): peso mínimo 0,1 kg por unidad y
     * dimensiones mínimas de 1 cm, para que un producto sin medidas no rompa la
     * emisión.
     *
     * @return array<string, mixed>
     */
    private static function build_package(WC_Order $order): array
    {
        $total_weight = 0.0;
        $max_height = 1.0;
        $max_width = 1.0;
        $max_length = 1.0;
        $found = false;

        foreach ($order->get_items() as $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }

            $product = $item->get_product();
            if (!$product instanceof WC_Product) {
                continue;
            }
            $found = true;

            $quantity = max(1, (int) $item->get_quantity());
            $total_weight += max(0.1, self::to_weight($product->get_weight())) * $quantity;
            $max_height = max($max_height, max(1.0, self::to_dimension($product->get_height())));
            $max_width = max($max_width, max(1.0, self::to_dimension($product->get_width())));
            $max_length = max($max_length, max(1.0, self::to_dimension($product->get_length())));
        }

        if (!$found) {
            return array(
                'type' => 'BULTO',
                'weight' => 1,
                'height' => 10,
                'width' => 10,
                'length' => 10,
            );
        }

        return array(
            'type' => 'BULTO',
            'weight' => round(max(0.1, $total_weight), 2),
            'height' => round($max_height, 2),
            'width' => round($max_width, 2),
            'length' => round($max_length, 2),
        );
    }

    /**
     * Contenido declarado: una línea por producto del pedido. El servidor
     * trunca la descripción a 200 caracteres, que es el límite del courier.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function build_items(WC_Order $order): array
    {
        $items = array();

        foreach ($order->get_items() as $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }

            $quantity = max(1, (int) $item->get_quantity());
            $description = trim((string) $item->get_name());
            if ($description === '') {
                continue;
            }

            $items[] = array(
                // La cantidad viaja en su propio campo y el servidor arma la
                // descripción "Polera (2)": repetirla acá daba "Polera (2) (2)".
                'description' => $description,
                'quantity' => $quantity,
            );
        }

        return $items;
    }

    /**
     * Couriers que el plugin sabe emitir hoy. El panel y el payload usan el
     * mismo mapeo para no mandar un código que el servidor rechace.
     */
    public static function courier_slug(string $value): string
    {
        $value = strtolower(remove_accents(trim($value)));
        if ($value === '') {
            return '';
        }

        $map = array(
            'starken' => 'starken',
            'chilexpress' => 'chilexpress',
            'bluexpress' => 'bluexpress',
            'blue express' => 'bluexpress',
            'fedex' => 'fedex',
            'correoschile' => 'correoschile',
            'correos de chile' => 'correoschile',
        );

        if (isset($map[$value])) {
            return $map[$value];
        }

        foreach ($map as $needle => $slug) {
            if (strpos($value, $needle) !== false) {
                return $slug;
            }
        }

        return '';
    }

    /**
     * Courier de la tarifa elegida en el pedido.
     *
     * La tarifa dinámica guarda `carrier` en la meta del envío del pedido; si
     * el pedido se creó con una tarifa fija o con un fallback no hay proveedor
     * y se usa Starken, que es el único courier con emisión hoy.
     */
    public static function resolve_courier(WC_Order $order): string
    {
        $stored = self::courier_slug((string) $order->get_meta(self::META_COURIER));
        if ($stored !== '') {
            return $stored;
        }

        foreach ($order->get_shipping_methods() as $item) {
            if (!is_object($item) || !method_exists($item, 'get_meta')) {
                continue;
            }

            foreach (array('carrier', 'provider', 'courier', '_mcws_courier') as $key) {
                $slug = self::courier_slug((string) $item->get_meta($key));
                if ($slug !== '') {
                    return $slug;
                }
            }

            $slug = self::courier_slug((string) $item->get_method_title());
            if ($slug !== '') {
                return $slug;
            }
        }

        return 'starken';
    }

    /**
     * `home` o `agency`.
     *
     * En esta etapa las cotizaciones son sólo a domicilio, así que el valor se
     * deduce de la tarifa elegida: si el nombre o la meta del método dicen
     * agencia, sucursal o retiro, no se emite. Cuando la Fase B guarde la
     * agencia de destino en el pedido, `_mcws_delivery_type` manda y este
     * heurístico deja de usarse.
     */
    public static function resolve_delivery_type(WC_Order $order): string
    {
        $stored = strtolower(trim((string) $order->get_meta('_mcws_delivery_type')));
        if ($stored === 'agency') {
            return 'agency';
        }

        $needles = array('agencia', 'sucursal', 'retiro', 'agency', 'branch', 'pickup');

        foreach ($order->get_shipping_methods() as $item) {
            if (!is_object($item) || !method_exists($item, 'get_meta')) {
                continue;
            }

            $haystack = strtolower(remove_accents((string) $item->get_method_title() . ' ' . (string) $item->get_meta('service')));
            foreach ($needles as $needle) {
                if (strpos($haystack, $needle) !== false) {
                    return 'agency';
                }
            }
        }

        return 'home';
    }

    /**
     * Traduce la ciudad del pedido al código de ciudad que pide
     * `GET /v1/communes`.
     *
     * El catálogo de comunas del checkout (`MCWS_Chile_Address`) sirve para
     * mostrar y para el código postal, pero no trae el código de ciudad del
     * courier: la cotización trabaja a nivel ciudad y la emisión a nivel comuna.
     * Por eso se usa el catálogo público `/cities/courier`, que sí trae
     * `name` + `code` + `state`, se cruza por nombre normalizado (y región
     * cuando ambos la informan) y se cachea en un transient. Sin red disponible
     * devuelve cadena vacía y el panel lo dice, en vez de adivinar un código.
     */
    public static function resolve_city_code(WC_Order $order): string
    {
        $city = self::pick($order->get_shipping_city(), $order->get_billing_city());
        $state = self::pick($order->get_shipping_state(), $order->get_billing_state());

        return self::match_city_code($city, $state);
    }

    public static function match_city_code(string $city, string $state): string
    {
        $normalized_city = self::normalize_name($city);
        if ($normalized_city === '') {
            return '';
        }

        $state = strtoupper(trim($state));
        $cache_key = 'mcws_city_code_' . md5($normalized_city . '|' . $state);
        $cached = get_transient($cache_key);
        if (is_string($cached)) {
            return $cached;
        }

        $client = self::client();
        if ($client === null) {
            return '';
        }

        $catalog = $client->get_courier_cities();
        if (!$catalog['ok'] || empty($catalog['cities'])) {
            return '';
        }

        $by_name = array();
        foreach ($catalog['cities'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = self::normalize_name((string) ($row['name'] ?? ''));
            $code = trim((string) ($row['code'] ?? ''));
            if ($name === '' || $code === '') {
                continue;
            }
            $by_name[$name][] = array(
                'code' => $code,
                'state' => strtoupper(trim((string) ($row['state'] ?? ''))),
            );
        }

        $code = '';
        $candidates = isset($by_name[$normalized_city]) ? $by_name[$normalized_city] : array();

        if (count($candidates) === 1) {
            $code = (string) $candidates[0]['code'];
        } elseif (count($candidates) > 1 && $state !== '') {
            // Mismo nombre en dos regiones: la región del pedido desempata.
            foreach ($candidates as $candidate) {
                if ($candidate['state'] === $state) {
                    $code = (string) $candidate['code'];
                    break;
                }
            }
        }

        // El catálogo cachea 12 h también el "no está": un pedido con una
        // comuna que el courier no conoce no vuelve a golpear la API en cada
        // carga del panel.
        set_transient($cache_key, $code, 12 * HOUR_IN_SECONDS);

        return $code;
    }

    /**
     * Comunas de la ciudad del pedido, para el select del panel.
     *
     * @return array{ok: bool, city_code: string, communes: array<int, array{code: string, name: string}>, error: string}
     */
    public static function get_commune_options(WC_Order $order): array
    {
        $city_code = self::resolve_city_code($order);
        if ($city_code === '') {
            return array(
                'ok' => false,
                'city_code' => '',
                'communes' => array(),
                'error' => __('Could not resolve the city of this order to the courier city code. Check the commune in the order address.', 'clevers-shipping-for-multicouriers'),
            );
        }

        $cache_key = 'mcws_communes_' . md5($city_code);
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return array('ok' => true, 'city_code' => $city_code, 'communes' => $cached, 'error' => '');
        }

        $client = self::client();
        if ($client === null) {
            return array(
                'ok' => false,
                'city_code' => $city_code,
                'communes' => array(),
                'error' => __('The Multicouriers API key is not configured.', 'clevers-shipping-for-multicouriers'),
            );
        }

        $response = $client->get_communes($city_code);
        if (!$response['ok']) {
            return array(
                'ok' => false,
                'city_code' => $city_code,
                'communes' => array(),
                'error' => $response['error'],
            );
        }

        $communes = array();
        foreach ($response['communes'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $code = trim((string) ($row['code'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            if ($code === '' || $name === '') {
                continue;
            }
            $communes[] = array('code' => $code, 'name' => $name);
        }

        set_transient($cache_key, $communes, 12 * HOUR_IN_SECONDS);

        return array('ok' => true, 'city_code' => $city_code, 'communes' => $communes, 'error' => '');
    }

    /**
     * Guarda en el pedido lo que devolvió la API. Un envío `failed` conserva su
     * motivo; uno sano limpia el error anterior.
     *
     * @param array<string, mixed> $shipment
     */
    public static function save_shipment_meta(WC_Order $order, array $shipment): void
    {
        $id = (int) ($shipment['id'] ?? 0);
        if ($id > 0) {
            $order->update_meta_data(self::META_SHIPMENT_ID, $id);
        }

        if (isset($shipment['status']) && (string) $shipment['status'] !== '') {
            $order->update_meta_data(self::META_STATUS, (string) $shipment['status']);
        }
        if (isset($shipment['courier']) && (string) $shipment['courier'] !== '') {
            $order->update_meta_data(self::META_COURIER, (string) $shipment['courier']);
        }

        $order->update_meta_data(self::META_PROVIDER_STATUS, (string) ($shipment['provider_status'] ?? ''));
        $order->update_meta_data(self::META_TRACKING_NUMBER, (string) ($shipment['tracking_number'] ?? ''));
        $order->update_meta_data(self::META_LABEL_URL, (string) ($shipment['label_url'] ?? ''));
        $order->update_meta_data(self::META_LABEL_EXPIRES_AT, (string) ($shipment['label_expires_at'] ?? ''));
        $order->update_meta_data(self::META_UPDATED_AT, (string) current_time('mysql'));

        $error_message = trim((string) ($shipment['error_message'] ?? ''));
        if ($error_message !== '') {
            $order->update_meta_data(self::META_ERROR, $error_message);
            $order->update_meta_data(self::META_ERROR_CODE, (string) ($shipment['error_code'] ?? ''));
        } else {
            $order->delete_meta_data(self::META_ERROR);
            $order->delete_meta_data(self::META_ERROR_CODE);
        }

        $order->save();
    }

    public static function store_error(WC_Order $order, string $message, string $error_code = ''): void
    {
        $order->update_meta_data(self::META_ERROR, $message);
        if ($error_code !== '') {
            $order->update_meta_data(self::META_ERROR_CODE, $error_code);
        }
        $order->save();
    }

    public static function get_shipment_id(WC_Order $order): int
    {
        return (int) $order->get_meta(self::META_SHIPMENT_ID);
    }

    public static function is_terminal(string $status): bool
    {
        return in_array(strtolower(trim($status)), self::TERMINAL_STATUSES, true);
    }

    /**
     * URL pública de seguimiento del courier. Starken la expone por número de
     * orden de flete; para los demás se muestra el número sin link.
     */
    public static function tracking_url(WC_Order $order): string
    {
        $number = trim((string) $order->get_meta(self::META_TRACKING_NUMBER));
        if ($number === '' || self::resolve_courier($order) !== 'starken') {
            return '';
        }

        return 'https://starken.cl/seguimiento?codigo=' . rawurlencode($number);
    }

    /**
     * Cliente autenticado, o `null` si todavía no hay API key.
     */
    public static function client(): ?MCWS_Api_Client
    {
        $settings = MCWS_Admin_Settings::get_premium_settings();
        $token = isset($settings['api_token']) ? trim((string) $settings['api_token']) : '';
        if ($token === '') {
            return null;
        }

        return new MCWS_Api_Client(MCWS_Admin_Settings::get_api_base_url(), $token);
    }

    /**
     * Separa "Av. Siempre Viva 742, depto 302" en calle, número y
     * departamento, que el courier pide en campos distintos.
     *
     * Si la dirección no trae número se usa `S/N` (sin número), que es lo que
     * acepta el courier; bloquear la emisión por eso dejaría pedidos sin
     * etiqueta por un dato que el cliente no siempre escribe.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function split_address(string $address_1, string $address_2 = ''): array
    {
        $street = trim(preg_replace('/\s+/', ' ', $address_1) ?? '');
        $apartment = trim($address_2);

        // A unit is a marker plus a value with digits or a single letter ("depto
        // 302", "torre B"), so street names such as "Pasaje Sofia" stay whole.
        // "casa", "block" and "torre" only count after the street number: "La
        // Torre 742" is a street.
        $unit = '(?:\d[\w\-]*|[a-z]\-?\d*)';
        $patterns = array(
            '/^(.*?)(?<![\p{L}])((?:departamento|depto|dpto|oficina|of)\b\.?\s*(' . $unit . '))$/iu',
            '/^(.*?)(?<![\p{L}])((?:departamento|depto|dpto|oficina|of)(\d[\w\-]*))$/iu',
            '/^(.*\s\d+[a-z]?[\s,;]+)((?:casa|block|torre)\s*\.?\s*(' . $unit . '))$/iu',
        );

        $units = array();
        do {
            $found = false;
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $street, $matches) !== 1) {
                    continue;
                }

                $candidate_street = trim((string) $matches[1], ' ,;');
                if ($candidate_street === '') {
                    continue;
                }

                $street = $candidate_street;
                array_unshift($units, array('text' => $matches[2], 'value' => $matches[3]));
                $found = true;
                break;
            }
        } while ($found);

        if ($apartment === '' && count($units) === 1) {
            $apartment = (string) $units[0]['value'];
        } elseif (count($units) > 0) {
            // Several units ("torre B depto 5") keep their markers: dropping one
            // would send the parcel to the wrong door.
            $texts = array();
            foreach ($units as $row) {
                if ($apartment === '' || preg_match('/(?<![\w])' . preg_quote((string) $row['value'], '/') . '(?![\w])/iu', $apartment) !== 1) {
                    $texts[] = (string) $row['text'];
                }
            }
            $apartment = trim(implode(' ', $texts) . ' ' . $apartment);
        }

        $number = 'S/N';
        if (preg_match('/^(.*?)\s+(\d+[A-Za-z]?)$/u', $street, $matches) === 1) {
            $candidate_street = trim((string) $matches[1]);
            if ($candidate_street !== '') {
                $street = $candidate_street;
                $number = trim((string) $matches[2]);
            }
        }

        $street = rtrim($street, " ,;");

        return array($street, $number, $apartment);
    }

    private static function to_weight($value): float
    {
        if ($value === '' || $value === null) {
            return 0.0;
        }

        return function_exists('wc_get_weight') ? (float) wc_get_weight((string) $value, 'kg') : (float) $value;
    }

    private static function to_dimension($value): float
    {
        if ($value === '' || $value === null) {
            return 0.0;
        }

        return function_exists('wc_get_dimension') ? (float) wc_get_dimension((string) $value, 'cm') : (float) $value;
    }

    private static function normalize_status(string $status): string
    {
        $status = strtolower(trim($status));
        if ($status === '') {
            return '';
        }

        return strpos($status, 'wc-') === 0 ? $status : 'wc-' . $status;
    }

    private static function normalize_name(string $value): string
    {
        $value = strtolower(remove_accents(trim($value)));

        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }

    /**
     * Primer valor no vacío de la lista, ya normalizado a string.
     *
     * @param mixed ...$values
     */
    private static function pick(...$values): string
    {
        foreach ($values as $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $value = trim((string) $value);
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * @param mixed $order_id
     * @param mixed $order
     */
    private static function resolve_order($order_id, $order = null): ?WC_Order
    {
        if ($order instanceof WC_Order) {
            return $order;
        }

        if (!function_exists('wc_get_order')) {
            return null;
        }

        $resolved = wc_get_order((int) $order_id);

        return $resolved instanceof WC_Order ? $resolved : null;
    }

    /**
     * @return array{ok: bool, status: int, shipment_id: int, message: string, error: string, error_code: string, conflict: bool}
     */
    private static function result(bool $ok, int $status, int $shipment_id, string $message, string $error_code, bool $conflict): array
    {
        return array(
            'ok' => $ok,
            'status' => $status,
            'shipment_id' => $shipment_id,
            'message' => $message,
            'error' => $ok ? '' : $message,
            'error_code' => $error_code,
            'conflict' => $conflict,
        );
    }
}
