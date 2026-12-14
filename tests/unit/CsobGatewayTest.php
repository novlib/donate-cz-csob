<?php
/**
 * GP webpay (and Fio) and ČSOB adapters (M5).
 *
 * Threat model rows (spec 23.1): forged gateway response (RSA signatures
 * checked with the bank key), state change from the return URL (only a
 * status query changes it), XXE in SOAP responses, private key disclosure.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Csob\Tests;

use DonateCZ\Admin\GatewaysPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\KeyStore;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Http\HttpError;
use DonateCZ\Http\HttpResponse;
use DonateCZ\Http\SoapXml;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Csob\CsobGateway;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Security\RsaKey;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryOrderNumbers;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\TestKeys;
use DonateCZ\Tests\Support\WpTestCase;

final class CsobGatewayTest extends WpTestCase {

	private const PAY_ID = '7624c5e60252@HA';

	private DonationFlow $f;
	private string $keys_dir = '';

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow();
	}

	protected function tearDown(): void {
		if ( '' !== $this->keys_dir && is_dir( $this->keys_dir ) ) {
			foreach ( (array) glob( $this->keys_dir . '/*' ) as $file ) {
				unlink( (string) $file );
			}
			rmdir( $this->keys_dir );
		}
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $overrides Input overrides.
	 */
	private function donate( array $overrides = array() ): Donation {
		$out = $this->f->service->create( $this->f->input( $overrides ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status, (string) wp_json_encode( $out->body ) );
		$rows = array_values( $this->f->store->donations );
		$last = end( $rows );
		$this->assertIsArray( $last );
		return Donation::from_row( $last );
	}

	private function reload( Donation $donation ): Donation {
		$fresh = $this->f->store->find_donation( $donation->public_id );
		$this->assertNotNull( $fresh );
		return $fresh;
	}

	private static function merchant_public(): string {
		return TestKeys::pair( 'merchant', 'key pass' )['public'];
	}

	/* ---------------------------------------------------------------- ČSOB */

	/**
	 * Configured ČSOB gateway with a temporary bank key.
	 *
	 * @param bool $recurring OneClick enabled.
	 */
	private function csob( bool $recurring = false ): CsobGateway {
		if ( '' === $this->keys_dir ) {
			$this->keys_dir = sys_get_temp_dir() . '/dcz-csob-' . bin2hex( random_bytes( 4 ) );
			mkdir( $this->keys_dir );
			file_put_contents( $this->keys_dir . '/csob-test.pub', TestKeys::pair( 'bank' )['public'] );
		}
		$settings = $this->f->settings;
		$names    = CsobGateway::secret_names( Mode::Test );
		$settings->set_secret( $names['merchant'], 'M1MIPS0000' );
		$settings->set_secret( $names['private_key'], TestKeys::pair( 'merchant', 'key pass' )['private'] );
		$settings->set_secret( $names['key_password'], 'key pass' );
		$gateway = new CsobGateway(
			$this->f->http,
			new KeyStore( $settings ),
			new MemoryOrderNumbers(),
			Mode::Test,
			static fn( string $name ): string => $settings->get_secret( $name ),
			static fn(): int => DonationFlow::NOW,
			$recurring,
			$this->keys_dir
		);
		$this->f->gateways->register( $gateway );
		$this->f->routing->save( array( 'card' => array( 'gateway' => CsobGateway::ID ) ) );
		return $gateway;
	}

	/**
	 * Queues a bank response signed by the test bank key.
	 *
	 * @param int                  $payment_status paymentStatus.
	 * @param array<string, mixed> $extra          More fields.
	 * @param bool                 $signed         Sign correctly.
	 */
	private function bank_reply( int $payment_status, array $extra = array(), bool $signed = true ): void {
		$data              = array_merge(
			array(
				'payId'         => self::PAY_ID,
				'dttm'          => '20270115090000',
				'resultCode'    => 0,
				'resultMessage' => 'OK',
				'paymentStatus' => $payment_status,
			),
			$extra
		);
		$data['signature'] = $signed ? (string) RsaKey::sign( CsobGateway::text_to_sign( $data, CsobGateway::RESPONSE_ORDER ), TestKeys::pair( 'bank' )['private'], '', RsaKey::SHA256 ) : 'AAAA';
		$this->f->http->reply( $data );
	}

	public function test_csob_texts_follow_the_documentation(): void {
		$init = array(
			'merchantId'   => 'M1MIPS0000',
			'orderNo'      => '5547',
			'dttm'         => '20220125131559',
			'payOperation' => 'payment',
			'payMethod'    => 'card',
			'totalAmount'  => 123400,
			'currency'     => 'CZK',
			'closePayment' => true,
			'returnUrl'    => 'https://shop.example.com/return',
			'returnMethod' => 'POST',
			'cart'         => array(
				array(
					'name'     => 'Wireless headphones',
					'quantity' => 1,
					'amount'   => 123400,
				),
				array(
					'name'        => 'Shipping',
					'quantity'    => 1,
					'amount'      => 0,
					'description' => 'DPL',
				),
			),
			'merchantData' => 'some-base64-encoded-merchant-data',
			'language'     => 'cs',
		);
		$this->assertSame(
			'M1MIPS0000|5547|20220125131559|payment|card|123400|CZK|true|https://shop.example.com/return|POST|Wireless headphones|1|123400|Shipping|1|0|DPL|some-base64-encoded-merchant-data|cs',
			CsobGateway::text_to_sign( $init, CsobGateway::INIT_ORDER )
		);
		$response = array(
			'payId'         => self::PAY_ID,
			'dttm'          => '20220125131610',
			'resultCode'    => 0,
			'resultMessage' => 'OK',
			'paymentStatus' => 1,
			'signature'     => 'ignored',
		);
		$this->assertSame( '7624c5e60252@HA|20220125131610|0|OK|1', CsobGateway::text_to_sign( $response, CsobGateway::RESPONSE_ORDER ) );
	}

	public function test_csob_payment_init_and_process_url(): void {
		$this->csob();
		$this->bank_reply( 1 );
		$out = $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status, (string) wp_json_encode( $out->body ) );
		$donation = $this->f->store->only();
		$this->assertSame( self::PAY_ID, $donation->gateway_payment_id );

		$init = $this->f->http->requests[0];
		$this->assertSame( CsobGateway::API_TEST . '/payment/init', $init['url'] );
		$body = json_decode( $init['body'], true );
		$this->assertIsArray( $body );
		$this->assertSame( ( new \DateTimeImmutable( '@' . DonationFlow::NOW ) )->setTimezone( new \DateTimeZone( 'Europe/Prague' ) )->format( 'YmdHis' ), $body['dttm'] );
		$this->assertSame( base64_encode( $donation->public_id ), $body['merchantData'] );
		$this->assertSame( 'GET', $body['returnMethod'] );
		$this->assertLessThanOrEqual( 20, mb_strlen( $body['cart'][0]['name'] ) );
		$signature = $body['signature'];
		unset( $body['signature'] );
		$this->assertTrue( RsaKey::verify( CsobGateway::text_to_sign( $body, CsobGateway::INIT_ORDER ), $signature, self::merchant_public(), RsaKey::SHA256 ) );

		$url = (string) ( $out->body['redirect'] ?? '' );
		$this->assertSame( 1, preg_match( '#^' . preg_quote( CsobGateway::API_TEST, '#' ) . '/payment/process/M1MIPS0000/7624c5e60252%40HA/(\d{14})/([^/]+)$#', $url, $m ) );
		$this->assertTrue( RsaKey::verify( 'M1MIPS0000|' . self::PAY_ID . '|' . $m[1], rawurldecode( $m[2] ), self::merchant_public(), RsaKey::SHA256 ) );
	}

	public function test_csob_unsigned_or_failed_init_is_refused(): void {
		$this->csob();
		$this->bank_reply( 1, array(), false );
		$this->assertNotSame( 200, $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW )->status );
		$this->f->http->reply(
			array(
				'resultCode'    => 110,
				'resultMessage' => 'Invalid signature',
			),
			400
		);
		$this->assertNotSame( 200, $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW )->status );
	}

	public function test_csob_return_and_status(): void {
		$gateway = $this->csob();
		$this->bank_reply( 1 );
		$donation = $this->donate();

		$fields              = array(
			'payId'         => self::PAY_ID,
			'dttm'          => '20270115090500',
			'resultCode'    => '0',
			'resultMessage' => 'OK',
			'paymentStatus' => '7',
			'authCode'      => '637413',
			'merchantData'  => base64_encode( $donation->public_id ),
		);
		$fields['signature'] = (string) RsaKey::sign( CsobGateway::text_to_sign( $fields, CsobGateway::RESPONSE_ORDER ), TestKeys::pair( 'bank' )['private'], '', RsaKey::SHA256 );
		$request             = new \WP_REST_Request( 'GET', '/donate-cz/v1/return/csob' );
		foreach ( $fields as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$this->assertSame( $donation->public_id, $gateway->handle_return( $request )->donation_public_id );
		$request->set_param( 'paymentStatus', '4' );
		$this->assertSame( '', $gateway->handle_return( $request )->donation_public_id, 'Changed fields break the signature.' );
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status );

		$this->bank_reply( 7, array( 'authCode' => '637413' ) );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $gateway->fetch_status( $donation ) ) );
		$this->assertSame( DonationStatus::Paid, $this->reload( $donation )->status );
		$status = end( $this->f->http->requests );
		$this->assertIsArray( $status );
		$this->assertStringStartsWith( CsobGateway::API_TEST . '/payment/status/M1MIPS0000/7624c5e60252%40HA/', $status['url'] );

		$this->bank_reply( 8, array(), false );
		$this->expectException( HttpError::class );
		$gateway->fetch_status( $donation );
	}

	public function test_csob_refund_reverses_unsettled_payments(): void {
		$gateway = $this->csob();
		$this->bank_reply( 1 );
		$donation = $this->donate();
		$this->bank_reply( 4 );
		$this->f->processor->process( $gateway->fetch_status( $donation ) );
		$paid = $this->reload( $donation );
		$this->assertSame( DonationStatus::Paid, $paid->status );

		$this->bank_reply( 4 );
		$this->assertFalse( $gateway->refund( $paid, 1000 )->success, 'Unsettled payments are only reversed in full.' );

		$this->bank_reply( 4 );
		$this->bank_reply( 5 );
		$this->assertTrue( $gateway->refund( $paid, null )->success );
		$reverse = end( $this->f->http->requests );
		$this->assertIsArray( $reverse );
		$this->assertSame( 'PUT', $reverse['method'] );
		$this->assertSame( CsobGateway::API_TEST . '/payment/reverse', $reverse['url'] );

		$this->bank_reply( 8 );
		$this->bank_reply( 9 );
		$this->assertTrue( $gateway->refund( $paid, 1000 )->success );
		$refund = end( $this->f->http->requests );
		$this->assertIsArray( $refund );
		$this->assertSame( CsobGateway::API_TEST . '/payment/refund', $refund['url'] );
		$body = json_decode( $refund['body'], true );
		$this->assertIsArray( $body );
		$this->assertSame( 1000, $body['amount'] );
		$this->assertTrue( RsaKey::verify( 'M1MIPS0000|' . self::PAY_ID . '|' . $body['dttm'] . '|1000', $body['signature'], self::merchant_public(), RsaKey::SHA256 ) );
	}

	public function test_csob_monthly_donations_follow_the_setting(): void {
		$off     = $this->csob();
		$sub     = new Subscription( Money::of( 50000 ) );
		$initial = new Donation( Money::of( 50000 ) );
		$context = new PaymentContext( 'https://example.org/r', 'https://example.org/c', 'https://example.org/n', 'Donation', 'jana@example.org' );
		$this->assertNotContains( GatewayInterface::FEATURE_RECURRING, $off->features() );
		$this->assertTrue( $off->create_subscription( $sub, $initial, $context )->is_error() );
		$this->assertTrue( $off->charge_renewal( $sub, $initial )->is_error() );

		$settings = $this->f->settings;
		$on       = new CsobGateway( $this->f->http, new KeyStore( $settings ), new MemoryOrderNumbers(), Mode::Test, static fn( string $name ): string => $settings->get_secret( $name ), static fn(): int => DonationFlow::NOW, true, $this->keys_dir );
		$this->assertContains( GatewayInterface::FEATURE_RECURRING, $on->features() );
	}
}
