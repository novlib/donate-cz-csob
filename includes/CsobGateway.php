<?php
/**
 * ČSOB payment gateway adapter (eAPI 1.9).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Csob;

use DonateCZ\Core\KeyStore;
use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Http\HttpClient;
use DonateCZ\Http\HttpError;
use DonateCZ\Payments\Credentials;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\FailureReason;
use DonateCZ\Payments\OrderNumbers;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentResult;
use DonateCZ\Payments\RefundResult;
use DonateCZ\Payments\ReturnResult;
use DonateCZ\Security\RsaKey;

defined( 'ABSPATH' ) || exit;

/**
 * Card payments through the ČSOB payment gateway (spec 7.5).
 *
 * Verified against the eAPI 1.9 documentation (github.com/csob/paymentgateway,
 * wiki) on 2026-12-03: SHA256withRSA signatures of the values joined by "|"
 * in the documented order (absent optional fields skipped, booleans as
 * true/false); payment/init (orderNo at most 10 digits, dttm in Prague time,
 * cart with 1-2 items, merchantData base64), payment/process opened in the
 * donor's browser, the return by returnMethod (a cancel always by GET) and
 * payment/status, reverse and refund; signed responses (payId|dttm|
 * resultCode|resultMessage|paymentStatus|authCode, merchantData when filled);
 * paymentStatus 4, 7 and 8 count as paid. ČSOB sends no server
 * notifications: the return only identifies the donation and the state is
 * always confirmed by payment/status (also by the pending-payments task).
 * The bank's public keys come from the official repository (keys/).
 *
 * Monthly donations (OneClick, charged by the plugin) are offered only when
 * the csob_recurring setting is on (owner decision M5: off until
 * oneclick/init is verified in the ČSOB test environment).
 */
final class CsobGateway implements GatewayInterface {

	public const ID = 'csob';

	public const API_TEST = 'https://iapi.iplatebnibrana.csob.cz/api/v1.9';
	public const API_LIVE = 'https://api.platebnibrana.csob.cz/api/v1.9';

	/**
	 * Signed fields of payment/init in the documented order.
	 */
	public const INIT_ORDER = array( 'merchantId', 'orderNo', 'dttm', 'payOperation', 'payMethod', 'totalAmount', 'currency', 'closePayment', 'returnUrl', 'returnMethod', 'cart', 'customer', 'order', 'merchantData', 'customerId', 'language', 'ttlSec', 'logoVersion', 'colorSchemeVersion', 'customExpiry' );

	/**
	 * Signed fields of oneclick/init in the documented field order.
	 */
	public const ONECLICK_ORDER = array( 'merchantId', 'origPayId', 'orderNo', 'dttm', 'payMethod', 'clientIp', 'totalAmount', 'currency', 'closePayment', 'returnUrl', 'returnMethod', 'customer', 'order', 'clientInitiated', 'sdkUsed', 'merchantData', 'language', 'ttlSec' );

	/**
	 * Signed fields of a response in the documented order.
	 */
	public const RESPONSE_ORDER = array( 'payId', 'dttm', 'resultCode', 'resultMessage', 'paymentStatus', 'authCode', 'merchantData' );

	private const PAY_ID = '/^[A-Za-z0-9@]{1,15}$/D';

	/**
	 * Constructor.
	 *
	 * @param HttpClient               $http      HTTP client.
	 * @param KeyStore                 $keys      Merchant private key.
	 * @param OrderNumbers             $numbers   Numeric order numbers.
	 * @param Mode                     $mode      Site payment mode.
	 * @param \Closure(string): string $secret    Secret reader (Settings::get_secret).
	 * @param \Closure(): int          $clock     Unix time.
	 * @param bool                     $recurring OneClick monthly donations enabled (csob_recurring).
	 * @param string                   $keys_dir  Directory with the bank's public keys.
	 */
	public function __construct(
		private HttpClient $http,
		private KeyStore $keys,
		private OrderNumbers $numbers,
		private Mode $mode,
		private \Closure $secret,
		private \Closure $clock,
		private bool $recurring = false,
		private string $keys_dir = __DIR__ . '/keys',
	) {
	}

	/**
	 * Gateway ID.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'ČSOB';
	}

	/**
	 * Features (monthly donations only with the csob_recurring setting).
	 *
	 * @return list<string>
	 */
	public function features(): array {
		$features = array( self::FEATURE_ONE_TIME, self::FEATURE_REFUND, self::FEATURE_TEST_MODE );
		if ( $this->recurring ) {
			$features[] = self::FEATURE_RECURRING;
		}
		return $features;
	}

	/**
	 * Method groups.
	 *
	 * @return list<string>
	 */
	public function methods(): array {
		return array( 'card' );
	}

	/**
	 * Names of the stored secrets and keys of a mode.
	 *
	 * @param Mode $mode Mode.
	 * @return array{merchant: string, private_key: string, key_password: string}
	 */
	public static function secret_names( Mode $mode ): array {
		return array(
			'merchant'     => 'csob_' . $mode->value . '_merchant_id',
			'private_key'  => 'csob_' . $mode->value . '_private_key',
			'key_password' => 'csob_' . $mode->value . '_key_password',
		);
	}

	/**
	 * Credentials of the current mode are complete.
	 */
	public function is_configured(): bool {
		return Credentials::complete( $this->credentials() );
	}

	/**
	 * Merchant ID and private key of the current mode, and the bank's public
	 * key that comes with the plugin (the key password is optional).
	 *
	 * @return list<array{key: string, label: string, state: string}>
	 */
	public function credentials(): array {
		$names   = self::secret_names( $this->mode );
		$fields  = $this->settings_fields();
		$private = $this->private_key();
		$bank    = $this->bank_key();
		$is_key  = 'private' === RsaKey::kind( $private );
		$items   = array(
			Credentials::item( $fields, $names['merchant'], $this->credential( 'merchant' ), 1 === preg_match( '/^[A-Za-z0-9]{1,20}$/D', $this->credential( 'merchant' ) ) ),
			Credentials::item( $fields, $names['private_key'], $private, $is_key ),
		);
		// The bank's key is not entered by the site owner: it is listed only
		// when the plugin's copy is missing or broken (a damaged install).
		if ( 'public' !== RsaKey::kind( $bank ) ) {
			$items[] = array(
				'key'   => 'csob_bank_key',
				'label' => __( 'ČSOB public key (comes with the plugin)', 'donate-cz-csob' ),
				'state' => Credentials::INVALID,
			);
		}
		return $items;
	}

	/**
	 * Fields for the gateways page.
	 *
	 * @return list<array{key: string, type: string, label: string, description: string}>
	 */
	public function settings_fields(): array {
		$fields = array();
		foreach ( Mode::cases() as $mode ) {
			$names    = self::secret_names( $mode );
			$is_live  = Mode::Live === $mode;
			$fields[] = array(
				'key'         => $names['merchant'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Merchant ID (live)', 'donate-cz-csob' ) : __( 'Merchant ID (test)', 'donate-cz-csob' ),
				'description' => __( 'The ID from the ČSOB merchant portal (keys generator).', 'donate-cz-csob' ),
			);
			$fields[] = array(
				'key'         => $names['private_key'],
				'type'        => 'key',
				'label'       => $is_live ? __( 'Your private key (live)', 'donate-cz-csob' ) : __( 'Your private key (test)', 'donate-cz-csob' ),
				'description' => __( 'The private key generated in the ČSOB keys generator. The ČSOB public key is included in the plugin.', 'donate-cz-csob' ),
			);
			$fields[] = array(
				'key'         => $names['key_password'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Private key password (live)', 'donate-cz-csob' ) : __( 'Private key password (test)', 'donate-cz-csob' ),
				'description' => '',
			);
		}
		return $fields;
	}

	/**
	 * OneClick payments are charged by the plugin.
	 */
	public function renewal_mode(): RenewalMode {
		return RenewalMode::GatewayMerchantInitiated;
	}

	/**
	 * Creates the payment and returns the payment/process URL.
	 *
	 * @param Donation       $donation Donation.
	 * @param PaymentContext $context  URLs and donor data.
	 */
	public function create_payment( Donation $donation, PaymentContext $context ): PaymentResult {
		return $this->start( $donation, $context, 'payment' );
	}

	/**
	 * Starts a monthly donation: the first payment is a OneClick template.
	 *
	 * @param Subscription   $subscription Subscription.
	 * @param Donation       $initial      First payment.
	 * @param PaymentContext $context      URLs and donor data.
	 */
	public function create_subscription( Subscription $subscription, Donation $initial, PaymentContext $context ): PaymentResult {
		unset( $subscription );
		if ( ! $this->recurring ) {
			return PaymentResult::error( 'csob_recurring_off', 'ČSOB monthly donations are switched off.' );
		}
		$result = $this->start( $initial, $context, 'oneclickPayment' );
		return $result->is_error() ? $result : PaymentResult::redirect( $result->redirect_url, $result->gateway_payment_id, $result->gateway_payment_id );
	}

	/**
	 * Calls payment/init.
	 *
	 * @param Donation       $donation  Donation.
	 * @param PaymentContext $context   Context.
	 * @param string         $operation payment or oneclickPayment.
	 */
	private function start( Donation $donation, PaymentContext $context, string $operation ): PaymentResult {
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return PaymentResult::error( 'not_configured', 'ČSOB is not configured for this mode.' );
		}
		$charged = $donation->charged_amount();
		if ( 'CZK' !== $charged->currency || strlen( $context->return_url ) > 300 ) {
			return PaymentResult::error( 'csob_request', 'Currency or return URL not accepted by ČSOB.' );
		}
		try {
			$number = $this->numbers->next( $donation->id, self::ID, gmdate( 'Y-m-d H:i:s', ( $this->clock )() ) );
		} catch ( \Throwable $e ) {
			return PaymentResult::error( 'order_number', $e->getMessage() );
		}
		$body = array(
			'merchantId'   => $this->credential( 'merchant' ),
			'orderNo'      => (string) $number,
			'dttm'         => $this->dttm(),
			'payOperation' => $operation,
			'payMethod'    => 'card',
			'totalAmount'  => $charged->amount,
			'currency'     => 'CZK',
			'closePayment' => true,
			'returnUrl'    => $context->return_url,
			'returnMethod' => 'GET',
			'cart'         => array(
				array(
					'name'     => mb_substr( '' !== trim( $context->description ) ? trim( $context->description ) : 'Donation', 0, 20 ),
					'quantity' => 1,
					'amount'   => $charged->amount,
				),
			),
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- merchantData is base64 by specification.
			'merchantData' => base64_encode( $donation->public_id ),
			'language'     => 'cs' === $context->language() ? 'cs' : 'en',
		);
		try {
			$data = $this->post( 'POST', '/payment/init', $body, self::INIT_ORDER );
		} catch ( HttpError $e ) {
			return PaymentResult::error( 'http_error', $e->getMessage() );
		}
		$pay_id = is_string( $data['payId'] ?? null ) && 1 === preg_match( self::PAY_ID, $data['payId'] ) ? $data['payId'] : '';
		if ( '' === $pay_id || 0 !== ( $data['resultCode'] ?? null ) ) {
			return PaymentResult::error( 'csob_' . self::code( $data ), 'ČSOB refused the payment.' );
		}
		$url = $this->signed_get_url( '/payment/process', $pay_id );
		return null === $url ? PaymentResult::error( 'csob_key', 'The private key cannot sign.' ) : PaymentResult::redirect( $url, $pay_id );
	}

	/**
	 * Text to sign of a request or response: present fields in the given
	 * order, cart items expanded, booleans as true/false.
	 *
	 * @param array<string, mixed> $fields Fields.
	 * @param list<string>         $order  Documented order.
	 */
	public static function text_to_sign( array $fields, array $order ): string {
		$parts = array();
		foreach ( $order as $name ) {
			if ( ! array_key_exists( $name, $fields ) || null === $fields[ $name ] ) {
				continue;
			}
			$value = $fields[ $name ];
			if ( 'cart' === $name && is_array( $value ) ) {
				foreach ( $value as $item ) {
					foreach ( array( 'name', 'quantity', 'amount', 'description' ) as $key ) {
						if ( is_array( $item ) && array_key_exists( $key, $item ) ) {
							$parts[] = self::scalar( $item[ $key ] );
						}
					}
				}
				continue;
			}
			$parts[] = self::scalar( $value );
		}
		return implode( '|', $parts );
	}

	/**
	 * The donor came back (GET): a response signed by ČSOB names the
	 * donation; payment/status then confirms the state.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function handle_return( \WP_REST_Request $request ): ReturnResult {
		$fields = array();
		foreach ( self::RESPONSE_ORDER as $name ) {
			$value = $request->get_param( $name );
			if ( is_string( $value ) && strlen( $value ) <= 512 ) {
				$fields[ $name ] = $value;
			}
		}
		$signature = $request->get_param( 'signature' );
		if ( ! $this->is_configured() || ! is_string( $signature ) || ! isset( $fields['payId'], $fields['merchantData'] ) || ! RsaKey::verify( self::text_to_sign( $fields, self::RESPONSE_ORDER ), $signature, $this->bank_key(), RsaKey::SHA256 ) ) {
			return new ReturnResult( '' );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- merchantData is base64 by specification.
		$public_id = (string) base64_decode( $fields['merchantData'], true );
		return new ReturnResult( Uuid::is_valid( $public_id ) ? $public_id : '', '3' === ( $fields['paymentStatus'] ?? '' ) );
	}

	/**
	 * ČSOB sends no server notifications.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @throws InvalidNotification Always.
	 */
	public function handle_webhook( \WP_REST_Request $request ): array {
		unset( $request );
		throw new InvalidNotification( 'ČSOB sends no notifications.' );
	}

	/**
	 * State of a payment (payment/status).
	 *
	 * @param Donation $donation Donation.
	 * @throws HttpError When ČSOB cannot be reached or answers unexpectedly.
	 */
	public function fetch_status( Donation $donation ): NormalizedEvent {
		$pay_id = (string) $donation->gateway_payment_id;
		if ( 1 !== preg_match( self::PAY_ID, $pay_id ) || ! $this->is_configured() || $donation->mode !== $this->mode ) {
			throw new HttpError( 'The donation has no ČSOB payment.' );
		}
		$status  = $this->status( $pay_id );
		$charged = $donation->charged_amount();
		$type    = match ( $status ) {
			4, 7, 8 => NormalizedEvent::PAYMENT_PAID,
			6       => NormalizedEvent::PAYMENT_FAILED,
			3, 5    => NormalizedEvent::PAYMENT_CANCELLED,
			1, 2    => NormalizedEvent::PAYMENT_PENDING,
			// 9 and 10 (refunds) are recorded by the refund from the administration.
			default => NormalizedEvent::UNKNOWN,
		};
		return new NormalizedEvent(
			gateway: self::ID,
			event_id: 'status:' . $pay_id . ':' . $status,
			type: $type,
			donation_public_id: $donation->public_id,
			gateway_payment_id: $pay_id,
			// The status carries no amount: totalAmount was signed by the plugin in payment/init.
			amount: $charged->amount,
			currency: $charged->currency,
			mode: $this->mode,
			payload_hash: hash( 'sha256', $pay_id . '|' . $status ),
			failure_reason: FailureReason::for_event( $type, 'csob', 'status_' . $status ),
		);
	}

	/**
	 * Returns the paymentStatus of a payment.
	 *
	 * @param string $pay_id payId.
	 * @throws HttpError On errors or invalid signatures.
	 */
	private function status( string $pay_id ): int {
		$url = $this->signed_get_url( '/payment/status', $pay_id );
		if ( null === $url ) {
			throw new HttpError( 'The private key cannot sign.' );
		}
		$data = $this->verified( $this->http->request( 'GET', $url, array( 'Accept' => 'application/json' ) )->json() );
		if ( 0 !== ( $data['resultCode'] ?? null ) || ( $data['payId'] ?? null ) !== $pay_id || ! is_int( $data['paymentStatus'] ?? null ) ) {
			throw new HttpError( 'ČSOB status refused (' . self::code( $data ) . ').' );
		}
		return $data['paymentStatus'];
	}

	/**
	 * Refunds a paid donation: an unsettled payment (status 4 or 7) is
	 * reversed in full, a settled one (8) refunded in full or in part.
	 *
	 * @param Donation $donation      Donation.
	 * @param int|null $amount_halere Amount, null = the remaining amount.
	 */
	public function refund( Donation $donation, ?int $amount_halere ): RefundResult {
		$remaining = $donation->charged_amount()->amount - $donation->refunded_amount;
		$amount    = $amount_halere ?? $remaining;
		$pay_id    = (string) $donation->gateway_payment_id;
		if ( $amount <= 0 || $amount > $remaining || 1 !== preg_match( self::PAY_ID, $pay_id ) ) {
			return RefundResult::failed( __( 'The refund amount is not valid.', 'donate-cz-csob' ) );
		}
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return RefundResult::failed( __( 'ČSOB is not configured for the mode of this donation.', 'donate-cz-csob' ) );
		}
		try {
			$status = $this->status( $pay_id );
			if ( in_array( $status, array( 4, 7 ), true ) ) {
				if ( $amount !== $donation->charged_amount()->amount ) {
					return RefundResult::failed( __( 'ČSOB has not settled this payment yet, so only the full amount can be returned now. Try a partial refund after the settlement (usually the next working day).', 'donate-cz-csob' ) );
				}
				$path = '/payment/reverse';
				$body = array(
					'merchantId' => $this->credential( 'merchant' ),
					'payId'      => $pay_id,
					'dttm'       => $this->dttm(),
				);
			} else {
				$path = '/payment/refund';
				$body = array(
					'merchantId' => $this->credential( 'merchant' ),
					'payId'      => $pay_id,
					'dttm'       => $this->dttm(),
				);
				if ( $amount !== $donation->charged_amount()->amount || $donation->refunded_amount > 0 ) {
					$body['amount'] = $amount;
				}
			}
			$data = $this->post( 'PUT', $path, $body, array( 'merchantId', 'payId', 'dttm', 'amount' ) );
		} catch ( HttpError $e ) {
			/* translators: %s: technical reason. */
			return RefundResult::failed( sprintf( __( 'ČSOB refused the refund (%s).', 'donate-cz-csob' ), $e->getMessage() ) );
		}
		if ( 0 !== ( $data['resultCode'] ?? null ) ) {
			/* translators: %s: technical reason. */
			return RefundResult::failed( sprintf( __( 'ČSOB refused the refund (%s).', 'donate-cz-csob' ), self::code( $data ) ) );
		}
		return RefundResult::ok( $amount, $pay_id );
	}

	/**
	 * Charges a monthly payment from the OneClick template.
	 *
	 * @param Subscription $subscription Running subscription (gateway_subscription_id = template payId).
	 * @param Donation     $renewal      Stored pending renewal.
	 */
	public function charge_renewal( Subscription $subscription, Donation $renewal ): PaymentResult {
		$template = (string) $subscription->gateway_subscription_id;
		if ( ! $this->recurring || ! $this->is_configured() || $subscription->mode !== $this->mode || 1 !== preg_match( self::PAY_ID, $template ) ) {
			return PaymentResult::error( 'not_configured', 'ČSOB monthly donations are not available.' );
		}
		try {
			$number = $this->numbers->next( $renewal->id, self::ID, gmdate( 'Y-m-d H:i:s', ( $this->clock )() ) );
			// TODO(donate-cz): OVĚŘIT the signed field order of oneclick/init in the ČSOB test environment (OPEN-QUESTIONS); the documentation has no example.
			$data   = $this->post(
				'POST',
				'/oneclick/init',
				array(
					'merchantId'      => $this->credential( 'merchant' ),
					'origPayId'       => $template,
					'orderNo'         => (string) $number,
					'dttm'            => $this->dttm(),
					'totalAmount'     => $renewal->amount->amount,
					'currency'        => 'CZK',
					'closePayment'    => true,
					'clientInitiated' => false,
					// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- merchantData is base64 by specification.
					'merchantData'    => base64_encode( $renewal->public_id ),
				),
				self::ONECLICK_ORDER
			);
			$pay_id = is_string( $data['payId'] ?? null ) && 1 === preg_match( self::PAY_ID, $data['payId'] ) ? $data['payId'] : '';
			if ( '' === $pay_id || 0 !== ( $data['resultCode'] ?? null ) ) {
				return PaymentResult::error( 'csob_' . self::code( $data ), 'ČSOB refused the OneClick payment.' );
			}
			$process = $this->post(
				'POST',
				'/oneclick/process',
				array(
					'merchantId' => $this->credential( 'merchant' ),
					'payId'      => $pay_id,
					'dttm'       => $this->dttm(),
				),
				array( 'merchantId', 'payId', 'dttm' )
			);
		} catch ( HttpError $e ) {
			return PaymentResult::error( 'http_error', $e->getMessage() );
		} catch ( \Throwable $e ) {
			return PaymentResult::error( 'order_number', $e->getMessage() );
		}
		if ( 0 !== ( $process['resultCode'] ?? null ) ) {
			return PaymentResult::error( 'csob_' . self::code( $process ), 'ČSOB refused the OneClick payment.' );
		}
		return PaymentResult::started( $pay_id );
	}

	/**
	 * Nothing to cancel at ČSOB: the plugin stops charging.
	 *
	 * @param Subscription $subscription Subscription.
	 */
	public function cancel_subscription( Subscription $subscription ): bool {
		return $subscription->mode === $this->mode;
	}

	/**
	 * The plugin charges every month with its own amount.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Money        $amount       New amount.
	 */
	public function change_subscription_amount( Subscription $subscription, Money $amount ): bool {
		unset( $amount );
		return $subscription->mode === $this->mode;
	}

	/**
	 * Signs and sends a JSON request; returns the verified response.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path below the API base.
	 * @param array<string, mixed> $body   Fields.
	 * @param list<string>         $order  Signed order.
	 * @return array<string, mixed>
	 * @throws HttpError On transport errors, refused requests or invalid signatures.
	 */
	private function post( string $method, string $path, array $body, array $order ): array {
		$signature = RsaKey::sign( self::text_to_sign( $body, $order ), $this->private_key(), $this->credential( 'key_password' ), RsaKey::SHA256 );
		if ( null === $signature ) {
			throw new HttpError( 'The private key cannot sign.' );
		}
		$body['signature'] = $signature;
		$response          = $this->http->request(
			$method,
			$this->base() . $path,
			array(
				'Accept'       => 'application/json',
				'Content-Type' => 'application/json',
			),
			(string) wp_json_encode( $body )
		);
		if ( 200 !== $response->status ) {
			// Responses other than HTTP 200 are not signed.
			throw new HttpError( 'ČSOB returned HTTP ' . $response->status . '.' );
		}
		return $this->verified( $response->json() );
	}

	/**
	 * Checks the signature of a response.
	 *
	 * @param array<string, mixed> $data Decoded response.
	 * @return array<string, mixed>
	 * @throws HttpError When the signature is missing or wrong.
	 */
	private function verified( array $data ): array {
		$signature = is_string( $data['signature'] ?? null ) ? $data['signature'] : '';
		$key       = $this->bank_key();
		$text      = self::text_to_sign( $data, self::RESPONSE_ORDER );
		// TODO(donate-cz): OVĚŘIT where statusDetail of payment/status is signed (OPEN-QUESTIONS); both candidates are tried.
		$detailed = isset( $data['statusDetail'] ) ? self::text_to_sign( $data, array( 'payId', 'dttm', 'resultCode', 'resultMessage', 'paymentStatus', 'authCode', 'statusDetail', 'merchantData' ) ) : null;
		if ( '' === $signature || ( ! RsaKey::verify( $text, $signature, $key, RsaKey::SHA256 ) && ( null === $detailed || ! RsaKey::verify( $detailed, $signature, $key, RsaKey::SHA256 ) ) ) ) {
			throw new HttpError( 'Invalid ČSOB response signature.' );
		}
		return $data;
	}

	/**
	 * URL of a signed GET operation (process, status): merchantId, payId,
	 * dttm and the URL-encoded signature as path segments.
	 *
	 * @param string $path   Operation path.
	 * @param string $pay_id payId.
	 */
	private function signed_get_url( string $path, string $pay_id ): ?string {
		$merchant  = $this->credential( 'merchant' );
		$dttm      = $this->dttm();
		$signature = RsaKey::sign( $merchant . '|' . $pay_id . '|' . $dttm, $this->private_key(), $this->credential( 'key_password' ), RsaKey::SHA256 );
		return null === $signature ? null : $this->base() . $path . '/' . rawurlencode( $merchant ) . '/' . rawurlencode( $pay_id ) . '/' . $dttm . '/' . rawurlencode( $signature );
	}

	/**
	 * Current time as YYYYMMDDHHMMSS in Prague time.
	 */
	private function dttm(): string {
		return ( new \DateTimeImmutable( '@' . ( $this->clock )() ) )->setTimezone( new \DateTimeZone( 'Europe/Prague' ) )->format( 'YmdHis' );
	}

	/**
	 * API base of the current mode.
	 */
	private function base(): string {
		return Mode::Live === $this->mode ? self::API_LIVE : self::API_TEST;
	}

	/**
	 * The bank's public key of the current mode.
	 */
	private function bank_key(): string {
		$file = $this->keys_dir . '/' . ( Mode::Live === $this->mode ? 'csob-live.pub' : 'csob-test.pub' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bundled public key.
		$pem = is_readable( $file ) ? file_get_contents( $file ) : false;
		return is_string( $pem ) ? RsaKey::normalize( $pem ) : '';
	}

	/**
	 * Merchant private key of the current mode.
	 */
	private function private_key(): string {
		return $this->keys->get( self::secret_names( $this->mode )['private_key'] );
	}

	/**
	 * A secret of the current mode.
	 *
	 * @param string $name merchant or key_password.
	 */
	private function credential( string $name ): string {
		$value = ( $this->secret )( self::secret_names( $this->mode )[ $name ] );
		return 'key_password' === $name ? $value : trim( $value );
	}

	/**
	 * A value as signed text.
	 *
	 * @param mixed $value Value.
	 */
	private static function scalar( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Result code of a response (never the message).
	 *
	 * @param array<string, mixed> $data Decoded response.
	 */
	private static function code( array $data ): string {
		$code = $data['resultCode'] ?? 'unknown';
		return is_scalar( $code ) ? substr( (string) preg_replace( '/[^A-Za-z0-9_]/', '', (string) $code ), 0, 20 ) : 'unknown';
	}
}
