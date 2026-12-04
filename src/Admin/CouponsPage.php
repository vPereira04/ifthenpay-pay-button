<?php
/**
 * The Discount codes screen.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Admin;

use Ifthenpay\PayButton\Admin\Buttons\AiStudioPage;
use Ifthenpay\PayButton\Admin\Buttons\ButtonsPage;
use Ifthenpay\PayButton\Buttons\ButtonRepository;
use Ifthenpay\PayButton\Buttons\Spots;
use Ifthenpay\PayButton\Checkout\CheckoutService;
use Ifthenpay\PayButton\Dates;
use Ifthenpay\PayButton\Plugin;
use Ifthenpay\PayButton\Repository\CouponStore;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lists the codes with how often each was used, and adds, edits, switches off and deletes them.
 * A button's checkout shows the code box on its own once a code can be used on it.
 *
 * @phpstan-import-type Coupon from CouponStore
 */
class CouponsPage {

	public const PAGE_SLUG   = 'iftp-btn-codes';
	public const SAVE_ACTION = 'iftp_btn_save_coupon';
	public const ROW_ACTION  = 'iftp_btn_coupon_row';
	public const TOGGLE_AJAX = 'iftp_btn_coupon_toggle';
	public const BATCH_AJAX  = 'iftp_btn_coupon_batch';

	/**
	 * Codes storage.
	 *
	 * @var CouponStore
	 */
	private CouponStore $coupons;

	/**
	 * Buttons storage, for the "only on" choice.
	 *
	 * @var ButtonRepository
	 */
	private ButtonRepository $buttons;

	/**
	 * The AI chat for codes.
	 *
	 * @var CouponStudioPage
	 */
	private CouponStudioPage $studio;

	/**
	 * The screen's hook suffix.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Sets up the screen.
	 *
	 * @param CouponStore|null      $coupons Codes storage.
	 * @param ButtonRepository|null $buttons Buttons storage.
	 */
	public function __construct( ?CouponStore $coupons = null, ?ButtonRepository $buttons = null ) {
		$this->coupons = $coupons ?? new CouponStore();
		$this->buttons = $buttons ?? new ButtonRepository();
		$this->studio  = new CouponStudioPage( $this->coupons, $this->buttons );
	}

	/**
	 * Hooks the saves and the assets.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'save' ) );
		add_action( 'admin_post_' . self::ROW_ACTION, array( $this, 'row_action' ) );
		add_action( 'wp_ajax_' . self::TOGGLE_AJAX, array( $this, 'toggle' ) );
		add_action( 'wp_ajax_' . self::BATCH_AJAX, array( $this, 'batch' ) );
		$this->studio->register();
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Adds the submenu.
	 *
	 * @param string $parent_slug The parent menu slug.
	 */
	public function add_page( string $parent_slug ): void {
		$hook = add_submenu_page( $parent_slug, __( 'Discount codes', 'ifthenpay-pay-button' ), __( 'Discount codes', 'ifthenpay-pay-button' ), Plugin::admin_cap(), self::PAGE_SLUG, array( $this, 'render' ) );

		$this->hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * The screen's URL.
	 *
	 * @param array<string, string|int> $args Extra query args, e.g. edit.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE_SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Loads the shared admin styles, only here.
	 *
	 * @param string $hook The current admin page hook suffix.
	 */
	public function enqueue_assets( string $hook ): void {
		if ( '' === $this->hook || $hook !== $this->hook ) {
			return;
		}

		wp_enqueue_style( Plugin::ADMIN_STYLE_HANDLE );
		$chat = CouponStudioPage::requested();

		// The chat has its own script and styles.
		if ( null !== $chat ) {
			$this->studio->enqueue( $chat );

			return;
		}

		wp_enqueue_style( 'iftp-btn-buttons' );
		wp_enqueue_script( Plugin::UI_SCRIPT_HANDLE );
		// The "Build with AI" buttons wear the studio's look.
		wp_enqueue_style( AiPanel::STYLE_HANDLE, Plugin::asset_url( 'assets/css/ai.css' ), array( Plugin::ADMIN_STYLE_HANDLE ), Plugin::asset_version( 'assets/css/ai.css' ) );

		$css = Plugin::asset_path( 'assets/css/admin/codes.css' );
		$js  = Plugin::asset_path( 'assets/js/codes.js' );

		wp_enqueue_style( 'iftp-btn-codes', IFTP_BTN_URL . $css, array( 'iftp-btn-buttons' ), Plugin::asset_version( $css ) );
		wp_enqueue_script( 'iftp-btn-codes', IFTP_BTN_URL . $js, array( Plugin::UI_SCRIPT_HANDLE ), Plugin::asset_version( $js ), true );
		wp_localize_script(
			'iftp-btn-codes',
			'iftpBtnCodes',
			array(
				'url'    => admin_url( 'admin-ajax.php' ),
				'action' => self::TOGGLE_AJAX,
				'nonce'  => wp_create_nonce( self::TOGGLE_AJAX ),
				'batch'  => array(
					'action' => self::BATCH_AJAX,
					'nonce'  => wp_create_nonce( self::BATCH_AJAX ),
				),
				'i18n'   => array(
					'none'       => __( 'Pick at least one code and an action.', 'ifthenpay-pay-button' ),
					'pick_none'  => __( 'Pick codes to change', 'ifthenpay-pay-button' ),
					'pick_one'   => __( '1 code picked', 'ifthenpay-pay-button' ),
					/* translators: %s: number of codes */
					'pick_many'  => __( '%s codes picked', 'ifthenpay-pay-button' ),
					'delete_one' => __( 'Delete this code?', 'ifthenpay-pay-button' ),
					/* translators: %s: number of codes */
					'delete_ask' => __( 'Delete %s codes?', 'ifthenpay-pay-button' ),
					'active'     => __( 'Active', 'ifthenpay-pay-button' ),
					'off'        => __( 'Inactive', 'ifthenpay-pay-button' ),
					'on_msg'     => __( 'Code switched on.', 'ifthenpay-pay-button' ),
					'copied'     => __( 'Code copied.', 'ifthenpay-pay-button' ),
					'off_msg'    => __( 'Code switched off.', 'ifthenpay-pay-button' ),
					'error'      => __( 'Could not change the code. Please try again.', 'ifthenpay-pay-button' ),
				),
			)
		);
	}

	/**
	 * AJAX: switches a code on or off from its card, without leaving the page.
	 */
	public function toggle(): void {
		check_ajax_referer( self::TOGGLE_AJAX );

		if ( ! current_user_can( Plugin::admin_cap() ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do that.', 'ifthenpay-pay-button' ) ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by check_ajax_referer() above.
		$id     = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$active = isset( $_POST['active'] ) && '1' === sanitize_key( wp_unslash( $_POST['active'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( null === $this->coupons->find( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'That code no longer exists.', 'ifthenpay-pay-button' ) ), 404 );
		}

		$this->coupons->set_active( $id, $active );
		wp_send_json_success( array( 'active' => $active ) );
	}

	/**
	 * AJAX: turns several codes on or off, or deletes them, from select mode. Answers with the page to go back to.
	 */
	public function batch(): void {
		check_ajax_referer( self::BATCH_AJAX );

		if ( ! current_user_can( Plugin::admin_cap() ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do that.', 'ifthenpay-pay-button' ) ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by check_ajax_referer() above.
		$op  = isset( $_POST['op'] ) && is_string( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$ids = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_values( array_unique( array_filter( array_map( 'absint', wp_unslash( $_POST['ids'] ) ) ) ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( array() === $ids || ! in_array( $op, array( 'on', 'off', 'delete' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Pick at least one code and an action.', 'ifthenpay-pay-button' ) ), 400 );
		}

		foreach ( $ids as $id ) {
			if ( 'delete' === $op ) {
				$this->coupons->delete( $id );
			} else {
				$this->coupons->set_active( $id, 'on' === $op );
			}
		}

		wp_send_json_success( array( 'url' => add_query_arg( 'iftp_notice', 'bulk_' . $op, self::url() ) ) );
	}

	/**
	 * Admin-post: adds or changes a code. On a mistake it goes back to the form with what was typed.
	 */
	public function save(): void {
		check_admin_referer( self::SAVE_ACTION );

		if ( ! current_user_can( Plugin::admin_cap() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'ifthenpay-pay-button' ), '', array( 'response' => 403 ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked by check_admin_referer() above.
		$text = static fn( string $key ): string => isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
		$id   = (int) $text( 'id' );

		$data = array(
			'code'       => $text( 'code' ),
			'name'       => $text( 'name' ),
			'type'       => $text( 'type' ),
			'value'      => str_replace( ',', '.', $text( 'value' ) ),
			'min_amount' => str_replace( ',', '.', $text( 'min_amount' ) ),
			'max_uses'   => $text( 'max_uses' ),
			'button_ids' => isset( $_POST['button_ids'] ) && is_array( $_POST['button_ids'] ) ? array_map( 'absint', wp_unslash( $_POST['button_ids'] ) ) : array(),
			'products'   => $this->posted_products(),
			'starts_at'  => self::day_to_time( $text( 'starts_at' ), false ),
			'expires_at' => self::day_to_time( $text( 'expires_at' ), true ),
			'active'     => isset( $_POST['active'] ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$result = $this->coupons->save( $data, $id );

		if ( is_wp_error( $result ) ) {
			set_transient(
				self::flash_key(),
				array(
					'error' => $result->get_error_message(),
					'data'  => $data + array( 'id' => $id ),
				),
				MINUTE_IN_SECONDS
			);
			wp_safe_redirect( self::url( $id > 0 ? array( 'edit' => $id ) : array( 'new' => 1 ) ) );
			exit;
		}

		wp_safe_redirect( add_query_arg( 'iftp_notice', $id > 0 ? 'updated' : 'created', self::url() ) );
		exit;
	}

	/**
	 * The product choice from the form: per button, only keys that really are one of its products.
	 *
	 * @return array<int, array<int, string>>
	 */
	private function posted_products(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked in save(); every key is matched against the button's own products below.
		$raw = isset( $_POST['products'] ) && is_array( $_POST['products'] ) ? wp_unslash( $_POST['products'] ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$out = array();

		foreach ( $this->buttons->all() as $button ) {
			$sent = $raw[ $button->id ] ?? null;

			if ( ! is_array( $sent ) ) {
				continue;
			}

			$valid = array_map( 'strval', array_keys( Spots::products( $button ) ) );
			$keys  = array_values( array_intersect( $valid, array_map( static fn( $key ): string => is_scalar( $key ) ? (string) $key : '', $sent ) ) );

			if ( array() !== $keys && count( $keys ) < count( $valid ) ) {
				$out[ $button->id ] = $keys;
			}
		}

		return $out;
	}

	/**
	 * Saves a copy of a code under a free code of its own, switched off. Payments and uses stay with the original.
	 *
	 * @param array<string, mixed> $coupon The code to copy.
	 * @phpstan-param Coupon $coupon
	 * @return int The new id, or 0 when it couldn't be saved.
	 */
	private function duplicate( array $coupon ): int {
		$base = substr( $coupon['code'], 0, 34 );
		$n    = 2;

		while ( null !== $this->coupons->find_by_code( $base . '-' . $n ) && $n < 100 ) {
			++$n;
		}

		$copy = array_merge(
			$coupon,
			array(
				'code'   => $base . '-' . $n,
				'name'   => '' !== $coupon['name'] ? mb_substr( $coupon['name'], 0, 73 ) . ' (copy)' : '',
				'active' => false,
			)
		);
		$id   = $this->coupons->save( $copy );

		return is_int( $id ) ? $id : 0;
	}

	/**
	 * Admin-post: switches a code on or off, or deletes it, from its row.
	 */
	public function row_action(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the id and the action are part of the nonce name checked next.
		$id     = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$action = isset( $_GET['do'] ) && is_string( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';

		check_admin_referer( self::ROW_ACTION . '_' . $action . '_' . $id );

		if ( ! current_user_can( Plugin::admin_cap() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'ifthenpay-pay-button' ), '', array( 'response' => 403 ) );
		}

		$coupon = $this->coupons->find( $id );
		$notice = '';

		if ( null !== $coupon ) {
			if ( 'delete' === $action ) {
				$this->coupons->delete( $id );
				$notice = 'deleted';
			} elseif ( 'toggle' === $action ) {
				$this->coupons->set_active( $id, ! $coupon['active'] );
				$notice = $coupon['active'] ? 'off' : 'on';
			} elseif ( 'duplicate' === $action ) {
				$new = $this->duplicate( $coupon );

				if ( $new > 0 ) {
					// Straight to the copy, so its code can be changed.
					wp_safe_redirect( add_query_arg( 'iftp_notice', 'duplicated', self::url( array( 'edit' => $new ) ) ) );
					exit;
				}
			}
		}

		wp_safe_redirect( '' !== $notice ? add_query_arg( 'iftp_notice', $notice, self::url() ) : self::url() );
		exit;
	}

	/**
	 * Renders the screen: the codes, then the form to add or change one.
	 */
	public function render(): void {
		if ( ! current_user_can( Plugin::admin_cap() ) ) {
			return;
		}

		$chat = CouponStudioPage::requested();

		if ( null !== $chat ) {
			$this->studio->render( $chat );

			return;
		}

		$flash   = get_transient( self::flash_key() );
		$flash   = is_array( $flash ) ? $flash : array();
		$coupons = $this->coupons->all();
		$used    = $this->coupons->used_many( array_column( $coupons, 'id' ) );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only flags from a redirect after a checked action.
		$edit_id = isset( $_GET['edit'] ) ? absint( $_GET['edit'] ) : 0;
		$editing = $edit_id > 0 ? $this->coupons->find( $edit_id ) : null;
		$notice  = isset( $_GET['iftp_notice'] ) && is_string( $_GET['iftp_notice'] ) ? sanitize_key( wp_unslash( $_GET['iftp_notice'] ) ) : '';
		$form_on = null !== $editing || isset( $_GET['new'] );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( array() !== $flash ) {
			delete_transient( self::flash_key() );
		}

		$messages = array(
			'created'     => __( 'Code added.', 'ifthenpay-pay-button' ),
			'updated'     => __( 'Code saved.', 'ifthenpay-pay-button' ),
			'deleted'     => __( 'Code deleted.', 'ifthenpay-pay-button' ),
			'on'          => __( 'Code switched on.', 'ifthenpay-pay-button' ),
			'off'         => __( 'Code switched off.', 'ifthenpay-pay-button' ),
			'duplicated'  => __( 'Code duplicated. It is switched off until you turn it on.', 'ifthenpay-pay-button' ),
			'bulk_on'     => __( 'Codes switched on.', 'ifthenpay-pay-button' ),
			'bulk_off'    => __( 'Codes switched off.', 'ifthenpay-pay-button' ),
			'bulk_delete' => __( 'Codes deleted.', 'ifthenpay-pay-button' ),
			'ai_done'     => __( 'Codes saved.', 'ifthenpay-pay-button' ),
		);
		?>
		<div id="iftp-btn-codes" class="wrap iftp-btn-buttons iftp-btn-soft iftp-btn-codes">
			<?php ButtonsPage::print_header( __( 'Discount codes', 'ifthenpay-pay-button' ), '<a class="iftp-btn-btn iftp-btn-btn--ai" href="' . esc_url( CouponStudioPage::url() ) . '">' . AiPanel::sparkle() . esc_html__( 'Build with AI', 'ifthenpay-pay-button' ) . '</a><a class="iftp-btn-btn iftp-btn-btn--primary" href="' . esc_url( self::url( array( 'new' => 1 ) ) ) . '">' . esc_html__( 'Add a code', 'ifthenpay-pay-button' ) . '</a>' ); ?>
			<?php
			if ( isset( $messages[ $notice ] ) ) {
				Toast::add( esc_html( $messages[ $notice ] ) );
			}

			if ( is_string( $flash['error'] ?? null ) ) {
				Toast::add( esc_html( $flash['error'] ), 'error' );
			}
			?>

			<section class="iftp-btn-panel iftp-btn-panel--stack" aria-labelledby="iftp-btn-codes-title">
				<div class="iftp-btn-panel__intro iftp-btn-codes__intro">
					<div class="iftp-btn-codes__text">
						<h2 id="iftp-btn-codes-title" class="iftp-btn-panel__title"><?php esc_html_e( 'Your codes', 'ifthenpay-pay-button' ); ?></h2>
						<p class="iftp-btn-panel__description"><?php esc_html_e( 'A button\'s checkout shows a "Have a discount code?" link once a code can be used on it. A payment that fails or expires gives its use back.', 'ifthenpay-pay-button' ); ?></p>
					</div>
				</div>
				<?php if ( array() === $coupons ) : ?>
					<div class="iftp-btn-panel__body">
						<p><?php esc_html_e( 'No codes yet. Add one and payers can use it right away.', 'ifthenpay-pay-button' ); ?></p>
					</div>
				<?php endif; ?>
			</section>

			<?php if ( array() !== $coupons ) : ?>
				<?php $this->print_toolbar( $coupons, $used ); ?>
				<div class="iftp-btn-codes__list">
					<ul class="iftp-btn-bcards iftp-btn-codecards" data-iftp-ticketlist>
						<li class="iftp-btn-bcards__head" aria-hidden="true">
							<span class="iftp-btn-bcards__col iftp-btn-bcards__col--button"><?php esc_html_e( 'Code', 'ifthenpay-pay-button' ); ?></span>
							<span class="iftp-btn-bcards__col iftp-btn-bcards__col--stats">
								<span><?php esc_html_e( 'Used', 'ifthenpay-pay-button' ); ?></span>
								<span><?php esc_html_e( 'Starts', 'ifthenpay-pay-button' ); ?></span>
								<span><?php esc_html_e( 'Ends', 'ifthenpay-pay-button' ); ?></span>
							</span>
							<span class="iftp-btn-bcards__col iftp-btn-bcards__col--spots"><?php esc_html_e( 'Uses', 'ifthenpay-pay-button' ); ?></span>
							<span class="iftp-btn-bcards__col iftp-btn-bcards__col--on"><?php esc_html_e( 'On', 'ifthenpay-pay-button' ); ?></span>
						</li>
						<?php foreach ( $coupons as $coupon ) : ?>
							<?php $this->print_card( $coupon, $used[ $coupon['id'] ] ?? 0 ); ?>
						<?php endforeach; ?>
						<li class="iftp-btn-bcard iftp-btn-bcard--new" data-iftp-bcard-new>
							<a class="iftp-btn-bcard__half iftp-btn-bcard__half--new" href="<?php echo esc_url( self::url( array( 'new' => 1 ) ) ); ?>">
								<span class="iftp-btn-bcard__new-icon" aria-hidden="true"><?php echo ButtonsPage::icon( 'plus' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?></span>
								<span class="iftp-btn-bcard__new-title"><?php esc_html_e( 'New code', 'ifthenpay-pay-button' ); ?></span>
								<span class="iftp-btn-bcard__new-text"><?php esc_html_e( 'Set the discount, the dates and the limit yourself.', 'ifthenpay-pay-button' ); ?></span>
							</a>
							<span class="iftp-btn-bcard__or" aria-hidden="true"><?php esc_html_e( 'or', 'ifthenpay-pay-button' ); ?></span>
							<a class="iftp-btn-bcard__half iftp-btn-bcard__half--ai" href="<?php echo esc_url( CouponStudioPage::url() ); ?>">
								<span class="iftp-btn-bcard__new-icon" aria-hidden="true"><?php echo AiPanel::sparkle(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?></span>
								<span class="iftp-btn-bcard__new-title"><?php esc_html_e( 'Build with AI', 'ifthenpay-pay-button' ); ?></span>
								<span class="iftp-btn-bcard__new-text"><?php esc_html_e( 'Describe the codes you need; review them, then apply.', 'ifthenpay-pay-button' ); ?></span>
							</a>
						</li>
					</ul>
					<nav class="iftp-btn-bpager" data-iftp-bpager aria-label="<?php esc_attr_e( 'Pages', 'ifthenpay-pay-button' ); ?>" hidden>
						<button type="button" class="iftp-btn-btn" data-iftp-bpage="prev"><?php esc_html_e( 'Previous', 'ifthenpay-pay-button' ); ?></button>
						<span class="iftp-btn-bpager__status" data-iftp-bpager-status data-template="<?php /* translators: 1: current page, 2: number of pages */ echo esc_attr_x( 'Page %1$s of %2$s', 'pager', 'ifthenpay-pay-button' ); ?>"></span>
						<button type="button" class="iftp-btn-btn" data-iftp-bpage="next"><?php esc_html_e( 'Next', 'ifthenpay-pay-button' ); ?></button>
					</nav>
					<p class="iftp-btn-bnone" data-iftp-bnone hidden><?php esc_html_e( 'No codes match.', 'ifthenpay-pay-button' ); ?></p>
				</div>
			<?php endif; ?>

			<?php
			if ( $form_on ) {
				$this->print_form( is_array( $flash['data'] ?? null ) ? $flash['data'] : $editing );
			}

			?>
		</div>
		<?php
	}

	/**
	 * What state a code is in right now.
	 *
	 * @param array<string, mixed> $coupon A code.
	 * @param int                  $used   How many payments hold it.
	 * @phpstan-param Coupon $coupon
	 * @return array{ended: bool, used_up: bool, usable: bool}
	 */
	private static function state( array $coupon, int $used ): array {
		$ended   = $coupon['expires_at'] > 0 && $coupon['expires_at'] < time();
		$used_up = $coupon['max_uses'] > 0 && $used >= $coupon['max_uses'];

		return array(
			'ended'   => $ended,
			'used_up' => $used_up,
			'usable'  => $coupon['active'] && ! $ended && ! $used_up,
		);
	}

	/**
	 * Search, kind, sort, how many per page, the status filter, select mode and the layout. All of it runs in the browser,
	 * like the Buttons list.
	 *
	 * @param array<int, array<string, mixed>> $coupons Every code.
	 * @param array<int, int>                  $used    Uses by code id.
	 * @phpstan-param array<int, Coupon> $coupons
	 */
	private function print_toolbar( array $coupons, array $used ): void {
		$count = array(
			'all'     => count( $coupons ),
			'on'      => 0,
			'off'     => 0,
			'ended'   => 0,
			'used_up' => 0,
		);

		foreach ( $coupons as $coupon ) {
			$state = self::state( $coupon, $used[ $coupon['id'] ] ?? 0 );

			$count['on']      += $state['usable'] ? 1 : 0;
			$count['off']     += $coupon['active'] ? 0 : 1;
			$count['ended']   += $state['ended'] ? 1 : 0;
			$count['used_up'] += $state['used_up'] ? 1 : 0;
		}

		$filters = array(
			'all'     => __( 'All', 'ifthenpay-pay-button' ),
			'on'      => __( 'On', 'ifthenpay-pay-button' ),
			'off'     => __( 'Off', 'ifthenpay-pay-button' ),
			'ended'   => __( 'Ended', 'ifthenpay-pay-button' ),
			'used_up' => __( 'Used up', 'ifthenpay-pay-button' ),
		);
		$sorts   = array(
			'newest'   => __( 'Newest', 'ifthenpay-pay-button' ),
			'oldest'   => __( 'Oldest', 'ifthenpay-pay-button' ),
			'name'     => __( 'Name (A–Z)', 'ifthenpay-pay-button' ),
			'code'     => __( 'Code (A–Z)', 'ifthenpay-pay-button' ),
			'biggest'  => __( 'Takes off most', 'ifthenpay-pay-button' ),
			'smallest' => __( 'Takes off least', 'ifthenpay-pay-button' ),
			'ending'   => __( 'Ends soonest', 'ifthenpay-pay-button' ),
			'starting' => __( 'Starts soonest', 'ifthenpay-pay-button' ),
			'used'     => __( 'Most used', 'ifthenpay-pay-button' ),
		);
		$sizes   = array( 12, 24, 48 );
		$views   = array(
			'grid' => __( 'Grid view', 'ifthenpay-pay-button' ),
			'list' => __( 'List view', 'ifthenpay-pay-button' ),
		);
		?>
		<div class="iftp-btn-btoolbar" data-iftp-ctoolbar hidden>
			<label class="iftp-btn-bsearch">
				<span class="screen-reader-text"><?php esc_html_e( 'Search codes', 'ifthenpay-pay-button' ); ?></span>
				<?php echo ButtonsPage::icon( 'search' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?>
				<input type="search" class="iftp-btn-bsearch__input" placeholder="<?php esc_attr_e( 'Search by name or code', 'ifthenpay-pay-button' ); ?>" data-iftp-csearch />
			</label>
			<label class="iftp-btn-btoolbar__select">
				<span class="screen-reader-text"><?php esc_html_e( 'Kind of discount', 'ifthenpay-pay-button' ); ?></span>
				<select class="iftp-btn-bselect" data-iftp-ctype>
					<option value=""><?php esc_html_e( 'All kinds', 'ifthenpay-pay-button' ); ?></option>
					<option value="<?php echo esc_attr( CouponStore::TYPE_PERCENT ); ?>"><?php esc_html_e( '% off', 'ifthenpay-pay-button' ); ?></option>
					<option value="<?php echo esc_attr( CouponStore::TYPE_FIXED ); ?>"><?php esc_html_e( '€ off', 'ifthenpay-pay-button' ); ?></option>
				</select>
			</label>
			<label class="iftp-btn-btoolbar__select">
				<span class="screen-reader-text"><?php esc_html_e( 'Sort by', 'ifthenpay-pay-button' ); ?></span>
				<select class="iftp-btn-bselect" data-iftp-csort>
					<?php foreach ( $sorts as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<div class="iftp-btn-bsize">
				<label class="iftp-btn-btoolbar__select">
					<span class="screen-reader-text"><?php esc_html_e( 'Codes per page', 'ifthenpay-pay-button' ); ?></span>
					<select class="iftp-btn-bselect" data-iftp-csize>
						<?php foreach ( $sizes as $size ) : ?>
							<option value="<?php echo esc_attr( (string) $size ); ?>"><?php /* translators: %s: number of codes on a page */ echo esc_html( sprintf( __( '%s per page', 'ifthenpay-pay-button' ), number_format_i18n( $size ) ) ); ?></option>
						<?php endforeach; ?>
						<option value="custom"><?php esc_html_e( 'Custom', 'ifthenpay-pay-button' ); ?></option>
					</select>
				</label>
				<input type="number" class="iftp-btn-bsize__custom" min="1" max="200" step="1" value="12" data-iftp-csize-custom aria-label="<?php esc_attr_e( 'Custom codes per page', 'ifthenpay-pay-button' ); ?>" hidden />
			</div>
			<div class="iftp-btn-bfilter" role="group" aria-label="<?php esc_attr_e( 'Show', 'ifthenpay-pay-button' ); ?>">
				<?php foreach ( $filters as $key => $label ) : ?>
					<button type="button" class="iftp-btn-bfilter__option" data-iftp-cfilter="<?php echo esc_attr( $key ); ?>" aria-pressed="<?php echo 'all' === $key ? 'true' : 'false'; ?>">
						<?php echo esc_html( $label ); ?>
						<span class="iftp-btn-bfilter__count" data-iftp-cfilter-count="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( number_format_i18n( $count[ $key ] ) ); ?></span>
					</button>
				<?php endforeach; ?>
			</div>
			<button type="button" class="iftp-btn-btn iftp-btn-btn--secondary iftp-btn-bbatch-toggle" data-iftp-cbatch-toggle aria-pressed="false"><?php echo ButtonsPage::icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php esc_html_e( 'Select', 'ifthenpay-pay-button' ); ?></button>
			<div class="iftp-btn-bfilter iftp-btn-bview" role="group" aria-label="<?php esc_attr_e( 'Layout', 'ifthenpay-pay-button' ); ?>">
				<?php foreach ( $views as $key => $label ) : ?>
					<button type="button" class="iftp-btn-bfilter__option" data-iftp-ticket-view="<?php echo esc_attr( $key ); ?>" aria-pressed="<?php echo 'grid' === $key ? 'true' : 'false'; ?>" aria-label="<?php echo esc_attr( $label ); ?>" data-iftp-tip="<?php echo esc_attr( $label ); ?>"><?php echo ButtonsPage::icon( $key ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?></button>
				<?php endforeach; ?>
			</div>
		</div>
		<div class="iftp-btn-bbatch" data-iftp-cbatch role="region" aria-label="<?php esc_attr_e( 'Batch actions', 'ifthenpay-pay-button' ); ?>" hidden>
			<span class="iftp-btn-bbatch__count" data-iftp-cbatch-count aria-live="polite"></span>
			<button type="button" class="iftp-btn-bbatch__link" data-iftp-cbatch-all><?php esc_html_e( 'Select all shown', 'ifthenpay-pay-button' ); ?></button>
			<button type="button" class="iftp-btn-bbatch__link" data-iftp-cbatch-clear><?php esc_html_e( 'Clear', 'ifthenpay-pay-button' ); ?></button>
			<span class="iftp-btn-bbatch__spacer"></span>
			<label class="iftp-btn-btoolbar__select">
				<span class="screen-reader-text"><?php esc_html_e( 'Batch action', 'ifthenpay-pay-button' ); ?></span>
				<select class="iftp-btn-bselect" data-iftp-cbatch-op>
					<option value=""><?php esc_html_e( 'Batch action', 'ifthenpay-pay-button' ); ?></option>
					<option value="on"><?php esc_html_e( 'Turn on', 'ifthenpay-pay-button' ); ?></option>
					<option value="off"><?php esc_html_e( 'Turn off', 'ifthenpay-pay-button' ); ?></option>
					<option value="delete"><?php esc_html_e( 'Delete', 'ifthenpay-pay-button' ); ?></option>
				</select>
			</label>
			<button type="button" class="iftp-btn-btn iftp-btn-btn--primary" data-iftp-cbatch-apply disabled><?php esc_html_e( 'Apply', 'ifthenpay-pay-button' ); ?></button>
			<button type="button" class="iftp-btn-btn iftp-btn-btn--secondary" data-iftp-cbatch-done><?php esc_html_e( 'Done', 'ifthenpay-pay-button' ); ?></button>
		</div>
		<dialog class="iftp-btn-dialog" role="alertdialog" aria-labelledby="iftp-btn-cbatch-title" data-iftp-cbatch-dialog>
			<h2 id="iftp-btn-cbatch-title" class="iftp-btn-dialog__title" data-iftp-cbatch-title></h2>
			<p class="iftp-btn-dialog__text"><?php esc_html_e( 'Payments that used them keep what they paid.', 'ifthenpay-pay-button' ); ?></p>
			<div class="iftp-btn-dialog__actions">
				<button type="button" class="iftp-btn-btn iftp-btn-btn--secondary" data-iftp-cbatch-cancel><?php esc_html_e( 'Keep them', 'ifthenpay-pay-button' ); ?></button>
				<button type="button" class="iftp-btn-btn iftp-btn-btn--danger" data-iftp-cbatch-confirm><?php esc_html_e( 'Delete', 'ifthenpay-pay-button' ); ?></button>
			</div>
		</dialog>
		<?php
	}

	/**
	 * One code of the list, drawn as a ticket: what it takes off on the left, then the code, who can use it and for how long.
	 *
	 * @param array<string, mixed> $coupon A code.
	 * @param int                  $used   How many payments hold it.
	 * @phpstan-param Coupon $coupon
	 */
	private function print_card( array $coupon, int $used ): void {
		$short    = str_replace( 'F', 'M', (string) get_option( 'date_format' ) );
		$off      = CouponStore::TYPE_PERCENT === $coupon['type'] ? rtrim( rtrim( number_format( $coupon['value'], 2, '.', '' ), '0' ), '.' ) . ' %' : CheckoutService::format_money( $coupon['value'] );
		$state    = self::state( $coupon, $used );
		$locked   = $state['ended'] || $state['used_up'];
		$edit     = self::url( array( 'edit' => $coupon['id'] ) );
		$delete   = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ROW_ACTION . '&do=delete&id=' . $coupon['id'] ), self::ROW_ACTION . '_delete_' . $coupon['id'] );
		$copy     = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ROW_ACTION . '&do=duplicate&id=' . $coupon['id'] ), self::ROW_ACTION . '_duplicate_' . $coupon['id'] );
		$share    = $coupon['max_uses'] > 0 ? min( 100, (int) round( $used / $coupon['max_uses'] * 100 ) ) : 0;
		$from     = $coupon['starts_at'] > 0 ? Dates::local( $short, $coupon['starts_at'] ) : '—';
		$to       = $coupon['expires_at'] > 0 ? Dates::local( $short, $coupon['expires_at'] ) : '—';
		$only_for = array() === $coupon['button_ids'] ? __( 'All buttons', 'ifthenpay-pay-button' ) : sprintf(
			/* translators: %d: how many buttons */
			_n( '%d button', '%d buttons', count( $coupon['button_ids'] ), 'ifthenpay-pay-button' ),
			count( $coupon['button_ids'] )
		);

		if ( array() !== $coupon['products'] ) {
			$only_for .= ' · ' . __( 'some products', 'ifthenpay-pay-button' );
		}

		if ( $state['ended'] ) {
			$status = __( 'Ended', 'ifthenpay-pay-button' );
		} elseif ( $state['used_up'] ) {
			$status = __( 'Used up', 'ifthenpay-pay-button' );
		} else {
			$status = $coupon['active'] ? __( 'Active', 'ifthenpay-pay-button' ) : __( 'Inactive', 'ifthenpay-pay-button' );
		}

		$search = strtolower( remove_accents( $coupon['name'] . ' ' . $coupon['code'] ) );
		?>
		<li class="iftp-btn-bcard iftp-btn-codecard<?php echo $coupon['active'] && ! $locked ? '' : ' iftp-btn-bcard--off'; ?>" data-iftp-bcard data-iftp-code-card data-id="<?php echo esc_attr( (string) $coupon['id'] ); ?>" data-search="<?php echo esc_attr( $search ); ?>" data-name="<?php echo esc_attr( strtolower( remove_accents( $coupon['name'] ) ) ); ?>" data-code="<?php echo esc_attr( strtolower( $coupon['code'] ) ); ?>" data-type="<?php echo esc_attr( $coupon['type'] ); ?>" data-value="<?php echo esc_attr( (string) $coupon['value'] ); ?>" data-order="<?php echo esc_attr( (string) $coupon['id'] ); ?>" data-starts="<?php echo esc_attr( (string) $coupon['starts_at'] ); ?>" data-ends="<?php echo esc_attr( (string) $coupon['expires_at'] ); ?>" data-used="<?php echo esc_attr( (string) $used ); ?>" data-active="<?php echo $coupon['active'] ? '1' : '0'; ?>" data-ended="<?php echo $state['ended'] ? '1' : '0'; ?>" data-usedup="<?php echo $state['used_up'] ? '1' : '0'; ?>">
			<div class="iftp-btn-bcard__stage iftp-btn-codestage">
				<div class="iftp-btn-stub">
					<span class="iftp-btn-stub__off"><strong><?php echo esc_html( $off ); ?></strong><em><?php esc_html_e( 'off', 'ifthenpay-pay-button' ); ?></em></span>
					<button type="button" class="iftp-btn-stub__code" data-iftp-copy-code="<?php echo esc_attr( $coupon['code'] ); ?>" title="<?php esc_attr_e( 'Copy the code', 'ifthenpay-pay-button' ); ?>">
						<span class="iftp-btn-stub__text"><?php echo esc_html( $coupon['code'] ); ?></span>
						<?php echo ButtonsPage::icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?>
						<span class="screen-reader-text">
							<?php
							/* translators: %s: the discount code */
							echo esc_html( sprintf( __( 'Copy %s', 'ifthenpay-pay-button' ), $coupon['code'] ) );
							?>
						</span>
					</button>
				</div>
			</div>

			<div class="iftp-btn-bcard__body">
				<div class="iftp-btn-bcard__top">
					<div class="iftp-btn-bcard__heading">
						<h2 class="iftp-btn-bcard__title<?php echo '' === $coupon['name'] ? ' iftp-btn-codecard__title--empty' : ''; ?>"><a href="<?php echo esc_url( $edit ); ?>" title="<?php echo esc_attr( $coupon['name'] ); ?>"><?php echo '' !== $coupon['name'] ? esc_html( $coupon['name'] ) : esc_html__( 'Unnamed code', 'ifthenpay-pay-button' ); ?></a></h2>
						<p class="iftp-btn-bcard__amount">
							<span class="iftp-btn-bcard__mode iftp-btn-bcard__mode--fixed"><?php echo CouponStore::TYPE_PERCENT === $coupon['type'] ? esc_html__( '% off', 'ifthenpay-pay-button' ) : esc_html__( '€ off', 'ifthenpay-pay-button' ); ?></span>
							<span>
								<?php
								echo $coupon['min_amount'] > 0
									/* translators: %s: an amount */
									? esc_html( sprintf( __( 'from %s', 'ifthenpay-pay-button' ), CheckoutService::format_money( $coupon['min_amount'] ) ) )
									: esc_html__( 'No minimum', 'ifthenpay-pay-button' );
								?>
							</span>
							<span class="iftp-btn-bcard__look"><?php echo esc_html( $only_for ); ?></span>
						</p>
					</div>
					<span class="iftp-btn-bcard__status" data-iftp-code-status><?php echo esc_html( $status ); ?></span>
					<details class="iftp-btn-more" data-iftp-more>
						<summary class="iftp-btn-more__toggle" aria-haspopup="menu" aria-expanded="false" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: the discount code */ __( 'More actions for %s', 'ifthenpay-pay-button' ), $coupon['code'] ) ); ?>"><svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg></summary>
						<div class="iftp-btn-more__menu" role="menu">
							<button type="button" class="iftp-btn-more__item iftp-btn-more__item--live" role="menuitem" data-iftp-copy-code="<?php echo esc_attr( $coupon['code'] ); ?>"><?php echo ButtonsPage::icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php esc_html_e( 'Copy the code', 'ifthenpay-pay-button' ); ?></button>
							<a class="iftp-btn-more__item iftp-btn-more__item--live" role="menuitem" href="<?php echo esc_url( CouponStudioPage::url( (string) $coupon['id'] ) ); ?>"><?php echo AiPanel::sparkle(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php esc_html_e( 'Edit with AI', 'ifthenpay-pay-button' ); ?></a>
							<a class="iftp-btn-more__item iftp-btn-more__item--live" role="menuitem" href="<?php echo esc_url( $copy ); ?>"><?php echo ButtonsPage::icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php esc_html_e( 'Duplicate', 'ifthenpay-pay-button' ); ?></a>
							<a class="iftp-btn-more__item iftp-btn-more__item--danger" role="menuitem" href="<?php echo esc_url( $delete ); ?>" onclick="return confirm( '<?php echo esc_js( __( 'Delete this code? Payments that used it keep what they paid.', 'ifthenpay-pay-button' ) ); ?>' );"><?php esc_html_e( 'Delete', 'ifthenpay-pay-button' ); ?></a>
						</div>
					</details>
					<label class="iftp-btn-bcard__toggle">
						<span class="screen-reader-text">
							<?php
							/* translators: %s: the discount code */
							echo esc_html( sprintf( __( 'Let payers use %s', 'ifthenpay-pay-button' ), $coupon['code'] ) );
							?>
						</span>
						<input type="checkbox" class="iftp-btn-bcard__check" data-iftp-code-toggle="<?php echo esc_attr( (string) $coupon['id'] ); ?>" data-locked="<?php echo $locked ? '1' : '0'; ?>" <?php checked( $coupon['active'] ); ?> />
					</label>
				</div>

				<dl class="iftp-btn-bcard__stats">
					<div>
						<dt><?php esc_html_e( 'Used', 'ifthenpay-pay-button' ); ?></dt>
						<dd><?php echo esc_html( number_format_i18n( $used ) ); ?></dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Starts', 'ifthenpay-pay-button' ); ?></dt>
						<dd><?php echo esc_html( $from ); ?></dd>
					</div>
					<div>
						<dt><?php esc_html_e( 'Ends', 'ifthenpay-pay-button' ); ?></dt>
						<dd><?php echo esc_html( $to ); ?></dd>
					</div>
				</dl>
				<?php if ( $coupon['max_uses'] > 0 ) : ?>
					<div class="iftp-btn-bcard__spots<?php echo $state['used_up'] ? ' iftp-btn-bcard__spots--sold' : ''; ?>">
						<span class="iftp-btn-bcard__spots-head">
							<span>
								<?php
								/* translators: %s: a percentage, e.g. 80 */
								echo esc_html( sprintf( __( '%s%% of uses taken', 'ifthenpay-pay-button' ), number_format_i18n( $share ) ) );
								?>
							</span>
							<span class="iftp-btn-bcard__spots-count">
								<?php
								/* translators: 1: times used, 2: the limit */
								echo esc_html( sprintf( __( '%1$s of %2$s', 'ifthenpay-pay-button' ), number_format_i18n( $used ), number_format_i18n( $coupon['max_uses'] ) ) );
								?>
							</span>
						</span>
						<span class="iftp-btn-bcard__meter" aria-hidden="true"><svg class="iftp-btn-bcard__fill" width="<?php echo esc_attr( (string) $share ); ?>%" focusable="false"></svg></span>
					</div>
				<?php endif; ?>
			</div>

			<div class="iftp-btn-bcard__foot">
				<a class="iftp-btn-btn iftp-btn-btn--primary iftp-btn-bcard__edit" href="<?php echo esc_url( $edit ); ?>"><?php echo ButtonsPage::icon( 'pencil' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php esc_html_e( 'Edit', 'ifthenpay-pay-button' ); ?></a>
				<button type="button" class="iftp-btn-btn iftp-btn-btn--secondary iftp-btn-bcard__paylink" data-iftp-copy-code="<?php echo esc_attr( $coupon['code'] ); ?>"><?php echo ButtonsPage::icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php esc_html_e( 'Copy code', 'ifthenpay-pay-button' ); ?></button>
			</div>
		</li>
		<?php
	}

	/**
	 * The add / edit form.
	 *
	 * @param array<string, mixed>|null $coupon The code being changed, what was typed before a mistake, or null for a new one.
	 */
	private function print_form( ?array $coupon ): void {
		$value     = static fn( string $key, string $fallback = '' ): string => is_scalar( $coupon[ $key ] ?? null ) ? (string) $coupon[ $key ] : $fallback;
		$id        = (int) $value( 'id', '0' );
		$type      = CouponStore::TYPE_FIXED === $value( 'type' ) ? CouponStore::TYPE_FIXED : CouponStore::TYPE_PERCENT;
		$picked    = is_array( $coupon['button_ids'] ?? null ) ? array_map( 'intval', $coupon['button_ids'] ) : array();
		$day       = static fn( string $key ): string => (int) $value( $key, '0' ) > 0 ? Dates::local( 'Y-m-d', (int) $value( $key, '0' ) ) : '';
		$is_new    = 0 === $id;
		$is_active = null === $coupon || ! empty( $coupon['active'] );
		?>
		<dialog class="iftp-btn-dialog iftp-btn-dialog--code" aria-labelledby="iftp-btn-code-form-title" aria-describedby="iftp-btn-code-form-desc" data-iftp-code-dialog data-iftp-close-url="<?php echo esc_url( self::url() ); ?>">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="iftp-btn-dialog__form">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>" />
				<input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>" />
				<?php wp_nonce_field( self::SAVE_ACTION ); ?>

				<h2 id="iftp-btn-code-form-title" class="iftp-btn-dialog__title"><?php echo $is_new ? esc_html__( 'Add a code', 'ifthenpay-pay-button' ) : esc_html__( 'Edit code', 'ifthenpay-pay-button' ); ?></h2>
				<p id="iftp-btn-code-form-desc" class="iftp-btn-dialog__text"><?php esc_html_e( 'Payers type it in the checkout, in any case. A code never takes a payment below ifthenpay\'s smallest amount, and doesn\'t apply to pay links that carry their own signed amount.', 'ifthenpay-pay-button' ); ?></p>

				<div class="iftp-btn-codeform">
					<fieldset class="iftp-btn-codeform__group">
						<legend class="iftp-btn-codeform__title"><?php esc_html_e( 'The code', 'ifthenpay-pay-button' ); ?></legend>
						<div class="iftp-btn-field">
							<label class="iftp-btn-field__label" for="iftp-btn-code-name"><?php esc_html_e( 'Name (only you see it)', 'ifthenpay-pay-button' ); ?></label>
							<input type="text" class="iftp-btn-field__control" id="iftp-btn-code-name" name="name" maxlength="80" value="<?php echo esc_attr( $value( 'name' ) ); ?>" placeholder="<?php esc_attr_e( 'Black Friday, newsletter, Ana…', 'ifthenpay-pay-button' ); ?>" />
						</div>
						<div class="iftp-btn-codeform__row">
							<div class="iftp-btn-field">
								<label class="iftp-btn-field__label" for="iftp-btn-code-code"><?php esc_html_e( 'Code', 'ifthenpay-pay-button' ); ?></label>
								<input type="text" class="iftp-btn-field__control" id="iftp-btn-code-code" name="code" maxlength="40" required value="<?php echo esc_attr( $value( 'code' ) ); ?>" placeholder="SUMMER10" autocapitalize="characters" />
							</div>
							<div class="iftp-btn-field">
								<label class="iftp-btn-field__label" for="iftp-btn-code-value"><?php esc_html_e( 'It takes off', 'ifthenpay-pay-button' ); ?></label>
								<span class="iftp-btn-inline">
									<input type="number" class="iftp-btn-field__control" id="iftp-btn-code-value" name="value" min="0.01" step="0.01" required value="<?php echo esc_attr( $value( 'value' ) ); ?>" aria-label="<?php esc_attr_e( 'Amount or percentage', 'ifthenpay-pay-button' ); ?>" />
									<select class="iftp-btn-field__control" id="iftp-btn-code-type" name="type" aria-label="<?php esc_attr_e( 'Kind of discount', 'ifthenpay-pay-button' ); ?>">
										<option value="<?php echo esc_attr( CouponStore::TYPE_PERCENT ); ?>" <?php selected( $type, CouponStore::TYPE_PERCENT ); ?>><?php esc_html_e( '% of each product', 'ifthenpay-pay-button' ); ?></option>
										<option value="<?php echo esc_attr( CouponStore::TYPE_FIXED ); ?>" <?php selected( $type, CouponStore::TYPE_FIXED ); ?>><?php esc_html_e( '€ off the total', 'ifthenpay-pay-button' ); ?></option>
									</select>
								</span>
							</div>
						</div>
					</fieldset>

					<fieldset class="iftp-btn-codeform__group">
						<legend class="iftp-btn-codeform__title"><?php esc_html_e( 'Rules', 'ifthenpay-pay-button' ); ?></legend>
						<div class="iftp-btn-codeform__row">
							<div class="iftp-btn-field">
								<label class="iftp-btn-field__label" for="iftp-btn-code-min"><?php esc_html_e( 'Works from a total of (€)', 'ifthenpay-pay-button' ); ?></label>
								<input type="number" class="iftp-btn-field__control" id="iftp-btn-code-min" name="min_amount" min="0" step="0.01" value="<?php echo esc_attr( (float) $value( 'min_amount', '0' ) > 0 ? $value( 'min_amount' ) : '' ); ?>" placeholder="0" />
							</div>
							<div class="iftp-btn-field">
								<label class="iftp-btn-field__label" for="iftp-btn-code-uses"><?php esc_html_e( 'Can be used (times)', 'ifthenpay-pay-button' ); ?></label>
								<input type="number" class="iftp-btn-field__control" id="iftp-btn-code-uses" name="max_uses" min="0" step="1" value="<?php echo esc_attr( (int) $value( 'max_uses', '0' ) > 0 ? $value( 'max_uses' ) : '' ); ?>" placeholder="∞" aria-describedby="iftp-btn-code-uses-help" />
								<p id="iftp-btn-code-uses-help" class="iftp-btn-field__help"><?php esc_html_e( 'Blank for no limit.', 'ifthenpay-pay-button' ); ?></p>
							</div>
						</div>
						<div class="iftp-btn-field">
							<span class="iftp-btn-field__label" id="iftp-btn-code-valid"><?php esc_html_e( 'Valid', 'ifthenpay-pay-button' ); ?></span>
							<span class="iftp-btn-inline" role="group" aria-labelledby="iftp-btn-code-valid">
								<input type="date" class="iftp-btn-field__control" id="iftp-btn-code-from" name="starts_at" value="<?php echo esc_attr( $day( 'starts_at' ) ); ?>" aria-label="<?php esc_attr_e( 'From', 'ifthenpay-pay-button' ); ?>" />
								<span aria-hidden="true" class="iftp-btn-codeform__dash">–</span>
								<input type="date" class="iftp-btn-field__control" id="iftp-btn-code-to" name="expires_at" value="<?php echo esc_attr( $day( 'expires_at' ) ); ?>" aria-label="<?php esc_attr_e( 'Until, including that day', 'ifthenpay-pay-button' ); ?>" />
							</span>
						</div>
					</fieldset>

					<fieldset class="iftp-btn-codeform__group">
						<legend class="iftp-btn-codeform__title"><?php esc_html_e( 'Works on', 'ifthenpay-pay-button' ); ?></legend>
						<p class="iftp-btn-field__help"><?php esc_html_e( 'Tick none and it works on every button. Tick a button with several products to choose which of them.', 'ifthenpay-pay-button' ); ?></p>
						<div class="iftp-btn-codes__picks">
							<?php foreach ( $this->buttons->all() as $button ) : ?>
								<?php
								$products = Spots::products( $button );
								$chosen   = array_map( 'strval', $coupon['products'][ $button->id ] ?? array() );
								?>
								<div class="iftp-btn-codes__pick<?php echo count( $products ) > 1 ? ' iftp-btn-codes__pick--products' : ''; ?>">
									<label class="iftp-btn-check">
										<input type="checkbox" name="button_ids[]" value="<?php echo esc_attr( (string) $button->id ); ?>" <?php checked( in_array( $button->id, $picked, true ) ); ?> />
										<?php echo esc_html( $button->title ); ?>
									</label>
									<?php if ( count( $products ) > 1 ) : ?>
										<div class="iftp-btn-codes__products">
											<p class="iftp-btn-field__help"><?php esc_html_e( 'Only on these products. Tick none and it works on all of them.', 'ifthenpay-pay-button' ); ?></p>
											<?php foreach ( $products as $key => $product ) : ?>
												<label class="iftp-btn-check">
													<input type="checkbox" name="products[<?php echo esc_attr( (string) $button->id ); ?>][]" value="<?php echo esc_attr( (string) $key ); ?>" <?php checked( in_array( (string) $key, $chosen, true ) ); ?> />
													<?php echo esc_html( $product['label'] . ' · ' . CheckoutService::format_money( $product['price'] ) ); ?>
												</label>
											<?php endforeach; ?>
										</div>
									<?php endif; ?>
								</div>
							<?php endforeach; ?>
						</div>
					</fieldset>

					<label class="iftp-btn-np__toggle">
						<input type="checkbox" class="iftp-btn-switch" name="active" value="1" <?php checked( $is_active ); ?> />
						<span class="iftp-btn-np__toggle-text">
							<span class="iftp-btn-np__toggle-title"><?php esc_html_e( 'On', 'ifthenpay-pay-button' ); ?></span>
							<span class="iftp-btn-np__toggle-hint"><?php esc_html_e( 'Off keeps the code but payers can\'t use it.', 'ifthenpay-pay-button' ); ?></span>
						</span>
					</label>
				</div>

				<div class="iftp-btn-dialog__actions">
					<?php if ( ! $is_new ) : ?>
						<a class="iftp-btn-btn iftp-btn-btn--ai" href="<?php echo esc_url( CouponStudioPage::url( (string) $id ) ); ?>"><?php echo AiPanel::sparkle(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php esc_html_e( 'Edit with AI', 'ifthenpay-pay-button' ); ?></a>
					<?php endif; ?>
					<a class="iftp-btn-btn iftp-btn-btn--secondary" href="<?php echo esc_url( self::url() ); ?>" data-iftp-code-cancel><?php esc_html_e( 'Cancel', 'ifthenpay-pay-button' ); ?></a>
					<button type="submit" class="iftp-btn-btn iftp-btn-btn--primary"><?php echo ButtonsPage::icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php esc_html_e( 'Save code', 'ifthenpay-pay-button' ); ?></button>
				</div>
			</form>
		</dialog>
		<?php
	}

	/**
	 * The transient that carries a mistake and what was typed back to the form, for this admin only.
	 */
	private static function flash_key(): string {
		return 'iftp_btn_coupon_flash_' . get_current_user_id();
	}

	/**
	 * A date from the form as a timestamp in the site's time zone: the start of that day, or the end of it for an "until".
	 *
	 * @param string $day   Y-m-d, or ''.
	 * @param bool   $until Whether it is the last day, which runs to the end of it.
	 */
	private static function day_to_time( string $day, bool $until ): int {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) {
			return 0;
		}

		$date = date_create_immutable( $day . ( $until ? ' 23:59:59' : ' 00:00:00' ), wp_timezone() );

		return false !== $date ? $date->getTimestamp() : 0;
	}
}
