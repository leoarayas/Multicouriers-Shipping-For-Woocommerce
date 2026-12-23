<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Seguimiento visible para el cliente en "Mi cuenta" y en la página de gracias
 * del pedido.
 *
 * Está detrás de una setting apagada por defecto: mostrar el número de
 * seguimiento es una decisión de la tienda, no del plugin.
 *
 * No consulta la API. Muestra lo último que se guardó en el pedido con el botón
 * "Sync" del panel: la vista del cliente no puede depender de que el gateway del
 * courier responda en ese momento.
 */
class MCWS_Tracking
{
    public static function init(): void
    {
        add_action('woocommerce_order_details_after_order_table', array(__CLASS__, 'render_order_details'), 20, 1);
    }

    /**
     * @param mixed $order
     */
    public static function render_order_details($order = null): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }

        $settings = MCWS_Admin_Settings::get_shipment_settings();
        if (($settings['customer_tracking'] ?? 'no') !== 'yes') {
            return;
        }

        $tracking_number = trim((string) $order->get_meta(MCWS_Shipment_Service::META_TRACKING_NUMBER));
        $label_url = trim((string) $order->get_meta(MCWS_Shipment_Service::META_LABEL_URL));

        if ($tracking_number === '' && $label_url === '') {
            return;
        }

        echo '<section class="mcws-tracking">';
        echo '<h2>' . esc_html__('Shipment tracking', 'clevers-shipping-for-multicouriers') . '</h2>';

        if ($tracking_number !== '') {
            echo '<p>' . esc_html__('Tracking number:', 'clevers-shipping-for-multicouriers') . ' <strong>' . esc_html($tracking_number) . '</strong>';

            $tracking_url = MCWS_Shipment_Service::tracking_url($order);
            if ($tracking_url !== '') {
                echo ' &middot; <a href="' . esc_url($tracking_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Track your shipment', 'clevers-shipping-for-multicouriers') . '</a>';
            }
            echo '</p>';
        }

        if ($label_url !== '') {
            echo '<p><a href="' . esc_url($label_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Download the shipping label', 'clevers-shipping-for-multicouriers') . '</a></p>';
        }

        echo '</section>';
    }
}
