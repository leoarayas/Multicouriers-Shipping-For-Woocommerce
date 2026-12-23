<?php
/**
 * Minimal WooCommerce order and nonce doubles, loaded only by OrderPanelTest.
 */

declare(strict_types=1);

if (!function_exists('admin_url')) {
    function admin_url($path = ''): string
    {
        return 'https://shop.test/wp-admin/' . $path;
    }
}
if (!function_exists('sanitize_key')) {
    function sanitize_key($key): string
    {
        return (string) preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $key));
    }
}
if (!function_exists('wp_create_nonce')) {
    function wp_create_nonce($action = -1): string
    {
        return substr(md5('nonce|' . $action), 0, 10);
    }
}

if (!class_exists('WC_Order')) {
    class WC_Order
    {
        private array $meta;

        public function __construct(array $meta = array())
        {
            $this->meta = $meta;
        }

        public function get_id(): int
        {
            return 5;
        }

        public function get_meta($key)
        {
            return $this->meta[$key] ?? '';
        }

        public function update_meta_data($key, $value): void
        {
            $this->meta[$key] = $value;
        }

        public function delete_meta_data($key): void
        {
            unset($this->meta[$key]);
        }

        public function save(): int
        {
            return 5;
        }

        public function get_subtotal(): float
        {
            return 10000.0;
        }

        public function get_items($type = 'line_item'): array
        {
            return array();
        }

        public function get_shipping_methods(): array
        {
            return array();
        }

        public function __call(string $name, array $arguments)
        {
            $fields = array(
                'first_name' => 'Ana',
                'last_name' => 'Soto',
                'email' => 'ana@example.com',
                'phone' => '+56900000000',
                'address_1' => 'Las Rosas 100',
            );

            return $fields[(string) preg_replace('/^get_(billing|shipping)_/', '', $name)] ?? '';
        }
    }
}
