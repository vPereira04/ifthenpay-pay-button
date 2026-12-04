<?php
/**
 * The merchant's saved chats with the AI about discount codes.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Ai;

use Ifthenpay\PayButton\Repository\CouponStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The same idea as Chats, for codes: every admin has their own list, a chat's thread is one option row, and a small list in
 * user meta says which chats there are. A chat is about new codes ("new") or about one code (its id); chats older than the
 * days set in Configuration › AI, and chats of codes that are gone, are dropped when the list is read.
 *
 * @phpstan-type Entry array{id: string, target: string, title: string, custom: bool, updated: int}
 */
class CouponChats {

	public const NEW_TARGET = 'new';

	// The most chats one admin keeps; the oldest go first.
	public const MAX = 40;

	private const META = 'iftp_btn_ai_code_chats';

	/**
	 * Where a chat's thread is kept.
	 *
	 * @param string $id The chat's id.
	 */
	private static function option( string $id ): string {
		return 'iftp_btn_ai_code_chat_' . get_current_user_id() . '_' . $id;
	}

	/**
	 * Whether a string can be a chat's target: "new", or a code's id.
	 *
	 * @param string $target The target.
	 */
	public static function valid_target( string $target ): bool {
		return self::NEW_TARGET === $target || 1 === preg_match( '/^[1-9][0-9]{0,9}$/', $target );
	}

	/**
	 * The chats, newest first.
	 *
	 * @return array<int, Entry>
	 */
	public static function all(): array {
		$entries = get_user_meta( get_current_user_id(), self::META, true );
		$entries = is_array( $entries ) ? $entries : array();
		$limit   = time() - AiSettings::get()['keep_days'] * DAY_IN_SECONDS;
		$coupons = new CouponStore();
		$kept    = array();

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) || ! is_string( $entry['id'] ?? null ) || ! Chats::valid( $entry['id'] ) ) {
				continue;
			}

			$target = is_string( $entry['target'] ?? null ) && self::valid_target( $entry['target'] ) ? $entry['target'] : self::NEW_TARGET;
			$gone   = self::NEW_TARGET !== $target && null === $coupons->find( (int) $target );

			if ( $gone || (int) ( $entry['updated'] ?? 0 ) < $limit ) {
				delete_option( self::option( $entry['id'] ) );

				continue;
			}

			$kept[] = array(
				'id'      => $entry['id'],
				'target'  => $target,
				'title'   => is_string( $entry['title'] ?? null ) ? $entry['title'] : '',
				'custom'  => ! empty( $entry['custom'] ),
				'updated' => (int) ( $entry['updated'] ?? 0 ),
			);
		}

		usort(
			$kept,
			static fn( array $a, array $b ): int => $b['updated'] <=> $a['updated']
		);

		if ( count( $kept ) !== count( $entries ) ) {
			update_user_meta( get_current_user_id(), self::META, $kept );
		}

		return $kept;
	}

	/**
	 * The chat the studio opens on for a target: its most recent one.
	 *
	 * @param string $target "new", or a code's id.
	 */
	public static function latest_for( string $target ): string {
		foreach ( self::all() as $entry ) {
			if ( $entry['target'] === $target ) {
				return $entry['id'];
			}
		}

		return '';
	}

	/**
	 * A chat's thread, or null when there is none under that id.
	 *
	 * @param string $id The chat's id.
	 * @return array<string, mixed>|null
	 */
	public static function load( string $id ): ?array {
		$thread = Chats::valid( $id ) ? get_option( self::option( $id ), false ) : false;

		return is_array( $thread ) ? $thread : null;
	}

	/**
	 * Stores a thread and keeps the list in step: its title and when it last moved.
	 *
	 * @param string               $id     The chat's id.
	 * @param array<string, mixed> $thread The thread.
	 * @param string               $target "new", or a code's id.
	 */
	public static function save( string $id, array $thread, string $target ): void {
		if ( ! Chats::valid( $id ) || ! self::valid_target( $target ) ) {
			return;
		}

		update_option( self::option( $id ), $thread, false );

		$entries = self::all();
		$custom  = false;
		$title   = '';

		foreach ( $entries as $index => $entry ) {
			if ( $entry['id'] === $id ) {
				$custom = $entry['custom'];
				$title  = $entry['title'];
				unset( $entries[ $index ] );
			}
		}

		if ( ! $custom ) {
			$title = self::shorten( self::first_message( $thread ) );
		}

		array_unshift(
			$entries,
			array(
				'id'      => $id,
				'target'  => $target,
				'title'   => $title,
				'custom'  => $custom,
				'updated' => time(),
			)
		);

		foreach ( array_slice( $entries, self::MAX ) as $dropped ) {
			delete_option( self::option( $dropped['id'] ) );
		}

		update_user_meta( get_current_user_id(), self::META, array_slice( array_values( $entries ), 0, self::MAX ) );
	}

	/**
	 * Gives a chat a name of the merchant's own; an empty one goes back to the automatic name.
	 *
	 * @param string $id    The chat's id.
	 * @param string $title The name.
	 */
	public static function rename( string $id, string $title ): bool {
		$title   = self::shorten( $title );
		$entries = self::all();
		$thread  = self::load( $id );

		foreach ( $entries as $index => $entry ) {
			if ( $entry['id'] !== $id || null === $thread ) {
				continue;
			}

			$entries[ $index ]['custom'] = '' !== $title;
			$entries[ $index ]['title']  = '' !== $title ? $title : self::shorten( self::first_message( $thread ) );

			update_user_meta( get_current_user_id(), self::META, $entries );

			return true;
		}

		return false;
	}

	/**
	 * Deletes a chat.
	 *
	 * @param string $id The chat's id.
	 */
	public static function delete( string $id ): void {
		if ( ! Chats::valid( $id ) ) {
			return;
		}

		delete_option( self::option( $id ) );

		update_user_meta(
			get_current_user_id(),
			self::META,
			array_values( array_filter( self::all(), static fn( array $entry ): bool => $entry['id'] !== $id ) )
		);
	}

	/**
	 * The first thing the merchant wrote in a thread.
	 *
	 * @param array<string, mixed> $thread The thread.
	 */
	private static function first_message( array $thread ): string {
		foreach ( is_array( $thread['messages'] ?? null ) ? $thread['messages'] : array() as $message ) {
			if ( 'user' === ( $message['role'] ?? '' ) ) {
				return (string) $message['text'];
			}
		}

		return is_array( $thread['pending'] ?? null ) ? (string) $thread['pending']['text'] : '';
	}

	/**
	 * A name that fits one line of the list.
	 *
	 * @param string $text Whatever the name comes from.
	 */
	private static function shorten( string $text ): string {
		$text = trim( (string) preg_replace( '/\s+/', ' ', sanitize_text_field( $text ) ) );

		return mb_strlen( $text ) > Chats::TITLE ? rtrim( mb_substr( $text, 0, Chats::TITLE - 1 ) ) . '…' : $text;
	}
}
