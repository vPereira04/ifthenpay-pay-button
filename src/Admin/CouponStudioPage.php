<?php
/**
 * Build or change discount codes by chatting.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Admin;

use Ifthenpay\PayButton\Admin\Buttons\ButtonsPage;
use Ifthenpay\PayButton\Ai\AiController;
use Ifthenpay\PayButton\Ai\AiSettings;
use Ifthenpay\PayButton\Ai\Chats;
use Ifthenpay\PayButton\Ai\Connection;
use Ifthenpay\PayButton\Ai\CouponAssistant;
use Ifthenpay\PayButton\Ai\CouponChats;
use Ifthenpay\PayButton\Ai\CouponStudio;
use Ifthenpay\PayButton\Buttons\ButtonRepository;
use Ifthenpay\PayButton\Plugin;
use Ifthenpay\PayButton\Repository\CouponStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Buttons studio's layout for codes: the chats on the left, the conversation beside them, and on the right the codes the AI
 * proposes, to review and apply. Every chat is saved, so as many as you like can be open over time; the address names the chat,
 * so a reload or a shared link comes back to it. It lives on the Discount codes page, as ?studio=new or ?studio=<code id>.
 *
 * @phpstan-import-type Thread from CouponStudio
 * @phpstan-import-type Coupon from CouponStore
 */
class CouponStudioPage {

	public const VAR   = 'studio';
	public const CHAT  = 'chat';
	public const NONCE = 'iftp_btn_code_studio';

	/**
	 * Codes storage.
	 *
	 * @var CouponStore
	 */
	private CouponStore $coupons;

	/**
	 * The AI connection.
	 *
	 * @var Connection
	 */
	private Connection $connection;

	/**
	 * The chat.
	 *
	 * @var CouponStudio
	 */
	private CouponStudio $studio;

	/**
	 * The connect form and the assets.
	 *
	 * @var AiPanel
	 */
	private AiPanel $panel;

	/**
	 * Sets up the page.
	 *
	 * @param CouponStore|null      $coupons    Codes storage.
	 * @param ButtonRepository|null $buttons    Buttons storage.
	 * @param Connection|null       $connection The AI connection.
	 */
	public function __construct( ?CouponStore $coupons = null, ?ButtonRepository $buttons = null, ?Connection $connection = null ) {
		$this->coupons    = $coupons ?? new CouponStore();
		$this->connection = $connection ?? new Connection();
		$this->studio     = new CouponStudio( $this->coupons, $buttons, $this->connection );
		$this->panel      = new AiPanel( $this->connection );
	}

	/**
	 * Hooks the chat's requests.
	 */
	public function register(): void {
		foreach ( array( 'send', 'open', 'apply', 'discard', 'rename', 'delete' ) as $action ) {
			add_action( 'wp_ajax_iftp_btn_cs_' . $action, array( $this, $action ) );
		}
	}

	/**
	 * The studio for new codes, or for one code; on a given chat, or else the one used last.
	 *
	 * @param string $target "new", or a code's id.
	 * @param string $chat   The chat's id, or '' for the latest.
	 */
	public static function url( string $target = CouponChats::NEW_TARGET, string $chat = '' ): string {
		$args = array( self::VAR => $target );

		if ( '' !== $chat ) {
			$args[ self::CHAT ] = $chat;
		}

		return CouponsPage::url( $args );
	}

	/**
	 * The target the address asks for, or null when the page isn't the studio.
	 */
	public static function requested(): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which screen to show.
		$target = isset( $_GET[ self::VAR ] ) ? sanitize_key( wp_unslash( $_GET[ self::VAR ] ) ) : '';

		return CouponChats::valid_target( $target ) ? $target : null;
	}

	/**
	 * The chat the studio opens: the one in the address, if it is this target's, else its latest, else a new one that exists once
	 * its first message is sent.
	 *
	 * @param string $target "new", or a code's id.
	 */
	private function open_chat( string $target ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks which chat to show.
		$wanted = isset( $_GET[ self::CHAT ] ) ? sanitize_key( wp_unslash( $_GET[ self::CHAT ] ) ) : '';

		foreach ( CouponChats::all() as $entry ) {
			if ( $entry['target'] === $target && $entry['id'] === $wanted ) {
				return $wanted;
			}
		}

		$latest = CouponChats::latest_for( $target );

		return '' !== $latest ? $latest : ( Chats::valid( $wanted ) ? $wanted : Chats::make_id() );
	}

	/**
	 * The admin's chats for the list: newest first, each with where it opens.
	 *
	 * @param string $current The open chat's id, if any.
	 * @return array<int, array<string, mixed>>
	 */
	private function chats( string $current ): array {
		return array_map(
			function ( array $entry ) use ( $current ): array {
				$code = CouponChats::NEW_TARGET === $entry['target'] ? null : $this->coupons->find( (int) $entry['target'] );

				return array(
					'id'      => $entry['id'],
					'title'   => '' !== $entry['title'] ? $entry['title'] : __( 'Untitled chat', 'ifthenpay-pay-button' ),
					'custom'  => $entry['custom'],
					'target'  => $entry['target'],
					/* translators: %s: a discount code */
					'sub'     => null === $code ? __( 'New codes', 'ifthenpay-pay-button' ) : sprintf( __( 'Edit %s', 'ifthenpay-pay-button' ), $code['code'] ),
					/* translators: %s: how long ago, e.g. "3 hours" */
					'when'    => sprintf( __( '%s ago', 'ifthenpay-pay-button' ), human_time_diff( $entry['updated'] ) ),
					'url'     => self::url( $entry['target'], $entry['id'] ),
					'current' => $entry['id'] === $current,
				);
			},
			CouponChats::all()
		);
	}

	/**
	 * What the screen shows for a chat, with the list of chats beside it.
	 *
	 * @param array<string, mixed> $thread The chat.
	 * @phpstan-param Thread $thread
	 * @return array<string, mixed>
	 */
	private function view( array $thread ): array {
		return CouponStudio::view( $thread ) + array( 'chats' => $this->chats( $thread['id'] ) );
	}

	/**
	 * AJAX: sends a message and answers with the chat after the model's reply.
	 */
	public function send(): void {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$message = isset( $_POST['message'] ) && is_string( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : '';
		$thread  = $this->studio->send( $this->target(), $this->chat(), $message );

		if ( is_wp_error( $thread ) ) {
			$this->fail( $thread );
		}

		wp_send_json_success( $this->view( $thread ) );
	}

	/**
	 * AJAX: opens a chat, or a new one under an id the browser made up (it exists once its first message is sent). Also how
	 * the screen checks on a message it stopped waiting for.
	 */
	public function open(): void {
		$this->guard();

		wp_send_json_success( $this->view( $this->studio->thread( $this->target(), $this->chat() ) ) );
	}

	/**
	 * AJAX: saves the proposed codes. When all of them went in, the chat is gone and the screen goes back to the codes.
	 */
	public function apply(): void {
		$this->guard();

		$result = $this->studio->apply( $this->target(), $this->chat() );

		if ( is_wp_error( $result ) ) {
			$this->fail( $result );
		}

		wp_send_json_success(
			$this->view( $result['thread'] ) + array(
				'saved' => $result['saved'],
				'done'  => $result['done'],
			)
		);
	}

	/**
	 * AJAX: drops the proposal.
	 */
	public function discard(): void {
		$this->guard();

		wp_send_json_success( $this->view( $this->studio->discard( $this->target(), $this->chat() ) ) );
	}

	/**
	 * AJAX: renames a chat; an empty name goes back to the automatic one.
	 */
	public function rename(): void {
		$this->guard();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$title = isset( $_POST['title'] ) && is_string( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';

		if ( ! CouponChats::rename( $this->chat(), $title ) ) {
			wp_send_json_error( array( 'message' => __( 'That chat no longer exists.', 'ifthenpay-pay-button' ) ), 404 );
		}

		wp_send_json_success( array( 'chats' => $this->chats( $this->chat() ) ) );
	}

	/**
	 * AJAX: deletes a chat.
	 */
	public function delete(): void {
		$this->guard();

		CouponChats::delete( $this->chat() );

		wp_send_json_success( array( 'chats' => $this->chats( '' ) ) );
	}

	/**
	 * Stops anyone without the nonce or the admin capability.
	 */
	private function guard(): void {
		check_ajax_referer( self::NONCE );

		if ( ! current_user_can( Plugin::admin_cap() ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do that.', 'ifthenpay-pay-button' ) ), 403 );
		}
	}

	/**
	 * What the request is about: "new", or a code that exists.
	 */
	private function target(): string {
		// phpcs:ignore WordPress.Security.NonceVerification -- checked by every caller first.
		$raw = isset( $_REQUEST['target'] ) ? sanitize_key( wp_unslash( $_REQUEST['target'] ) ) : '';

		if ( ! CouponChats::valid_target( $raw ) ) {
			wp_send_json_error( array( 'message' => __( 'That is not a valid target.', 'ifthenpay-pay-button' ) ), 400 );
		}

		if ( CouponChats::NEW_TARGET !== $raw && null === $this->coupons->find( (int) $raw ) ) {
			wp_send_json_error( array( 'message' => __( 'That code no longer exists.', 'ifthenpay-pay-button' ) ), 404 );
		}

		return $raw;
	}

	/**
	 * The chat the request is about. An id that couldn't be one stops here.
	 */
	private function chat(): string {
		// phpcs:ignore WordPress.Security.NonceVerification -- checked by every caller first.
		$id = isset( $_REQUEST['chat'] ) ? sanitize_key( wp_unslash( $_REQUEST['chat'] ) ) : '';

		if ( ! Chats::valid( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'That chat is not valid.', 'ifthenpay-pay-button' ) ), 400 );
		}

		return $id;
	}

	/**
	 * Sends an error as JSON, and stops.
	 *
	 * @param \WP_Error $error The error.
	 * @phpstan-return never
	 */
	private function fail( \WP_Error $error ): void {
		wp_send_json_error(
			array(
				'message' => $error->get_error_message(),
				'code'    => $error->get_error_code(),
			),
			400
		);
	}

	/**
	 * Enqueues the page's script and styles, with the conversation to show.
	 *
	 * @param string $target "new", or a code's id.
	 */
	public function enqueue( string $target ): void {
		$js  = Plugin::asset_path( 'assets/js/codes-studio.js' );
		$css = Plugin::asset_path( 'assets/css/admin/codes-studio.css' );

		wp_enqueue_style( Plugin::ADMIN_STYLE_HANDLE );
		wp_enqueue_style( 'iftp-btn-buttons' );
		wp_enqueue_script( Plugin::UI_SCRIPT_HANDLE );

		$summary = $this->connection->summary();

		// The same stylesheet as the button studio, for the chat's own look; its script only wakes up on the button studio's markup.
		$this->panel->enqueue( array() );

		if ( null === $summary ) {
			return;
		}

		$chat = $this->open_chat( $target );
		$code = CouponChats::NEW_TARGET === $target ? null : $this->coupons->find( (int) $target );

		wp_enqueue_style( 'iftp-btn-codes-studio', IFTP_BTN_URL . $css, array( AiPanel::STYLE_HANDLE, 'iftp-btn-buttons' ), Plugin::asset_version( $css ) );
		wp_enqueue_script( 'iftp-btn-codes-studio', IFTP_BTN_URL . $js, array( Plugin::UI_SCRIPT_HANDLE ), Plugin::asset_version( $js ), true );
		wp_localize_script(
			'iftp-btn-codes-studio',
			'iftpBtnCodeStudio',
			array(
				'url'        => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( self::NONCE ),
				'modelNonce' => wp_create_nonce( AiController::NONCE ),
				'target'     => $target,
				'code'       => null !== $code ? $code['code'] : '',
				'chat'       => $chat,
				'keepDays'   => AiSettings::get()['keep_days'],
				'maxLength'  => CouponAssistant::MAX_MESSAGE,
				'listUrl'    => CouponsPage::url( array( 'iftp_notice' => 'ai_done' ) ),
				'view'       => $this->view( $this->studio->thread( $target, $chat ) ),
				'i18n'       => self::strings( $code ),
			)
		);
	}

	/**
	 * Every string the script shows.
	 *
	 * @param array<string, mixed>|null $code The code being changed, if any.
	 * @phpstan-param Coupon|null $code
	 * @return array<string, mixed>
	 */
	private static function strings( ?array $code ): array {
		return array(
			'you'           => __( 'You', 'ifthenpay-pay-button' ),
			'assistant'     => __( 'Assistant', 'ifthenpay-pay-button' ),
			'welcomeNew'    => __( 'What codes do you need? Tell me how many, how much they take off, until when, and which buttons they are for. I can see your buttons and their prices, so "for the cheap ones" works too.', 'ifthenpay-pay-button' ),
			/* translators: %s: a discount code */
			'welcomeEdit'   => sprintf( __( 'What should change on %s? The discount, the dates, the limit, the buttons it works on.', 'ifthenpay-pay-button' ), null !== $code ? $code['code'] : '' ),
			'ideasNew'      => array(
				__( '5 codes for Black Friday, 20% off, from 27 to 30 November, 100 uses each', 'ifthenpay-pay-button' ),
				__( 'A welcome code, 10% off, one use per code, no end date', 'ifthenpay-pay-button' ),
				__( '€5 off orders from €30, valid until the end of the year', 'ifthenpay-pay-button' ),
				__( '10 codes for a campaign, 10% up to 20%, rising one step per code', 'ifthenpay-pay-button' ),
			),
			'ideasEdit'     => array(
				__( 'Make it 15% and extend it to the end of next month', 'ifthenpay-pay-button' ),
				__( 'Limit it to 50 uses', 'ifthenpay-pay-button' ),
				__( 'Only for my most expensive buttons', 'ifthenpay-pay-button' ),
				__( 'Switch it off', 'ifthenpay-pay-button' ),
			),
			'thinking'      => array(
				__( 'Reading your buttons and codes…', 'ifthenpay-pay-button' ),
				__( 'Working out the codes…', 'ifthenpay-pay-button' ),
				__( 'Checking the details…', 'ifthenpay-pay-button' ),
			),
			'thinkingSlow'  => array(
				array( 25, __( 'Still working. A long list of codes takes a little longer…', 'ifthenpay-pay-button' ) ),
				array( 70, __( 'Taking its time. You can leave: the answer is kept in this chat.', 'ifthenpay-pay-button' ) ),
			),
			'sendError'     => __( 'The AI could not answer. Please try again.', 'ifthenpay-pay-button' ),
			'applyError'    => __( 'Could not save the codes. Please try again.', 'ifthenpay-pay-button' ),
			'newChat'       => __( 'New chat', 'ifthenpay-pay-button' ),
			'noChats'       => __( 'No chats yet. Your conversations are kept here.', 'ifthenpay-pay-button' ),
			'rename'        => __( 'Rename', 'ifthenpay-pay-button' ),
			'renameLabel'   => __( 'Chat name', 'ifthenpay-pay-button' ),
			'delete'        => __( 'Delete', 'ifthenpay-pay-button' ),
			'collapseChats' => __( 'Collapse the list of chats', 'ifthenpay-pay-button' ),
			'expandChats'   => __( 'Show the list of chats', 'ifthenpay-pay-button' ),
			'keptForOne'    => __( 'Chats are kept for 1 day.', 'ifthenpay-pay-button' ),
			/* translators: %d: a number of days */
			'keptFor'       => __( 'Chats are kept for %d days.', 'ifthenpay-pay-button' ),
			'modelSaved'    => __( 'Model changed.', 'ifthenpay-pay-button' ),
			'modelError'    => __( 'Could not change the model.', 'ifthenpay-pay-button' ),
			'error'         => __( 'Something went wrong. Please try again.', 'ifthenpay-pay-button' ),
			'proposed'      => __( 'Proposed codes', 'ifthenpay-pay-button' ),
			'newBadge'      => __( 'New', 'ifthenpay-pay-button' ),
			'editBadge'     => __( 'Change', 'ifthenpay-pay-button' ),
			'off'           => __( 'off', 'ifthenpay-pay-button' ),
			'inactive'      => __( 'Switched off', 'ifthenpay-pay-button' ),
			'noLimit'       => __( 'No limit', 'ifthenpay-pay-button' ),
			/* translators: %s: a number of uses */
			'uses'          => __( '%s uses', 'ifthenpay-pay-button' ),
			/* translators: %s: an amount */
			'from'          => __( 'from %s €', 'ifthenpay-pay-button' ),
			/* translators: %s: a date */
			'starts'        => __( 'starts %s', 'ifthenpay-pay-button' ),
			/* translators: %s: a date */
			'ends'          => __( 'ends %s', 'ifthenpay-pay-button' ),
			/* translators: %s: a number of buttons */
			'buttons'       => __( '%s buttons', 'ifthenpay-pay-button' ),
			/* translators: %s: a number of products */
			'products'      => __( '%s products', 'ifthenpay-pay-button' ),
			'buttonOne'     => __( '1 button', 'ifthenpay-pay-button' ),
			'productOne'    => __( '1 product', 'ifthenpay-pay-button' ),
			'allButtons'    => __( 'All buttons', 'ifthenpay-pay-button' ),
			'applyOne'      => __( 'Apply 1 code', 'ifthenpay-pay-button' ),
			/* translators: %s: a number of codes */
			'applyMany'     => __( 'Apply %s codes', 'ifthenpay-pay-button' ),
			'applying'      => __( 'Saving…', 'ifthenpay-pay-button' ),
			/* translators: %s: a number of codes */
			'savedMany'     => __( '%s codes saved.', 'ifthenpay-pay-button' ),
			'savedOne'      => __( 'Code saved.', 'ifthenpay-pay-button' ),
			'retry'         => __( 'Send again', 'ifthenpay-pay-button' ),
		);
	}

	/**
	 * Renders the studio.
	 *
	 * @param string $target "new", or a code's id.
	 */
	public function render( string $target ): void {
		$summary   = $this->connection->summary();
		$connected = null !== $summary;
		$code      = CouponChats::NEW_TARGET === $target ? null : $this->coupons->find( (int) $target );
		$title     = null !== $code
			/* translators: %s: a discount code */
			? sprintf( __( 'Edit %s with AI', 'ifthenpay-pay-button' ), $code['code'] )
			: __( 'Build codes with AI', 'ifthenpay-pay-button' );
		$actions = ButtonsPage::back_link( CouponsPage::url(), __( 'All codes', 'ifthenpay-pay-button' ) );

		if ( $connected ) {
			$actions .= '<button type="button" class="iftp-btn-btn iftp-btn-btn--secondary" data-iftp-cs-reset hidden>' . esc_html__( 'Start over', 'ifthenpay-pay-button' ) . '</button>';
		}
		?>
		<div class="wrap iftp-btn-buttons iftp-btn-studio iftp-btn-cstudio<?php echo $connected ? '' : ' iftp-btn-studio--connect'; ?>" data-iftp-cs>
			<?php ButtonsPage::print_header( $title, $actions ); ?>

			<?php if ( ! $connected ) : ?>
				<section class="iftp-btn-studio__connect" aria-labelledby="iftp-btn-ai-connect-title">
					<?php $this->panel->render_form( true ); ?>
				</section>
			<?php else : ?>
				<div class="iftp-btn-studio__grid">
					<section class="iftp-btn-studio__chat" aria-label="<?php esc_attr_e( 'Chat', 'ifthenpay-pay-button' ); ?>">
						<aside class="iftp-btn-studio__history" aria-label="<?php esc_attr_e( 'Your chats', 'ifthenpay-pay-button' ); ?>" data-iftp-cs-history>
							<div class="iftp-btn-studio__history-head">
								<h2 class="iftp-btn-studio__history-title"><?php esc_html_e( 'Chats', 'ifthenpay-pay-button' ); ?></h2>
								<button type="button" class="iftp-btn-studio__history-collapse" aria-expanded="true" aria-label="<?php esc_attr_e( 'Collapse the list of chats', 'ifthenpay-pay-button' ); ?>" data-iftp-cs-collapse>
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="3.5" y="4.5" width="17" height="15" rx="2.5"/><path d="M9.5 4.5v15"/></svg>
								</button>
								<button type="button" class="iftp-btn-studio__history-close" aria-label="<?php esc_attr_e( 'Close the list of chats', 'ifthenpay-pay-button' ); ?>" data-iftp-cs-history-toggle>
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6 6 18"/></svg>
								</button>
							</div>
							<button type="button" class="iftp-btn-studio__newchat" data-iftp-cs-new>
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M12 5v14M5 12h14"/></svg>
								<span class="iftp-btn-studio__newchat-text"><?php esc_html_e( 'New chat', 'ifthenpay-pay-button' ); ?></span>
							</button>
							<ul class="iftp-btn-studio__chats" data-iftp-cs-chats></ul>
							<p class="iftp-btn-studio__history-fine" data-iftp-cs-history-fine></p>
						</aside>

						<div class="iftp-btn-studio__convo">
							<div class="iftp-btn-studio__bar">
								<button type="button" class="iftp-btn-studio__chats-toggle" aria-expanded="false" data-iftp-cs-history-toggle>
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 6h16M4 12h16M4 18h10"/></svg>
									<?php esc_html_e( 'Chats', 'ifthenpay-pay-button' ); ?>
								</button>
								<span class="iftp-btn-studio__bar-title" data-iftp-cs-chat-title></span>
							</div>
							<div class="iftp-btn-studio__log" role="log" aria-live="polite" aria-relevant="additions" data-iftp-cs-log></div>
							<div class="iftp-btn-studio__ideas" role="group" aria-label="<?php esc_attr_e( 'Ideas to start from', 'ifthenpay-pay-button' ); ?>" data-iftp-cs-ideas></div>
							<form class="iftp-btn-studio__composer" data-iftp-cs-form>
								<label class="screen-reader-text" for="iftp-btn-cs-input"><?php esc_html_e( 'Your message', 'ifthenpay-pay-button' ); ?></label>
								<textarea class="iftp-btn-studio__input" id="iftp-btn-cs-input" rows="1" maxlength="<?php echo esc_attr( (string) CouponAssistant::MAX_MESSAGE ); ?>" placeholder="<?php echo esc_attr( null !== $code ? __( 'What should change?', 'ifthenpay-pay-button' ) : __( 'Describe the codes you need…', 'ifthenpay-pay-button' ) ); ?>" data-iftp-cs-input></textarea>
								<button type="submit" class="iftp-btn-studio__send" data-iftp-cs-send>
									<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 19V5M5.5 11.5 12 5l6.5 6.5"/></svg>
									<span class="screen-reader-text"><?php esc_html_e( 'Send', 'ifthenpay-pay-button' ); ?></span>
								</button>
							</form>
							<div class="iftp-btn-studio__fine">
								<label class="screen-reader-text" for="iftp-btn-cs-model"><?php esc_html_e( 'Model', 'ifthenpay-pay-button' ); ?></label>
								<?php AiPanel::render_model_select( $summary, 'iftp-btn-cs-model', 'iftp-btn-studio__model' ); ?>
								<p class="iftp-btn-studio__hint"><?php esc_html_e( 'Uses your own key. Enter sends, Shift+Enter starts a new line.', 'ifthenpay-pay-button' ); ?></p>
							</div>
						</div>
					</section>

					<section class="iftp-btn-studio__stage iftp-btn-cs__stage" aria-label="<?php esc_attr_e( 'Proposed codes', 'ifthenpay-pay-button' ); ?>">
						<div class="iftp-btn-cs__head">
							<h2 class="iftp-btn-cs__title"><?php esc_html_e( 'Proposed codes', 'ifthenpay-pay-button' ); ?></h2>
							<span class="iftp-btn-cs__count" data-iftp-cs-count hidden></span>
						</div>
						<div class="iftp-btn-cs__body">
							<div class="iftp-btn-cs__empty" data-iftp-cs-empty>
								<span class="iftp-btn-cs__empty-mark" aria-hidden="true"><?php echo AiPanel::sparkle(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?></span>
								<p class="iftp-btn-cs__empty-title"><?php esc_html_e( 'Your codes appear here', 'ifthenpay-pay-button' ); ?></p>
								<p class="iftp-btn-cs__empty-text"><?php esc_html_e( 'Describe what you need in the chat. You review every code here before anything is saved.', 'ifthenpay-pay-button' ); ?></p>
							</div>
							<ul class="iftp-btn-cs__items" data-iftp-cs-items hidden></ul>
						</div>
						<div class="iftp-btn-cs__apply" data-iftp-cs-applybar hidden>
							<p class="iftp-btn-cs__note"><?php esc_html_e( 'Nothing is saved until you apply. Ask for changes in the chat to adjust them first.', 'ifthenpay-pay-button' ); ?></p>
							<div class="iftp-btn-cs__apply-actions">
								<button type="button" class="iftp-btn-btn iftp-btn-btn--secondary" data-iftp-cs-discard><?php esc_html_e( 'Discard', 'ifthenpay-pay-button' ); ?></button>
								<button type="button" class="iftp-btn-btn iftp-btn-btn--primary" data-iftp-cs-apply></button>
							</div>
						</div>
					</section>
				</div>

				<dialog class="iftp-btn-dialog" role="alertdialog" aria-labelledby="iftp-btn-cs-reset-title" aria-describedby="iftp-btn-cs-reset-text" data-iftp-cs-reset-dialog>
					<h2 id="iftp-btn-cs-reset-title" class="iftp-btn-dialog__title"><?php esc_html_e( 'Start over?', 'ifthenpay-pay-button' ); ?></h2>
					<p id="iftp-btn-cs-reset-text" class="iftp-btn-dialog__text"><?php esc_html_e( 'This chat and the codes it proposed are cleared. Codes you already saved are not touched.', 'ifthenpay-pay-button' ); ?></p>
					<div class="iftp-btn-dialog__actions">
						<button type="button" class="iftp-btn-btn iftp-btn-btn--secondary" data-iftp-dialog-close autofocus><?php esc_html_e( 'Keep chatting', 'ifthenpay-pay-button' ); ?></button>
						<button type="button" class="iftp-btn-btn iftp-btn-btn--danger" data-iftp-cs-reset-confirm><?php esc_html_e( 'Start over', 'ifthenpay-pay-button' ); ?></button>
					</div>
				</dialog>

				<dialog class="iftp-btn-dialog" role="alertdialog" aria-labelledby="iftp-btn-cs-delete-title" aria-describedby="iftp-btn-cs-delete-text" data-iftp-cs-delete-dialog>
					<h2 id="iftp-btn-cs-delete-title" class="iftp-btn-dialog__title"><?php esc_html_e( 'Delete this chat?', 'ifthenpay-pay-button' ); ?></h2>
					<p id="iftp-btn-cs-delete-text" class="iftp-btn-dialog__text"><span data-iftp-cs-delete-name></span> <?php esc_html_e( 'is removed for good. Codes you already saved are not touched.', 'ifthenpay-pay-button' ); ?></p>
					<div class="iftp-btn-dialog__actions">
						<button type="button" class="iftp-btn-btn iftp-btn-btn--secondary" data-iftp-dialog-close autofocus><?php esc_html_e( 'Keep it', 'ifthenpay-pay-button' ); ?></button>
						<button type="button" class="iftp-btn-btn iftp-btn-btn--danger" data-iftp-cs-delete-confirm><?php esc_html_e( 'Delete', 'ifthenpay-pay-button' ); ?></button>
					</div>
				</dialog>
			<?php endif; ?>
		</div>
		<?php
	}
}
