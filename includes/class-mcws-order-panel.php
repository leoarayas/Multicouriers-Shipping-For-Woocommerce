<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Panel "Multicouriers shipment" dentro del pedido: estado, número de orden de
 * flete, etiqueta, motivo del error, reintento, sincronización y emisión manual.
 *
 * Compatibilidad HPOS: WooCommerce deja registrar meta boxes con
 * `add_meta_box()` sobre la pantalla `woocommerce_page_wc-orders` (el editor
 * nuevo de pedidos) y sobre `shop_order` (almacenamiento clásico en posts). Se
 * registran las dos para que el panel aparezca con HPOS activo o apagado; no se
 * usa `add_meta_box()` sobre `shop_order` como única vía porque con HPOS esa
 * pantalla ya no existe.
 *
 * Los botones son formularios `admin-post.php` con nonce: no hace falta
 * JavaScript ni polling. El estado se refresca con el botón "Sync" (una sola
 * llamada `GET /shipments/{id}`), no con un bucle contra la API.
 */
class MCWS_Order_Panel
{
    public const ACTION_EMIT = 'mcws_emit_shipment';

    public const ACTION_RETRY = 'mcws_retry_shipment';

    public const ACTION_SYNC = 'mcws_sync_shipment';

    private const BOX_ID = 'mcws-order-shipment';

    /**
     * Formularios reales del panel, impresos en el footer del admin.
     *
     * El panel se dibuja dentro del formulario del pedido y HTML no permite
     * anidar formularios: el navegador descarta el interno y el submit termina
     * guardando el pedido en vez de emitir el envío. Por eso los controles se
     * asocian con el atributo `form` a un formulario vacío que se imprime
     * fuera, al final de la página.
     *
     * @var array<string, array{action: string, order_id: int}>
     */
    private static $forms = array();

    public static function init(): void
    {
        // 20: después de WooCommerce, que registra sus propios meta boxes.
        add_action('add_meta_boxes', array(__CLASS__, 'register_post_storage_box'), 20);
        add_action('add_meta_boxes_woocommerce_page_wc-orders', array(__CLASS__, 'register_hpos_box'), 20);

        add_action('admin_footer', array(__CLASS__, 'render_forms'));

        add_action('admin_post_' . self::ACTION_EMIT, array(__CLASS__, 'handle_emit'));
        add_action('admin_post_' . self::ACTION_RETRY, array(__CLASS__, 'handle_retry'));
        add_action('admin_post_' . self::ACTION_SYNC, array(__CLASS__, 'handle_sync'));

        add_action('admin_notices', array(__CLASS__, 'render_notice'));
    }

    public static function register_post_storage_box(): void
    {
        add_meta_box(
            self::BOX_ID,
            __('Multicouriers shipment', 'clevers-shipping-for-multicouriers'),
            array(__CLASS__, 'render'),
            'shop_order',
            'side',
            'default'
        );
    }

    public static function register_hpos_box(): void
    {
        add_meta_box(
            self::BOX_ID . '-hpos',
            __('Multicouriers shipment', 'clevers-shipping-for-multicouriers'),
            array(__CLASS__, 'render'),
            'woocommerce_page_wc-orders',
            'side',
            'default'
        );
    }

    /**
     * @param mixed $post Post de la pantalla clásica o de la pantalla HPOS.
     */
    public static function render($post = null): void
    {
        $order = self::order_from_screen($post);
        if (!$order instanceof WC_Order) {
            echo '<p>' . esc_html__('Order not found.', 'clevers-shipping-for-multicouriers') . '</p>';
            return;
        }

        $shipment_id = MCWS_Shipment_Service::get_shipment_id($order);
        $status = strtolower(trim((string) $order->get_meta(MCWS_Shipment_Service::META_STATUS)));
        $tracking_number = trim((string) $order->get_meta(MCWS_Shipment_Service::META_TRACKING_NUMBER));
        $label_url = trim((string) $order->get_meta(MCWS_Shipment_Service::META_LABEL_URL));
        $error = trim((string) $order->get_meta(MCWS_Shipment_Service::META_ERROR));
        $provider_status = trim((string) $order->get_meta(MCWS_Shipment_Service::META_PROVIDER_STATUS));
        $delivery_type = MCWS_Shipment_Service::resolve_delivery_type($order);

        if ($shipment_id <= 0) {
            echo '<p><mark class="order-status status-pending"><span>' . esc_html__('Not created', 'clevers-shipping-for-multicouriers') . '</span></mark></p>';
        } else {
            // `mark.order-status` es el badge de estado que ya usa WooCommerce en
            // el pedido, así se ve igual sin cargar CSS propio.
            echo '<p><mark class="order-status status-' . esc_attr(self::badge_status_class($status)) . '"><span>' . esc_html(self::status_label($status)) . '</span></mark></p>';
            echo '<p><strong>' . esc_html__('Shipment:', 'clevers-shipping-for-multicouriers') . '</strong> #' . esc_html((string) $shipment_id) . '</p>';
        }

        if ($provider_status !== '') {
            echo '<p class="description">' . esc_html__('Courier status:', 'clevers-shipping-for-multicouriers') . ' ' . esc_html($provider_status) . '</p>';
        }

        if ($tracking_number !== '') {
            echo '<p><strong>' . esc_html__('Freight order:', 'clevers-shipping-for-multicouriers') . '</strong> ' . esc_html($tracking_number);
            $tracking_url = MCWS_Shipment_Service::tracking_url($order);
            if ($tracking_url !== '') {
                echo ' <a href="' . esc_url($tracking_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Track', 'clevers-shipping-for-multicouriers') . '</a>';
            }
            echo '</p>';
        }

        if ($label_url !== '') {
            echo '<p><a class="button button-primary" href="' . esc_url($label_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('View label', 'clevers-shipping-for-multicouriers') . '</a></p>';
        }

        if ($error !== '') {
            echo '<div class="notice notice-error inline"><p>' . esc_html($error) . '</p></div>';
        }

        if ($delivery_type === 'agency') {
            echo '<p class="description">' . esc_html__('Pickup at a courier branch is not available for labels yet. Emit with home delivery for now.', 'clevers-shipping-for-multicouriers') . '</p>';
            return;
        }

        if ($shipment_id > 0) {
            if ($status === 'unknown') {
                echo '<p class="description">' . esc_html__('The courier response was ambiguous. Reconcile the shipment in Multicouriers before retrying: a blind retry can create a second freight order.', 'clevers-shipping-for-multicouriers') . '</p>';
            }

            if ($status === 'failed') {
                // Un rechazo por datos (RUT, comuna) se arregla corrigiéndolos
                // acá mismo: reintentar con los mismos datos vuelve a fallar.
                self::render_receiver_form(
                    $order,
                    self::ACTION_RETRY,
                    __('Retry', 'clevers-shipping-for-multicouriers')
                );
            }

            if (!MCWS_Shipment_Service::is_terminal($status)) {
                $form_id = self::form_target(self::ACTION_SYNC, $order);
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML armado con esc_*.
                echo self::submit_button_html($form_id, __('Sync with Multicouriers', 'clevers-shipping-for-multicouriers'));
            }

            $updated_at = trim((string) $order->get_meta(MCWS_Shipment_Service::META_UPDATED_AT));
            if ($updated_at !== '') {
                echo '<p class="description">' . esc_html__('Last update:', 'clevers-shipping-for-multicouriers') . ' ' . esc_html($updated_at) . '</p>';
            }

            return;
        }

        $settings = MCWS_Admin_Settings::get_shipment_settings();
        if (($settings['enabled'] ?? 'no') !== 'yes') {
            echo '<p class="description">' . esc_html__('Automatic shipment creation is off. You can still create the shipment for this order below.', 'clevers-shipping-for-multicouriers') . '</p>';
        }

        self::render_receiver_form($order, self::ACTION_EMIT, __('Create shipment', 'clevers-shipping-for-multicouriers'));
    }

    /**
     * Formulario mínimo para completar lo que el checkout no pide hoy: RUT y
     * comuna. El select se llena con las comunas de la ciudad del pedido, que es
     * lo que la emisión necesita (la cotización trabaja a nivel ciudad; el
     * courier emite por comuna).
     *
     * Los controles llevan el atributo `form` porque el panel se dibuja dentro
     * del formulario del pedido; el formulario real se imprime en el footer.
     */
    private static function render_receiver_form(WC_Order $order, string $action, string $label): void
    {
        $stored_rut = trim((string) $order->get_meta('_billing_rut'));
        $stored_commune_code = trim((string) $order->get_meta(MCWS_Shipment_Service::META_COMMUNE_CODE));
        $stored_commune_name = trim((string) $order->get_meta(MCWS_Shipment_Service::META_COMMUNE_NAME));

        // On retry the commune may be the rejected value, so it stays editable.
        $options = null;
        if ($stored_commune_code === '' || $action === self::ACTION_RETRY) {
            $options = MCWS_Shipment_Service::get_commune_options($order);
        }

        if ($stored_commune_code !== '' && is_array($options)) {
            if (!$options['ok'] || empty($options['communes'])) {
                // The list is unavailable: keep the stored commune so the RUT can still be fixed.
                $options = null;
            } elseif (!in_array($stored_commune_code, array_map('strval', array_column($options['communes'], 'code')), true)) {
                array_unshift($options['communes'], array(
                    'code' => $stored_commune_code,
                    'name' => $stored_commune_name !== '' ? $stored_commune_name : $stored_commune_code,
                ));
            }
        }

        if ($stored_commune_code === '') {
            if (!$options['ok']) {
                echo '<p class="description">' . esc_html($options['error']) . '</p>';

                return;
            }
            if (empty($options['communes'])) {
                echo '<p class="description">' . esc_html__('No communes were returned for the city of this order, so the label cannot be created yet.', 'clevers-shipping-for-multicouriers') . '</p>';

                return;
            }
        }

        $form_id = self::form_target($action, $order);

        echo '<p><label for="mcws-shipment-rut"><strong>' . esc_html__('RUT', 'clevers-shipping-for-multicouriers') . '</strong></label><br />';
        echo '<input form="' . esc_attr($form_id) . '" id="mcws-shipment-rut" name="mcws_rut" type="text" class="widefat" value="' . esc_attr($stored_rut) . '" placeholder="12345678-9" /></p>';

        if ($stored_commune_code !== '' && $options === null) {
            echo '<p><strong>' . esc_html__('Commune:', 'clevers-shipping-for-multicouriers') . '</strong> ' . esc_html($stored_commune_name !== '' ? $stored_commune_name : $stored_commune_code) . '</p>';
            echo '<input form="' . esc_attr($form_id) . '" type="hidden" name="mcws_commune_code" value="' . esc_attr($stored_commune_code) . '" />';
            if ($stored_commune_name !== '') {
                echo '<input form="' . esc_attr($form_id) . '" type="hidden" name="mcws_commune_name" value="' . esc_attr($stored_commune_name) . '" />';
            }
        }

        if (is_array($options) && !empty($options['communes'])) {
            $communes = $options['communes'];
            $selected = count($communes) === 1 ? (string) $communes[0]['code'] : $stored_commune_code;
            $commune_label = count($communes) === 1
                ? __('Commune:', 'clevers-shipping-for-multicouriers')
                : __('Choose the commune:', 'clevers-shipping-for-multicouriers');

            echo '<p><label for="mcws-shipment-commune"><strong>' . esc_html($commune_label) . '</strong></label><br />';
            echo '<select form="' . esc_attr($form_id) . '" id="mcws-shipment-commune" name="mcws_commune_code" class="widefat">';
            if (count($communes) > 1) {
                echo '<option value="">' . esc_html__('Select a commune', 'clevers-shipping-for-multicouriers') . '</option>';
            }
            foreach ($communes as $commune) {
                echo '<option value="' . esc_attr((string) $commune['code']) . '"' . selected($selected, (string) $commune['code'], false) . '>' . esc_html((string) $commune['name']) . '</option>';
            }
            echo '</select></p>';
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML armado con esc_*.
        echo self::submit_button_html($form_id, $label, 'primary');
    }

    public static function handle_emit(): void
    {
        $order = self::guard(self::ACTION_EMIT);

        self::store_receiver_data($order);

        self::finish($order, MCWS_Shipment_Service::create_for_order($order));
    }

    public static function handle_retry(): void
    {
        $order = self::guard(self::ACTION_RETRY);

        // El reintento también acepta el RUT y la comuna corregidos: un rechazo
        // del courier por datos se arregla desde el mismo panel.
        self::store_receiver_data($order);

        self::finish($order, MCWS_Shipment_Service::resubmit_order($order));
    }

    /**
     * Guarda el RUT y la comuna que llegan del panel, si vienen.
     */
    private static function store_receiver_data(WC_Order $order): void
    {
        $rut = isset($_POST['mcws_rut']) ? sanitize_text_field((string) wp_unslash($_POST['mcws_rut'])) : '';
        $commune_code = isset($_POST['mcws_commune_code']) ? sanitize_text_field((string) wp_unslash($_POST['mcws_commune_code'])) : '';
        $commune_name = isset($_POST['mcws_commune_name']) ? sanitize_text_field((string) wp_unslash($_POST['mcws_commune_name'])) : '';

        $changed = false;

        if ($rut !== '') {
            // El RUT es el `_billing_rut` del pedido: se guarda ahí para que la
            // próxima emisión (y el resto del plugin) lo encuentre en el mismo
            // lugar que el checkout.
            $order->update_meta_data('_billing_rut', $rut);
            $changed = true;
        }

        if ($commune_code !== '' && preg_match('/^[0-9A-Za-z\-]+$/', $commune_code) === 1) {
            if ($commune_name === '') {
                // The select only posts the code.
                $options = MCWS_Shipment_Service::get_commune_options($order);
                $names = array_column($options['communes'], 'name', 'code');
                $commune_name = (string) ($names[$commune_code] ?? '');
            }
            $order->update_meta_data(MCWS_Shipment_Service::META_COMMUNE_CODE, $commune_code);
            $order->update_meta_data(MCWS_Shipment_Service::META_COMMUNE_NAME, $commune_name);
            $changed = true;
        }

        if ($changed) {
            $order->save();
        }
    }

    public static function handle_sync(): void
    {
        $order = self::guard(self::ACTION_SYNC);

        self::finish($order, MCWS_Shipment_Service::sync_order($order));
    }

    /**
     * Notices del panel. Se reusa el canal por usuario que ya usa el admin del
     * plugin, pero sólo se imprime en las pantallas de pedido: si el redirect
     * cae en otra pantalla el aviso queda para la próxima visita al pedido.
     */
    public static function render_notice(): void
    {
        if (!function_exists('get_current_screen')) {
            return;
        }

        $screen = get_current_screen();
        if (!is_object($screen) || !isset($screen->id)) {
            return;
        }

        $post_type = isset($screen->post_type) ? (string) $screen->post_type : '';
        $is_order_screen = $screen->id === 'woocommerce_page_wc-orders'
            || $screen->id === 'shop_order'
            || in_array($post_type, array('shop_order', 'shop_order_placehold'), true);

        if (!$is_order_screen) {
            return;
        }

        MCWS_Admin_Page_Renderer::render_admin_notice();
    }

    /**
     * @param array{ok: bool, status: int, shipment_id: int, message: string, error: string, error_code: string, conflict: bool} $result
     */
    private static function finish(WC_Order $order, array $result): void
    {
        MCWS_Admin_Page_Renderer::set_notice($result['ok'] ? 'success' : 'error', $result['message']);

        $url = (string) $order->get_edit_order_url();
        wp_safe_redirect($url !== '' ? $url : admin_url());
        exit;
    }

    /**
     * Permiso + nonce del pedido antes de tocar nada. Devuelve el pedido ya
     * validado o corta la ejecución.
     */
    private static function guard(string $action): WC_Order
    {
        if (!current_user_can('edit_shop_orders')) {
            wp_die(esc_html__('Not authorized', 'clevers-shipping-for-multicouriers'));
        }

        $order_id = isset($_POST['mcws_order_id']) ? absint($_POST['mcws_order_id']) : 0;
        check_admin_referer($action . '_' . $order_id);

        $order = $order_id > 0 ? wc_get_order($order_id) : null;
        if (!$order instanceof WC_Order) {
            wp_die(esc_html__('Order not found.', 'clevers-shipping-for-multicouriers'));
        }

        return $order;
    }

    /**
     * Registra el formulario que van a usar los controles del panel y devuelve
     * su id. El formulario real se imprime en `render_forms()`.
     */
    private static function form_target(string $action, WC_Order $order): string
    {
        $id = 'mcws-' . sanitize_key($action) . '-' . $order->get_id();

        self::$forms[$id] = array(
            'action' => $action,
            'order_id' => (int) $order->get_id(),
        );

        return $id;
    }

    /**
     * Formularios vacíos del panel. Se imprimen al final de la página, fuera
     * del formulario del pedido: los controles se asocian con el atributo
     * `form` y el submit va a admin-post.php sin anidar formularios.
     */
    public static function render_forms(): void
    {
        foreach (self::$forms as $id => $form) {
            echo '<form id="' . esc_attr($id) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:none;">';
            echo '<input type="hidden" name="action" value="' . esc_attr($form['action']) . '" />';
            echo '<input type="hidden" name="mcws_order_id" value="' . esc_attr((string) $form['order_id']) . '" />';
            // Not wp_nonce_field(): it adds id="_wpnonce", which the order form already uses.
            echo '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce($form['action'] . '_' . $form['order_id'])) . '" />';
            echo '</form>';
        }
    }

    private static function submit_button_html(string $form_id, string $label, string $class = 'secondary'): string
    {
        return '<button type="submit" form="' . esc_attr($form_id) . '" class="button ' . esc_attr($class) . '">' . esc_html($label) . '</button>';
    }

    /**
     * Pedido de la pantalla que se está renderizando.
     *
     * En la pantalla HPOS el id viaja en `?id=`; en la clásica viene en el post.
     *
     * @param mixed $post
     */
    private static function order_from_screen($post = null): ?WC_Order
    {
        if ($post instanceof WC_Order) {
            return $post;
        }

        $order_id = 0;
        if (is_object($post) && isset($post->ID)) {
            $order_id = absint($post->ID);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen context, only reading the order id being edited.
        if ($order_id <= 0 && isset($_GET['id'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen context.
            $order_id = absint($_GET['id']);
        }

        if ($order_id <= 0 || !function_exists('wc_get_order')) {
            return null;
        }

        $order = wc_get_order($order_id);

        return $order instanceof WC_Order ? $order : null;
    }

    private static function status_label(string $status): string
    {
        if ($status === '') {
            return __('Pending', 'clevers-shipping-for-multicouriers');
        }

        $labels = array(
            'queued' => __('Queued', 'clevers-shipping-for-multicouriers'),
            'emitting' => __('Emitting', 'clevers-shipping-for-multicouriers'),
            'submitted' => __('Submitted', 'clevers-shipping-for-multicouriers'),
            'in_transit' => __('In transit', 'clevers-shipping-for-multicouriers'),
            'delivered' => __('Delivered', 'clevers-shipping-for-multicouriers'),
            'failed' => __('Failed', 'clevers-shipping-for-multicouriers'),
            'unknown' => __('Unknown', 'clevers-shipping-for-multicouriers'),
            'cancelled' => __('Cancelled', 'clevers-shipping-for-multicouriers'),
        );

        return $labels[$status] ?? $status;
    }

    /**
     * Clase de estado de WooCommerce para el badge (`mark.order-status`). Se
     * reusan los estados nativos para no cargar CSS propio; los estados de
     * envío que WooCommerce no conoce se mapean al más parecido.
     */
    private static function badge_status_class(string $status): string
    {
        if (in_array($status, array('submitted', 'in_transit'), true)) {
            return 'processing';
        }
        if ($status === 'delivered') {
            return 'completed';
        }
        if ($status === 'failed') {
            return 'failed';
        }
        if ($status === 'cancelled') {
            return 'cancelled';
        }

        return 'on-hold';
    }
}
