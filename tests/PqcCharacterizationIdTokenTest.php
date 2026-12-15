<?php

use PHPUnit\Framework\TestCase;

/**
 * Pins the current ID token verification behavior against the shared PQC fixtures (pqc-sdk-support Phase 0),
 * so later algorithm changes cannot silently alter what the plugin accepts or rejects.
 */
class PqcCharacterizationIdTokenTest extends TestCase {

	private const COVERED_TOKENS = [
		'validEdDSA',
		'validRS512With2048BitKey',
		'validRS512With4096BitKey',
		'validRS256With2048BitKey',
		'validES256',
		'validMlDsa44',
		'validEdDSAWhenJwkHasNoAlg',
		'validRS512WhenJwkHasNoAlg',
		'validEdDSAWithAkpKeyInJwks',
		'validEdDSAWithUnknownKeyTypeInJwks',
		'validEdDSAWithNonStringJwkMembers',
		'tamperedSignature',
		'tamperedPayload',
		'unknownKid',
		'expired',
		'wrongIssuer',
		'headerAlgDiffersFromJwkAlg',
		'headerAlgRS256ForRS512Key',
		'algNoneUnsigned',
		'validES384',
		'validES512',
		'validES384WhenJwkHasNoAlg',
		'validES512WhenJwkHasNoAlg',
		'validMlDsa65',
		'validMlDsa87',
		'validRS512With1024BitKey',
		'validRS512With3072BitKey',
		'validRS512With8192BitKey',
		'validRS512With8200BitKey',
		'validRS256With3072BitKey',
	];

	private const SIGNER_MISMATCH    = "Invalid user authentication token:The token violates some mandatory constraints, details:\n- Token signer mismatch";
	private const SIGNATURE_MISMATCH = "Invalid user authentication token:The token violates some mandatory constraints, details:\n- Token signature mismatch";

	private static $fixtures;

	private $php_errors = [];

	public static function setUpBeforeClass(): void {
		self::$fixtures = json_decode( file_get_contents( __DIR__ . '/fixtures/pqc-fixtures.json' ) );
	}

	protected function setUp(): void {
		Authress_Sso_Login_ErrorLog::$errors = [];
		$this->php_errors = [];
		// WordPress does not turn PHP warnings into exceptions, PHPUnit does by default. Recording them instead pins what production does after the warning.
		set_error_handler( function ( $level, $message ) {
			$this->php_errors[] = [ $level, $message ];
			return true;
		} );
	}

	protected function tearDown(): void {
		restore_error_handler();
	}

	private function decode( $token_name ) {
		$token   = self::$fixtures->tokens->$token_name;
		$options = $this->createMock( Authress_Sso_Login_Options::class );
		$options->method( 'get' )->with( 'customDomain' )->willReturn( self::$fixtures->issuer );
		$jwks    = self::$fixtures->jwks->{ $token->jwks }->keys;
		$manager = new JwksStubLoginManager( $this->createMock( Authress_Sso_Login_UsersRepo::class ), $options, $jwks );

		return $manager->decode_id_token( $token->token );
	}

	private function assertRejectedWithLoggedError( $token_name, $expected_log ) {
		try {
			$this->decode( $token_name );
			$this->fail( "$token_name was accepted." );
		} catch ( Authress_Sso_Login_InvalidIdTokenException $e ) {
			$this->assertSame( [ $expected_log ], Authress_Sso_Login_ErrorLog::$errors );
		}
	}

	private function assertUnsupported( $token_name, $algorithm, $key_type ) {
		try {
			$this->decode( $token_name );
			$this->fail( "$token_name was accepted." );
		} catch ( Authress_Sso_Login_UnsupportedAlgorithmException $e ) {
			$this->assertInstanceOf( Authress_Sso_Login_InvalidIdTokenException::class, $e );
			$this->assertSame( $algorithm, $e->algorithm );
			$this->assertSame( $key_type, $e->key_type );
			$this->assertSame( sprintf( "Unsupported algorithm '%s' for key type '%s'", $algorithm ?? '(none)', $key_type ), $e->getMessage() );
			$this->assertSame( [], $this->php_errors );
		}
	}

	public function testEveryFixtureTokenIsCharacterized() {
		$this->assertSame( self::COVERED_TOKENS, array_keys( (array) self::$fixtures->tokens ) );
	}

	public function testValidEdDSATokenIsAccepted() {
		$claims = $this->decode( 'validEdDSA' );

		$this->assertSame( 'user_fixture', $claims->sub );
		$this->assertSame( [], $this->php_errors );
	}

	public function testValidRS512TokenFromA2048BitKeyIsAccepted() {
		$claims = $this->decode( 'validRS512With2048BitKey' );

		$this->assertSame( 'user_fixture', $claims->sub );
		$this->assertSame( [], $this->php_errors );
	}

	public function testValidRS512TokenFromA4096BitKeyIsAccepted() {
		$claims = $this->decode( 'validRS512With4096BitKey' );

		$this->assertSame( 'user_fixture', $claims->sub );
		$this->assertSame( [], $this->php_errors );
	}

	/**
	 * @testWith ["validRS256With2048BitKey"]
	 *           ["validRS256With3072BitKey"]
	 */
	public function testWillChangeInPhase2ValidRS256TokenIsRejectedAsUnsupported( $token_name ) {
		$this->assertUnsupported( $token_name, 'RS256', 'RSA' );
	}

	public function testValidES256TokenIsRejectedAsUnsupported() {
		$this->assertUnsupported( 'validES256', 'ES256', 'EC' );
	}

	/**
	 * @testWith ["validMlDsa44", "ML-DSA-44"]
	 *           ["validMlDsa65", "ML-DSA-65"]
	 *           ["validMlDsa87", "ML-DSA-87"]
	 */
	public function testWillChangeInPhase4MlDsaTokenIsRejectedAsUnsupported( $token_name, $algorithm ) {
		$this->assertUnsupported( $token_name, $algorithm, 'AKP' );
	}

	/**
	 * @testWith ["validES384"]
	 *           ["validES512"]
	 *           ["validES384WhenJwkHasNoAlg"]
	 *           ["validES512WhenJwkHasNoAlg"]
	 */
	public function testEcTokenIsAccepted( $token_name ) {
		$claims = $this->decode( $token_name );

		$this->assertSame( 'user_fixture', $claims->sub );
		$this->assertSame( [], $this->php_errors );
	}

	private function decode_with_keys( $id_token, $keys ) {
		$options = $this->createMock( Authress_Sso_Login_Options::class );
		$options->method( 'get' )->with( 'customDomain' )->willReturn( self::$fixtures->issuer );
		$manager = new JwksStubLoginManager( $this->createMock( Authress_Sso_Login_UsersRepo::class ), $options, $keys );
		return $manager->decode_id_token( $id_token );
	}

	private static function jwk_of( $variant, $kid ) {
		return clone current( array_filter( self::$fixtures->jwks->$variant->keys, fn ( $key ) => $kid === $key->kid ) );
	}

	public function testEcKeyWhoseDeclaredAlgDoesNotMatchItsCurveIsRejectedAsUnsupported() {
		$key      = self::jwk_of( 'jwksEcWithAlg', 'es384-1' );
		$key->alg = 'ES512';
		try {
			$this->decode_with_keys( self::$fixtures->tokens->validES384->token, [ $key ] );
			$this->fail( 'The mismatched key was accepted.' );
		} catch ( Authress_Sso_Login_UnsupportedAlgorithmException $e ) {
			$this->assertSame( 'ES512', $e->algorithm );
		}
	}

	public function testP256KeyWithoutAnAlgIsRejectedAsUnsupportedBecauseP256HasNoDefault() {
		$key = self::jwk_of( 'jwksAllWithAlg', 'es256-1' );
		unset( $key->alg );
		try {
			$this->decode_with_keys( self::$fixtures->tokens->validES256->token, [ $key ] );
			$this->fail( 'The P-256 key was accepted.' );
		} catch ( Authress_Sso_Login_UnsupportedAlgorithmException $e ) {
			$this->assertNull( $e->algorithm );
		}
	}

	public function testEs384TokenWithATamperedSignatureIsRejected() {
		list( $header, $body, $signature ) = explode( '.', self::$fixtures->tokens->validES384->token );
		$tampered = "$header.$body." . ( 'A' === $signature[0] ? 'B' : 'A' ) . substr( $signature, 1 );
		$this->expectException( Authress_Sso_Login_InvalidIdTokenException::class );
		$this->decode_with_keys( $tampered, [ self::jwk_of( 'jwksEcWithAlg', 'es384-1' ) ] );
	}

	/**
	 * @testWith ["validEdDSAWhenJwkHasNoAlg"]
	 *           ["validRS512WhenJwkHasNoAlg"]
	 */
	public function testTokenIsAcceptedWhenTheJwkHasNoAlgByDefaultingFromTheKeyType( $token_name ) {
		$claims = $this->decode( $token_name );

		$this->assertSame( 'user_fixture', $claims->sub );
		$this->assertSame( [], $this->php_errors );
	}

	public function testJwkEntriesThatAreNullNotObjectsOrHaveANonStringKidAreIgnored() {
		$ed_key  = current( array_filter( self::$fixtures->jwks->jwksAllWithAlg->keys, fn ( $key ) => 'ed-1' === $key->kid ) );
		$options = $this->createMock( Authress_Sso_Login_Options::class );
		$options->method( 'get' )->with( 'customDomain' )->willReturn( self::$fixtures->issuer );
		$keys    = [ null, 'not-a-key', (object) [ 'kid' => [ 'ed-1' ], 'kty' => 'OKP' ], $ed_key ];
		$manager = new JwksStubLoginManager( $this->createMock( Authress_Sso_Login_UsersRepo::class ), $options, $keys );

		$this->assertSame( 'user_fixture', $manager->decode_id_token( self::$fixtures->tokens->validEdDSA->token )->sub );
		$this->assertSame( [], $this->php_errors );
	}

	/**
	 * @testWith ["not-a-jwt"]
	 *           [""]
	 */
	public function testMalformedIdTokenIsRejectedAsAnInvalidIdToken( $id_token ) {
		$options = $this->createMock( Authress_Sso_Login_Options::class );
		$options->method( 'get' )->with( 'customDomain' )->willReturn( self::$fixtures->issuer );
		$manager = new JwksStubLoginManager( $this->createMock( Authress_Sso_Login_UsersRepo::class ), $options, [] );

		$this->expectException( Authress_Sso_Login_InvalidIdTokenException::class );
		$manager->decode_id_token( $id_token );
	}

	public function testEdDSATokenIsAcceptedWhenTheJwksAlsoContainsAnAkpKey() {
		$claims = $this->decode( 'validEdDSAWithAkpKeyInJwks' );

		$this->assertSame( 'user_fixture', $claims->sub );
		$this->assertSame( [], $this->php_errors );
	}

	public function testEdDSATokenIsAcceptedWhenTheJwksAlsoContainsAnUnknownKeyType() {
		$claims = $this->decode( 'validEdDSAWithUnknownKeyTypeInJwks' );

		$this->assertSame( 'user_fixture', $claims->sub );
		$this->assertSame( [], $this->php_errors );
	}

	public function testEdDSATokenIsAcceptedWhenTheJwkHasNonStringMembers() {
		$claims = $this->decode( 'validEdDSAWithNonStringJwkMembers' );

		$this->assertSame( 'user_fixture', $claims->sub );
		$this->assertSame( [], $this->php_errors );
	}

	public function testTamperedSignatureIsRejected() {
		$this->assertRejectedWithLoggedError( 'tamperedSignature', self::SIGNATURE_MISMATCH );
	}

	public function testTamperedPayloadIsRejected() {
		$this->assertRejectedWithLoggedError( 'tamperedPayload', self::SIGNATURE_MISMATCH );
	}

	public function testUnknownKidIsRejectedWithoutLoggingAnError() {
		try {
			$this->decode( 'unknownKid' );
			$this->fail( 'unknownKid was accepted.' );
		} catch ( Authress_Sso_Login_InvalidIdTokenException $e ) {
			$this->assertNull( $e->getPrevious() );
			$this->assertSame( [], Authress_Sso_Login_ErrorLog::$errors );
		}
	}

	public function testExpiredTokenIsRejected() {
		$this->assertRejectedWithLoggedError(
			'expired',
			"Invalid user authentication token:The token violates some mandatory constraints, details:\n- The token is expired"
		);
	}

	public function testTokenFromTheWrongIssuerIsRejected() {
		$this->assertRejectedWithLoggedError(
			'wrongIssuer',
			"Invalid user authentication token:The token violates some mandatory constraints, details:\n- The token was not issued by the given issuers"
		);
	}

	public function testHeaderAlgRS512ForAnEdDSAJwkIsRejected() {
		$this->assertRejectedWithLoggedError( 'headerAlgDiffersFromJwkAlg', self::SIGNER_MISMATCH );
	}

	public function testHeaderAlgRS256ForAnRS512JwkIsRejected() {
		$this->assertRejectedWithLoggedError( 'headerAlgRS256ForRS512Key', self::SIGNER_MISMATCH );
	}

	public function testAlgNoneUnsignedTokenIsRejected() {
		$this->assertRejectedWithLoggedError( 'algNoneUnsigned', self::SIGNER_MISMATCH );
	}

	/**
	 * @testWith ["validRS512With3072BitKey"]
	 *           ["validRS512With8192BitKey"]
	 */
	public function testValidRS512TokenWithinTheKeySizeBoundsIsAccepted( $token_name ) {
		$claims = $this->decode( $token_name );

		$this->assertSame( 'user_fixture', $claims->sub );
		$this->assertSame( [], $this->php_errors );
	}

	public function testWillChangeInPhase2ValidRS512TokenAboveThe8192BitCeilingIsAccepted() {
		$claims = $this->decode( 'validRS512With8200BitKey' );

		$this->assertSame( 'user_fixture', $claims->sub );
		$this->assertSame( [], $this->php_errors );
	}

	public function testValidRS512TokenBelowThe2048BitFloorIsRejectedByTheJwtLibraryKeyLengthGuard() {
		try {
			$this->decode( 'validRS512With1024BitKey' );
			$this->fail( 'validRS512With1024BitKey was accepted.' );
		} catch ( Authress_Sso_Login_InvalidIdTokenException $e ) {
			$this->assertStringStartsWith(
				'Lcobucci\JWT\Signer\InvalidKeyProvided: Key provided is shorter than 2048 bits, only 1024 bits provided',
				$e->getMessage()
			);
			$this->assertSame( [], $this->php_errors );
		}
	}
}
