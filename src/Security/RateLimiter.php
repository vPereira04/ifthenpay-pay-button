<?php
/**
 * Request counting and client address for the public routes.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counts hits per key in a way two parallel requests can't both slip under the limit.
 */
class RateLimiter {

	private const CACHE_GROUP = 'iftp_btn_rate';

	/**
	 * The payer's address. Behind a proxy it is the proxy's, so a site that has one opts in to a forwarded header.
	 */
	public static function client_ip(): string {
		/**
		 * Filters the server variable that holds the real visitor address when the site sits behind a proxy,
		 * e.g. 'HTTP_CF_CONNECTING_IP' for Cloudflare. Empty (the default) means REMOTE_ADDR, which can't be faked.
		 * Only set it when the proxy always overwrites that header, otherwise a payer can pick their own address.
		 *
		 * @param string $header The $_SERVER key, or ''.
		 */
		$header = (string) apply_filters( 'iftp_btn_client_ip_header', '' );

		if ( '' !== $header && isset( $_SERVER[ $header ] ) ) {
			// A forwarded list reads client first; the first valid address is the one the proxy saw.
			$first = trim( explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) )[0] );

			if ( false !== filter_var( $first, FILTER_VALIDATE_IP ) ) {
				return $first;
			}
		}

		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}

	/**
	 * A key for this payer that holds no address in the clear.
	 *
	 * @param string $scope What is being counted.
	 */
	public static function client_key( string $scope ): string {
		return 'iftp_btn_' . $scope . '_' . md5( wp_salt() . self::client_ip() );
	}

	/**
	 * Counts one hit and says whether it went over the limit.
	 *
	 * @param string $key     What is being counted.
	 * @param int    $limit   Hits allowed in the window.
	 * @param int    $seconds How long the window lasts.
	 */
	public static function exceeded( string $key, int $limit, int $seconds ): bool {
		return self::hit( $key, $seconds ) > $limit;
	}

	/**
	 * Adds one to the counter and returns the new count.
	 *
	 * @param string $key     The counter.
	 * @param int    $seconds Seconds until it starts over.
	 */
	private static function hit( string $key, int $seconds ): int {
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, self::CACHE_GROUP, $seconds );
			$count = wp_cache_incr( $key, 1, self::CACHE_GROUP );

			if ( false !== $count ) {
				return (int) $count;
			}
		}

		global $wpdb;

		// Plain transient rows, so WordPress sweeps them when they expire; keys carry their window, so none is reused. The increment happens inside MySQL, in one statement.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_name = option_name",
				$wpdb->options,
				'_transient_timeout_' . $key,
				(string) ( time() + $seconds )
			)
		);

		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, '1', 'no') ON DUPLICATE KEY UPDATE option_value = option_value + 1",
				$wpdb->options,
				'_transient_' . $key
			)
		);

		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, '_transient_' . $key ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return (int) $count;
	}
}
