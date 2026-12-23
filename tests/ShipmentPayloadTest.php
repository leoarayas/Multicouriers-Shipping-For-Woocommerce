<?php

declare(strict_types=1);

namespace MCWS\Tests;

use PHPUnit\Framework\TestCase;
use MCWS_Shipment_Service;

/**
 * Helpers puros del servicio de envíos: dirección → calle/número/departamento y
 * nombre de courier → slug del contrato.
 *
 * El resto del servicio necesita un `WC_Order` real, así que se prueba desde el
 * panel y en la emisión real; acá van las dos decisiones que no dependen de
 * WooCommerce y que es fácil romper sin darse cuenta.
 */
class ShipmentPayloadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        require_once dirname(__DIR__) . '/includes/class-mcws-shipment-service.php';
    }

    public function test_splits_street_and_number(): void
    {
        $this->assertSame(
            array('Av. Siempre Viva', '742', ''),
            MCWS_Shipment_Service::split_address('Av. Siempre Viva 742')
        );
    }

    public function test_extracts_apartment_from_the_address_line(): void
    {
        $this->assertSame(
            array('Av. Providencia', '1234', '302'),
            MCWS_Shipment_Service::split_address('Av. Providencia 1234, depto 302')
        );
    }

    public function test_keeps_a_street_named_after_a_tower_with_its_number(): void
    {
        // "torre" es parte del nombre de la calle, no un departamento.
        $this->assertSame(
            array('La Torre', '742', ''),
            MCWS_Shipment_Service::split_address('La Torre 742')
        );
    }

    public function test_extracts_the_apartment_without_a_comma(): void
    {
        $this->assertSame(
            array('Av. Providencia', '1234', '302'),
            MCWS_Shipment_Service::split_address('Av. Providencia 1234 depto 302')
        );
    }

    /**
     * @dataProvider addresses
     */
    public function test_splits_real_world_addresses(string $address_1, string $address_2, array $expected): void
    {
        $this->assertSame($expected, MCWS_Shipment_Service::split_address($address_1, $address_2));
    }

    public function addresses(): array
    {
        return array(
            'house after the number' => array('Las Rosas 100 casa 5', '', array('Las Rosas', '100', '5')),
            'marker inside a word' => array('Pasaje Sofia', '', array('Pasaje Sofia', 'S/N', '')),
            'marker inside a longer word' => array('Pasaje Casablanca', '', array('Pasaje Casablanca', 'S/N', '')),
            'marker as street name' => array('Pasaje Oficina Alianza', '', array('Pasaje Oficina Alianza', 'S/N', '')),
            'street with a common ending' => array('Calle Picasa 123', '', array('Calle Picasa', '123', '')),
            'office' => array('Los Olmos 12 of. 4', '', array('Los Olmos', '12', '4')),
            'marker glued to the unit' => array('Los Olmos 12 depto302', '', array('Los Olmos', '12', '302')),
            'letter and number unit' => array('Los Olmos 12, Dpto. B-12', '', array('Los Olmos', '12', 'B-12')),
            'two units' => array('Las Rosas 100 torre B depto 5', '', array('Las Rosas', '100', 'torre B depto 5')),
            'unit split across both lines' => array('Las Rosas 100 torre B', 'depto 5', array('Las Rosas', '100', 'torre B depto 5')),
            'unit repeated in both lines' => array('Las Rosas 100 depto 5', 'depto 5', array('Las Rosas', '100', 'depto 5')),
        );
    }

    public function test_keeps_address_2_as_apartment(): void
    {
        $this->assertSame(
            array('Los Aromos', '45B', 'Block 3'),
            MCWS_Shipment_Service::split_address('Los Aromos 45B', 'Block 3')
        );
    }

    public function test_falls_back_to_sin_numero_when_the_address_has_no_number(): void
    {
        $this->assertSame(
            array('Camino Rural', 'S/N', ''),
            MCWS_Shipment_Service::split_address('Camino Rural')
        );
    }

    public function test_maps_known_courier_names_to_the_contract_slug(): void
    {
        $this->assertSame('starken', MCWS_Shipment_Service::courier_slug('Starken'));
        $this->assertSame('starken', MCWS_Shipment_Service::courier_slug('Starken - Normal'));
        $this->assertSame('chilexpress', MCWS_Shipment_Service::courier_slug('Chilexpress'));
        $this->assertSame('bluexpress', MCWS_Shipment_Service::courier_slug('Blue Express'));
        $this->assertSame('', MCWS_Shipment_Service::courier_slug('Envio normal'));
    }

    public function test_terminal_statuses_are_not_synced_forever(): void
    {
        $this->assertTrue(MCWS_Shipment_Service::is_terminal('delivered'));
        $this->assertTrue(MCWS_Shipment_Service::is_terminal('cancelled'));
        $this->assertFalse(MCWS_Shipment_Service::is_terminal('in_transit'));
        $this->assertFalse(MCWS_Shipment_Service::is_terminal('failed'));
    }
}
