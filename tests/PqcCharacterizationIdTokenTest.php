<?php

use Lcobucci\JWT\Signer\InvalidKeyProvided;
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

	private function assertCrashesWithEmptyKeyOutsideTheInvalidTokenException( $token_name ) {
		try {
			$this->decode( $token_name );
			$this->fail( "$token_name was accepted." );
		} catch ( InvalidKeyProvided $e ) {
			$this->assertSame( 'Key cannot be empty', $e->getMessage() );
			$this->assertSame( [], Authress_Sso_Login_ErrorLog::$errors );
		}
	}

	private function missingXMemberErrors() {
		return [
			[ E_WARNING, 'Undefined property: stdClass::$x' ],
			[ E_DEPRECATED, 'strtr(): Passing null to parameter #1 ($string) of type string is deprecated' ],
		];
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

	public function testWillChangeInPhase1ValidRS256TokenCrashesBecauseTheRsaKeyIsReadAsAnEd25519Key() {
		$this->assertCrashesWithEmptyKeyOutsideTheInvalidTokenException( 'validRS256With2048BitKey' );
		$this->assertSame( $this->missingXMemberErrors(), $this->php_errors );
	}

	public function testWillChangeInPhase1ValidES256TokenIsRejectedOnlyAsSignerMismatchAfterTheEcXCoordinateIsReadAsAnEd25519Key() {
		$this->assertRejectedWithLoggedError( 'validES256', self::SIGNER_MISMATCH );
		$this->assertSame( [], $this->php_errors );
	}

	public function testWillChangeInPhase1ValidMlDsa44TokenCrashesBecauseTheAkpKeyIsReadAsAnEd25519Key() {
		$this->assertCrashesWithEmptyKeyOutsideTheInvalidTokenException( 'validMlDsa44' );
		$this->assertSame( $this->missingXMemberErrors(), $this->php_errors );
	}

	public function testWillChangeInPhase1EdDSATokenIsAcceptedWhenTheJwkHasNoAlgOnlyByFallingIntoTheEdDSABranchWithAWarning() {
		$claims = $this->decode( 'validEdDSAWhenJwkHasNoAlg' );

		$this->assertSame( 'user_fixture', $claims->sub );
		$this->assertSame( [ [ E_WARNING, 'Undefined property: stdClass::$alg' ] ], $this->php_errors );
	}

	public function testWillChangeInPhase1RS512TokenCrashesWhenTheJwkHasNoAlg() {
		$this->assertCrashesWithEmptyKeyOutsideTheInvalidTokenException( 'validRS512WhenJwkHasNoAlg' );
		$this->assertSame(
			array_merge( [ [ E_WARNING, 'Undefined property: stdClass::$alg' ] ], $this->missingXMemberErrors() ),
			$this->php_errors
		);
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
	 * @testWith ["validES384"]
	 *           ["validES512"]
	 */
	public function testWillChangeInPhase1EcTokenIsRejectedOnlyAsSignerMismatchAfterTheEcXCoordinateIsReadAsAnEd25519Key( $token_name ) {
		$this->assertRejectedWithLoggedError( $token_name, self::SIGNER_MISMATCH );
		$this->assertSame( [], $this->php_errors );
	}

	/**
	 * @testWith ["validES384WhenJwkHasNoAlg"]
	 *           ["validES512WhenJwkHasNoAlg"]
	 */
	public function testWillChangeInPhase1EcTokenWhenTheJwkHasNoAlgIsRejectedAsSignerMismatchFromTheEdDSABranch( $token_name ) {
		$this->assertRejectedWithLoggedError( $token_name, self::SIGNER_MISMATCH );
		$this->assertSame( [ [ E_WARNING, 'Undefined property: stdClass::$alg' ] ], $this->php_errors );
	}

	/**
	 * @testWith ["validMlDsa65"]
	 *           ["validMlDsa87"]
	 *           ["validRS256With3072BitKey"]
	 */
	public function testWillChangeInPhase1TokenCrashesBecauseTheKeyIsReadAsAnEd25519Key( $token_name ) {
		$this->assertCrashesWithEmptyKeyOutsideTheInvalidTokenException( $token_name );
		$this->assertSame( $this->missingXMemberErrors(), $this->php_errors );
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

	public function testWillChangeInPhase1ValidRS512TokenAboveThe8192BitCeilingIsAccepted() {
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
