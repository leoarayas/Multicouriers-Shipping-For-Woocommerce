<?php

declare(strict_types=1);

namespace MCWS\Tests;

use DOMDocument;
use DOMXPath;
use MCWS_Order_Panel;
use MCWS_Shipment_Service;
use PHPUnit\Framework\TestCase;

/**
 * Order panel markup and the retry of a failed shipment. The WooCommerce order
 * is a small in-memory double and HTTP is queued, so nothing reaches the network.
 */
class OrderPanelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        require_once __DIR__ . '/order-stubs.php';
        foreach (array('logger', 'api-client', 'admin-settings', 'shipment-service', 'order-panel') as $file) {
            require_once dirname(__DIR__) . '/includes/class-mcws-' . $file . '.php';
        }

        mcws_test_reset_http();
        $GLOBALS['wp_test_options']['mcws_premium_settings'] = array('api_token' => 'mcws_test_token');

        $forms = new \ReflectionProperty(MCWS_Order_Panel::class, 'forms');
        $forms->setAccessible(true);
        $forms->setValue(null, array());
    }

    private function failed_order(): \WC_Order
    {
        return new \WC_Order(array(
            '_billing_rut' => '1-9',
            MCWS_Shipment_Service::META_SHIPMENT_ID => 91,
            MCWS_Shipment_Service::META_STATUS => 'failed',
            MCWS_Shipment_Service::META_COMMUNE_CODE => '3126',
            MCWS_Shipment_Service::META_COMMUNE_NAME => 'Santiago',
        ));
    }

    private function render_footer_forms(): DOMXPath
    {
        ob_start();
        MCWS_Order_Panel::render_forms();
        $html = (string) ob_get_clean();

        $document = new DOMDocument();
        $document->loadHTML('<html><body>' . $html . '</body></html>');

        return new DOMXPath($document);
    }

    public function test_every_panel_action_prints_a_form_with_a_valid_nonce(): void
    {
        $target = new \ReflectionMethod(MCWS_Order_Panel::class, 'form_target');
        $target->setAccessible(true);
        $order = $this->failed_order();
        $actions = array(MCWS_Order_Panel::ACTION_EMIT, MCWS_Order_Panel::ACTION_RETRY, MCWS_Order_Panel::ACTION_SYNC);

        foreach ($actions as $action) {
            $target->invoke(null, $action, $order);
        }

        $page = $this->render_footer_forms();
        $this->assertSame(3, $page->query('//form')->length);

        foreach ($actions as $action) {
            $form = $page->query('//form[input[@name="action" and @value="' . $action . '"]]')->item(0);
            $this->assertNotNull($form, $action);
            // Same action string that guard() hands to check_admin_referer().
            $this->assertSame(
                wp_create_nonce($action . '_5'),
                $page->evaluate('string(input[@name="_wpnonce"]/@value)', $form)
            );
            $this->assertSame('5', $page->evaluate('string(input[@name="mcws_order_id"]/@value)', $form));
        }
    }

    public function test_retry_sends_the_corrected_receiver_in_a_create(): void
    {
        $order = $this->failed_order();
        $order->update_meta_data('_billing_rut', '11111111-1');
        $order->update_meta_data(MCWS_Shipment_Service::META_COMMUNE_CODE, '4000');
        mcws_test_queue_http(202, array('success' => true, 'data' => array('id' => 91, 'status' => 'queued')));

        $result = MCWS_Shipment_Service::resubmit_order($order);

        $this->assertTrue($result['ok']);
        $log = mcws_test_http_log();
        $this->assertCount(1, $log);
        $this->assertStringEndsWith('/v1/shipments', $log[0]['url']);
        $body = json_decode($log[0]['args']['body'], true);
        $this->assertSame('11111111-1', $body['receiver']['rut']);
        $this->assertSame('4000', $body['receiver']['commune_code']);
        $this->assertSame('5', $body['reference']);
        $this->assertSame('queued', $order->get_meta(MCWS_Shipment_Service::META_STATUS));
    }

    public function test_retry_without_changes_falls_back_to_resubmit(): void
    {
        mcws_test_queue_http(200, array('success' => true, 'data' => array('id' => 91, 'status' => 'failed')));
        mcws_test_queue_http(202, array('success' => true, 'data' => array('id' => 91, 'status' => 'queued')));

        $result = MCWS_Shipment_Service::resubmit_order($this->failed_order());

        $this->assertTrue($result['ok']);
        $log = mcws_test_http_log();
        $this->assertCount(2, $log);
        $this->assertStringEndsWith('/v1/shipments/91/resubmit', $log[1]['url']);
    }

    public function test_retry_does_not_resubmit_a_shipment_that_already_moved_on(): void
    {
        $order = $this->failed_order();
        mcws_test_queue_http(200, array('success' => true, 'data' => array('id' => 91, 'status' => 'submitted')));

        MCWS_Shipment_Service::resubmit_order($order);

        $this->assertCount(1, mcws_test_http_log());
        $this->assertSame('submitted', $order->get_meta(MCWS_Shipment_Service::META_STATUS));
    }

    public function test_retry_stops_on_a_conflict(): void
    {
        mcws_test_queue_http(409, array(
            'success' => false,
            'message' => 'conflict',
            'error_code' => 'reference_conflict',
            'data' => array('id' => 91, 'status' => 'submitted'),
        ));

        $result = MCWS_Shipment_Service::resubmit_order($this->failed_order());

        $this->assertFalse($result['ok']);
        $this->assertCount(1, mcws_test_http_log());
    }
}
