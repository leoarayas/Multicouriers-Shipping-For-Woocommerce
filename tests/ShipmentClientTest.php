<?php

declare(strict_types=1);

namespace MCWS\Tests;

use PHPUnit\Framework\TestCase;
use MCWS_Api_Client;

/**
 * Contrato de `MCWS_Api_Client` para envíos (A7): firma HMAC del body vacío en
 * los GET, lectura de 202 (alta), 200 (replay) y 409 (conflicto con id
 * existente), y mensajes legibles en 401/422/429.
 *
 * Sin red: cada request se encola con `mcws_test_queue_http()`.
 */
class ShipmentClientTest extends TestCase
{
    private const TOKEN = 'mcws_test_token_shipments';

    private const BASE_URL = 'https://app.multicouriers.cl/api/';

    protected function setUp(): void
    {
        parent::setUp();

        require_once dirname(__DIR__) . '/includes/class-mcws-logger.php';
        require_once dirname(__DIR__) . '/includes/class-mcws-api-client.php';

        mcws_test_reset_http();
    }

    private function client(): MCWS_Api_Client
    {
        return new MCWS_Api_Client(self::BASE_URL, self::TOKEN);
    }

    /**
     * Firma esperada por el middleware del servidor: `timestamp \n nonce \n body`.
     */
    private function expected_signature(string $body, array $headers): string
    {
        return hash_hmac(
            'sha256',
            $headers['X-MC-Timestamp'] . "\n" . $headers['X-MC-Nonce'] . "\n" . $body,
            self::TOKEN
        );
    }

    private function last_request(): array
    {
        $log = mcws_test_http_log();
        $this->assertNotEmpty($log, 'Se esperaba una llamada HTTP');

        return $log[count($log) - 1];
    }

    public function test_get_shipment_signs_the_empty_body(): void
    {
        mcws_test_queue_http(200, array(
            'success' => true,
            'data' => array('id' => 91, 'status' => 'submitted', 'tracking_number' => '987654'),
        ));

        $result = $this->client()->get_shipment(91);

        $this->assertTrue($result['ok']);
        $this->assertSame(200, $result['status']);
        $this->assertSame(91, $result['shipment']['id']);

        $request = $this->last_request();
        $this->assertSame('GET', $request['method']);
        $this->assertSame('https://app.multicouriers.cl/api/v1/shipments/91', $request['url']);
        $this->assertArrayNotHasKey('body', $request['args'], 'Un GET no lleva body');

        $headers = $request['args']['headers'];
        $this->assertSame('Bearer ' . self::TOKEN, $headers['Authorization']);
        $this->assertArrayHasKey('X-MC-Store-Domain', $headers);

        // Firmar la cadena vacía es lo que acepta el middleware.
        $this->assertSame($this->expected_signature('', $headers), $headers['X-MC-Signature']);

        // Y no es la firma de "[]" ni de "{}", que es el 401 que ya vimos.
        $this->assertNotSame($this->expected_signature('[]', $headers), $headers['X-MC-Signature']);
        $this->assertNotSame($this->expected_signature('{}', $headers), $headers['X-MC-Signature']);
    }

    public function test_get_tracking_signs_the_empty_body_and_asks_for_refresh(): void
    {
        mcws_test_queue_http(200, array(
            'success' => true,
            'data' => array(
                'status' => 'in_transit',
                'tracking_number' => '987654',
                'events' => array(
                    array('status' => 'in_transit', 'note' => 'En reparto', 'happened_at' => '2026-12-22T10:00:00-03:00'),
                ),
            ),
        ));

        $result = $this->client()->get_tracking(91, true);

        $this->assertTrue($result['ok']);
        $this->assertSame('in_transit', $result['tracking']['status']);
        $this->assertSame('987654', $result['tracking_number']);
        $this->assertCount(1, $result['events']);

        $request = $this->last_request();
        $this->assertSame('GET', $request['method']);
        $this->assertStringEndsWith('/v1/shipments/91/tracking?refresh=1', $request['url']);
        $this->assertArrayNotHasKey('body', $request['args']);
        $this->assertSame($this->expected_signature('', $request['args']['headers']), $request['args']['headers']['X-MC-Signature']);
    }

    public function test_create_shipment_202_is_a_new_shipment(): void
    {
        mcws_test_queue_http(202, array(
            'success' => true,
            'data' => array('id' => 91, 'status' => 'queued', 'reference' => '1234', 'courier' => 'starken'),
        ));

        $payload = array('reference' => '1234', 'courier' => 'starken', 'delivery_type' => 'home');
        $result = $this->client()->create_shipment($payload);

        $this->assertTrue($result['ok']);
        $this->assertSame(202, $result['status']);
        $this->assertFalse($result['conflict']);
        $this->assertSame(91, $result['shipment']['id']);
        $this->assertSame('queued', $result['shipment']['status']);

        $request = $this->last_request();
        $this->assertSame('POST', $request['method']);
        $this->assertSame('https://app.multicouriers.cl/api/v1/shipments', $request['url']);
        // El body firmado es exactamente el JSON enviado.
        $this->assertSame((string) wp_json_encode($payload), $request['args']['body']);
        $this->assertSame(
            $this->expected_signature((string) wp_json_encode($payload), $request['args']['headers']),
            $request['args']['headers']['X-MC-Signature']
        );
    }

    public function test_create_shipment_200_is_a_replay_of_the_same_payload(): void
    {
        mcws_test_queue_http(200, array(
            'success' => true,
            'data' => array('id' => 91, 'status' => 'queued', 'reference' => '1234', 'courier' => 'starken'),
        ));

        $result = $this->client()->create_shipment(array('reference' => '1234', 'courier' => 'starken'));

        $this->assertTrue($result['ok'], 'Un replay idempotente no es un error');
        $this->assertSame(200, $result['status']);
        $this->assertFalse($result['conflict']);
        $this->assertSame(91, $result['shipment']['id']);
        $this->assertSame('', $result['error']);
    }

    public function test_create_shipment_409_returns_the_existing_id(): void
    {
        mcws_test_queue_http(409, array(
            'success' => false,
            'message' => 'Ya existe un envio para esta referencia con otros datos.',
            'error_code' => 'reference_conflict',
            'data' => array('id' => 77, 'reference' => '1234', 'courier' => 'starken', 'status' => 'submitted'),
        ));

        $result = $this->client()->create_shipment(array('reference' => '1234', 'courier' => 'starken'));

        $this->assertFalse($result['ok']);
        $this->assertTrue($result['conflict']);
        $this->assertSame(409, $result['status']);
        $this->assertSame('reference_conflict', $result['error_code']);
        $this->assertSame(77, $result['shipment']['id'], 'El 409 trae el id existente en data');
        $this->assertNotSame('', $result['error']);
    }

    public function test_create_shipment_422_reports_the_validation_detail(): void
    {
        mcws_test_queue_http(422, array(
            'message' => 'Errores de validacion',
            'errors' => array(
                'receiver.commune_code' => array('The receiver.commune code field is required.'),
            ),
        ));

        $result = $this->client()->create_shipment(array('reference' => '1234'));

        $this->assertFalse($result['ok']);
        $this->assertSame(422, $result['status']);
        $this->assertStringContainsString('Errores de validacion', $result['error']);
        $this->assertStringContainsString('commune code field is required', $result['error']);
    }

    public function test_401_explains_that_the_api_key_was_rejected(): void
    {
        mcws_test_queue_http(401, '');

        $result = $this->client()->get_shipment(91);

        $this->assertFalse($result['ok']);
        $this->assertSame(401, $result['status']);
        $this->assertStringContainsString('API key', $result['error']);
    }

    public function test_429_explains_the_usage_limit(): void
    {
        mcws_test_queue_http(429, array('error' => ''));

        $result = $this->client()->get_shipment(91);

        $this->assertFalse($result['ok']);
        $this->assertSame(429, $result['status']);
        $this->assertStringContainsString('usage limit', $result['error']);
    }

    public function test_transport_error_is_flagged_as_transport(): void
    {
        mcws_test_queue_http_error('cURL error 28: Operation timed out');

        $result = $this->client()->get_shipment(91);

        $this->assertFalse($result['ok']);
        $this->assertSame(0, $result['status']);
        $this->assertSame('transport', $result['error_code']);
        $this->assertStringContainsString('cURL error 28', $result['error']);
    }

    public function test_resubmit_posts_signed_and_reads_the_new_status(): void
    {
        mcws_test_queue_http(202, array('success' => true, 'data' => array('id' => 91, 'status' => 'queued')));

        $result = $this->client()->resubmit_shipment(91);

        $this->assertTrue($result['ok']);
        $this->assertSame('queued', $result['shipment']['status']);

        $request = $this->last_request();
        $this->assertSame('POST', $request['method']);
        $this->assertStringEndsWith('/v1/shipments/91/resubmit', $request['url']);
        $this->assertSame($this->expected_signature('', $request['args']['headers']), $request['args']['headers']['X-MC-Signature']);
    }

    public function test_resolve_sends_only_the_provided_ids(): void
    {
        mcws_test_queue_http(200, array('success' => true, 'data' => array('id' => 91, 'status' => 'submitted')));

        $result = $this->client()->resolve_shipment(91, true, '12983', null);

        $this->assertTrue($result['ok']);

        $request = $this->last_request();
        $body = json_decode((string) $request['args']['body'], true);
        $this->assertTrue($body['emitted']);
        $this->assertSame('12983', $body['provider_shipment_id']);
        $this->assertArrayNotHasKey('tracking_number', $body);
    }

    public function test_get_communes_filters_by_city_code_and_signs_empty_body(): void
    {
        mcws_test_queue_http(200, array(
            'success' => true,
            'data' => array(
                array('id' => 632, 'name' => 'Santiago', 'code' => '3126', 'city_code' => '1'),
            ),
        ));

        $result = $this->client()->get_communes('1');

        $this->assertTrue($result['ok']);
        $this->assertCount(1, $result['communes']);
        $this->assertSame('3126', $result['communes'][0]['code']);

        $request = $this->last_request();
        $this->assertStringEndsWith('/v1/communes?city_code=1', $request['url']);
        $this->assertSame($this->expected_signature('', $request['args']['headers']), $request['args']['headers']['X-MC-Signature']);
    }

    public function test_courier_cities_is_public_and_unsigned(): void
    {
        mcws_test_queue_http(200, array(
            'success' => true,
            'data' => array(array('name' => 'Santiago', 'code' => '1', 'state' => 'CL-RM')),
        ));

        $result = $this->client()->get_courier_cities();

        $this->assertTrue($result['ok']);
        $this->assertSame('Santiago', $result['cities'][0]['name']);

        $headers = $this->last_request()['args']['headers'];
        $this->assertArrayNotHasKey('Authorization', $headers);
        $this->assertArrayNotHasKey('X-MC-Signature', $headers);
    }
}
