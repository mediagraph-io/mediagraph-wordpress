<?php
/**
 * Credential store.
 *
 * Single source of truth for the connection: tokens, expiry, and the cached
 * identity we got back from /api/whoami. Nothing else in the plugin reads the
 * mediagraph_* options directly, so token state can never go stale in one
 * place while being fresh in another.
 *
 * @package MediagraphAssets
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the plugin's connection state.
 */
class Mediagraph_Credentials {

	const TOKEN_STATE = 'mediagraph_oauth_tokens';

	private const LEGACY_TOKEN_OPTIONS = array(
		'access_token'  => 'mediagraph_access_token',
		'refresh_token' => 'mediagraph_refresh_token',
		'expires_at'    => 'mediagraph_token_expires_at',
		'created_at'    => 'mediagraph_token_created_at',
		'scope'         => 'mediagraph_token_scope',
	);

	const USER_ID   = 'mediagraph_user_id';
	const USER_NAME = 'mediagraph_user_name';
	const USER_MAIL = 'mediagraph_user_email';

	const ORG_ID   = 'mediagraph_organization_id';
	const ORG_NAME = 'mediagraph_organization_name';
	const ORG_SLUG = 'mediagraph_organization_slug';
	const ROLE     = 'mediagraph_membership_role';

	const API_BASE_URL = 'mediagraph_api_base_url';
	const PLATFORM     = 'mediagraph_platform';

	const DEFAULT_API_BASE_URL = 'https://mediagraph.io';

	/**
	 * Seconds before real expiry at which we treat a token as expired.
	 *
	 * @var int
	 */
	const EXPIRY_GRACE = 300;

	/**
	 * Configured API base URL, always without a trailing slash.
	 *
	 * @return string
	 */
	public function api_base_url() {
		return $this->normalize_api_base_url( get_option( self::API_BASE_URL, '' ) );
	}

	/**
	 * @param mixed $url Stored origin option.
	 * @return string
	 */
	private function normalize_api_base_url( $url ) {
		$url = is_string( $url ) && '' !== trim( $url ) ? trim( $url ) : self::DEFAULT_API_BASE_URL;

		return untrailingslashit( $url );
	}

	/**
	 * Browser-facing base URL.
	 *
	 * Docker development points the server at host.docker.internal, which the
	 * user's browser cannot resolve.
	 *
	 * @param string|null $api_base_url Captured API origin, if already read.
	 * @return string
	 */
	public function browser_base_url( ?string $api_base_url = null ) {
		return str_replace( 'host.docker.internal', 'localhost', $api_base_url ?? $this->api_base_url() );
	}

	/**
	 * Read the token pair as one value, with a fallback for existing installs.
	 *
	 * @return array
	 */
	public function tokens() {
		$tokens = get_option( self::TOKEN_STATE );

		if ( is_array( $tokens ) && ! isset( $tokens['rejected_legacy_refresh'] ) ) {
			return $tokens;
		}

		// Another worker can repopulate a shared cache miss during migration.
		return $this->fresh_tokens() ?? array();
	}

	/**
	 * Read after acquiring the connection lock. A waiting PHP worker may
	 * still have its earlier option values in its in-process object cache.
	 *
	 * @return array|null Null when the database read failed.
	 */
	public function fresh_tokens() {
		global $wpdb;

		$options      = array_merge( array( self::TOKEN_STATE, self::API_BASE_URL ), array_values( self::LEGACY_TOKEN_OPTIONS ) );
		$placeholders = implode( ', ', array_fill( 0, count( $options ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- This read must bypass the option cache; the table and placeholders are derived locally.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name IN ($placeholders)", $options ),
			OBJECT_K
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( null === $rows || '' !== $wpdb->last_error ) {
			return null;
		}

		$stored       = isset( $rows[ self::TOKEN_STATE ] ) ? maybe_unserialize( $rows[ self::TOKEN_STATE ]->option_value ) : null;
		$api_base_url = $this->normalize_api_base_url( $rows[ self::API_BASE_URL ]->option_value ?? '' );

		if ( is_array( $stored ) && ! isset( $stored['rejected_legacy_refresh'] ) ) {
			return $stored + array( 'api_base_url' => $api_base_url );
		}

		$tokens = array( 'connection_id' => '', 'api_base_url' => $api_base_url, 'legacy' => true );

		foreach ( self::LEGACY_TOKEN_OPTIONS as $key => $name ) {
			$value          = $rows[ $name ]->option_value ?? '';
			$tokens[ $key ] = in_array( $key, array( 'expires_at', 'created_at' ), true ) ? (int) $value : $value;
		}

		// An older in-flight worker may still save a replacement in the legacy
		// options. Mark only the rejected token so that replacement stays visible.
		if ( isset( $stored['rejected_legacy_refresh'] ) && hash( 'sha256', $tokens['refresh_token'] ) === $stored['rejected_legacy_refresh'] ) {
			$tokens['refresh_token'] = '';
		}

		return $tokens;
	}

	/**
	 * Current access token.
	 *
	 * @return string
	 */
	public function access_token() {
		return $this->tokens()['access_token'] ?? '';
	}

	/**
	 * Current refresh token.
	 *
	 * @return string
	 */
	public function refresh_token() {
		return $this->tokens()['refresh_token'] ?? '';
	}

	/**
	 * Whether the site has any stored token at all.
	 *
	 * @return bool
	 */
	public function has_token() {
		return '' !== $this->access_token();
	}

	/**
	 * Whether the connection is usable right now.
	 *
	 * A stored-but-expired token that can still be refreshed counts as
	 * connected: the client will refresh transparently on the next call.
	 *
	 * @return bool
	 */
	public function is_connected() {
		$tokens = $this->tokens();

		return ! empty( $tokens['access_token'] ) && ( ! $this->is_expired( $tokens ) || ! empty( $tokens['refresh_token'] ) );
	}

	/**
	 * Whether the access token is expired (or within the grace window).
	 *
	 * Tokens with no recorded expiry are assumed live; the 401 retry in the
	 * client is the backstop.
	 *
	 * @param array|null $tokens Token snapshot, if already read.
	 * @return bool
	 */
	public function is_expired( ?array $tokens = null ) {
		$tokens     = $tokens ?? $this->tokens();
		$expires_at = $tokens['expires_at'] ?? 0;

		if ( $expires_at <= 0 ) {
			return false;
		}

		return ( time() + self::EXPIRY_GRACE ) >= $expires_at;
	}

	/**
	 * Whether a refresh is even possible.
	 *
	 * @return bool
	 */
	public function can_refresh() {
		return '' !== $this->refresh_token();
	}

	/**
	 * Unix timestamp the token expires at, or 0 when unknown.
	 *
	 * @return int
	 */
	public function expires_at() {
		return $this->tokens()['expires_at'] ?? 0;
	}

	/**
	 * Persist a token response while holding the connection lock. A refresh
	 * keeps its connection ID and preserves any omitted refresh token.
	 *
	 * @param string $lock         Held database lock.
	 * @param string $api_base_url Token issuer and API origin.
	 * @param array  $response     Decoded token endpoint response.
	 * @param array  $current      Tokens being refreshed, empty for a new connection.
	 * @return array|null Saved tokens or null on failure.
	 */
	public function store_tokens( $lock, $api_base_url, array $response, array $current = array() ) {
		$created_at = ! empty( $response['created_at'] ) ? (int) $response['created_at'] : time();
		$tokens     = array(
			'connection_id' => $current['connection_id'] ?? wp_generate_uuid4(),
			'api_base_url'  => $api_base_url,
			'access_token'  => (string) $response['access_token'],
			'refresh_token' => ! empty( $response['refresh_token'] ) ? (string) $response['refresh_token'] : ( $current['refresh_token'] ?? '' ),
			'expires_at'    => ! empty( $response['expires_in'] ) ? $created_at + (int) $response['expires_in'] : 0,
			'created_at'    => $created_at,
			'scope'         => ! empty( $response['scope'] ) ? (string) $response['scope'] : ( $current['scope'] ?? '' ),
		);

		if ( ! $this->write_tokens( $lock, $tokens ) ) {
			return null;
		}

		// A saved snapshot is authoritative before removing its legacy copy.
		foreach ( self::LEGACY_TOKEN_OPTIONS as $option ) {
			delete_option( $option );
		}

		return $tokens;
	}

	/**
	 * Mark the rejected grant while leaving its access token usable until expiry.
	 *
	 * @param string $lock   Held database lock.
	 * @param array  $tokens Rejected token snapshot.
	 * @return bool Whether the rejection was recorded.
	 */
	public function reject_refresh_token( $lock, array $tokens ) {
		if ( ! empty( $tokens['legacy'] ) ) {
			return $this->write_tokens( $lock, array( 'rejected_legacy_refresh' => hash( 'sha256', $tokens['refresh_token'] ) ) );
		}

		$tokens['refresh_token'] = '';

		return $this->write_tokens( $lock, $tokens );
	}

	/**
	 * Store credentials atomically. Guard the write itself because wpdb may
	 * retry a query after reconnecting, at which point the session lock is gone.
	 *
	 * @param string $lock   Held database lock.
	 * @param array  $tokens Replacement token snapshot.
	 * @return bool Whether the snapshot is saved.
	 */
	private function write_tokens( $lock, array $tokens ) {
		global $wpdb;

		$value = maybe_serialize( $tokens );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Write one private option only while this database session owns the lock.
		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload)
				SELECT %s, %s, 'no' FROM DUAL WHERE IS_USED_LOCK(%s) = CONNECTION_ID()
				ON DUPLICATE KEY UPDATE option_value = %s",
				self::TOKEN_STATE,
				$value,
				$lock,
				$value
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( ! $written ) {
			return false;
		}

		wp_cache_set( self::TOKEN_STATE, $tokens, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return true;
	}

	/**
	 * Store the identity returned by /api/whoami.
	 *
	 * @param array $whoami Decoded whoami response.
	 * @return void
	 */
	public function store_identity( array $whoami ) {
		$this->set_if( self::USER_ID, isset( $whoami['id'] ) ? $whoami['id'] : null );
		$this->set_if( self::USER_NAME, isset( $whoami['name'] ) ? $whoami['name'] : null );
		$this->set_if( self::USER_MAIL, isset( $whoami['email'] ) ? $whoami['email'] : null );

		$org = isset( $whoami['organization'] ) && is_array( $whoami['organization'] )
			? $whoami['organization']
			: array();

		// Organizations expose "title" as their display name; there is no
		// "name" column on the model.
		$this->set_if( self::ORG_ID, isset( $org['id'] ) ? $org['id'] : null );
		$this->set_if( self::ORG_NAME, isset( $org['title'] ) ? $org['title'] : null );
		$this->set_if( self::ORG_SLUG, isset( $org['slug'] ) ? $org['slug'] : null );

		if ( isset( $whoami['membership']['role_level'] ) ) {
			$this->set_if( self::ROLE, $whoami['membership']['role_level'] );
		}
	}

	/**
	 * Mediagraph organization ID this site is bound to.
	 *
	 * @return string
	 */
	public function organization_id() {
		return (string) get_option( self::ORG_ID, '' );
	}

	/**
	 * Mediagraph organization display name.
	 *
	 * @return string
	 */
	public function organization_name() {
		return (string) get_option( self::ORG_NAME, '' );
	}

	/**
	 * Mediagraph organization slug, which every in-app URL is scoped by.
	 *
	 * @return string
	 */
	public function organization_slug() {
		return (string) get_option( self::ORG_SLUG, '' );
	}

	/**
	 * Browser URL for an asset inside the Mediagraph app.
	 *
	 * The app scopes everything by organization slug and addresses a single
	 * asset through a hash route under /explore, so the shape is:
	 *
	 *     https://mediagraph.io/<org-slug>/explore#/assets/<guid>
	 *
	 * Built from the browser base URL rather than the API one, because a person
	 * clicks this — a Docker host.docker.internal API address would not resolve
	 * for them.
	 *
	 * Returns an empty string when the slug is unknown, so callers can omit the
	 * link instead of offering one that 404s.
	 *
	 * @param string $guid Asset GUID.
	 * @return string
	 */
	public function asset_url( $guid ) {
		$guid = trim( (string) $guid );
		$slug = $this->organization_slug();

		if ( '' === $guid || '' === $slug ) {
			return '';
		}

		return sprintf(
			'%s/%s/explore#/assets/%s',
			untrailingslashit( $this->browser_base_url() ),
			rawurlencode( $slug ),
			rawurlencode( $guid )
		);
	}

	/**
	 * Configured publishing platform.
	 *
	 * @return string
	 */
	public function platform() {
		$platform = (string) get_option( self::PLATFORM, 'wordpress' );

		return '' !== $platform ? $platform : 'wordpress';
	}

	/**
	 * Everything the settings screen needs to describe the connection.
	 *
	 * @return array
	 */
	public function connection_info() {
		$tokens      = $this->tokens();
		$has_token   = ! empty( $tokens['access_token'] );
		$can_refresh = ! empty( $tokens['refresh_token'] );
		$expired     = $this->is_expired( $tokens );

		return array(
			'connected'         => $has_token && ( ! $expired || $can_refresh ),
			'has_token'         => $has_token,
			'expired'           => $expired,
			'can_refresh'       => $can_refresh,
			'user_name'         => (string) get_option( self::USER_NAME, '' ),
			'user_email'        => (string) get_option( self::USER_MAIL, '' ),
			'organization_id'   => $this->organization_id(),
			'organization_name' => $this->organization_name(),
			'membership_role'   => (string) get_option( self::ROLE, '' ),
			'token_created_at'  => $tokens['created_at'] ?? 0,
			'token_expires_at'  => $tokens['expires_at'] ?? 0,
			'scope'             => $tokens['scope'] ?? '',
		);
	}

	/**
	 * Forget the connection while holding the connection lock.
	 *
	 * @param string $lock Held database lock.
	 * @return bool Whether the credentials were cleared.
	 */
	public function forget( $lock ) {
		if ( ! $this->write_tokens( $lock, array( 'connection_id' => wp_generate_uuid4() ) ) ) {
			return false;
		}

		foreach ( self::LEGACY_TOKEN_OPTIONS as $option ) {
			delete_option( $option );
		}

		$this->forget_identity();
		Mediagraph_Cache::flush();

		return true;
	}

	/**
	 * Clear the identity cached for a previous authorization.
	 *
	 * @return void
	 */
	public function forget_identity() {
		$options = array(
			self::USER_ID,
			self::USER_NAME,
			self::USER_MAIL,
			self::ORG_ID,
			self::ORG_NAME,
			self::ORG_SLUG,
			self::ROLE,
		);

		foreach ( $options as $option ) {
			delete_option( $option );
		}
	}

	/**
	 * Write an option only when the incoming value is meaningful.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Candidate value.
	 * @return void
	 */
	private function set_if( $option, $value ) {
		if ( null === $value || '' === $value ) {
			return;
		}

		update_option( $option, is_scalar( $value ) ? (string) $value : $value, false );
	}
}
