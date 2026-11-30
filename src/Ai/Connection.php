<?php
/**
 * The merchant's AI connection.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Ai;

use Ifthenpay\PayButton\Ai\Providers\ChatGpt;
use Ifthenpay\PayButton\Ai\Providers\Claude;
use Ifthenpay\PayButton\Ai\Providers\Gemini;
use Ifthenpay\PayButton\Ai\Providers\Provider;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which providers, which keys and which models, all sealed together in one Vault entry: the database only ever
 * holds a row with a meaningless name and an encrypted value. One key per provider; one of them is the one in use. The key never leaves the server except in the
 * header of a call to its own provider; screens get its last four characters at most.
 *
 * @phpstan-type Stored array{provider: string, key: string, model: string, models: array<string, string>, since: int}
 */
class Connection {

	// Longer than any real key, so a paste of something else is caught here.
	private const MAX_KEY = 300;

	/**
	 * The decrypted connection, read once per request.
	 *
	 * @var array<string, mixed>|false|null
	 * @phpstan-var Stored|false|null
	 */
	private static $cache = null;

	/**
	 * Every connection, by provider id, read with the one in use.
	 *
	 * @var array<string, array<string, mixed>>|null
	 * @phpstan-var array<string, Stored>|null
	 */
	private static ?array $items = null;

	/**
	 * Every provider, in the order the connect dialog shows them.
	 *
	 * @return array<string, Provider>
	 */
	public static function providers(): array {
		$providers = array( new Gemini(), new Claude(), new ChatGpt() );

		return array_combine( array_map( static fn( Provider $provider ): string => $provider->id(), $providers ), $providers );
	}

	/**
	 * The connection, or null when there is none or it can't be opened.
	 *
	 * @return Stored|null
	 */
	public function get(): ?array {
		if ( null === self::$cache ) {
			self::$cache = $this->read();
		}

		return false === self::$cache ? null : self::$cache;
	}

	/**
	 * Every connected provider's connection, by provider id. The one in use comes first.
	 *
	 * @return array<string, array<string, mixed>>
	 * @phpstan-return array<string, Stored>
	 */
	public function all(): array {
		$active = $this->get();

		if ( null === $active ) {
			return array();
		}

		$list = array( $active['provider'] => $active );

		foreach ( $this->items() as $id => $item ) {
			$list[ $id ] ??= $item;
		}

		return $list;
	}

	/**
	 * Whether the chat can run.
	 */
	public function is_connected(): bool {
		return null !== $this->get();
	}

	/**
	 * A connection is stored but won't open, usually because the site's secret keys changed. It has to be made again.
	 */
	public function is_broken(): bool {
		return ! $this->is_connected() && '' !== (string) get_option( Vault::name( 'connection' ), '' );
	}

	/**
	 * The provider in use.
	 */
	public function provider(): ?Provider {
		$stored = $this->get();

		return null !== $stored ? ( self::providers()[ $stored['provider'] ] ?? null ) : null;
	}

	/**
	 * Checks the key with its provider (listing its models costs nothing), then stores it all sealed.
	 *
	 * @param string $provider_id One of providers().
	 * @param string $key         The API key.
	 * @return true|WP_Error
	 */
	public function connect( string $provider_id, string $key ) {
		$provider = self::providers()[ $provider_id ] ?? null;
		$key      = trim( $key );

		if ( null === $provider ) {
			return new WP_Error( 'iftp_btn_ai_provider', __( 'Pick which AI to connect.', 'ifthenpay-pay-button' ) );
		}

		if ( '' === $key || strlen( $key ) > self::MAX_KEY || 1 === preg_match( '/\s/', $key ) ) {
			return new WP_Error( 'iftp_btn_ai_key_format', __( 'That doesn\'t look like an API key. Paste it again, all of it.', 'ifthenpay-pay-button' ) );
		}

		$models = $provider->models( $key );

		if ( is_wp_error( $models ) ) {
			return $models;
		}

		$items                    = $this->items();
		$items[ $provider->id() ] = array(
			'provider' => $provider->id(),
			'key'      => $key,
			'model'    => $provider->default_model( $models ),
			'models'   => $models,
			'since'    => time(),
		);

		// The one just connected is the one used from now on.
		$this->write( $provider->id(), $items );

		return true;
	}

	/**
	 * Switches the model of the provider in use, if the key has it.
	 *
	 * @param string $model A model id.
	 */
	public function set_model( string $model ): bool {
		$stored = $this->get();

		return null !== $stored && $this->select( $stored['provider'], $model );
	}

	/**
	 * Uses a provider and one of its models from now on.
	 *
	 * @param string $provider_id A connected provider.
	 * @param string $model       One of its models.
	 */
	public function select( string $provider_id, string $model ): bool {
		$items = $this->items();

		if ( ! isset( $items[ $provider_id ]['models'][ $model ] ) ) {
			return false;
		}

		$items[ $provider_id ]['model'] = $model;
		$this->write( $provider_id, $items );

		return true;
	}

	/**
	 * Forgets a connection, or all of them. Another connected provider takes over as the one in use.
	 *
	 * @param string $provider_id The provider to forget, or '' for every one.
	 */
	public function disconnect( string $provider_id = '' ): void {
		$items = $this->items();
		unset( $items[ $provider_id ] );

		if ( '' === $provider_id || array() === $items ) {
			delete_option( Vault::name( 'connection' ) );
			self::$cache = false;
			self::$items = null;

			return;
		}

		$active = $this->get();
		$this->write( null !== $active && isset( $items[ $active['provider'] ] ) ? $active['provider'] : (string) array_key_first( $items ), $items );
	}

	/**
	 * What the screens may show: never the key, only its last four characters. The top level is the provider in use;
	 * "connections" has every connected provider.
	 *
	 * @return array{provider: string, label: string, model: string, models: array<string, string>, hint: string, connections: array<int, array{provider: string, label: string, model: string, models: array<string, string>, hint: string}>}|null
	 */
	public function summary(): ?array {
		$stored   = $this->get();
		$provider = $this->provider();

		if ( null === $stored || null === $provider ) {
			return null;
		}

		$connections = array();

		foreach ( $this->all() as $id => $item ) {
			$connections[] = array(
				'provider' => $id,
				'label'    => self::providers()[ $id ]->label(),
				'model'    => $item['model'],
				'models'   => $item['models'],
				'hint'     => '••••' . substr( $item['key'], -4 ),
			);
		}

		return array(
			'provider'    => $provider->id(),
			'label'       => $provider->label(),
			'model'       => $stored['model'],
			'models'      => $stored['models'],
			'hint'        => '••••' . substr( $stored['key'], -4 ),
			'connections' => $connections,
		);
	}

	/**
	 * The connected providers other than the one in use, for when it fails: each with its own picked model.
	 *
	 * @return array<int, array{provider: Provider, stored: array<string, mixed>}>
	 * @phpstan-return array<int, array{provider: Provider, stored: Stored}>
	 */
	public function others(): array {
		$active = $this->get();
		$out    = array();

		foreach ( $this->all() as $id => $item ) {
			if ( null !== $active && $id === $active['provider'] ) {
				continue;
			}

			$out[] = array(
				'provider' => self::providers()[ $id ],
				'stored'   => $item,
			);
		}

		return $out;
	}

	/**
	 * Every stored connection by provider id, in the order they were made.
	 *
	 * @return array<string, array<string, mixed>>
	 * @phpstan-return array<string, Stored>
	 */
	private function items(): array {
		$this->get();

		return self::$items ?? array();
	}

	/**
	 * Reads and opens the stored connections, and sets the one in use.
	 *
	 * @return Stored|false The one in use.
	 */
	private function read() {
		$sealed = get_option( Vault::name( 'connection' ), '' );
		$plain  = is_string( $sealed ) && '' !== $sealed ? Vault::open( $sealed ) : null;
		$stored = null !== $plain ? json_decode( $plain, true ) : null;

		if ( ! is_array( $stored ) ) {
			return false;
		}

		// One connection, as it was stored before there could be several.
		$raw   = is_array( $stored['items'] ?? null ) ? $stored['items'] : array( (string) ( $stored['provider'] ?? '' ) => $stored );
		$items = array();

		foreach ( $raw as $id => $item ) {
			if ( ! is_array( $item ) || ! is_string( $item['key'] ?? null ) || ! isset( self::providers()[ (string) $id ] ) ) {
				continue;
			}

			$models = is_array( $item['models'] ?? null ) ? array_map( 'strval', $item['models'] ) : array();

			$items[ (string) $id ] = array(
				'provider' => (string) $id,
				'key'      => $item['key'],
				'model'    => is_string( $item['model'] ?? null ) ? $item['model'] : (string) array_key_first( $models ),
				'models'   => $models,
				'since'    => (int) ( $item['since'] ?? 0 ),
			);
		}

		if ( array() === $items ) {
			return false;
		}

		$active      = is_string( $stored['active'] ?? null ) && isset( $items[ $stored['active'] ] ) ? $stored['active'] : (string) array_key_first( $items );
		self::$items = $items;

		return $items[ $active ];
	}

	/**
	 * Seals and stores the connections. Not autoloaded, so it's only read when the chat or its settings need it.
	 *
	 * @param string               $active The provider in use.
	 * @param array<string, mixed> $items  Every connection, by provider id.
	 * @phpstan-param array<string, Stored> $items
	 */
	private function write( string $active, array $items ): void {
		update_option(
			Vault::name( 'connection' ),
			Vault::seal(
				(string) wp_json_encode(
					array(
						'active' => $active,
						'items'  => $items,
					)
				)
			),
			false
		);

		self::$items = $items;
		self::$cache = $items[ $active ];
	}
}
