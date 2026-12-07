<?php
/**
 * Bootstrap for the unit suite: no WordPress, only the plugin's autoloader and the few functions the code under test calls.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

if ( ! function_exists( 'wp_unslash' ) ) {
	/**
	 * Stand-in for WordPress's wp_unslash().
	 *
	 * @param mixed $value The value.
	 * @return mixed
	 */
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	/**
	 * Stand-in for WordPress's sanitize_textarea_field(): the same, line breaks kept.
	 *
	 * @param string $value The value.
	 */
	function sanitize_textarea_field( $value ): string {
		return trim( strip_tags( (string) $value ) );
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	/**
	 * Stand-in for WordPress's sanitize_text_field(): enough for the plain values the tests send.
	 *
	 * @param string $value The value.
	 */
	function sanitize_text_field( $value ): string {
		return trim( strip_tags( (string) $value ) );
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	/**
	 * Stand-in for WordPress's esc_html().
	 *
	 * @param string $value The value.
	 */
	function esc_html( $value ): string {
		return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' );
	}
}

// A secret of the plugin's own, so the Vault works without WordPress's salts.
if ( ! defined( 'IFTP_BTN_SECRET' ) ) {
	define( 'IFTP_BTN_SECRET', str_repeat( 'k', 40 ) );
}

// Options in memory, so the repositories can be exercised without a database.
$GLOBALS['iftp_test_options'] = array();

if ( ! function_exists( 'get_option' ) ) {
	/**
	 * Stand-in for get_option().
	 *
	 * @param string $name    The option.
	 * @param mixed  $default Returned when unset.
	 * @return mixed
	 */
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['iftp_test_options'] ) ? $GLOBALS['iftp_test_options'][ $name ] : $default;
	}

	/**
	 * Stand-in for update_option().
	 *
	 * @param string $name  The option.
	 * @param mixed  $value The value.
	 */
	function update_option( $name, $value ): bool {
		$GLOBALS['iftp_test_options'][ $name ] = $value;

		return true;
	}

	/**
	 * Stand-in for delete_option().
	 *
	 * @param string $name The option.
	 */
	function delete_option( $name ): bool {
		unset( $GLOBALS['iftp_test_options'][ $name ] );

		return true;
	}

	/**
	 * Stand-in for wp_generate_password().
	 *
	 * @param int $length How long.
	 */
	function wp_generate_password( $length = 12 ): string {
		return substr( str_repeat( bin2hex( random_bytes( 16 ) ), (int) ceil( $length / 32 ) ), 0, (int) $length );
	}
}

// What the AI's drawn-code checks call: who may post unfiltered HTML is up to the test (DrawnCheckoutTest).
if ( ! function_exists( 'current_user_can' ) ) {
	/**
	 * Stand-in for current_user_can(): the test says who may post unfiltered HTML.
	 *
	 * @param string $capability The capability.
	 */
	function current_user_can( $capability ): bool {
		return 'unfiltered_html' === $capability ? ! empty( $GLOBALS['iftp_test_unfiltered'] ) : true;
	}
}

if ( ! function_exists( '__' ) ) {
	/**
	 * Stand-in for __().
	 *
	 * @param string $text The text.
	 */
	function __( $text ): string {
		return $text;
	}
}

if ( ! function_exists( 'wp_check_invalid_utf8' ) ) {
	/**
	 * Stand-in for wp_check_invalid_utf8().
	 *
	 * @param string $text The text.
	 */
	function wp_check_invalid_utf8( $text ): string {
		return (string) $text;
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	/**
	 * Stand-in for wp_strip_all_tags().
	 *
	 * @param string $text The text.
	 */
	function wp_strip_all_tags( $text ): string {
		return strip_tags( (string) $text );
	}
}

if ( ! function_exists( 'sanitize_key' ) ) {
	/**
	 * Stand-in for sanitize_key().
	 *
	 * @param string $key The key.
	 */
	function sanitize_key( $key ): string {
		return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	/**
	 * Stand-in for esc_url_raw().
	 *
	 * @param mixed $value The value.
	 * @return mixed
	 */
	function esc_url_raw( $value ) {
		return (string) $value;
	}
}

if ( ! function_exists( 'wp_attachment_is_image' ) ) {
	/**
	 * Stand-in for wp_attachment_is_image(): the tests have no media library.
	 *
	 * @param mixed $post The attachment.
	 */
	function wp_attachment_is_image( $post ): bool {
		return false;
	}
}

// What the codes' AI chats call: one admin (id 1) with their user meta kept in memory, and the little WordPress helpers around it.
$GLOBALS['iftp_test_user_meta'] = array();

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	/**
	 * Stand-in for get_current_user_id(): always the same admin.
	 */
	function get_current_user_id(): int {
		return 1;
	}

	/**
	 * Stand-in for get_user_meta(): the stored value, or an empty string.
	 *
	 * @param int    $user The user.
	 * @param string $key  The key.
	 * @return mixed
	 */
	function get_user_meta( $user, $key ) {
		return $GLOBALS['iftp_test_user_meta'][ $user ][ $key ] ?? '';
	}

	/**
	 * Stand-in for update_user_meta().
	 *
	 * @param int    $user  The user.
	 * @param string $key   The key.
	 * @param mixed  $value The value.
	 */
	function update_user_meta( $user, $key, $value ): bool {
		$GLOBALS['iftp_test_user_meta'][ $user ][ $key ] = $value;

		return true;
	}
}

if ( ! function_exists( 'number_format_i18n' ) ) {
	/**
	 * Stand-in for number_format_i18n().
	 *
	 * @param float $number   The number.
	 * @param int   $decimals How many decimals.
	 */
	function number_format_i18n( $number, $decimals = 0 ): string {
		return number_format( (float) $number, (int) $decimals, '.', ',' );
	}
}

if ( ! function_exists( '_n' ) ) {
	/**
	 * Stand-in for _n().
	 *
	 * @param string $single The singular.
	 * @param string $plural The plural.
	 * @param int    $number How many.
	 */
	function _n( $single, $plural, $number ): string {
		return 1 === (int) $number ? (string) $single : (string) $plural;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	/**
	 * Stand-in for wp_json_encode().
	 *
	 * @param mixed $value The value.
	 */
	function wp_json_encode( $value ): string {
		return (string) json_encode( $value );
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Stand-in for WP_Error: a code and a message.
	 */
	class WP_Error {

		/**
		 * The code.
		 *
		 * @var string
		 */
		private string $code;

		/**
		 * The message.
		 *
		 * @var string
		 */
		private string $message;

		/**
		 * Makes an error.
		 *
		 * @param string $code    The code.
		 * @param string $message The message.
		 */
		public function __construct( $code = '', $message = '' ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
		}

		/**
		 * The code.
		 */
		public function get_error_code(): string {
			return $this->code;
		}

		/**
		 * The message.
		 */
		public function get_error_message(): string {
			return $this->message;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * Stand-in for is_wp_error().
	 *
	 * @param mixed $thing The thing.
	 */
	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'wp_timezone' ) ) {
	/**
	 * Stand-in for wp_timezone(): the site is on UTC.
	 */
	function wp_timezone(): \DateTimeZone {
		return new \DateTimeZone( 'UTC' );
	}
}

if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	/**
	 * Stand-in for wp_specialchars_decode().
	 *
	 * @param string $text  The text.
	 * @param mixed  $quote Which quotes to decode.
	 */
	function wp_specialchars_decode( $text, $quote = ENT_NOQUOTES ): string {
		return htmlspecialchars_decode( (string) $text, (int) $quote );
	}
}
