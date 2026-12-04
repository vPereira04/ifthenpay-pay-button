<?php
/**
 * The "Pay Button" admin menu.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Admin;

use Ifthenpay\PayButton\Admin\Buttons\ButtonsPage;
use Ifthenpay\PayButton\Admin\Entries\EntriesPage;
use Ifthenpay\PayButton\Plugin;
use Ifthenpay\PayButton\Repository\SettingsRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One top-level "Pay Button" menu with the ifthenpay glyph. Buttons first (it explains what to do before
 * connecting), then Payments once connected, then the two settings screens.
 */
class Menu {

	public const SLUG = 'iftp-btn';

	/**
	 * Settings storage.
	 *
	 * @var SettingsRepository
	 */
	private SettingsRepository $settings;

	/**
	 * The Buttons screen.
	 *
	 * @var ButtonsPage
	 */
	private ButtonsPage $buttons_page;

	/**
	 * The Payments screen.
	 *
	 * @var EntriesPage
	 */
	private EntriesPage $entries_page;

	/**
	 * The Configuration screen.
	 *
	 * @var ConfigurationPage
	 */
	private ConfigurationPage $settings_page;

	/**
	 * The Checkout screen.
	 *
	 * @var CheckoutSettingsPage
	 */
	private CheckoutSettingsPage $checkout_page;

	/**
	 * The Discount codes screen.
	 *
	 * @var CouponsPage
	 */
	private CouponsPage $coupons_page;

	/**
	 * Sets up the menu.
	 *
	 * @param SettingsRepository   $settings      Settings storage.
	 * @param ButtonsPage          $buttons_page  The Buttons screen.
	 * @param EntriesPage          $entries_page  The Payments screen.
	 * @param ConfigurationPage    $settings_page The Configuration screen.
	 * @param CheckoutSettingsPage $checkout_page The Checkout screen.
	 * @param CouponsPage          $coupons_page  The Discount codes screen.
	 */
	public function __construct( SettingsRepository $settings, ButtonsPage $buttons_page, EntriesPage $entries_page, ConfigurationPage $settings_page, CheckoutSettingsPage $checkout_page, CouponsPage $coupons_page ) {
		$this->settings      = $settings;
		$this->buttons_page  = $buttons_page;
		$this->entries_page  = $entries_page;
		$this->settings_page = $settings_page;
		$this->checkout_page = $checkout_page;
		$this->coupons_page  = $coupons_page;
	}

	/**
	 * Registers the menu, the menu icon and each screen's own hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_pages' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_menu_icon' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		add_filter( 'admin_footer_text', array( $this, 'footer_text' ), 99 );
		add_filter( 'update_footer', array( $this, 'footer_text' ), 99 );
		add_action( 'in_admin_footer', array( $this, 'print_footer' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_back_to_top' ) );

		$this->buttons_page->register();
		$this->settings_page->register();
		$this->entries_page->register();
		$this->checkout_page->register();
		$this->coupons_page->register();
	}

	/**
	 * Adds the top-level menu and its submenus. Payments only exists once a Backoffice Key is connected, so WP refuses its URL before that.
	 */
	public function add_pages(): void {
		$buttons_hook = add_menu_page(
			__( 'Pay buttons', 'ifthenpay-pay-button' ),
			__( 'Pay Button', 'ifthenpay-pay-button' ),
			Plugin::admin_cap(),
			self::SLUG,
			array( $this->buttons_page, 'render' ),
			// 'none' leaves the icon slot empty for the font glyph in menu-icon.css.
			'none',
			58
		);

		add_submenu_page( self::SLUG, __( 'Pay buttons', 'ifthenpay-pay-button' ), __( 'Buttons', 'ifthenpay-pay-button' ), Plugin::admin_cap(), self::SLUG, array( $this->buttons_page, 'render' ) );

		$this->buttons_page->set_hook( $buttons_hook );

		if ( $this->settings->is_connected() ) {
			$this->entries_page->add_page( self::SLUG );
		}

		$this->coupons_page->add_page( self::SLUG );
		$this->checkout_page->add_page( self::SLUG );

		$settings_hook = add_submenu_page(
			self::SLUG,
			__( 'Configuration', 'ifthenpay-pay-button' ),
			__( 'Configuration', 'ifthenpay-pay-button' ),
			Plugin::admin_cap(),
			ConfigurationPage::PAGE_SLUG,
			array( $this->settings_page, 'render' )
		);

		if ( is_string( $settings_hook ) ) {
			$this->settings_page->set_hook( $settings_hook );
		}
	}

	/**
	 * Marks our screens on <body>, so admin.css can paint the whole page (canvas, dialogs, toast) without leaking elsewhere.
	 *
	 * @param string $classes Space-separated body classes.
	 */
	public function body_class( string $classes ): string {
		$screen = get_current_screen();

		if ( null !== $screen && false !== strpos( $screen->id, 'page_' . self::SLUG ) ) {
			$classes .= ' iftp-btn-screen';
		}

		return $classes;
	}

	/**
	 * Whether this is one of our screens.
	 */
	private function is_our_screen(): bool {
		$screen = get_current_screen();

		return null !== $screen && false !== strpos( $screen->id, 'page_' . self::SLUG );
	}

	/**
	 * Empties WordPress's own footer lines on our screens; the credit row below replaces them.
	 *
	 * @param string $text What WordPress would print.
	 */
	public function footer_text( $text ): string {
		return $this->is_our_screen() ? '' : (string) $text;
	}

	/**
	 * Only the Buttons, Payments and Discount codes screens are long enough to want the back-to-top button.
	 */
	private function wants_back_to_top(): bool {
		$screen = get_current_screen();

		return null !== $screen && 1 === preg_match( '/page_(' . preg_quote( ButtonsPage::PAGE_SLUG, '/' ) . '|' . preg_quote( EntriesPage::PAGE_SLUG, '/' ) . '|' . preg_quote( CouponsPage::PAGE_SLUG, '/' ) . ')$/', $screen->id );
	}

	/**
	 * The script behind the back-to-top button, on our screens only.
	 */
	public function enqueue_back_to_top(): void {
		if ( ! $this->wants_back_to_top() ) {
			return;
		}

		$js = 'assets/js/backtotop.js';

		wp_enqueue_script( 'iftp-btn-backtotop', Plugin::asset_url( $js ), array(), Plugin::asset_version( $js ), true );
	}

	/**
	 * Rate us on the left, "Powered by ifthenpay" in the middle, our version on the right.
	 */
	public function print_footer(): void {
		if ( ! $this->is_our_screen() ) {
			return;
		}
		?>
		<?php if ( $this->wants_back_to_top() ) : ?>
		<button type="button" class="iftp-btn-totop" data-iftp-totop tabindex="-1" aria-label="<?php esc_attr_e( 'Back to top', 'ifthenpay-pay-button' ); ?>">
			<svg width="20" height="20" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M8 13V3m0 0L3.5 7.5M8 3l4.5 4.5" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/></svg>
		</button>
		<?php endif; ?>
		<div class="iftp-btn-credit">
			<span class="iftp-btn-credit__rate">
				<?php
				printf(
					/* translators: %s: link to the plugin's reviews, reads "give it 5 stars" */
					esc_html__( 'Enjoying Pay Button? Please %s on WordPress.org. It helps a lot!', 'ifthenpay-pay-button' ),
					'<a href="https://wordpress.org/support/plugin/ifthenpay-pay-button/reviews/#new-post" target="_blank" rel="noopener noreferrer">' . esc_html__( 'give it ★★★★★', 'ifthenpay-pay-button' ) . '</a>'
				);
				?>
			</span>
			<span class="iftp-btn-credit__by"><?php esc_html_e( 'Powered by ifthenpay', 'ifthenpay-pay-button' ); ?></span>
			<span class="iftp-btn-credit__version">
				<?php
				/* translators: %s: plugin version */
				echo esc_html( sprintf( __( 'Version %s', 'ifthenpay-pay-button' ), IFTP_BTN_VERSION ) );
				?>
			</span>
		</div>
		<?php
	}

	/**
	 * The ifthenpay glyph for the menu, on every admin page since the menu shows on all of them.
	 */
	public function enqueue_menu_icon(): void {
		$css = 'assets/css/menu-icon.css';

		wp_enqueue_style( 'iftp-btn-menu-icon', Plugin::asset_url( $css ), array(), Plugin::asset_version( $css ) );
	}
}
