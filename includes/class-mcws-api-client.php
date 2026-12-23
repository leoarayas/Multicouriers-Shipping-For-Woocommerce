<?php

if (!defined('ABSPATH')) {
    exit;
}

class MCWS_Api_Client
{
    private const CIRCUIT_FAIL_THRESHOLD = 3;
    private const CIRCUIT_OPEN_SECONDS = 120;

    private string $base_url;
    private string $token;

    public function __construct(string $base_url, string $token)
    {
        $this->base_url = trailingslashit($base_url);
        $this->token = trim($token);
    }

    public function quote(array $payload, int $cache_minutes = 5, bool $use_cache = true): array
    {
        if ($this->is_circuit_open()) {
            MCWS_Logger::warning('Circuit breaker abierto, evitando llamada API', array('base_url' => $this->base_url));
            return array(
                'ok' => false,
                'error' => __('Temporarily paused due to consecutive errors. Try again in a few minutes.', 'clevers-shipping-for-multicouriers'),
                'rates' => array(),
                'correlation_id' => '',
            );
        }

        if ($use_cache && $cache_minutes > 0) {
            $cached = $this->get_cached_quote($payload, $cache_minutes);
            if (is_array($cached)) {
                MCWS_Logger::info('Cotizacion obtenida desde cache', array('cache_minutes' => $cache_minutes, 'correlation_id' => $cached['correlation_id'] ?? ''));
                return $cached;
            }
        }

        $url = $this->base_url . 'v1/quotes';
        $store_domain = $this->resolve_store_domain();
        $json_body = wp_json_encode($payload);
        $attempts = 3;
        $backoff_ms = array(200, 500);

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $correlationId = $this->generate_correlation_id();
            $signature_headers = $this->build_signature_headers($json_body);
            $args = array(
                'method' => 'POST',
                'timeout' => 20,
                'headers' => array(
                    'Authorization' => 'Bearer ' . $this->token,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                    'X-MC-Store-Domain' => (string) $store_domain,
                    'X-MC-Timestamp' => $signature_headers['timestamp'],
                    'X-MC-Nonce' => $signature_headers['nonce'],
                    'X-MC-Signature' => $signature_headers['signature'],
                    'X-MC-Correlation-ID' => $correlationId,
                ) + $this->site_context_headers(),
                'body' => $json_body,
                'data_format' => 'body',
            );

            $response = wp_remote_post($url, $args);

            if (is_wp_error($response)) {
                if ($attempt < $attempts) {
                    $this->backoff_sleep($backoff_ms[$attempt - 1] ?? 700);
                    continue;
                }

                $result = array(
                    'ok' => false,
                    'error' => $response->get_error_message(),
                    'rates' => array(),
                    'correlation_id' => $correlationId,
                );
                MCWS_Logger::error('Error HTTP en cotizacion', array('error' => $result['error'], 'correlation_id' => $correlationId));
                $this->mark_failure();
                return $result;
            }

            $status = (int) wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);
            $data = json_decode($body, true);
            $correlation = $this->extract_correlation_id($response, $data, $correlationId);

            if ($status >= 500 && $attempt < $attempts) {
                $this->backoff_sleep($backoff_ms[$attempt - 1] ?? 700);
                continue;
            }

            if ($status < 200 || $status >= 300 || !is_array($data)) {
                $result = array(
                    'ok' => false,
                    'error' => is_array($data) && isset($data['error']) ? (string) $data['error'] : __('Error consulting Multicouriers.', 'clevers-shipping-for-multicouriers'),
                    'rates' => array(),
                    'correlation_id' => $correlation,
                );
                MCWS_Logger::warning('Respuesta invalida de cotizacion', array('status' => $status, 'error' => $result['error'], 'correlation_id' => $correlation));
                $this->mark_failure();
                return $result;
            }

            $result = array(
                'ok' => true,
                'error' => '',
                'rates' => isset($data['rates']) && is_array($data['rates'])
                    ? $data['rates']
                    : (isset($data['data']['rates']) && is_array($data['data']['rates']) ? $data['data']['rates'] : array()),
                'correlation_id' => $correlation,
            );

            $this->mark_success();

            if ($use_cache && $cache_minutes > 0) {
                $this->set_cached_quote($payload, $result, $cache_minutes);
            }

            return $result;
        }

        $this->mark_failure();
        return array(
            'ok' => false,
            'error' => __('It was not possible to quote at this time.', 'clevers-shipping-for-multicouriers'),
            'rates' => array(),
            'correlation_id' => '',
        );
    }

    public function rotate_token(): array
    {
        $url = $this->base_url . 'v1/token/rotate';
        $store_domain = $this->resolve_store_domain();
        $body = wp_json_encode(array('rotate' => true));
        $signature = $this->build_signature_headers($body);
        $correlationId = $this->generate_correlation_id();

        $response = wp_remote_post($url, array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $this->token,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'X-MC-Store-Domain' => (string) $store_domain,
                'X-MC-Timestamp' => $signature['timestamp'],
                'X-MC-Nonce' => $signature['nonce'],
                'X-MC-Signature' => $signature['signature'],
                'X-MC-Correlation-ID' => $correlationId,
            ) + $this->site_context_headers(),
            'body' => $body,
            'data_format' => 'body',
        ));

        if (is_wp_error($response)) {
            return array('ok' => false, 'error' => $response->get_error_message(), 'new_key' => '', 'correlation_id' => $correlationId);
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        $data = json_decode($raw, true);
        $correlation = $this->extract_correlation_id($response, $data, $correlationId);

        if ($status < 200 || $status >= 300 || !is_array($data) || empty($data['new_key'])) {
            return array(
                'ok' => false,
                'error' => is_array($data) && isset($data['error']) ? (string) $data['error'] : __('Could not rotate token.', 'clevers-shipping-for-multicouriers'),
                'new_key' => '',
                'correlation_id' => $correlation,
            );
        }

        return array('ok' => true, 'error' => '', 'new_key' => (string) $data['new_key'], 'correlation_id' => $correlation);
    }

    public function get_token_rotations(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $url = $this->base_url . 'v1/token/rotations?limit=' . $limit;
        $store_domain = $this->resolve_store_domain();
        $body = '';
        $signature = $this->build_signature_headers($body);
        $correlationId = $this->generate_correlation_id();

        $response = wp_remote_get($url, array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $this->token,
                'Accept' => 'application/json',
                'X-MC-Store-Domain' => (string) $store_domain,
                'X-MC-Timestamp' => $signature['timestamp'],
                'X-MC-Nonce' => $signature['nonce'],
                'X-MC-Signature' => $signature['signature'],
                'X-MC-Correlation-ID' => $correlationId,
            ) + $this->site_context_headers(),
        ));

        if (is_wp_error($response)) {
            return array('ok' => false, 'error' => $response->get_error_message(), 'rotations' => array(), 'correlation_id' => $correlationId);
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        $data = json_decode($raw, true);
        $correlation = $this->extract_correlation_id($response, $data, $correlationId);

        if ($status < 200 || $status >= 300 || !is_array($data)) {
            return array(
                'ok' => false,
                'error' => is_array($data) && isset($data['error']) ? (string) $data['error'] : __('Could not get rotation history.', 'clevers-shipping-for-multicouriers'),
                'rotations' => array(),
                'correlation_id' => $correlation,
            );
        }

        return array(
            'ok' => true,
            'error' => '',
            'rotations' => isset($data['rotations']) && is_array($data['rotations']) ? $data['rotations'] : array(),
            'correlation_id' => $correlation,
        );
    }

    public function get_project_status(): array
    {
        $url = $this->base_url . 'v1/project/status';
        $store_domain = $this->resolve_store_domain();
        $body = '';
        $signature = $this->build_signature_headers($body);
        $correlationId = $this->generate_correlation_id();

        $response = wp_remote_get($url, array(
            'timeout' => 20,
            'headers' => array(
                'Authorization' => 'Bearer ' . $this->token,
                'Accept' => 'application/json',
                'X-MC-Store-Domain' => (string) $store_domain,
                'X-MC-Timestamp' => $signature['timestamp'],
                'X-MC-Nonce' => $signature['nonce'],
                'X-MC-Signature' => $signature['signature'],
                'X-MC-Correlation-ID' => $correlationId,
            ) + $this->site_context_headers(),
        ));

        if (is_wp_error($response)) {
            return array('ok' => false, 'error' => $response->get_error_message(), 'project' => array(), 'correlation_id' => $correlationId);
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $raw = wp_remote_retrieve_body($response);
        $data = json_decode($raw, true);
        $correlation = $this->extract_correlation_id($response, $data, $correlationId);

        if ($status < 200 || $status >= 300 || !is_array($data) || empty($data['project']) || !is_array($data['project'])) {
            return array(
                'ok' => false,
                'error' => is_array($data) && isset($data['error']) ? (string) $data['error'] : __('Could not get project status.', 'clevers-shipping-for-multicouriers'),
                'project' => array(),
                'correlation_id' => $correlation,
            );
        }

        return array('ok' => true, 'error' => '', 'project' => $data['project'], 'correlation_id' => $correlation);
    }

    public function ping_cities(): array
    {
        $url = $this->base_url . 'chile/cities';
        $correlationId = $this->generate_correlation_id();
        $response = wp_remote_get($url, array(
            'timeout' => 10,
            'headers' => array(
                'Accept' => 'application/json',
                'X-MC-Correlation-ID' => $correlationId,
            ),
        ));

        if (is_wp_error($response)) {
            return array('ok' => false, 'status' => 0, 'error' => $response->get_error_message(), 'correlation_id' => $correlationId);
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $correlation = $this->extract_correlation_id($response, null, $correlationId);

        return array('ok' => $status >= 200 && $status < 300, 'status' => $status, 'error' => '', 'correlation_id' => $correlation);
    }

    /**
     * Alta de un envío (`POST /v1/shipments`).
     *
     * 202 es alta nueva, 200 es replay idempotente (ya existía con el mismo
     * payload) y 409 es conflicto de referencia (el payload cambió sobre un
     * envío que ya no es editable). Los tres traen el envío en `data`, así que
     * los tres se leen igual: un 409 no es un error de transporte, es un
     * envío existente con otros datos. El `id` sirve para sincronizar en vez
     * de seguir creando.
     *
     * Decisión: los envíos **no** pasan por el circuit breaker de las
     * cotizaciones. Una cotización se puede omitir ("no hay tarifas ahora");
     * una emisión no. Con el circuito abierto, este método tendría que
     * devolver un error inventado y el panel no podría distinguirlo de un
     * rechazo real de Multicouriers, que es justo el dato que el operador
     * necesita para decidir entre corregir datos y reintentar. Tampoco
     * reintenta solo: un timeout puede haber creado la orden de flete, y quien
     * resuelve esa ambigüedad es el estado `unknown` del servidor, no el
     * cliente.
     *
     * @param array<string, mixed> $payload Contrato en `docs/envios-etiquetas-y-tracking.md` §5.
     * @return array{ok: bool, status: int, shipment: array<string, mixed>, error: string, error_code: string, conflict: bool, correlation_id: string}
     */
    public function create_shipment(array $payload): array
    {
        $result = $this->build_shipment_result(
            $this->send('POST', $this->base_url . 'v1/shipments', (string) wp_json_encode($payload))
        );

        $context = array(
            'status' => $result['status'],
            'error_code' => $result['error_code'],
            'correlation_id' => $result['correlation_id'],
        );

        if ($result['ok']) {
            $context['shipment_id'] = (int) ($result['shipment']['id'] ?? 0);
            $context['outcome'] = $result['status'] === 200 ? 'replay' : 'created';
            MCWS_Logger::info('Envio aceptado por Multicouriers', $context);
        } elseif ($result['conflict']) {
            $context['existing_shipment_id'] = (int) ($result['shipment']['id'] ?? 0);
            MCWS_Logger::warning('Conflicto de referencia al crear envio', $context);
        } else {
            MCWS_Logger::warning('Alta de envio rechazada', $context);
        }

        return $result;
    }

    /**
     * Estado de un envío (`GET /v1/shipments/{id}`). Nunca llama al courier:
     * lee lo persistido en Multicouriers.
     *
     * @return array{ok: bool, status: int, shipment: array<string, mixed>, error: string, error_code: string, conflict: bool, correlation_id: string}
     */
    public function get_shipment(int $id): array
    {
        $id = max(1, $id);

        return $this->build_shipment_result($this->send('GET', $this->base_url . 'v1/shipments/' . $id));
    }

    /**
     * Tracking de un envío (`GET /v1/shipments/{id}/tracking`).
     *
     * `refresh` pide despachar la sincronización contra el courier; el
     * servidor respeta su ventana de cache, así que no es un bypass.
     *
     * @return array{ok: bool, status: int, tracking: array<string, mixed>, tracking_number: string, events: array<int, mixed>, error: string, error_code: string, correlation_id: string}
     */
    public function get_tracking(int $id, bool $refresh = false): array
    {
        $id = max(1, $id);
        $url = $this->base_url . 'v1/shipments/' . $id . '/tracking';
        if ($refresh) {
            $url .= '?refresh=1';
        }

        $result = $this->build_shipment_result($this->send('GET', $url));
        $tracking = $result['shipment'];

        return array(
            'ok' => $result['ok'],
            'status' => $result['status'],
            'tracking' => $tracking,
            'tracking_number' => isset($tracking['tracking_number']) ? (string) $tracking['tracking_number'] : '',
            'events' => isset($tracking['events']) && is_array($tracking['events']) ? $tracking['events'] : array(),
            'error' => $result['error'],
            'error_code' => $result['error_code'],
            'correlation_id' => $result['correlation_id'],
        );
    }

    /**
     * Reencola un envío `failed` (`POST /v1/shipments/{id}/resubmit`).
     *
     * El servidor hace la transición de forma atómica y limita los intentos;
     * un 409 acá significa que el envío no está en `failed` (o quedó en
     * `unknown`, que exige reconciliar antes de reintentar).
     *
     * @return array{ok: bool, status: int, shipment: array<string, mixed>, error: string, error_code: string, conflict: bool, correlation_id: string}
     */
    public function resubmit_shipment(int $id): array
    {
        $id = max(1, $id);

        return $this->build_shipment_result($this->send('POST', $this->base_url . 'v1/shipments/' . $id . '/resubmit'));
    }

    /**
     * Cierra a mano la ambigüedad de un envío `unknown`
     * (`POST /v1/shipments/{id}/resolve`).
     *
     * @return array{ok: bool, status: int, shipment: array<string, mixed>, error: string, error_code: string, conflict: bool, correlation_id: string}
     */
    public function resolve_shipment(
        int $id,
        bool $emitted,
        ?string $providerShipmentId = null,
        ?string $trackingNumber = null
    ): array {
        $payload = array('emitted' => $emitted);
        if ($providerShipmentId !== null && trim($providerShipmentId) !== '') {
            $payload['provider_shipment_id'] = trim($providerShipmentId);
        }
        if ($trackingNumber !== null && trim($trackingNumber) !== '') {
            $payload['tracking_number'] = trim($trackingNumber);
        }

        return $this->build_shipment_result($this->send(
            'POST',
            $this->base_url . 'v1/shipments/' . max(1, $id) . '/resolve',
            (string) wp_json_encode($payload)
        ));
    }

    /**
     * Comunas de una ciudad, con el código que usa el courier para emitir
     * (`GET /v1/communes?city_code=<code>`).
     *
     * @return array{ok: bool, status: int, communes: array<int, array<string, mixed>>, error: string, error_code: string, correlation_id: string}
     */
    public function get_communes(string $city_code): array
    {
        $city_code = trim($city_code);
        if ($city_code === '') {
            return array(
                'ok' => false,
                'status' => 0,
                'communes' => array(),
                'error' => __('A city code is required to list the communes.', 'clevers-shipping-for-multicouriers'),
                'error_code' => 'missing_city_code',
                'correlation_id' => '',
            );
        }

        $response = $this->send('GET', $this->base_url . 'v1/communes?city_code=' . rawurlencode($city_code));
        $data = $response['data'];
        $communes = isset($data['data']) && is_array($data['data']) ? $data['data'] : array();

        return array(
            'ok' => $response['error'] === '' && $response['status'] >= 200 && $response['status'] < 300,
            'status' => (int) $response['status'],
            'communes' => $communes,
            'error' => $response['error'] !== '' ? $response['error'] : $this->extract_error_message((int) $response['status'], $data),
            'error_code' => isset($data['error_code']) && is_string($data['error_code']) ? trim($data['error_code']) : '',
            'correlation_id' => $response['correlation_id'],
        );
    }

    /**
     * Catálogo público de ciudades con su código de courier
     * (`GET /cities/courier`). No lleva firma ni token: es público y no expone
     * datos del proyecto. Sirve para traducir la comuna del pedido al
     * `city_code` que pide `/v1/communes`.
     *
     * @return array{ok: bool, status: int, cities: array<int, array<string, mixed>>, error: string, correlation_id: string}
     */
    public function get_courier_cities(): array
    {
        $response = $this->send('GET', $this->base_url . 'cities/courier', '', false);
        $data = $response['data'];
        $cities = isset($data['data']) && is_array($data['data']) ? $data['data'] : array();

        return array(
            'ok' => $response['error'] === '' && $response['status'] >= 200 && $response['status'] < 300,
            'status' => (int) $response['status'],
            'cities' => $cities,
            'error' => $response['error'],
            'correlation_id' => $response['correlation_id'],
        );
    }

    /**
     * Request firmado (o público) contra la API de Multicouriers.
     *
     * El middleware del servidor firma el **body crudo**. En los GET el body es
     * la cadena vacía: firmar `[]` o `{}` responde 401.
     *
     * @return array{status: int, data: array<string, mixed>|null, error: string, correlation_id: string}
     */
    private function send(string $method, string $url, string $body = '', bool $signed = true): array
    {
        $correlation_id = $this->generate_correlation_id();
        $headers = array(
            'Accept' => 'application/json',
            'X-MC-Correlation-ID' => $correlation_id,
        );

        if ($signed) {
            $signature = $this->build_signature_headers($body);
            $headers = array(
                'Authorization' => 'Bearer ' . $this->token,
                'X-MC-Store-Domain' => $this->resolve_store_domain(),
                'X-MC-Timestamp' => $signature['timestamp'],
                'X-MC-Nonce' => $signature['nonce'],
                'X-MC-Signature' => $signature['signature'],
            ) + $headers + $this->site_context_headers();
        }

        $args = array(
            'method' => $method,
            'timeout' => 20,
            'headers' => $headers,
        );

        if ($method === 'GET') {
            $response = wp_remote_get($url, $args);
        } else {
            if ($body !== '') {
                $args['headers']['Content-Type'] = 'application/json';
            }
            $args['body'] = $body;
            $args['data_format'] = 'body';
            $response = wp_remote_post($url, $args);
        }

        if (is_wp_error($response)) {
            return array(
                'status' => 0,
                'data' => null,
                'error' => $response->get_error_message(),
                'correlation_id' => $correlation_id,
            );
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $raw = (string) wp_remote_retrieve_body($response);
        $data = json_decode($raw, true);
        $correlation = $this->extract_correlation_id($response, is_array($data) ? $data : null, $correlation_id);

        return array(
            'status' => $status,
            'data' => is_array($data) ? $data : null,
            'error' => '',
            'correlation_id' => $correlation,
        );
    }

    /**
     * Normaliza la respuesta de un endpoint de envíos al contrato que consumen
     * el servicio y el panel del pedido.
     *
     * @param array{status: int, data: array<string, mixed>|null, error: string, correlation_id: string} $response
     * @return array{ok: bool, status: int, shipment: array<string, mixed>, error: string, error_code: string, conflict: bool, correlation_id: string}
     */
    private function build_shipment_result(array $response): array
    {
        $status = (int) $response['status'];
        $data = $response['data'];
        $correlation = (string) $response['correlation_id'];
        $shipment = isset($data['data']) && is_array($data['data']) ? $data['data'] : array();
        $error_code = isset($data['error_code']) && is_string($data['error_code']) ? trim($data['error_code']) : '';

        if ((string) $response['error'] !== '') {
            return array(
                'ok' => false,
                'status' => 0,
                'shipment' => array(),
                'error' => sprintf(
                    /* translators: %s: transport error returned by WordPress. */
                    __('Could not reach Multicouriers: %s', 'clevers-shipping-for-multicouriers'),
                    (string) $response['error']
                ),
                'error_code' => 'transport',
                'conflict' => false,
                'correlation_id' => $correlation,
            );
        }

        if ($status >= 200 && $status < 300 && is_array($data)) {
            return array(
                'ok' => true,
                'status' => $status,
                'shipment' => $shipment,
                'error' => '',
                'error_code' => '',
                'conflict' => false,
                'correlation_id' => $correlation,
            );
        }

        return array(
            'ok' => false,
            'status' => $status,
            'shipment' => $shipment,
            'error' => $this->extract_error_message($status, $data),
            'error_code' => $error_code,
            'conflict' => $status === 409,
            'correlation_id' => $correlation,
        );
    }

    /**
     * Mensaje legible para el operador. Se prefiere el del servidor (nombra el
     * dato que falta); si no vino, se traduce el código HTTP a algo accionable
     * en vez de mostrar un número pelado.
     *
     * @param array<string, mixed>|null $data
     */
    private function extract_error_message(int $status, ?array $data): string
    {
        $message = '';
        if (is_array($data)) {
            foreach (array('message', 'error') as $key) {
                if (isset($data[$key]) && is_string($data[$key]) && trim($data[$key]) !== '') {
                    $message = trim($data[$key]);
                    break;
                }
            }
        }

        if ($message !== '' && $status === 422 && isset($data['errors']) && is_array($data['errors'])) {
            // El mensaje genérico de validación no dice qué campo falló.
            foreach ($data['errors'] as $field_errors) {
                if (is_array($field_errors) && isset($field_errors[0]) && is_string($field_errors[0]) && trim($field_errors[0]) !== '') {
                    return $message . ' ' . trim($field_errors[0]);
                }
                if (is_string($field_errors) && trim($field_errors) !== '') {
                    return $message . ' ' . trim($field_errors);
                }
            }
        }

        if ($message !== '') {
            return $message;
        }

        switch (true) {
            case $status === 401:
                return __('Multicouriers rejected the API key. Check the key on WooCommerce > Multicouriers Premium.', 'clevers-shipping-for-multicouriers');
            case $status === 403:
                return __('Multicouriers refused the request: the API key expired, the subscription is inactive or the store domain does not match the project.', 'clevers-shipping-for-multicouriers');
            case $status === 404:
                return __('That shipment does not exist in Multicouriers for this store.', 'clevers-shipping-for-multicouriers');
            case $status === 409:
                return __('Multicouriers reports a conflict with this shipment.', 'clevers-shipping-for-multicouriers');
            case $status === 422:
                return __('Multicouriers rejected the shipment data. Check the receiver data and the commune code.', 'clevers-shipping-for-multicouriers');
            case $status === 429:
                return __('The API usage limit for this key was reached. Try again later or raise the plan limit.', 'clevers-shipping-for-multicouriers');
            case $status >= 500:
                return __('Multicouriers is not available right now. Nothing was created; try again later.', 'clevers-shipping-for-multicouriers');
        }

        return sprintf(
            /* translators: %d: HTTP status code. */
            __('Multicouriers responded with HTTP %d.', 'clevers-shipping-for-multicouriers'),
            $status
        );
    }

    private function get_cached_quote(array $payload, int $cache_minutes): ?array
    {
        $key = $this->get_quote_cache_key($payload);
        $cached = get_transient($key);
        if (!is_array($cached)) {
            return null;
        }

        return $cached;
    }

    private function set_cached_quote(array $payload, array $result, int $cache_minutes): void
    {
        $key = $this->get_quote_cache_key($payload);
        set_transient($key, $result, max(1, $cache_minutes) * MINUTE_IN_SECONDS);
    }

    private function get_quote_cache_key(array $payload): string
    {
        return 'mcws_quote_' . md5(
            $this->base_url
            . '|'
            . $this->token
            . '|'
            . $this->resolve_store_domain()
            . '|'
            . (string) get_current_blog_id()
            . '|'
            . wp_json_encode($payload)
        );
    }

    private function build_signature_headers(string $json_body): array
    {
        $timestamp = (string) time();
        $nonce = wp_generate_uuid4();
        $signature_payload = $timestamp . "\n" . $nonce . "\n" . $json_body;
        $signature = hash_hmac('sha256', $signature_payload, $this->token);

        return array(
            'timestamp' => $timestamp,
            'nonce' => $nonce,
            'signature' => $signature,
        );
    }

    private function generate_correlation_id(): string
    {
        return 'mcws-' . wp_generate_uuid4();
    }

    private function extract_correlation_id($response, ?array $data, string $fallback): string
    {
        $correlation = wp_remote_retrieve_header($response, 'x-mc-correlation-id');
        if (!is_string($correlation) || $correlation === '') {
            $correlation = is_array($data) && isset($data['correlation_id']) ? (string) $data['correlation_id'] : $fallback;
        }

        return $correlation;
    }

    private function backoff_sleep(int $milliseconds): void
    {
        if ($milliseconds <= 0) {
            return;
        }

        usleep($milliseconds * 1000);
    }

    private function get_circuit_key(): string
    {
        return 'mcws_circuit_' . md5(
            $this->base_url
            . '|'
            . $this->token
            . '|'
            . $this->resolve_store_domain()
            . '|'
            . (string) get_current_blog_id()
        );
    }

    private function resolve_store_domain(): string
    {
        $host = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field((string) wp_unslash($_SERVER['HTTP_HOST'])) : '';
        $host = strtolower(trim($host));
        if ($host !== '') {
            return preg_replace('/:\d+$/', '', $host);
        }

        $fallback = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        return strtolower(trim($fallback));
    }

    private function site_context_headers(): array
    {
        return array(
            'X-MC-WP-Blog-ID' => (string) get_current_blog_id(),
            'X-MC-WP-Home-URL' => (string) home_url('/'),
        );
    }

    private function is_circuit_open(): bool
    {
        $state = get_transient($this->get_circuit_key());
        if (!is_array($state)) {
            return false;
        }

        $open_until = isset($state['open_until']) ? (int) $state['open_until'] : 0;
        return $open_until > time();
    }

    private function mark_failure(): void
    {
        $key = $this->get_circuit_key();
        $state = get_transient($key);
        if (!is_array($state)) {
            $state = array('failures' => 0, 'open_until' => 0);
        }

        $state['failures'] = (int) ($state['failures'] ?? 0) + 1;

        if ($state['failures'] >= self::CIRCUIT_FAIL_THRESHOLD) {
            $state['open_until'] = time() + self::CIRCUIT_OPEN_SECONDS;
            $state['failures'] = 0;
            MCWS_Logger::warning('Circuit breaker activado', array('open_seconds' => self::CIRCUIT_OPEN_SECONDS));
        }

        set_transient($key, $state, self::CIRCUIT_OPEN_SECONDS);
    }

    private function mark_success(): void
    {
        delete_transient($this->get_circuit_key());
    }
}
