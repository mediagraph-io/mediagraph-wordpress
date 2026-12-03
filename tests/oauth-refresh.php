<?php
/**
 * Run from the plugin checkout against a disposable WordPress installation:
 * WP_ENVIRONMENT_TYPE=local WP_TEST_ROOT=/path/to/wordpress php tests/oauth-refresh.php
 * Leave the plugin inactive. The test loads the classes from this checkout.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

function assert_refresh_test( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function refresh_test_response( $status, array $body ) {
	return array( 'response' => array( 'code' => $status ), 'body' => wp_json_encode( $body ) );
}

$wordpress = getenv( 'WP_TEST_ROOT' );
assert_refresh_test( $wordpress && is_file( $wordpress . '/wp-load.php' ), 'Set WP_TEST_ROOT to an installed, disposable WordPress site.' );
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
define( 'DISABLE_WP_CRON', true );
require $wordpress . '/wp-load.php';
assert_refresh_test( 'local' === wp_get_environment_type(), 'Use a disposable WordPress site with WP_ENVIRONMENT_TYPE=local.' );
assert_refresh_test( ! class_exists( 'Mediagraph_Credentials', false ), 'Deactivate Mediagraph in the test WordPress installation.' );

define( 'MEDIAGRAPH_VERSION', 'oauth-refresh-test' );
foreach ( array( 'logger', 'credentials', 'oauth', 'client' ) as $file ) {
	require __DIR__ . '/../includes/class-mediagraph-' . $file . '.php';
}

$credentials = new Mediagraph_Credentials();
$oauth       = new Mediagraph_OAuth( $credentials );
$case        = $argv[1] ?? '';

if ( 'picker-worker' === $case ) {
	$directory     = $argv[2];
	$worker_number = (int) $argv[3];
	$client        = new Mediagraph_Client( $credentials, $oauth );

	add_filter( 'pre_http_request', static function ( $preempt, $args, $url ) use ( $directory, $worker_number ) {
		assert_refresh_test( 'mediagraph-refresh.test' === wp_parse_url( $url, PHP_URL_HOST ), 'Unexpected request outside the test service.' );

		if ( '/oauth/token' === wp_parse_url( $url, PHP_URL_PATH ) ) {
			assert_refresh_test( 'old-refresh' === $args['body']['refresh_token'], 'A picker request tried to rotate the fresh token again.' );
			file_put_contents( $directory . '/exchanges', "refresh\n", FILE_APPEND | LOCK_EX );
			usleep( 300000 );

			return refresh_test_response( 200, array( 'access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 3600 ) );
		}

		if ( 'Bearer old-access' === $args['headers']['Authorization'] ) {
			touch( $directory . '/waiting-' . $worker_number );
			$deadline = microtime( true ) + 10;
			while ( count( glob( $directory . '/waiting-*' ) ) < 6 && microtime( true ) < $deadline ) {
				usleep( 20000 );
			}
			assert_refresh_test( 6 === count( glob( $directory . '/waiting-*' ) ), 'Picker workers did not all use the original access token.' );

			return refresh_test_response( 401, array( 'error' => 'invalid_token' ) );
		}

		assert_refresh_test( 'Bearer new-access' === $args['headers']['Authorization'], 'Picker did not retry with the saved access token.' );

		return refresh_test_response( 200, array( 'ok' => true ) );
	}, 10, 3 );

	assert_refresh_test( array( 'ok' => true ) === $client->get( '/api/collections' ), 'The picker did not recover from its 401 response.' );
	exit;
}

if ( 'cache-worker' === $case ) {
	// A worker that read the legacy state can republish this stale miss after migration.
	$notoptions                                       = (array) wp_cache_get( 'notoptions', 'options' );
	$notoptions[ Mediagraph_Credentials::TOKEN_STATE ] = true;
	wp_cache_set( 'notoptions', $notoptions, 'options' );
	assert_refresh_test( 'new-access' === $credentials->access_token() && 'new-refresh' === $credentials->refresh_token(), 'A stale cached miss hid the saved token pair.' );
	exit;
}

$existing      = $credentials->fresh_tokens();
assert_refresh_test( is_array( $existing ) && empty( $existing['access_token'] ) && empty( $existing['refresh_token'] ), 'Use a fresh WordPress install without Mediagraph credentials.' );
$option_values = array(
	'mediagraph_access_token'            => 'old-access',
	'mediagraph_refresh_token'           => 'old-refresh',
	'mediagraph_token_expires_at'        => time() + 3600,
	Mediagraph_Credentials::API_BASE_URL => 'https://mediagraph-refresh.test',
);
foreach ( array_merge( array_keys( $option_values ), array( Mediagraph_Credentials::TOKEN_STATE ) ) as $name ) {
	assert_refresh_test( null === get_option( $name, null ), 'Use a fresh WordPress install without Mediagraph options.' );
}
$directory = tempnam( sys_get_temp_dir(), 'mediagraph-refresh-test-' );
assert_refresh_test( $directory && unlink( $directory ) && mkdir( $directory, 0700 ), 'Unable to create a temporary test directory.' );
$workers = array();

try {
	foreach ( $option_values as $name => $value ) {
		add_option( $name, $value, '', false );
	}

	for ( $number = 1; $number <= 6; $number++ ) {
		$worker = proc_open( array( PHP_BINARY, __FILE__, 'picker-worker', $directory, (string) $number ), array( STDIN, STDOUT, STDERR ), $pipes );
		assert_refresh_test( is_resource( $worker ), 'Unable to start a picker worker.' );
		$workers[] = $worker;
	}

	foreach ( $workers as $worker ) {
		assert_refresh_test( 0 === proc_close( $worker ), 'A picker worker failed.' );
	}
	assert_refresh_test( 1 === count( file( $directory . '/exchanges' ) ?: array() ), 'Concurrent picker requests exchanged more than one refresh token.' );

	$worker = proc_open( array( PHP_BINARY, __FILE__, 'cache-worker' ), array( STDIN, STDOUT, STDERR ), $pipes );
	assert_refresh_test( is_resource( $worker ) && 0 === proc_close( $worker ), 'A new worker could not read the migrated grant.' );

	add_filter( 'pre_http_request', static function ( $preempt, $args, $url ) {
		assert_refresh_test( 'https://mediagraph-refresh.test/oauth/token' === $url && 'new-refresh' === $args['body']['refresh_token'], 'The current grant was not sent for refresh.' );

		return refresh_test_response( 400, array( 'error' => 'invalid_grant' ) );
	}, 10, 3 );

	$result = $oauth->refresh( $credentials->fresh_tokens() );
	assert_refresh_test( is_wp_error( $result ) && 'mediagraph_session_expired' === $result->get_error_code(), 'A rejected current grant should ask the user to reconnect.' );
	$saved = $credentials->fresh_tokens();
	assert_refresh_test( 'new-access' === $saved['access_token'] && '' === $saved['refresh_token'], 'Rejection should clear the current refresh token only.' );

	fwrite( STDOUT, "Passed six concurrent 401 retries, stale cache, and rejected current grant.\n" );
} finally {
	foreach ( $workers as $worker ) {
		if ( is_resource( $worker ) ) {
			proc_terminate( $worker );
			proc_close( $worker );
		}
	}
	foreach ( array_merge( array_keys( $option_values ), array( Mediagraph_Credentials::TOKEN_STATE ) ) as $name ) {
		delete_option( $name );
	}
	foreach ( glob( $directory . '/*' ) as $file ) {
		unlink( $file );
	}
	rmdir( $directory );
}
