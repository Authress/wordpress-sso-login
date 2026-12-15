<?php
/**
 * Class Authress_Sso_Login_UnsupportedAlgorithmException
 *
 * The ID token was signed by a key whose algorithm this plugin version does not verify, so the login is rejected like any other invalid ID token.
 * Upgrading the plugin adds newer algorithms published in the Authress JWKS.
 */
class Authress_Sso_Login_UnsupportedAlgorithmException extends Authress_Sso_Login_InvalidIdTokenException {

	/**
	 * @var string|null The algorithm resolved from the JWK, or null when the key type has no default algorithm.
	 */
	public $algorithm;

	/**
	 * @var string|null
	 */
	public $key_type;

	public function __construct( $algorithm, $key_type ) {
		$this->algorithm = $algorithm;
		$this->key_type  = $key_type;
		parent::__construct( sprintf( "Unsupported algorithm '%s' for key type '%s'", $algorithm ?? '(none)', $key_type ?? '(none)' ) );
	}
}
