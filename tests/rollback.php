<?php
/**
 * Run a test inside a transaction that is rolled back for certain.
 *
 * A plugin that opens or commits its own transaction on a hook ends ours without
 * a word, and from then on the test writes to the site for real. So while this
 * runs, transaction commands of others do nothing, and every write first proves
 * that our transaction is still open. When it is not, the test stops there.
 *
 * Usage: $undo = require __DIR__ . '/rollback.php'; ... $undo();
 *
 * @package WP_Career_Board
 */

// phpcs:disable
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return ( static function (): callable {
	global $wpdb;
	$db   = $wpdb->dbh;
	$do   = static function ( string $sql ) use ( $db ): bool {
		try {
			return (bool) mysqli_query( $db, $sql );
		} catch ( \mysqli_sql_exception $e ) {
			return false;
		}
	};
	$stop = static function ( string $why ) use ( $do ): void {
		$do( 'ROLLBACK' );
		fwrite( STDERR, "STOPPED, nothing more is written: {$why}\n" );
		exit( 1 );
	};
	$seen  = array();
	$guard = static function ( $sql ) use ( $do, $stop, &$seen ) {
		$first = strtoupper( (string) strtok( ltrim( (string) $sql ), " \t\r\n(;" ) );
		if ( in_array( $first, array( 'SELECT', 'SHOW', 'DESCRIBE', 'DESC', 'EXPLAIN', '' ), true ) ) {
			return $sql;
		}
		if ( in_array( $first, array( 'START', 'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RELEASE' ), true ) ) {
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $call ) {
				if ( str_contains( $call['file'] ?? '', '/wp-content/' ) ) {
					$seen[ str_replace( WP_CONTENT_DIR, '', $call['file'] ) . ':' . $call['line'] ] = $first;
					break;
				}
			}
			return 'DO 0';
		}
		if ( in_array( $first, array( 'CREATE', 'ALTER', 'DROP', 'TRUNCATE', 'RENAME', 'LOCK', 'UNLOCK', 'ANALYZE', 'OPTIMIZE' ), true ) && ! preg_match( '/^\s*(CREATE|DROP)\s+TEMPORARY/i', $sql ) ) {
			$stop( 'this would end the transaction: ' . substr( $sql, 0, 120 ) );
		}
		// The savepoint lives exactly as long as the transaction.
		if ( ! $do( 'RELEASE SAVEPOINT wcb_test' ) || ! $do( 'SAVEPOINT wcb_test' ) ) {
			$stop( 'the transaction ended before: ' . substr( $sql, 0, 120 ) );
		}
		return $sql;
	};
	if ( ! $do( 'START TRANSACTION' ) || ! $do( 'SAVEPOINT wcb_test' ) ) {
		$stop( 'no transaction' );
	}
	add_filter( 'query', $guard, PHP_INT_MAX );
	// A fatal error or an exit in the test must undo too.
	register_shutdown_function( static fn() => $do( 'ROLLBACK' ) );

	return static function () use ( $guard, $do, &$seen ): array {
		remove_filter( 'query', $guard, PHP_INT_MAX );
		$do( 'ROLLBACK' );
		wp_cache_flush();
		return $seen;
	};
} )();
