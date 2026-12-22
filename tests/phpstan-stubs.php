<?php
/**
 * PHPStan stubs for Multicouriers Shipping for WooCommerce.
 *
 * @phpstan-ignore-file
 */

if (!defined('MINUTE_IN_SECONDS')) {
    define('MINUTE_IN_SECONDS', 60);
}
if (!defined('HOUR_IN_SECONDS')) {
    define('HOUR_IN_SECONDS', 3600);
}
if (!defined('DAY_IN_SECONDS')) {
    define('DAY_IN_SECONDS', 86400);
}
if (!defined('WEEK_IN_SECONDS')) {
    define('WEEK_IN_SECONDS', 604800);
}
if (!defined('MONTH_IN_SECONDS')) {
    define('MONTH_IN_SECONDS', 2592000);
}
if (!defined('YEAR_IN_SECONDS')) {
    define('YEAR_IN_SECONDS', 31536000);
}

class WC_Shipping_Method
{
    /** @var string */
    public $id = '';

    /** @var int */
    public $instance_id = 0;

    /** @var string */
    public $method_title = '';

    /** @var string */
    public $method_description = '';

    /** @var string */
    public $title = '';

    /** @var string */
    public $enabled = 'yes';

    /** @var array<string, mixed> */
    public $instance_form_fields = array();

    /** @var array<string> */
    public $supports = array();

    public function __construct($instance_id = 0) {}

    /**
     * @param string $key
     * @param mixed $empty_value
     * @return mixed
     */
    public function get_option($key, $empty_value = null)
    {
        return $empty_value;
    }

    public function init_settings(): void {}

    public function init_form_fields(): void {}

    /**
     * @param array<string, mixed> $args
     */
    public function add_rate($args = array()): void {}
}

class WC_Order
{
    /** @return int */
    public function get_id() { return 0; }

    /** @return string */
    public function get_billing_country() { return ''; }

    /** @return string */
    public function get_billing_postcode() { return ''; }

    /** @return string */
    public function get_billing_city() { return ''; }

    /** @return string */
    public function get_billing_state() { return ''; }

    /** @param string $postcode */
    public function set_billing_postcode($postcode): void {}

    /** @return string */
    public function get_shipping_country() { return ''; }

    /** @return string */
    public function get_shipping_city() { return ''; }

    /** @return string */
    public function get_shipping_state() { return ''; }

    /** @return string */
    public function get_shipping_postcode() { return ''; }

    /** @param string $postcode */
    public function set_shipping_postcode($postcode): void {}

    /** @return string */
    public function get_billing_first_name() { return ''; }

    /** @return string */
    public function get_shipping_first_name() { return ''; }

    /** @return string */
    public function get_billing_last_name() { return ''; }

    /** @return string */
    public function get_shipping_last_name() { return ''; }

    /** @return string */
    public function get_billing_email() { return ''; }

    /** @return string */
    public function get_billing_phone() { return ''; }

    /** @return string */
    public function get_shipping_phone() { return ''; }

    /** @return string */
    public function get_billing_address_1() { return ''; }

    /** @return string */
    public function get_shipping_address_1() { return ''; }

    /** @return string */
    public function get_billing_address_2() { return ''; }

    /** @return string */
    public function get_shipping_address_2() { return ''; }

    /** @return float */
    public function get_subtotal() { return 0.0; }

    /** @return string */
    public function get_edit_order_url() { return ''; }

    /** @return array<int, WC_Order_Item_Product> */
    public function get_items() { return array(); }

    /** @return array<int, WC_Order_Item_Shipping> */
    public function get_shipping_methods() { return array(); }

    /**
     * @param string $key
     * @param bool $single
     * @return mixed
     */
    public function get_meta($key = '', $single = true) { return ''; }

    /**
     * @param string $key
     * @param mixed $value
     */
    public function update_meta_data($key, $value): void {}

    /** @param string $key */
    public function delete_meta_data($key): void {}

    /** @return int */
    public function save() { return 0; }
}

class WC_Order_Item_Product
{
    /** @return int|float */
    public function get_quantity() { return 0; }

    /** @return string */
    public function get_name() { return ''; }

    /** @return WC_Product|null */
    public function get_product() { return null; }
}

class WC_Order_Item_Shipping
{
    /** @return string */
    public function get_method_title() { return ''; }

    /** @return string */
    public function get_name() { return ''; }

    /**
     * @param string $key
     * @return mixed
     */
    public function get_meta($key = '') { return ''; }
}

class WC_Product
{
    /** @return int */
    public function get_id() { return 0; }

    /** @return int */
    public function get_shipping_class_id() { return 0; }

    /** @return string */
    public function get_weight() { return ''; }

    /** @return string */
    public function get_height() { return ''; }

    /** @return string */
    public function get_width() { return ''; }

    /** @return string */
    public function get_length() { return ''; }
}

class WC_Cart
{
    /** @return array<mixed> */
    public function get_cart() { return array(); }
}
