<?php
/**
 * The add-on registers its gateway through the Donate CZ add-on API.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Csob\Tests;

use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;
use DonateCZ\Csob\Addon;

final class AddonTest extends WpTestCase {

	public function test_registers_its_gateways_with_the_add_on_api(): void {
		$f        = new DonationFlow();
		$registry = new GatewayRegistry();
		Addon::register( $registry, $f->gateway_context() );
		$this->assertSame( array( 'csob' ), array_keys( $registry->all() ) );
	}

	public function test_without_the_add_on_api_nothing_is_registered(): void {
		$registry = new GatewayRegistry();
		Addon::register( $registry );
		Addon::register( $registry, new \stdClass() );
		$this->assertSame( array(), $registry->all() );
	}

	public function test_gateways_speak_the_add_on_text_domain(): void {
		foreach ( glob( dirname( __DIR__, 2 ) . '/includes/*.php' ) as $file ) {
			$this->assertStringNotContainsString( "'donate-cz' )", (string) file_get_contents( $file ), basename( $file ) );
		}
	}
}
