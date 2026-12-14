<?php
/**
 * Registers the ČSOB gateway with Donate CZ.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Csob;

use DonateCZ\Addons\GatewayContext;
use DonateCZ\Payments\GatewayRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Hooked to the "dcz_gateways" action of Donate CZ (add-on API version 1).
 */
final class Addon {

	/**
	 * Add-on API version this add-on is written for.
	 */
	public const API_VERSION = 1;

	/**
	 * Registers the gateway.
	 *
	 * @param mixed $registry Gateway registry.
	 * @param mixed $context  Services of Donate CZ (missing before Donate CZ 1.0.8).
	 */
	public static function register( mixed $registry, mixed $context = null ): void {
		if ( ! $registry instanceof GatewayRegistry || ! $context instanceof GatewayContext || $context->api_version() < self::API_VERSION ) {
			return;
		}
		$registry->register(
			new CsobGateway(
				$context->http(),
				$context->keys(),
				$context->order_numbers(),
				$context->mode(),
				$context->secrets(),
				$context->clock(),
				(bool) $context->setting( 'csob_recurring' )
			)
		);
	}
}
