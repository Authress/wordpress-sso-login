<?php
/**
 * Authress_Sso_Login_LoginManager class
 *
 * @package WordPress
 * @subpackage WP-Authress
 * @since 2.0.0
 */

use Lcobucci\Clock\SystemClock;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Validation\Constraint;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use Lcobucci\JWT\Signer\Key\InMemory;

 /**
 * Handles login callbacks and auto-login redirecting
 *
 * @since 2.0.0
 */
class Authress_Sso_Login_LoginManager {

	/**
	 * Instance of Authress_Sso_Login_Options.
	 *
	 * @var null|Authress_Sso_Login_Options
	 */
	protected $a0_options;

	/**
	 * User strategy to use.
	 *
	 * @var Authress_Sso_Login_UsersRepo
	 */
	protected $users_repo;

	/**
	 * Authress_Sso_Login_LoginManager constructor.
	 *
	 * @param Authress_Sso_Login_UsersRepo $users_repo - see member variable doc comment.
	 * @param Authress_Sso_Login_Options   $a0_options - see member variable doc comment.
	 */
	public function __construct( Authress_Sso_Login_UsersRepo $users_repo, Authress_Sso_Login_Options $a0_options ) {
		$this->users_repo = $users_repo;
		$this->a0_options = $a0_options;
	}

	/**
	 * Redirect logged-in users from wp-login.php.
	 * Redirect to Universal Login Page under certain conditions and if the option is turned on.
	 *
	 * @return bool
	 */
	public function login_auto() {
		authress_debug_log('=> login_auto');
		// Not processing form data, just using a redirect parameter if present.
		// phpcs:disable WordPress.Security.NonceVerification.NoNonceVerification

		// Do not redirect anywhere if this is a logout action.
		if ( authress_user_is_currently_on_login_action( [ 'logout' ] ) ) {
			return false;
		}

		// Do not redirect anywhere if the force action is set
		if ( authress_user_is_currently_on_login_action( [ 'force' ] ) ) {
			return false;
		}

		// Do not redirect login page override.
		if ( authress_show_user_wordpress_login_form() ) {
			return false;
		}

		// If the user has a WP session, determine where they should end up and redirect.
		if ( is_user_logged_in() ) {
			$login_redirect = empty( $_REQUEST['redirect_to'] ) ?
				$this->a0_options->get( 'default_login_redirection' ) :
				filter_var( wp_unslash( $_REQUEST['redirect_to'] ), FILTER_SANITIZE_URL );

			// Add a cache buster to avoid an infinite redirect loop on pages that check for auth.
			$login_redirect = add_query_arg( time(), '', $login_redirect );
			wp_safe_redirect( $login_redirect );
			exit;
		}

		return $this->init_authress();

		// phpcs:enable WordPress.Security.NonceVerification.NoNonceVerification
	}

	/**
	 * Process an incoming successful login from Authress, aka login callback.
	 * Authress must be configured and 'authress' URL parameter not empty.
	 * Handles errors and state validation
	 */
	public function init_authress() {
		authress_debug_log('=> init_authress');

		// Not an Authress login process or settings are not configured to allow logins.
		if ( ! authress_plugin_has_been_fully_configured() ) {
			authress_debug_log('    Plugin has not been loaded yet.');
			return false;
		}

		// Catch any incoming errors and stop the login process.
		if ( ! empty( $_REQUEST['error'] ) || ! empty( $_REQUEST['error_description'] ) ) {
			setcookie('authress-authorization-step', 'log');
			// Input variable is sanitized.
			// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$error_msg  = sanitize_text_field( rawurldecode( wp_unslash( $_REQUEST['error_description'] ) ) );
			$error_code = sanitize_text_field( rawurldecode( wp_unslash( $_REQUEST['error'] ) ) );
			// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$this->die_on_login( $error_msg, $error_code );
			return false;
		}

		// No need to process a login if the user is already logged in and there is no error.
		if (is_user_logged_in()) {
			authress_debug_log('    returning without further setup');
			return true;
		}

		try {
			return $this->handle_login_redirect();
		} catch ( Authress_Sso_Login_LoginFlowValidationException $e ) {

			// Errors encountered during the OAuth login flow.
			$this->die_on_login( $e->getMessage(), $e->getCode() );
		} catch ( Authress_Sso_Login_BeforeLoginException $e ) {

			// Errors encountered during the WordPress login flow.
			$this->die_on_login( $e->getMessage(), $e->getCode() );
		} catch ( Authress_Sso_Login_InvalidIdTokenException $e ) {
			$code            = 'invalid_id_token';
			$display_message = __( 'Invalid ID token', 'wp-authress' );
			Authress_Sso_Login_ErrorLog::insert_error(__METHOD__ . ' L:' . __LINE__, new WP_Error( $code, $display_message . ': ' . $e->getMessage() ));
			$this->die_on_login( $display_message, $code );
		}

		return is_user_logged_in();
	}

	/**
	 * Main login flow using the Authorization Code Grant.
	 *
	 * @throws Authress_Sso_Login_LoginFlowValidationException - OAuth login flow errors.
	 * @throws Authress_Sso_Login_BeforeLoginException - Errors encountered during the authress_before_login action.
	 * @throws Authress_Sso_Login_InvalidIdTokenException If the ID token does not validate.
	 *
	 */
	public function handle_login_redirect() {
		setcookie('authress-authorization-step', 'parse');
		authress_debug_log('=> handle_login_redirect()');
		$access_token = sanitize_text_field(isset($_COOKIE['authorization']) ? wp_unslash($_COOKIE['authorization']) : '');
		if (!isset($_COOKIE['authorization']) && isset($_REQUEST['access_token'])) {
			$access_token = sanitize_text_field(wp_unslash($_REQUEST['access_token']));
			setcookie('authorization', $access_token);
		}

		$id_token = sanitize_text_field(wp_unslash(isset($_COOKIE['user']) ? $_COOKIE['user'] : ''));
		if (!isset($_COOKIE['user']) && isset($_REQUEST['id_token'])) {
			$id_token = sanitize_text_field(wp_unslash($_REQUEST['id_token']));
			setcookie('user', $id_token);
		}

		authress_debug_log('    access_token: ' . $access_token);
		authress_debug_log('    id_token:' . $id_token);

		if (empty($id_token) || empty($access_token)) {
			authress_debug_log('    No tokens set, user is not logged in');
			return false;
		}

		// Decode the incoming ID token for the Authress user.
		$decoded_token = $this->decode_id_token( $id_token );
		$userinfo = $this->clean_id_token( $decoded_token );
		setcookie('authress-authorization-step', 'valid');

		if ( $this->login_user($userinfo) ) {
			authress_debug_log('    Tokens set, user is logged in');
			return true;
		}
	}

	/**
	 * Attempts to log the user in and create a new user, if possible/needed.
	 *
	 * @param object      $userinfo - Authress profile of the user.
	 *
	 * @return bool
	 *
	 * @throws Authress_Sso_Login_LoginFlowValidationException - OAuth login flow errors.
	 * @throws Authress_Sso_Login_BeforeLoginException - Errors encountered during the authress_before_login action.
	 */
	public function login_user( $userinfo) {
		$authress_sub        = $userinfo->sub;
		list( $strategy ) = explode( '|', $authress_sub );
		$user = $this->users_repo->find_authress_user( $authress_sub );

		if ( ! is_null( $user ) ) {
			setcookie('authress-authorization-step', 'update');
			authress_debug_log('    Existing user: updating');
			// User exists so log them in.
			if ( isset( $userinfo->email ) && $user->data->user_email !== $userinfo->email ) {
				$description = $user->data->description;
				if ( empty( $description ) ) {
					if ( isset( $userinfo->headline ) ) {
						$description = $userinfo->headline;
					}
					if ( isset( $userinfo->description ) ) {
						$description = $userinfo->description;
					}
					if ( isset( $userinfo->bio ) ) {
						$description = $userinfo->bio;
					}
					if ( isset( $userinfo->about ) ) {
						$description = $userinfo->about;
					}
				}

				setcookie('authress-authorization-step', 'propagate');
				$updater = new Authress_Sso_Login_UsersRepo( $this->a0_options );
				$updater->update($user->data->ID, $userinfo);
			}

			setcookie('authress-authorization-step', 'store');
			$this->users_repo->update_authress_object( $user->data->ID, $userinfo );
			$this->do_login( $user);
			return is_user_logged_in();
		}
		try {
			setcookie('authress-authorization-step', 'create');
			authress_debug_log('    New user: creating.');
			$creator = new Authress_Sso_Login_UsersRepo( $this->a0_options );
			$user_id = $creator->create( $userinfo);
			$user    = get_user_by( 'id', $user_id );
			$this->do_login( $user);
			return is_user_logged_in();
		} catch ( Authress_Sso_Login_CouldNotCreateUserException $e ) {

			throw new Authress_Sso_Login_LoginFlowValidationException( $e->getMessage() );
		}
		return is_user_logged_in();
	}

	/**
	 * Does all actions required to log the user in to WordPress, invoking hooks as necessary
	 *
	 * @param object      $user - the WP user object, such as returned by get_user_by().
	 *
	 * @throws Authress_Sso_Login_BeforeLoginException - Errors encountered during the authress_before_login action.
	 */
	private function do_login( $user) {
		authress_debug_log('=> LoginManager.do_login');
		$remember_users_session = $this->a0_options->get( 'remember_users_session', true);

		$secure_cookie = is_ssl();
		$secure_cookie = apply_filters('secure_signon_cookie',
			$secure_cookie,
			[
				'user_login' => $user->user_login,
				'user_password' => null,
				'remember' => $remember_users_session
			]
		);

		authress_debug_log($user->user_login);

		setcookie('authress-authorization-step', 'complete');
		wp_set_auth_cookie( $user->ID, $remember_users_session, $secure_cookie );
		do_action( 'wp_login', $user->user_login, $user );
	}

	/**
	 * Complete the logout process based on settings.
	 * Hooked to `wp_logout` action.
	 * IMPORTANT: Internal callback use only, do not call this function directly!
	 *
	 * @see Authress_Sso_Login_LoginManager::init()
	 *
	 * @link https://codex.wordpress.org/Plugin_API/Action_Reference/wp_logout
	 */
	public function logout() {
		authress_debug_log('=> LoginManager.logout          ' . wp_parse_url(get_site_url())['host']);

		if (!isset($_COOKIE['user']) && !isset($_COOKIE['authorization'])) {
			authress_debug_log("    User not logged in, going to login screen.");
			wp_safe_redirect(wp_login_url());
			exit();
		}
		
		setcookie('user', '');
		setcookie('authorization', '');
		if ( ! authress_plugin_has_been_fully_configured() ) {
			return;
		}

		$authressLoginHostUrl = $this->a0_options->get('customDomain');
		$applicationId = $this->a0_options->get('applicationId');

		$authressLogoutUrl = $authressLoginHostUrl . "/logout?" . build_query(array(
			"redirect_uri" => rawurlencode(home_url()),
			"client_id" => $applicationId
		));

		authress_debug_log("     Logout Redirect: " . $authressLogoutUrl);

		wp_safe_redirect( $authressLogoutUrl );
		exit();
	}

	/**
	 * Get a value from query_vars or request global.
	 *
	 * @see https://developer.wordpress.org/reference/hooks/query_vars/
	 *
	 * @param string $key - query var key to return.
	 *
	 * @return string|null
	 */
	protected function query_vars( $key ) {
		global $wp_query;

		if ( isset( $wp_query->query_vars[ $key ] ) ) {
			return $wp_query->query_vars[ $key ];
		}

		if ( isset( $_REQUEST[ $key ] ) ) {
			return sanitize_text_field(wp_unslash( $_REQUEST[ $key ] ));
		}

		return null;
	}

	/**
	 * Die during login process with a message
	 *
	 * @param string     $msg - translated error message to display.
	 * @param string|int $code - error code, if given.
	 */
	protected function die_on_login( $msg = '', $code = 0 ) {
		authress_debug_log('    Ending User Session: ' . $msg . ' ' . $code);

		// Log the user out completely.
		wp_destroy_current_session();
		wp_clear_auth_cookie();
		wp_set_current_user( 0 );
		wp_logout();
		exit;
	}

	/**
	 * @param string $id_token
	 * @return object
	 * @throws Authress_Sso_Login_InvalidIdTokenException - Token was not valid.
	 */
	public function decode_id_token( $id_token ) {
		authress_debug_log('=> decode_id_token()');
		$configured_issuer = rtrim( (string) $this->a0_options->get('customDomain'), '/' );

		$config = Configuration::forUnsecuredSigner();
		try {
			$token = $config->parser()->parse( (string) $id_token );
		} catch ( InvalidArgumentException $e ) {
			authress_debug_log( '   Malformed ID token: ' . $e->getMessage() );
			throw new Authress_Sso_Login_InvalidIdTokenException( $e );
		}
		$keyId = $token->headers()->get('kid');

		$keys = $this->fetch_jwks( $configured_issuer );

		// Authress adds new key types to the JWKS over time, so only the entry matching the kid is ever interpreted.
		$element = null;
		foreach ( is_array( $keys ) ? $keys : [] as $candidate ) {
			if ( is_object( $candidate ) && isset( $candidate->kid ) && is_string( $candidate->kid ) && $candidate->kid === $keyId ) {
				$element = $candidate;
				break;
			}
		}

		if ( null === $element ) {
			authress_debug_log('   No $JWK found: ' . wp_json_encode($keys));
			throw new Authress_Sso_Login_InvalidIdTokenException();
		}

		$key_type  = isset( $element->kty ) && is_string( $element->kty ) ? $element->kty : null;
		$algorithm = self::resolve_algorithm( $element );
		// Older plugin versions only read alg and x, so an EdDSA key without kty must keep verifying.
		if ( ( 'RS256' === $algorithm || 'RS512' === $algorithm ) && 'RSA' === $key_type ) {
			$modulus      = is_string( $element->n ?? null ) ? ltrim( (string) base64_decode( strtr( $element->n, '-_', '+/' ), true ), "\x00" ) : '';
			$modulus_bits = '' === $modulus ? 0 : ( strlen( $modulus ) - 1 ) * 8 + strlen( decbin( ord( $modulus[0] ) ) );
			if ( $modulus_bits < 2048 || $modulus_bits > 8192 ) {
				authress_debug_log( "   RSA key size {$modulus_bits} bits is outside 2048 to 8192" );
				throw new Authress_Sso_Login_InvalidIdTokenException( "RSA key size {$modulus_bits} bits is outside 2048 to 8192" );
			}
			$signer       = 'RS256' === $algorithm ? new Signer\Rsa\Sha256() : new Signer\Rsa\Sha512();
			$jwkConverter = new CoderCat\JWKToPEM\JWKConverter();
			try {
				$jwk = InMemory::plainText( $jwkConverter->toPEM( json_decode( wp_json_encode( $element ), true ) ) );
			} catch ( Exception $e ) {
				authress_debug_log( '   Invalid RSA JWK: ' . $e->getMessage() );
				throw new Authress_Sso_Login_InvalidIdTokenException( $e );
			}
		} elseif ( 'EdDSA' === $algorithm && ( null === $key_type || 'OKP' === $key_type ) && isset( $element->x ) && is_string( $element->x ) && '' !== $element->x ) {
			$signer = new Signer\Eddsa();
			$jwk    = InMemory::plainText( base64_decode( strtr( $element->x, '-_', '+/' ) ), true );
		} elseif ( ( 'ES384' === $algorithm && 'EC' === $key_type && 'P-384' === ( $element->crv ?? null ) ) || ( 'ES512' === $algorithm && 'EC' === $key_type && 'P-521' === ( $element->crv ?? null ) ) ) {
			$signer = 'ES384' === $algorithm ? Signer\Ecdsa\Sha384::create() : Signer\Ecdsa\Sha512::create();
			$pem    = self::ec_jwk_to_pem( $element );
			if ( null === $pem ) {
				authress_debug_log( '   Invalid EC JWK coordinates' );
				throw new Authress_Sso_Login_InvalidIdTokenException();
			}
			$jwk = InMemory::plainText( $pem );
		} else {
			authress_debug_log( "   Unsupported JWK algorithm: {$algorithm} for kty {$key_type}" );
			throw new Authress_Sso_Login_UnsupportedAlgorithmException( $algorithm, $key_type );
		}

		$config->setValidationConstraints(
			new Constraint\LooseValidAt(SystemClock::fromUTC()),
			new Constraint\IssuedBy(...$this->get_allowed_issuers( $configured_issuer )),
			new Constraint\SignedWith($signer, $jwk)
		);
		$constraints = $config->validationConstraints();

		try {
			$config->validator()->assert($token, ...$constraints);
			$userObject = (object) $token->claims()->all();
			return $userObject;
		} catch (RequiredConstraintsViolated $e) {
			authress_debug_log('   Invalid user authentication token. Error:' . $e->getMessage());
			Authress_Sso_Login_ErrorLog::insert_error( __METHOD__, __( 'Invalid user authentication token:', 'wp-authress' ) . $e->getMessage());
			throw new Authress_Sso_Login_InvalidIdTokenException($e);
		} catch (Exception $e) {
			authress_debug_log('   Invalid user authentication token. Error:' . $e->getMessage());
			Authress_Sso_Login_ErrorLog::insert_error( __METHOD__, __( 'Failed to verify authentication token:', 'wp-authress' ) . $e->getMessage());
			throw new Authress_Sso_Login_InvalidIdTokenException($e);
		}
	}

	protected function fetch_jwks( $issuer ) {
		$client = new GuzzleHttp\Client([
			'base_uri' => $issuer,
			'decode_content' => false,
			'headers' => [ 'User-Agent' => 'Authress SDK; WordPress; ;' ]
		]);

		$response = $client->request('GET', '/.well-known/openid-configuration/jwks');
		$jwks = json_decode($response->getBody()->getContents());
		return is_object( $jwks ) && isset( $jwks->keys ) && is_array( $jwks->keys ) ? $jwks->keys : [];
	}

	/**
	 * The algorithm always comes from the JWK, the token header never selects it. A JWK without an alg uses the Authress default for its key type.
	 *
	 * @param object $element - The JWK matching the token kid.
	 *
	 * @return string|null
	 */
	private static function resolve_algorithm( $element ) {
		if ( isset( $element->alg ) && is_string( $element->alg ) && '' !== $element->alg ) {
			return $element->alg;
		}
		$key_type = $element->kty ?? null;
		if ( 'OKP' === $key_type && 'Ed25519' === ( $element->crv ?? null ) ) {
			return 'EdDSA';
		}
		if ( 'RSA' === $key_type ) {
			return 'RS512';
		}
		// P-256 has no default, ES256 is not verified.
		if ( 'EC' === $key_type && 'P-384' === ( $element->crv ?? null ) ) {
			return 'ES384';
		}
		if ( 'EC' === $key_type && 'P-521' === ( $element->crv ?? null ) ) {
			return 'ES512';
		}
		return null;
	}

	/**
	 * JWS ECDSA keys are an uncompressed point, so the PEM is the fixed SubjectPublicKeyInfo prefix for the curve followed by 0x04 || x || y.
	 *
	 * @param object $element - A P-384 or P-521 JWK.
	 *
	 * @return string|null The PEM, or null when the coordinates are not valid for the curve.
	 */
	private static function ec_jwk_to_pem( $element ) {
		$prefixes = [
			'P-384' => [ '3076301006072a8648ce3d020106052b81040022036200', 48 ],
			'P-521' => [ '30819b301006072a8648ce3d020106052b8104002303818600', 66 ],
		];
		if ( ! isset( $element->x, $element->y ) || ! is_string( $element->x ) || ! is_string( $element->y ) ) {
			return null;
		}
		list( $prefix, $coordinate_length ) = $prefixes[ $element->crv ];
		$x = base64_decode( strtr( $element->x, '-_', '+/' ), true );
		$y = base64_decode( strtr( $element->y, '-_', '+/' ), true );
		if ( false === $x || false === $y || strlen( $x ) !== $coordinate_length || strlen( $y ) !== $coordinate_length ) {
			return null;
		}
		$der = hex2bin( $prefix ) . "\x04" . $x . $y;
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PEM armor is base64 of the DER by definition.
		return "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( $der ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	}

	/**
	 * Authress accounts are reachable on both their login and api hosts, so ID tokens issued from either host are valid for the configured account domain.
	 *
	 * @param string $configured_issuer - The configured custom domain without trailing slashes.
	 *
	 * @return string[]
	 */
	public function get_allowed_issuers( $configured_issuer ) {
		$issuers = [ $configured_issuer ];
		$host = wp_parse_url( $configured_issuer, PHP_URL_HOST );
		if ( is_string( $host ) && preg_match( '/^([a-z0-9-]+)\.[a-z0-9-]+\.authress\.io$/', $host, $account ) ) {
			$issuers[] = "https://{$account[1]}.login.authress.io";
			$issuers[] = "https://{$account[1]}.api.authress.io";
		}
		return array_values( array_unique( $issuers ) );
	}

	/**
	 * Remove unnecessary ID token properties.
	 *
	 * @param stdClass $id_token_obj - ID token object to clean.
	 *
	 * @return stdClass
	 *
	 * @codeCoverageIgnore - Private method
	 */
	private function clean_id_token( $id_token_obj ) {
		foreach ( [ 'iss', 'aud', 'iat', 'exp', 'nonce' ] as $attr ) {
			unset( $id_token_obj->$attr );
		}
		return $id_token_obj;
	}
}
