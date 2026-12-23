<?php
/**
 * Legacy-runner checks for the shipment endpoints of MCWS_Api_Client (A7).
 *
 * Same subject as tests/ShipmentClientTest.php: the PHPUnit suite has the full
 * matrix, this file keeps `php tests/run-all.php` meaningful for the
 * environments that only run the light suite.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/class-mcws-logger.php';
require_once dirname(__DIR__) . '/includes/class-mcws-api-client.php';

const MCWS_TEST_SHIPMENT_TOKEN = 'mcws_test_token_legacy';
const MCWS_TEST_SHIPMENT_URL = 'https://app.multicouriers.cl/api/';

mcws_test_reset_http();

mcws_test_queue_http(200, array(
    'success' => true,
    'data' => array('id' => 91, 'status' => 'submitted', 'tracking_number' => '987654'),
));

$mcws_client = new MCWS_Api_Client(MCWS_TEST_SHIPMENT_URL, MCWS_TEST_SHIPMENT_TOKEN);
$mcws_shipment = $mcws_client->get_shipment(91);

mcws_assert_true($mcws_shipment['ok'], 'GET /shipments/{id} responde ok');
mcws_assert_same(91, $mcws_shipment['shipment']['id'], 'GET /shipments/{id} devuelve el envio');

$mcws_request = mcws_test_http_log();
$mcws_request = $mcws_request[count($mcws_request) - 1];
$mcws_headers = $mcws_request['args']['headers'];

mcws_assert_same('GET', $mcws_request['method'], 'La consulta es un GET');
mcws_assert_false(isset($mcws_request['args']['body']), 'Un GET no lleva body');

mcws_assert_same(
    hash_hmac('sha256', $mcws_headers['X-MC-Timestamp'] . "\n" . $mcws_headers['X-MC-Nonce'] . "\n", MCWS_TEST_SHIPMENT_TOKEN),
    $mcws_headers['X-MC-Signature'],
    'El GET firma el body vacio (no "[]" ni "{}")'
);
mcws_assert_true(
    hash_hmac('sha256', $mcws_headers['X-MC-Timestamp'] . "\n" . $mcws_headers['X-MC-Nonce'] . "\n[]", MCWS_TEST_SHIPMENT_TOKEN) !== $mcws_headers['X-MC-Signature'],
    'Firmar "[]" produce otra firma'
);

// 202 alta
mcws_test_reset_http();
mcws_test_queue_http(202, array('success' => true, 'data' => array('id' => 92, 'status' => 'queued')));
$mcws_created = $mcws_client->create_shipment(array('reference' => '1234', 'courier' => 'starken'));
mcws_assert_true($mcws_created['ok'], '202 es alta correcta');
mcws_assert_same(92, $mcws_created['shipment']['id'], 'El alta devuelve el id nuevo');

// 200 replay
mcws_test_reset_http();
mcws_test_queue_http(200, array('success' => true, 'data' => array('id' => 92, 'status' => 'queued')));
$mcws_replay = $mcws_client->create_shipment(array('reference' => '1234', 'courier' => 'starken'));
mcws_assert_true($mcws_replay['ok'], '200 es replay idempotente, no error');

// 409 conflicto con id existente
mcws_test_reset_http();
mcws_test_queue_http(409, array(
    'success' => false,
    'message' => 'Ya existe un envio para esta referencia con otros datos.',
    'error_code' => 'reference_conflict',
    'data' => array('id' => 77, 'status' => 'submitted'),
));
$mcws_conflict = $mcws_client->create_shipment(array('reference' => '1234', 'courier' => 'starken'));
mcws_assert_false($mcws_conflict['ok'], '409 no es exito');
mcws_assert_true($mcws_conflict['conflict'], '409 se marca como conflicto');
mcws_assert_same(77, $mcws_conflict['shipment']['id'], 'El 409 devuelve el id existente');

// 401 legible
mcws_test_reset_http();
mcws_test_queue_http(401, '');
$mcws_unauthorized = $mcws_client->get_shipment(91);
mcws_assert_false($mcws_unauthorized['ok'], '401 es error');
mcws_assert_true(
    strpos($mcws_unauthorized['error'], 'API key') !== false,
    'El 401 explica que la API key fue rechazada'
);

// 429 legible
mcws_test_reset_http();
mcws_test_queue_http(429, array('error' => ''));
$mcws_limited = $mcws_client->get_shipment(91);
mcws_assert_true(
    strpos($mcws_limited['error'], 'usage limit') !== false,
    'El 429 explica el limite de uso'
);

mcws_test_reset_http();

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI test output.
fwrite(STDOUT, "OK: shipment-client-test.php" . PHP_EOL);
