<?php
/**
 * One button's editor.
 *
 * @package Ifthenpay\PayButton
 */

declare(strict_types=1);

namespace Ifthenpay\PayButton\Admin\Buttons;

use Ifthenpay\PayButton\Admin\AiPanel;
use Ifthenpay\PayButton\Admin\CodeFields;
use Ifthenpay\PayButton\Admin\CheckoutSettingsPage;
use Ifthenpay\PayButton\Admin\ConfigurationPage;
use Ifthenpay\PayButton\Admin\DesignControls;
use Ifthenpay\PayButton\Admin\LookControls;
use Ifthenpay\PayButton\Admin\MessagesFields;
use Ifthenpay\PayButton\Admin\MethodsTable;
use Ifthenpay\PayButton\Ai\ButtonSchema;
use Ifthenpay\PayButton\Bridge\InvoiceHook;
use Ifthenpay\PayButton\Bridge\PayLinks;
use Ifthenpay\PayButton\Buttons\Button;
use Ifthenpay\PayButton\Buttons\ButtonDesign;
use Ifthenpay\PayButton\Buttons\FieldIcons;
use Ifthenpay\PayButton\Buttons\FormFields;
use Ifthenpay\PayButton\Buttons\Spots;
use Ifthenpay\PayButton\Checkout\CheckoutLook;
use Ifthenpay\PayButton\Checkout\CheckoutService;
use Ifthenpay\PayButton\Checkout\CheckoutTexts;
use Ifthenpay\PayButton\Checkout\MergeTags;
use Ifthenpay\PayButton\Dates;
use Ifthenpay\PayButton\Frontend\ButtonRenderer;
use Ifthenpay\PayButton\Frontend\Shortcode;
use Ifthenpay\PayButton\Repository\CheckoutSettings;
use Ifthenpay\PayButton\Repository\SettingsRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The editor: tabs for what the button charges and asks, how it looks, what happens after, and how other
 * plugins reach it; the live preview and the ways to share it on the right. "Connect another plugin" is the bridge for forms ifthenpay doesn't integrate with.
 */
class ButtonEditor {

	/**
	 * Gateway settings.
	 *
	 * @var SettingsRepository
	 */
	private SettingsRepository $settings;

	/**
	 * Pay links.
	 *
	 * @var PayLinks
	 */
	private PayLinks $links;

	/**
	 * Checkout settings, for the site's look and the popup words.
	 *
	 * @var CheckoutSettings
	 */
	private CheckoutSettings $checkout_settings;

	/**
	 * The methods table of the Gateway tab.
	 *
	 * @var MethodsTable
	 */
	private MethodsTable $methods_table;

	/**
	 * Sets up the editor.
	 *
	 * @param SettingsRepository    $settings          Gateway settings.
	 * @param PayLinks              $links             Pay links.
	 * @param CheckoutSettings|null $checkout_settings Checkout settings.
	 */
	public function __construct( SettingsRepository $settings, PayLinks $links, ?CheckoutSettings $checkout_settings = null ) {
		$this->settings          = $settings;
		$this->links             = $links;
		$this->checkout_settings = $checkout_settings ?? new CheckoutSettings();
		$this->methods_table     = new MethodsTable( $settings );
	}

	/**
	 * Renders the editor for a button, or for a new one.
	 *
	 * @param Button|null $button The button, or null for a new one.
	 * @param Button|null $draft  The AI chat's latest version, shown unsaved in its place.
	 * @param string      $chat   The chat that made the draft.
	 */
	public function render( ?Button $button, ?Button $draft = null, string $chat = '' ): void {
		$is_new  = null === $button;
		$saved   = $button;
		$button  = $draft ?? $button ?? new Button( 0, '', '', true, Button::defaults() );
		$config  = $button->config;
		$title   = null === $saved ? __( 'New pay button', 'ifthenpay-pay-button' ) : $saved->title;
		$actions = ButtonsPage::back_link( ButtonsPage::list_url(), __( 'All buttons', 'ifthenpay-pay-button' ) ) . '<a class="iftp-btn-btn iftp-btn-btn--ai" href="' . esc_url( AiStudioPage::url( $saved ) ) . '">' . AiPanel::sparkle() . ( $is_new ? esc_html__( 'Build with AI', 'ifthenpay-pay-button' ) : esc_html__( 'Edit with AI', 'ifthenpay-pay-button' ) ) . '</a>';
		// Preview opens the demo page with what's in the form right now; editor.js posts it, so nothing has to be saved first.
		$actions .= '<button type="button" class="iftp-btn-btn iftp-btn-btn--secondary" data-iftp-demo-open aria-label="' . esc_attr__( 'Preview (opens in a new tab)', 'ifthenpay-pay-button' ) . '">' . ButtonsPage::icon( 'eye' ) . esc_html__( 'Preview', 'ifthenpay-pay-button' ) . '</button>';
		$tabs     = array(
			'basics'        => __( 'Basics', 'ifthenpay-pay-button' ),
			'form'          => __( 'Form', 'ifthenpay-pay-button' ),
			'design'        => __( 'Design', 'ifthenpay-pay-button' ),
			'after'         => __( 'After payment', 'ifthenpay-pay-button' ),
			'configuration' => __( 'Configuration', 'ifthenpay-pay-button' ),
			'connect'       => __( 'Connect', 'ifthenpay-pay-button' ),
		);
		?>
		<div class="wrap iftp-btn-buttons iftp-btn-editor-wrap">
			<?php ButtonsPage::print_header( $title, $actions ); ?>
			<?php ButtonsPage::print_notice(); ?>

			<?php
			if ( null !== $draft ) {
				$this->render_draft_note( $saved, $draft, $chat );
			}
			?>

			<form class="iftp-btn-editor" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-iftp-editor<?php echo null !== $draft ? ' data-iftp-start-dirty' : ''; ?>>
				<input type="hidden" name="action" value="<?php echo esc_attr( ButtonsPage::SAVE_ACTION ); ?>" />
				<?php if ( null !== $draft ) : ?>
					<input type="hidden" name="<?php echo esc_attr( AiStudioPage::DRAFT_VAR ); ?>" value="<?php echo esc_attr( $chat ); ?>" />
				<?php endif; ?>
				<input type="hidden" name="<?php echo esc_attr( ButtonsPage::EDIT_VAR ); ?>" value="<?php echo esc_attr( (string) $button->id ); ?>" />
				<input type="hidden" name="tab" value="basics" data-iftp-tab-input />
				<?php wp_nonce_field( ButtonsPage::SAVE_ACTION . '_' . $button->id ); ?>

				<div class="iftp-btn-editor__main">
					<div class="iftp-btn-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Button settings', 'ifthenpay-pay-button' ); ?>" data-iftp-tabs hidden>
						<?php foreach ( $tabs as $key => $label ) : ?>
							<button type="button" class="iftp-btn-tabs__tab" role="tab" id="iftp-btn-tab-<?php echo esc_attr( $key ); ?>" aria-controls="iftp-btn-panel-<?php echo esc_attr( $key ); ?>" aria-selected="<?php echo 'basics' === $key ? 'true' : 'false'; ?>" tabindex="<?php echo 'basics' === $key ? '0' : '-1'; ?>" data-iftp-tab="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></button>
						<?php endforeach; ?>
					</div>

					<div class="iftp-btn-tabpanel" role="tabpanel" id="iftp-btn-panel-basics" aria-labelledby="iftp-btn-tab-basics" data-iftp-panel="basics">
						<?php
						$this->render_basics( $button );
						$this->render_amount( $button, $is_new );
						?>
					</div>
					<div class="iftp-btn-tabpanel" role="tabpanel" id="iftp-btn-panel-form" aria-labelledby="iftp-btn-tab-form" data-iftp-panel="form">
						<?php
						$this->render_fields( $config );
						$this->render_form( $button );
						$this->render_spots( $config );
						?>
					</div>
					<div class="iftp-btn-tabpanel" role="tabpanel" id="iftp-btn-panel-design" aria-labelledby="iftp-btn-tab-design" data-iftp-panel="design">
						<?php // Two designs, one at a time: the button on the page, and the checkout it opens. ?>
						<div class="iftp-btn-editor__designpick" role="group" aria-label="<?php esc_attr_e( 'Design', 'ifthenpay-pay-button' ); ?>">
							<button type="button" class="iftp-btn-editor__designcard" data-iftp-design-view-pick="button" aria-pressed="true">
								<span class="iftp-btn-editor__designcard-title"><?php esc_html_e( 'The button', 'ifthenpay-pay-button' ); ?></span>
								<span class="iftp-btn-editor__designcard-text"><?php esc_html_e( 'How it looks on your page.', 'ifthenpay-pay-button' ); ?></span>
							</button>
							<button type="button" class="iftp-btn-editor__designcard" data-iftp-design-view-pick="checkout" aria-pressed="false">
								<span class="iftp-btn-editor__designcard-title"><?php esc_html_e( 'Checkout & pay page', 'ifthenpay-pay-button' ); ?></span>
								<span class="iftp-btn-editor__designcard-text"><?php esc_html_e( 'The form and page payers get after they click.', 'ifthenpay-pay-button' ); ?></span>
							</button>
						</div>
						<div class="iftp-btn-tabpanel__group" data-iftp-design-view="button">
							<?php $this->render_design( $button ); ?>
						</div>
						<div class="iftp-btn-tabpanel__group" data-iftp-design-view="checkout" hidden>
							<?php $this->render_look( $button ); ?>
						</div>
					</div>
					<div class="iftp-btn-tabpanel" role="tabpanel" id="iftp-btn-panel-after" aria-labelledby="iftp-btn-tab-after" data-iftp-panel="after">
						<?php $this->render_after( $config ); ?>
					</div>
					<div class="iftp-btn-tabpanel" role="tabpanel" id="iftp-btn-panel-configuration" aria-labelledby="iftp-btn-tab-configuration" data-iftp-panel="configuration">
						<?php // Two parts, one at a time: the gateway the button charges through, and the popup words after paying. ?>
						<div class="iftp-btn-editor__designpick" role="group" aria-label="<?php esc_attr_e( 'Configuration', 'ifthenpay-pay-button' ); ?>">
							<button type="button" class="iftp-btn-editor__designcard" data-iftp-config-view-pick="gateway" aria-pressed="true">
								<span class="iftp-btn-editor__designcard-title"><?php esc_html_e( 'Gateway', 'ifthenpay-pay-button' ); ?></span>
								<span class="iftp-btn-editor__designcard-text"><?php esc_html_e( 'The Gateway Key, methods and hosted page.', 'ifthenpay-pay-button' ); ?></span>
							</button>
							<button type="button" class="iftp-btn-editor__designcard" data-iftp-config-view-pick="messages" aria-pressed="false">
								<span class="iftp-btn-editor__designcard-title"><?php esc_html_e( 'Messages', 'ifthenpay-pay-button' ); ?></span>
								<span class="iftp-btn-editor__designcard-text"><?php esc_html_e( 'What payers read after paying.', 'ifthenpay-pay-button' ); ?></span>
							</button>
						</div>
						<div class="iftp-btn-tabpanel__group" data-iftp-config-view="gateway">
							<?php $this->render_gateway( $button ); ?>
						</div>
						<div class="iftp-btn-tabpanel__group" data-iftp-config-view="messages" hidden>
							<?php MessagesFields::render( $this->checkout_settings->get_confirmation_for( $button ), false ); ?>
						</div>
					</div>
					<div class="iftp-btn-tabpanel" role="tabpanel" id="iftp-btn-panel-connect" aria-labelledby="iftp-btn-tab-connect" data-iftp-panel="connect">
						<?php
						$this->render_invoice( $button, $is_new );
						$this->render_bridge( $button, $is_new );
						?>
					</div>
				</div>

				<aside class="iftp-btn-editor__aside">
					<div class="iftp-btn-editor__sticky">
						<div class="iftp-btn-editor__save">
							<p class="iftp-btn-editor__dirty" data-iftp-dirty hidden><?php esc_html_e( 'Unsaved changes', 'ifthenpay-pay-button' ); ?></p>
							<div class="iftp-btn-editor__save-row">
								<button type="submit" class="iftp-btn-btn iftp-btn-btn--primary"><?php echo ButtonsPage::icon( 'save' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php echo $is_new ? esc_html__( 'Create button', 'ifthenpay-pay-button' ) : esc_html__( 'Save button', 'ifthenpay-pay-button' ); ?></button>
								<?php if ( ! $is_new ) : ?>
									<a class="iftp-btn-btn iftp-btn-btn--link iftp-btn-bcard__delete" href="<?php echo esc_url( ButtonsPage::action_url( ButtonsPage::DELETE_ACTION, $button->id ) ); ?>" data-iftp-confirm-delete="<?php echo esc_attr( $button->title ); ?>"><?php echo ButtonsPage::icon( 'trash' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?><?php esc_html_e( 'Delete', 'ifthenpay-pay-button' ); ?></a>
								<?php endif; ?>
							</div>
						</div>
						<?php $this->render_preview( null === $saved ? 0 : $saved->id ); ?>
						<div class="iftp-btn-editor__lookpreview">
							<?php ( new LookControls( 'config[look]' ) )->render_preview( CheckoutLook::for_button( $button, $this->checkout_settings ), $this->checkout_settings->get_confirmation_for( $button ) ); ?>
						</div>
						<?php
						if ( ! $is_new ) {
							$this->render_share( $button );
						}
						?>
					</div>
				</aside>
			</form>
			<?php ButtonsPage::print_shared_ui(); ?>
		</div>
		<?php
	}

	/**
	 * Above an AI-built version: it isn't saved, every price it set wants a look, and the chat is one click back.
	 *
	 * @param Button|null $saved The saved button, or null for a new one.
	 * @param Button      $draft The AI's version.
	 * @param string      $chat  The chat that made it.
	 */
	private function render_draft_note( ?Button $saved, Button $draft, string $chat ): void {
		?>
		<section class="iftp-btn-ai-note" aria-labelledby="iftp-btn-ai-note-title">
			<span class="iftp-btn-ai-note__mark" aria-hidden="true"><?php echo AiPanel::sparkle(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?></span>
			<div class="iftp-btn-ai-note__body">
				<h2 id="iftp-btn-ai-note-title" class="iftp-btn-ai-note__title"><?php echo null !== $saved ? esc_html__( 'The AI\'s changes, not saved yet', 'ifthenpay-pay-button' ) : esc_html__( 'Built with AI, not saved yet', 'ifthenpay-pay-button' ); ?></h2>
				<p class="iftp-btn-ai-note__text">
					<?php
					echo null !== $saved
						? esc_html__( 'Look it over and save to put it live. Leave without saving and your button stays as it was.', 'ifthenpay-pay-button' )
						: esc_html__( 'Look it over, then create it. It starts switched off, so nothing is charged until you check the prices and turn on Take payments.', 'ifthenpay-pay-button' );
					?>
				</p>
				<p class="iftp-btn-ai-note__label"><?php esc_html_e( 'Prices the AI set', 'ifthenpay-pay-button' ); ?></p>
				<ul class="iftp-btn-ai-note__prices">
					<?php foreach ( ButtonSchema::prices( $draft->config ) as $price ) : ?>
						<li><?php echo esc_html( $price ); ?></li>
					<?php endforeach; ?>
				</ul>
			</div>
			<a class="iftp-btn-btn iftp-btn-btn--secondary iftp-btn-ai-note__back" href="<?php echo esc_url( AiStudioPage::url( $saved, $chat ) ); ?>"><?php esc_html_e( 'Back to the chat', 'ifthenpay-pay-button' ); ?></a>
		</section>
		<?php
	}

	/**
	 * Opens a card.
	 *
	 * @param string $id          The heading's id.
	 * @param string $title       The heading.
	 * @param string $description The line under it.
	 */
	private static function open_card( string $id, string $title, string $description ): void {
		?>
		<details class="iftp-btn-ecard iftp-btn-ecard--fold" data-iftp-fold="<?php echo esc_attr( $id ); ?>">
			<summary class="iftp-btn-ecard__intro">
				<h2 class="iftp-btn-ecard__title" id="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $title ); ?></h2>
				<p class="iftp-btn-ecard__description"><?php echo esc_html( $description ); ?></p>
			</summary>
			<div class="iftp-btn-ecard__body">
		<?php
	}

	/**
	 * Closes a card.
	 */
	private static function close_card(): void {
		?>
			</div>
		</details>
		<?php
	}

	/**
	 * Title, summary, link slug and the on/off switch.
	 *
	 * @param Button $button The button.
	 */
	private function render_basics( Button $button ): void {
		$prefix = (string) preg_replace( '#[^/]+/?$#', '', $this->links->url( new Button( 0, '', 'x', true, array() ) ) );

		self::open_card( 'iftp-btn-ec-basics', __( 'Basics', 'ifthenpay-pay-button' ), __( 'What the payer sees first, and the address of its pay page.', 'ifthenpay-pay-button' ) );
		?>
		<div class="iftp-btn-field">
			<label class="iftp-btn-field__label" for="iftp-btn-title"><?php esc_html_e( 'Title', 'ifthenpay-pay-button' ); ?></label>
			<input type="text" class="iftp-btn-field__control" id="iftp-btn-title" name="title" maxlength="120" required value="<?php echo esc_attr( $button->title ); ?>" placeholder="<?php esc_attr_e( 'e.g. Consultation, Donation, Booking deposit', 'ifthenpay-pay-button' ); ?>" data-iftp-preview="title" />
		</div>
		<div class="iftp-btn-field">
			<label class="iftp-btn-field__label" for="iftp-btn-summary"><?php esc_html_e( 'Description', 'ifthenpay-pay-button' ); ?> <span class="iftp-btn-field__optional"><?php esc_html_e( '(optional)', 'ifthenpay-pay-button' ); ?></span></label>
			<input type="text" class="iftp-btn-field__control" id="iftp-btn-summary" name="config[summary]" maxlength="200" value="<?php echo esc_attr( $button->config['summary'] ); ?>" aria-describedby="iftp-btn-summary-help" data-iftp-preview="summary" />
			<p class="iftp-btn-field__help" id="iftp-btn-summary-help"><?php esc_html_e( 'Shown under the title in the checkout.', 'ifthenpay-pay-button' ); ?></p>
		</div>
		<div class="iftp-btn-field">
			<label class="iftp-btn-field__label" for="iftp-btn-slug"><?php esc_html_e( 'Pay link', 'ifthenpay-pay-button' ); ?></label>
			<span class="iftp-btn-affix">
				<span class="iftp-btn-affix__text" title="<?php echo esc_attr( $prefix ); ?>"><?php echo esc_html( (string) preg_replace( '#^https?://#', '', $prefix ) ); ?></span>
				<input type="text" class="iftp-btn-field__control" id="iftp-btn-slug" name="slug" maxlength="80" value="<?php echo esc_attr( $button->slug ); ?>" placeholder="<?php esc_attr_e( 'from the title', 'ifthenpay-pay-button' ); ?>" pattern="[a-z0-9\-]*" />
			</span>
		</div>
		<label class="iftp-btn-np__toggle">
			<input type="hidden" name="active" value="0" />
			<input type="checkbox" class="iftp-btn-switch" name="active" value="1" <?php checked( $button->active ); ?> />
			<span class="iftp-btn-np__toggle-text">
				<span class="iftp-btn-np__toggle-title"><?php esc_html_e( 'Take payments', 'ifthenpay-pay-button' ); ?></span>
				<span class="iftp-btn-np__toggle-hint"><?php esc_html_e( 'When off, the button shows disabled and its pay page is not found.', 'ifthenpay-pay-button' ); ?></span>
			</span>
		</label>
		<?php
		self::close_card();
	}

	/**
	 * Design › Checkout & pay page: the site's look, or one of the button's own for its checkout, pay page and popups.
	 *
	 * @param Button $button The button.
	 */
	private function render_look( Button $button ): void {
		$own = Button::LOOK_OWN === $button->config['look_mode'];
		// Until the button has its own, the controls start from the site's look.
		$look  = $own ? $button->config['look'] : $this->checkout_settings->get_look();
		$modes = array(
			Button::LOOK_SITE => array( __( 'The site\'s look', 'ifthenpay-pay-button' ), __( 'Same as every other button, from Default Design › Checkout.', 'ifthenpay-pay-button' ) ),
			Button::LOOK_OWN  => array( __( 'Its own look', 'ifthenpay-pay-button' ), __( 'Colours, shape, pay page and popups just for this button.', 'ifthenpay-pay-button' ) ),
			Button::LOOK_CODE => array( __( 'My own code', 'ifthenpay-pay-button' ), __( 'No styles from us on the checkout and pay page. Your CSS and JavaScript do it.', 'ifthenpay-pay-button' ) ),
		);

		self::open_card( 'iftp-btn-ec-look', __( 'Checkout design', 'ifthenpay-pay-button' ), __( 'How this button\'s checkout, its pay page and the popups after paying look. Their words are in Configuration › Messages.', 'ifthenpay-pay-button' ) );
		?>
		<fieldset class="iftp-btn-segment">
			<legend class="screen-reader-text"><?php esc_html_e( 'Whose look it uses', 'ifthenpay-pay-button' ); ?></legend>
			<?php foreach ( $modes as $mode => $labels ) : ?>
				<label class="iftp-btn-segment__option">
					<input type="radio" name="config[look_mode]" value="<?php echo esc_attr( $mode ); ?>" <?php checked( $button->config['look_mode'], $mode ); ?> data-iftp-look-mode />
					<span class="iftp-btn-segment__title"><?php echo esc_html( $labels[0] ); ?></span>
					<span class="iftp-btn-segment__hint"><?php echo esc_html( $labels[1] ); ?></span>
				</label>
			<?php endforeach; ?>
		</fieldset>
		<p class="iftp-btn-field__help" data-iftp-when-lookmode="site">
			<?php esc_html_e( 'Change the site\'s look for every button at once:', 'ifthenpay-pay-button' ); ?>
			<a href="<?php echo esc_url( CheckoutSettingsPage::url() ); ?>"><?php esc_html_e( 'Default Design › Checkout', 'ifthenpay-pay-button' ); ?></a>
		</p>
		<?php
		self::close_card();
		?>
		<div class="iftp-btn-tabpanel__group" data-iftp-when-lookmode="code"<?php echo Button::LOOK_CODE === $button->config['look_mode'] ? '' : ' hidden'; ?>>
			<?php
			self::open_card( 'iftp-btn-ec-code-page', __( 'Checkout and pay page code', 'ifthenpay-pay-button' ), __( 'Checked before it is saved; a mistake keeps the last good version live.', 'ifthenpay-pay-button' ) );
			CodeFields::render_page_code( $button->config['code'] );
			self::close_card();
			?>
		</div>
		<div class="iftp-btn-tabpanel__group" data-iftp-when-lookmode="own"<?php echo $own ? '' : ' hidden'; ?>>
			<?php ( new LookControls( 'config[look]' ) )->render_cards( $look, false, $this->checkout_settings->get_look(), $own && $button->id > 0 ? $button->config['look'] : array() ); ?>
		</div>
		<?php
	}

	/**
	 * The button's look: its text, the site's default design, the theme's style or a custom one.
	 *
	 * @param Button $button The button.
	 */
	private function render_design( Button $button ): void {
		$design = $button->config['design'];
		// Only a saved custom design can be come back to; a new button has none yet.
		$saved_own = $button->id > 0 && ButtonDesign::SOURCE_CUSTOM === $design['source'] ? $design : array();

		// Following the default, the controls start from it, so Custom picks up where the default left off.
		if ( ButtonDesign::SOURCE_SITE === $design['source'] ) {
			$design = array( 'source' => ButtonDesign::SOURCE_SITE ) + $this->checkout_settings->get_button_design();
		}

		self::open_card( 'iftp-btn-ec-design', __( 'Button design', 'ifthenpay-pay-button' ), __( 'How the button looks on your pages. A block\'s own colour settings still win over these.', 'ifthenpay-pay-button' ) );
		?>
		<div class="iftp-btn-field">
			<label class="iftp-btn-field__label" for="iftp-btn-label"><?php esc_html_e( 'Button text', 'ifthenpay-pay-button' ); ?></label>
			<input type="text" class="iftp-btn-field__control" id="iftp-btn-label" name="config[label]" maxlength="60" value="<?php echo esc_attr( $button->config['label'] ); ?>" placeholder="<?php echo esc_attr( CheckoutTexts::get( 'pay_now' ) ); ?>" aria-describedby="iftp-btn-label-help" data-iftp-preview="label" />
			<p class="iftp-btn-field__help" id="iftp-btn-label-help"><?php esc_html_e( 'A fixed amount is added after it when "Show the amount on the button" is on.', 'ifthenpay-pay-button' ); ?></p>
		</div>
		<?php ( new DesignControls( 'config[design]', true, $this->checkout_settings->get_button_design(), $saved_own ) )->render( $design ); ?>
		<div class="iftp-btn-design" data-iftp-when-source="code"<?php echo ButtonDesign::SOURCE_CODE === $design['source'] ? '' : ' hidden'; ?>>
			<?php CodeFields::render_button_code( $button->config['code'] ); ?>
		</div>
		<div class="iftp-btn-makedefault" data-iftp-when-source="theme custom advanced"<?php echo ButtonDesign::SOURCE_SITE === $design['source'] ? ' hidden' : ''; ?>>
			<p class="iftp-btn-makedefault__text"><?php esc_html_e( 'Like it? Make it the default design: every button set to Default design wears it, and this one switches to it.', 'ifthenpay-pay-button' ); ?></p>
			<button type="submit" class="iftp-btn-btn iftp-btn-btn--secondary" name="make_default" value="1"><?php esc_html_e( 'Save and make it the default', 'ifthenpay-pay-button' ); ?></button>
		</div>
		<?php
		self::close_card();
	}

	/**
	 * How the amount is set: fixed, chosen by the payer, or carried by the link.
	 *
	 * @param Button $button The button.
	 * @param bool   $is_new Whether it's not saved yet.
	 */
	private function render_amount( Button $button, bool $is_new ): void {
		$config = $button->config;
		$modes  = array(
			Button::MODE_FIXED => array( __( 'Fixed', 'ifthenpay-pay-button' ), __( 'Everyone pays the same.', 'ifthenpay-pay-button' ) ),
			Button::MODE_PAYER => array( __( 'Payer chooses', 'ifthenpay-pay-button' ), __( 'Donations, tips, top-ups.', 'ifthenpay-pay-button' ) ),
			Button::MODE_LINK  => array( __( 'From the link', 'ifthenpay-pay-button' ), __( 'Another plugin sends the total.', 'ifthenpay-pay-button' ) ),
		);

		self::open_card( 'iftp-btn-ec-amount', __( 'Amount', 'ifthenpay-pay-button' ), __( 'In euros. A signed link can always set its own amount.', 'ifthenpay-pay-button' ) );
		?>
		<fieldset class="iftp-btn-segment" data-iftp-mode>
			<legend class="screen-reader-text"><?php esc_html_e( 'How the amount is set', 'ifthenpay-pay-button' ); ?></legend>
			<?php foreach ( $modes as $mode => $labels ) : ?>
				<label class="iftp-btn-segment__option">
					<input type="radio" name="config[amount_mode]" value="<?php echo esc_attr( $mode ); ?>" <?php checked( $config['amount_mode'], $mode ); ?> />
					<span class="iftp-btn-segment__title"><?php echo esc_html( $labels[0] ); ?></span>
					<span class="iftp-btn-segment__hint"><?php echo esc_html( $labels[1] ); ?></span>
				</label>
			<?php endforeach; ?>
		</fieldset>

		<div class="iftp-btn-editor__pair" data-iftp-when-mode="fixed">
			<div class="iftp-btn-field">
				<label class="iftp-btn-field__label" for="iftp-btn-amount"><?php esc_html_e( 'Amount (€)', 'ifthenpay-pay-button' ); ?></label>
				<input type="number" class="iftp-btn-field__control iftp-btn-field__control--short" id="iftp-btn-amount" name="config[amount]" min="0" max="<?php echo esc_attr( (string) Button::MAX_AMOUNT ); ?>" step="0.01" inputmode="decimal" value="<?php echo esc_attr( number_format( (float) $config['amount'], 2, '.', '' ) ); ?>" data-iftp-preview="amount" />
			</div>
			<label class="iftp-btn-check">
				<input type="hidden" name="config[show_amount]" value="0" />
				<input type="checkbox" name="config[show_amount]" value="1" <?php checked( $config['show_amount'] ); ?> data-iftp-preview="show_amount" />
				<?php esc_html_e( 'Show the amount on the button', 'ifthenpay-pay-button' ); ?>
			</label>
		</div>

		<div class="iftp-btn-editor__pair" data-iftp-when-mode="payer link">
			<div class="iftp-btn-field">
				<label class="iftp-btn-field__label" for="iftp-btn-min"><?php esc_html_e( 'Smallest (€)', 'ifthenpay-pay-button' ); ?></label>
				<input type="number" class="iftp-btn-field__control iftp-btn-field__control--short" id="iftp-btn-min" name="config[min]" min="<?php echo esc_attr( (string) Button::MIN_AMOUNT ); ?>" step="0.01" inputmode="decimal" value="<?php echo esc_attr( number_format( (float) $config['min'], 2, '.', '' ) ); ?>" data-iftp-preview="min" />
			</div>
			<div class="iftp-btn-field">
				<label class="iftp-btn-field__label" for="iftp-btn-max"><?php esc_html_e( 'Largest (€)', 'ifthenpay-pay-button' ); ?></label>
				<input type="number" class="iftp-btn-field__control iftp-btn-field__control--short" id="iftp-btn-max" name="config[max]" min="<?php echo esc_attr( (string) Button::MIN_AMOUNT ); ?>" step="0.01" inputmode="decimal" value="<?php echo esc_attr( number_format( (float) $config['max'], 2, '.', '' ) ); ?>" data-iftp-preview="max" />
			</div>
		</div>

		<div class="iftp-btn-amount-link" data-iftp-when-mode="link">
			<?php if ( $is_new ) : ?>
				<p class="iftp-btn-field__help"><?php esc_html_e( 'Save the button first; the link for the other plugin appears here.', 'ifthenpay-pay-button' ); ?></p>
			<?php else : ?>
				<?php ButtonsPage::print_copy_field( __( 'Link for the other plugin', 'ifthenpay-pay-button' ), $this->bridge_link( $button ), 'iftp-btn-amount-link-out' ); ?>
				<p class="iftp-btn-field__help">
					<?php esc_html_e( 'Paste it into the other plugin\'s "redirect after submit" and swap each {tag} for that plugin\'s own merge tag.', 'ifthenpay-pay-button' ); ?>
					<button type="button" class="iftp-btn-btn iftp-btn-btn--link" data-iftp-goto-tab="connect"><?php esc_html_e( 'Choose the fields in Connect', 'ifthenpay-pay-button' ); ?></button>
				</p>
			<?php endif; ?>
		</div>

		<div class="iftp-btn-field" data-iftp-when-mode="payer">
			<label class="iftp-btn-field__label" for="iftp-btn-presets"><?php esc_html_e( 'Suggested amounts', 'ifthenpay-pay-button' ); ?> <span class="iftp-btn-field__optional"><?php esc_html_e( '(optional)', 'ifthenpay-pay-button' ); ?></span></label>
			<input type="text" class="iftp-btn-field__control" id="iftp-btn-presets" name="config[presets]" value="<?php echo esc_attr( implode( ', ', array_map( static fn( float $preset ): string => number_format( $preset, 2, '.', '' ), $config['presets'] ) ) ); ?>" placeholder="5, 10, 25" aria-describedby="iftp-btn-presets-help" data-iftp-preview="presets" />
			<p class="iftp-btn-field__help" id="iftp-btn-presets-help">
				<?php
				/* translators: %d: how many suggestions are allowed */
				echo esc_html( sprintf( __( 'Up to %d, separated by commas. The payer taps one or types their own.', 'ifthenpay-pay-button' ), Button::MAX_PRESETS ) );
				?>
			</p>
		</div>
		<?php
		self::close_card();
	}

	/**
	 * What the checkout asks for: each field off, optional or required.
	 *
	 * @param array<string, mixed> $config The button's config.
	 */
	private function render_fields( array $config ): void {
		$preview = new Button( 0, '', '', true, $config );
		$labels  = CheckoutService::field_labels( $preview );
		$states  = array(
			Button::FIELD_OFF      => __( 'Off', 'ifthenpay-pay-button' ),
			Button::FIELD_OPTIONAL => __( 'Optional', 'ifthenpay-pay-button' ),
			Button::FIELD_REQUIRED => __( 'Required', 'ifthenpay-pay-button' ),
		);

		self::open_card( 'iftp-btn-ec-fields', __( 'Payer details', 'ifthenpay-pay-button' ), __( 'Ask only what you need. With an email, the payer gets a receipt.', 'ifthenpay-pay-button' ) );
		?>
		<fieldset class="iftp-btn-field">
			<legend class="iftp-btn-field__label"><?php esc_html_e( 'Icon style', 'ifthenpay-pay-button' ); ?></legend>
			<span class="iftp-btn-seg">
				<?php
				$icon_styles = array(
					'outline' => __( 'Outline', 'ifthenpay-pay-button' ),
					'filled'  => __( 'Filled', 'ifthenpay-pay-button' ),
					'duotone' => __( 'Duotone', 'ifthenpay-pay-button' ),
				);

				foreach ( $icon_styles as $style => $style_label ) :
					?>
					<label class="iftp-btn-seg__option">
						<input type="radio" name="config[field_icon_style]" value="<?php echo esc_attr( $style ); ?>" <?php checked( $config['field_icon_style'] ?? 'outline', $style ); ?> data-iftp-preview="field_icon_style" />
						<span><?php echo esc_html( $style_label ); ?></span>
					</label>
				<?php endforeach; ?>
			</span>
			<span class="iftp-btn-field__help"><?php esc_html_e( 'How the icons before the field titles are drawn, on this checkout.', 'ifthenpay-pay-button' ); ?></span>
		</fieldset>

		<div class="iftp-btn-fields-list">
			<?php foreach ( Button::FIELDS as $field ) : ?>
				<div class="iftp-btn-fields-list__row">
					<div class="iftp-btn-fields-list__name">
						<?php $this->render_icon_pick( $field, (string) ( $config['field_icons'][ $field ] ?? '' ), $labels[ $field ] ); ?>
						<?php if ( 'note' === $field ) : ?>
							<label class="screen-reader-text" for="iftp-btn-note-label"><?php esc_html_e( 'Label for the free-text field', 'ifthenpay-pay-button' ); ?></label>
							<input type="text" class="iftp-btn-field__control iftp-btn-fields-list__label" id="iftp-btn-note-label" name="config[note_label]" maxlength="60" value="<?php echo esc_attr( $config['note_label'] ); ?>" placeholder="<?php echo esc_attr( CheckoutTexts::get( 'note' ) ); ?>" data-iftp-preview="note_label" />
						<?php else : ?>
							<?php echo esc_html( $labels[ $field ] ); ?>
						<?php endif; ?>
					</div>
					<div class="iftp-btn-fields-list__value">
						<fieldset class="iftp-btn-pills">
							<legend class="screen-reader-text"><?php echo esc_html( $labels[ $field ] ); ?></legend>
							<?php foreach ( $states as $state => $state_label ) : ?>
								<label class="iftp-btn-pills__option">
									<input type="radio" name="config[fields][<?php echo esc_attr( $field ); ?>]" value="<?php echo esc_attr( $state ); ?>" <?php checked( $config['fields'][ $field ] ?? Button::FIELD_OFF, $state ); ?> data-iftp-preview="field" data-iftp-field="<?php echo esc_attr( $field ); ?>" />
									<span><?php echo esc_html( $state_label ); ?></span>
								</label>
							<?php endforeach; ?>
						</fieldset>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
		self::close_card();
	}

	/**
	 * The little picker for the icon before a built-in field's title: the current icon, and a grid of the others.
	 *
	 * @param string $field   The field.
	 * @param string $current The icon picked, or ''.
	 * @param string $label   The field's title, for the screen reader.
	 */
	private function render_icon_pick( string $field, string $current, string $label ): void {
		$paths = FieldIcons::paths();
		$svg   = static fn( string $inner ): string => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $inner . '</svg>';
		?>
		<details class="iftp-btn-iconpick" data-iftp-iconpick>
			<summary class="iftp-btn-iconpick__summary" title="<?php esc_attr_e( 'Icon before the title', 'ifthenpay-pay-button' ); ?>">
				<span class="iftp-btn-iconpick__current" data-iftp-iconpick-current>
					<?php echo isset( $paths[ $current ] ) ? $svg( $paths[ $current ] ) : '<span class="iftp-btn-fb__icon-none" aria-hidden="true"></span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup. ?>
				</span>
				<span class="screen-reader-text">
					<?php
					/* translators: %s: a field's title, e.g. Email */
					echo esc_html( sprintf( __( 'Icon before %s', 'ifthenpay-pay-button' ), $label ) );
					?>
				</span>
			</summary>
			<div class="iftp-btn-iconpick__grid" role="radiogroup">
				<?php foreach ( array_merge( array( '' ), array_keys( $paths ) ) as $name ) : ?>
					<label class="iftp-btn-fb__icon" title="<?php echo esc_attr( '' !== $name ? $name : __( 'No icon', 'ifthenpay-pay-button' ) ); ?>">
						<input type="radio" name="config[field_icons][<?php echo esc_attr( $field ); ?>]" value="<?php echo esc_attr( $name ); ?>" <?php checked( $current, $name ); ?> data-iftp-preview="field_icon" data-iftp-icon-field="<?php echo esc_attr( $field ); ?>" />
						<span class="iftp-btn-fb__icon-glyph"><?php echo '' !== $name ? $svg( $paths[ $name ] ) : '<span class="iftp-btn-fb__icon-none" aria-hidden="true"></span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed markup. ?></span>
					</label>
				<?php endforeach; ?>
			</div>
		</details>
		<?php
	}

	/**
	 * The checkout form: the merchant's own fields, text blocks and page breaks, around the amount and the
	 * payer details. buttons.js draws and edits the list; it's submitted as JSON in one hidden field.
	 *
	 * @param Button $button The button.
	 */
	private function render_form( Button $button ): void {
		$types = FormFields::type_labels();
		$adds  = array_diff_key( $types, array( FormFields::TYPE_PAGE => true ) );

		self::open_card( 'iftp-btn-ec-form', __( 'Checkout form', 'ifthenpay-pay-button' ), __( 'Ask your own questions and split a long checkout into pages. Amount and Your details move like any other item.', 'ifthenpay-pay-button' ) );
		?>
		<div class="iftp-btn-fb" data-iftp-fb data-types="<?php echo esc_attr( (string) wp_json_encode( $types ) ); ?>">
			<input type="hidden" name="config[form]" value="<?php echo esc_attr( (string) wp_json_encode( $button->config['form'] ) ); ?>" data-iftp-fb-input />

			<div class="iftp-btn-field iftp-btn-fb__first" data-iftp-fb-first hidden>
				<label class="iftp-btn-field__label" for="iftp-btn-first-step"><?php esc_html_e( 'First page title', 'ifthenpay-pay-button' ); ?></label>
				<input type="text" class="iftp-btn-field__control" id="iftp-btn-first-step" name="config[first_step]" maxlength="60" value="<?php echo esc_attr( $button->config['first_step'] ); ?>" placeholder="<?php echo esc_attr( CheckoutTexts::get( 'first_step' ) ); ?>" data-iftp-preview="first_step" />
			</div>

			<ol class="iftp-btn-fb__list" data-iftp-fb-list></ol>

			<div class="iftp-btn-fb__add">
				<span class="iftp-btn-fb__add-label"><?php esc_html_e( 'Add', 'ifthenpay-pay-button' ); ?></span>
				<?php foreach ( $adds as $type => $label ) : ?>
					<button type="button" class="iftp-btn-fb__chip" data-iftp-fb-add="<?php echo esc_attr( $type ); ?>"><span class="iftp-btn-fb__chip-icon" data-iftp-fb-icon="<?php echo esc_attr( $type ); ?>" aria-hidden="true"></span><?php echo esc_html( $label ); ?></button>
				<?php endforeach; ?>
				<button type="button" class="iftp-btn-fb__chip iftp-btn-fb__chip--page" data-iftp-fb-add="<?php echo esc_attr( FormFields::TYPE_PAGE ); ?>"><span class="iftp-btn-fb__chip-icon" data-iftp-fb-icon="page" aria-hidden="true"></span><?php echo esc_html( $types[ FormFields::TYPE_PAGE ] ); ?></button>
			</div>
			<p class="iftp-btn-field__help"><?php esc_html_e( 'Each field\'s answer shows in Payments, goes out with the webhook, and has a tag like {field:company} for the description and the popups. A pay link can fill one in with f_company=….', 'ifthenpay-pay-button' ); ?></p>
		</div>
		<?php
		self::close_card();
	}

	/**
	 * How many people can pay: no limit, one shared number, or spots and prices per option of a choice field.
	 * buttons.js lists the choice fields and draws the options table from the form builder as it changes.
	 *
	 * @param array<string, mixed> $config The button's config.
	 */
	private function render_spots( array $config ): void {
		$spots = $config['spots'];
		$days  = $config['expiry_days'] > 0 ? $config['expiry_days'] : $this->settings->get_expiry_days();
		$modes = array(
			Spots::MODE_NONE    => array( __( 'No limit', 'ifthenpay-pay-button' ), __( 'Anyone can pay, as often as they like.', 'ifthenpay-pay-button' ) ),
			Spots::MODE_TOTAL   => array( __( 'Limited spots', 'ifthenpay-pay-button' ), __( 'One number for everyone.', 'ifthenpay-pay-button' ) ),
			Spots::MODE_OPTIONS => array( __( 'Spots per option', 'ifthenpay-pay-button' ), __( 'Spots and prices for each choice, e.g. each date.', 'ifthenpay-pay-button' ) ),
		);

		self::open_card( 'iftp-btn-ec-spots', __( 'Spots', 'ifthenpay-pay-button' ), __( 'Sell a fixed number of places, in total or per option, all from one button.', 'ifthenpay-pay-button' ) );
		?>
		<fieldset class="iftp-btn-segment">
			<legend class="screen-reader-text"><?php esc_html_e( 'How many people can pay', 'ifthenpay-pay-button' ); ?></legend>
			<?php foreach ( $modes as $mode => $labels ) : ?>
				<label class="iftp-btn-segment__option">
					<input type="radio" name="config[spots][mode]" value="<?php echo esc_attr( $mode ); ?>" <?php checked( $spots['mode'], $mode ); ?> />
					<span class="iftp-btn-segment__title"><?php echo esc_html( $labels[0] ); ?></span>
					<span class="iftp-btn-segment__hint"><?php echo esc_html( $labels[1] ); ?></span>
				</label>
			<?php endforeach; ?>
		</fieldset>

		<div class="iftp-btn-spots" data-iftp-when-spots="options" data-iftp-spots data-saved="<?php echo esc_attr( (string) wp_json_encode( $spots['options'] ) ); ?>">
			<div class="iftp-btn-field">
				<label class="iftp-btn-field__label" for="iftp-btn-spots-field"><?php esc_html_e( 'Split by', 'ifthenpay-pay-button' ); ?></label>
				<select class="iftp-btn-field__control" id="iftp-btn-spots-field" name="config[spots][field]" data-iftp-spots-field data-saved="<?php echo esc_attr( $spots['field'] ); ?>" aria-describedby="iftp-btn-spots-field-help"></select>
				<p class="iftp-btn-field__help" id="iftp-btn-spots-field-help"><?php esc_html_e( 'A Dropdown, Single choice or Multiple choice field from the checkout form. The payer always has to pick, so it is required. With Multiple choice, each ticked option takes its own spot and adds its own price. Need more than one field? Add the others below.', 'ifthenpay-pay-button' ); ?></p>
			</div>
			<p class="iftp-btn-spots__empty" data-iftp-spots-empty hidden><?php esc_html_e( 'Add a Dropdown, Single choice or Multiple choice field to the checkout form above, with one option per date, session or ticket type. It shows up here straight away.', 'ifthenpay-pay-button' ); ?></p>
			<div class="iftp-btn-spots__grid" data-iftp-spots-grid>
				<?php // Each input carries "Option · Spots" as its own label, so this header row is only for sighted users. ?>
				<div class="iftp-btn-spots__row iftp-btn-spots__row--head" aria-hidden="true">
					<span><?php esc_html_e( 'Option', 'ifthenpay-pay-button' ); ?></span>
					<span><?php esc_html_e( 'Spots', 'ifthenpay-pay-button' ); ?></span>
					<span data-iftp-spots-price><?php esc_html_e( 'Price (€)', 'ifthenpay-pay-button' ); ?></span>
				</div>
				<div data-iftp-spots-rows></div>
			</div>
			<p class="iftp-btn-field__help" data-iftp-spots-sum></p>
		</div>

		<div class="iftp-btn-field iftp-btn-spots__more" data-iftp-spots-more>
			<span class="iftp-btn-field__label"><?php esc_html_e( 'Other fields with spots or prices', 'ifthenpay-pay-button' ); ?></span>
			<p class="iftp-btn-field__help"><?php esc_html_e( 'Give the options of more fields their own spots and price, e.g. accessories or extra nights. A payment takes a spot from every option it picks, and their prices add to the total.', 'ifthenpay-pay-button' ); ?></p>
			<div class="iftp-btn-spots__extras" data-iftp-spots-extras></div>
			<button type="button" class="iftp-btn-fb__chip" data-iftp-spots-add><span aria-hidden="true">+</span> <?php esc_html_e( 'Add a field', 'ifthenpay-pay-button' ); ?></button>
		</div>

		<div class="iftp-btn-field" data-iftp-when-spots="total options">
			<label class="iftp-btn-field__label" for="iftp-btn-spots-total">
				<span data-iftp-when-spots="total"><?php esc_html_e( 'Spots', 'ifthenpay-pay-button' ); ?></span>
				<span data-iftp-when-spots="options"><?php esc_html_e( 'Total spots', 'ifthenpay-pay-button' ); ?> <span class="iftp-btn-field__optional"><?php esc_html_e( '(optional)', 'ifthenpay-pay-button' ); ?></span></span>
			</label>
			<input type="number" class="iftp-btn-field__control iftp-btn-field__control--short" id="iftp-btn-spots-total" name="config[spots][total]" min="0" max="<?php echo esc_attr( (string) Spots::MAX_SPOTS ); ?>" step="1" inputmode="numeric" value="<?php echo esc_attr( $spots['total'] > 0 ? (string) $spots['total'] : '' ); ?>" aria-describedby="iftp-btn-spots-total-help" />
			<p class="iftp-btn-field__help" id="iftp-btn-spots-total-help">
				<span data-iftp-when-spots="total"><?php esc_html_e( 'Once they are all taken, the button shows Sold out.', 'ifthenpay-pay-button' ); ?></span>
				<span data-iftp-when-spots="options"><?php esc_html_e( 'A cap across every option, e.g. the size of the venue. Leave it empty to just add the options up.', 'ifthenpay-pay-button' ); ?></span>
			</p>
		</div>

		<label class="iftp-btn-np__toggle">
			<input type="hidden" name="config[spots][quantity]" value="0" />
			<input type="checkbox" class="iftp-btn-switch" name="config[spots][quantity]" value="1" <?php checked( $spots['quantity'] ); ?> />
			<span class="iftp-btn-np__toggle-text">
				<span class="iftp-btn-np__toggle-title"><?php esc_html_e( 'Payer picks how many', 'ifthenpay-pay-button' ); ?></span>
				<span class="iftp-btn-np__toggle-hint"><?php esc_html_e( 'Each one takes a spot, and a fixed amount is charged for each.', 'ifthenpay-pay-button' ); ?></span>
			</span>
		</label>
		<div class="iftp-btn-field" data-iftp-when-quantity="1">
			<label class="iftp-btn-field__label" for="iftp-btn-spots-each"><?php esc_html_e( 'Most in one payment', 'ifthenpay-pay-button' ); ?></label>
			<input type="number" class="iftp-btn-field__control iftp-btn-field__control--short" id="iftp-btn-spots-each" name="config[spots][max_each]" min="1" max="<?php echo esc_attr( (string) Spots::MAX_EACH ); ?>" step="1" inputmode="numeric" value="<?php echo esc_attr( (string) $spots['max_each'] ); ?>" />
		</div>

		<div class="iftp-btn-spots__left" data-iftp-when-spots="total options">
			<label class="iftp-btn-np__toggle">
				<input type="hidden" name="config[spots][show_left]" value="0" />
				<input type="checkbox" class="iftp-btn-switch" name="config[spots][show_left]" value="1" <?php checked( $spots['show_left'] ); ?> />
				<span class="iftp-btn-np__toggle-text">
					<span class="iftp-btn-np__toggle-title"><?php esc_html_e( 'Say when few are left', 'ifthenpay-pay-button' ); ?></span>
					<span class="iftp-btn-np__toggle-hint"><?php esc_html_e( 'The checkout shows “Only 4 spots left”. Sold-out options always show.', 'ifthenpay-pay-button' ); ?></span>
				</span>
			</label>
			<div class="iftp-btn-field" data-iftp-when-left="1">
				<label class="iftp-btn-field__label" for="iftp-btn-spots-below"><?php esc_html_e( 'From this many left', 'ifthenpay-pay-button' ); ?></label>
				<input type="number" class="iftp-btn-field__control iftp-btn-field__control--short" id="iftp-btn-spots-below" name="config[spots][left_below]" min="1" max="<?php echo esc_attr( (string) Spots::MAX_SPOTS ); ?>" step="1" inputmode="numeric" value="<?php echo esc_attr( (string) $spots['left_below'] ); ?>" />
			</div>
			<p class="iftp-btn-field__help">
				<?php
				/* translators: %d: how many days a payment link stays open */
				echo esc_html( sprintf( _n( 'A spot is taken as soon as the payer goes to ifthenpay. If they never pay, it opens again when their link expires, after %d day (set under Configuration › Gateway).', 'A spot is taken as soon as the payer goes to ifthenpay. If they never pay, it opens again when their link expires, after %d days (set under Configuration › Gateway).', $days, 'ifthenpay-pay-button' ), $days ) );
				?>
			</p>
		</div>
		<?php
		self::close_card();
	}

	/**
	 * The Gateway part of Configuration: which Gateway Key this button charges through, which of its methods it offers
	 * and what the hosted payment page says and how long it stays open. An account has one Backoffice but many
	 * Gateway Keys, so each button picks its own; the Backoffice itself is in the Configuration screen.
	 *
	 * @param Button $button The button.
	 */
	private function render_gateway( Button $button ): void {
		$config      = $button->config;
		$connected   = $this->settings->is_connected();
		$gateway_key = $this->settings->resolve_gateway_key( $config['gateway_key'] );

		self::open_card( 'iftp-btn-ec-gateway', __( 'Gateway Key', 'ifthenpay-pay-button' ), __( 'The Gateway Key this button\'s payments are created under. Each Gateway Key has its own payment methods.', 'ifthenpay-pay-button' ) );

		if ( ! $connected ) {
			?>
			<p class="iftp-btn-field__help">
				<?php esc_html_e( 'Connect your ifthenpay account first: its Backoffice Key unlocks the Gateway Keys.', 'ifthenpay-pay-button' ); ?>
				<a href="<?php echo esc_url( ConfigurationPage::url( 'backoffice' ) ); ?>"><?php esc_html_e( 'Open Configuration › Backoffice', 'ifthenpay-pay-button' ); ?></a>
			</p>
			<?php
			self::close_card();
		} else {
			?>
			<div class="iftp-btn-field">
				<label class="iftp-btn-field__label" for="iftp-btn-gateway-key"><?php esc_html_e( 'Gateway Key', 'ifthenpay-pay-button' ); ?></label>
				<select class="iftp-btn-field__control" id="iftp-btn-gateway-key" name="config[gateway_key]" data-iftp-gateway-key>
					<?php foreach ( $this->settings->get_gateway_keys() as $key ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $key, $gateway_key ); ?>><?php echo esc_html( $key ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<?php
			self::close_card();
			self::open_card( 'iftp-btn-ec-methods', __( 'Payment methods', 'ifthenpay-pay-button' ), __( 'Choose which methods this button offers, and star the one the hosted payment page opens on.', 'ifthenpay-pay-button' ) );
			?>
			<div class="iftp-btn-methods-wrap" data-iftp-gateway-methods>
				<?php $this->methods_table->output( $gateway_key, $config['methods'], $config['default_method'], 'config[methods][]', 'config[default_method]' ); ?>
			</div>
			<p class="iftp-btn-field__help" data-iftp-gateway-status role="status"></p>
			<?php
			self::close_card();
		}

		self::open_card( 'iftp-btn-ec-hosted', __( 'Hosted payment page', 'ifthenpay-pay-button' ), __( 'What the payer reads on the ifthenpay page, and how long an unpaid link stays open.', 'ifthenpay-pay-button' ) );
		?>
		<div class="iftp-btn-field" data-iftp-tag-scope>
			<label class="iftp-btn-field__label" for="iftp-btn-pay-description"><?php esc_html_e( 'Description', 'ifthenpay-pay-button' ); ?> <span class="iftp-btn-field__optional"><?php esc_html_e( '(optional)', 'ifthenpay-pay-button' ); ?></span></label>
			<input type="text" class="iftp-btn-field__control" id="iftp-btn-pay-description" name="config[pay_description]" maxlength="200" value="<?php echo esc_attr( $config['pay_description'] ); ?>" placeholder="<?php echo esc_attr( SettingsRepository::DEFAULT_DESCRIPTION ); ?>" aria-describedby="iftp-btn-pay-description-help" data-iftp-tag-target />
			<p class="iftp-btn-field__help" id="iftp-btn-pay-description-help"><?php esc_html_e( 'Shown on the ifthenpay page while paying. Tags fill in each payment\'s details, e.g. "{button} · {payment_id}". Empty shows the button\'s title.', 'ifthenpay-pay-button' ); ?></p>
			<?php ButtonsPage::print_tags( MergeTags::available( false ) ); ?>
		</div>
		<div class="iftp-btn-field">
			<label class="iftp-btn-field__label" for="iftp-btn-expiry-days"><?php esc_html_e( 'Expiry days', 'ifthenpay-pay-button' ); ?></label>
			<input type="number" class="iftp-btn-field__control iftp-btn-field__control--short" id="iftp-btn-expiry-days" name="config[expiry_days]" min="1" max="365" step="1" inputmode="numeric" value="<?php echo esc_attr( $config['expiry_days'] > 0 ? (string) $config['expiry_days'] : '' ); ?>" placeholder="<?php echo esc_attr( (string) $this->settings->get_expiry_days() ); ?>" aria-describedby="iftp-btn-expiry-days-help" data-iftp-expiry-days />
			<p class="iftp-btn-field__help" id="iftp-btn-expiry-days-help"><?php esc_html_e( 'After this many days an unpaid payment is marked Expired, and any spot it held opens again. With limited spots, fewer days reopens abandoned or declined spots sooner. Empty uses 3 days.', 'ifthenpay-pay-button' ); ?></p>
		</div>
		<?php
		self::close_card();
	}

	/**
	 * Where a paid payer goes.
	 *
	 * @param array<string, mixed> $config The button's config.
	 */
	private function render_after( array $config ): void {
		self::open_card( 'iftp-btn-ec-after', __( 'After payment', 'ifthenpay-pay-button' ), __( 'Failed, cancelled and pending outcomes always show the popup set in Configuration › Messages.', 'ifthenpay-pay-button' ) );
		?>
		<div class="iftp-btn-field">
			<label class="iftp-btn-field__label" for="iftp-btn-paid-redirect"><?php esc_html_e( 'When paid', 'ifthenpay-pay-button' ); ?></label>
			<select class="iftp-btn-field__control" id="iftp-btn-paid-redirect" name="config[paid_redirect]" data-iftp-paid-type>
				<option value="" <?php selected( $config['paid_redirect'], '' ); ?>><?php esc_html_e( 'Use the Default Design setting', 'ifthenpay-pay-button' ); ?></option>
				<option value="popup" <?php selected( $config['paid_redirect'], 'popup' ); ?>><?php esc_html_e( 'Show the thank-you popup', 'ifthenpay-pay-button' ); ?></option>
				<option value="page" <?php selected( $config['paid_redirect'], 'page' ); ?>><?php esc_html_e( 'Go to a page on this site', 'ifthenpay-pay-button' ); ?></option>
				<option value="url" <?php selected( $config['paid_redirect'], 'url' ); ?>><?php esc_html_e( 'Go to an address', 'ifthenpay-pay-button' ); ?></option>
			</select>
			<p class="iftp-btn-field__help"><button type="button" class="iftp-btn-btn iftp-btn-btn--link" data-iftp-goto-config="messages"><?php esc_html_e( 'Edit the popup messages in Configuration', 'ifthenpay-pay-button' ); ?></button></p>
		</div>
		<div class="iftp-btn-field" data-iftp-when-paid="page">
			<label class="iftp-btn-field__label" for="iftp-btn-paid-page"><?php esc_html_e( 'Page', 'ifthenpay-pay-button' ); ?></label>
			<?php
			wp_dropdown_pages(
				array(
					'name'              => 'config[paid_page]',
					'id'                => 'iftp-btn-paid-page',
					'class'             => 'iftp-btn-field__control',
					'selected'          => (int) $config['paid_page'],
					'show_option_none'  => esc_html__( 'Choose a page…', 'ifthenpay-pay-button' ),
					'option_none_value' => '0',
				)
			);
			?>
		</div>
		<div class="iftp-btn-field" data-iftp-when-paid="url">
			<label class="iftp-btn-field__label" for="iftp-btn-paid-url"><?php esc_html_e( 'Address', 'ifthenpay-pay-button' ); ?></label>
			<input type="url" class="iftp-btn-field__control" id="iftp-btn-paid-url" name="config[paid_url]" value="<?php echo esc_attr( $config['paid_url'] ); ?>" placeholder="https://" />
		</div>
		<?php
		self::close_card();
	}

	/**
	 * The request to an invoicing app on every paid payment, written the way that app's API wants it.
	 *
	 * @param Button $button The button.
	 * @param bool   $is_new Whether it's not saved yet.
	 */
	private function render_invoice( Button $button, bool $is_new ): void {
		$hook = $button->config['invoice_hook'];
		$log  = $is_new ? array() : InvoiceHook::log( $button->id );
		$tags = MergeTags::available( true ) + InvoiceHook::extra_tags();

		self::open_card( 'iftp-btn-ec-invoice', __( 'Send to your invoicing app', 'ifthenpay-pay-button' ), __( 'The moment a payment is paid, its details go straight to InvoiceXpress, Moloni, Vendus, TOConline or any app with an API, so nobody copies them by hand.', 'ifthenpay-pay-button' ) );
		?>
		<label class="iftp-btn-np__toggle">
			<input type="hidden" name="config[invoice_hook][enabled]" value="0" />
			<input type="checkbox" class="iftp-btn-switch" name="config[invoice_hook][enabled]" value="1" <?php checked( $hook['enabled'] ); ?> />
			<span class="iftp-btn-np__toggle-text">
				<span class="iftp-btn-np__toggle-title"><?php esc_html_e( 'Send each paid payment', 'ifthenpay-pay-button' ); ?></span>
				<span class="iftp-btn-np__toggle-hint"><?php esc_html_e( 'Only paid ones. If the app is down, I try again after 5 minutes, 30 minutes and 3 hours.', 'ifthenpay-pay-button' ); ?></span>
			</span>
		</label>

		<div class="iftp-btn-invoice" data-iftp-when-invoice="1" data-iftp-invoice>
			<div class="iftp-btn-field">
				<label class="iftp-btn-field__label" for="iftp-btn-invoice-url"><?php esc_html_e( 'Address', 'ifthenpay-pay-button' ); ?></label>
				<input type="url" class="iftp-btn-field__control" id="iftp-btn-invoice-url" name="config[invoice_hook][url]" value="<?php echo esc_attr( $hook['url'] ); ?>" placeholder="https://" spellcheck="false" aria-describedby="iftp-btn-invoice-url-help" data-iftp-invoice-key="url" />
				<p class="iftp-btn-field__help" id="iftp-btn-invoice-url-help"><?php esc_html_e( 'Where the app\'s API creates an invoice or invoice-receipt; its API docs give it. Some apps take the API key in the address, others in a header.', 'ifthenpay-pay-button' ); ?></p>
			</div>

			<div class="iftp-btn-design__grid">
				<div class="iftp-btn-field">
					<label class="iftp-btn-field__label" for="iftp-btn-invoice-method"><?php esc_html_e( 'Method', 'ifthenpay-pay-button' ); ?></label>
					<select class="iftp-btn-field__control" id="iftp-btn-invoice-method" name="config[invoice_hook][method]" data-iftp-invoice-key="method">
						<?php foreach ( InvoiceHook::METHODS as $method ) : ?>
							<option value="<?php echo esc_attr( $method ); ?>" <?php selected( $hook['method'], $method ); ?>><?php echo esc_html( $method ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="iftp-btn-field">
					<label class="iftp-btn-field__label" for="iftp-btn-invoice-format"><?php esc_html_e( 'Body', 'ifthenpay-pay-button' ); ?></label>
					<select class="iftp-btn-field__control" id="iftp-btn-invoice-format" name="config[invoice_hook][format]" data-iftp-invoice-key="format">
						<option value="json" <?php selected( $hook['format'], 'json' ); ?>><?php esc_html_e( 'JSON', 'ifthenpay-pay-button' ); ?></option>
						<option value="form" <?php selected( $hook['format'], 'form' ); ?>><?php esc_html_e( 'Form fields (name=value)', 'ifthenpay-pay-button' ); ?></option>
					</select>
				</div>
			</div>

			<div class="iftp-btn-field">
				<label class="iftp-btn-field__label" for="iftp-btn-invoice-headers"><?php esc_html_e( 'Headers', 'ifthenpay-pay-button' ); ?> <span class="iftp-btn-field__optional"><?php esc_html_e( '(optional)', 'ifthenpay-pay-button' ); ?></span></label>
				<textarea class="iftp-btn-field__control iftp-btn-code-input" id="iftp-btn-invoice-headers" name="config[invoice_hook][headers]" rows="2" spellcheck="false" placeholder="Authorization: Bearer YOUR_API_KEY" aria-describedby="iftp-btn-invoice-headers-help" data-iftp-invoice-key="headers"><?php echo esc_textarea( $hook['headers'] ); ?></textarea>
				<p class="iftp-btn-field__help" id="iftp-btn-invoice-headers-help"><?php esc_html_e( 'One per line, as Name: value. The content type follows the body you picked.', 'ifthenpay-pay-button' ); ?></p>
			</div>

			<div class="iftp-btn-field" data-iftp-tag-scope>
				<label class="iftp-btn-field__label" for="iftp-btn-invoice-body"><?php esc_html_e( 'What to send', 'ifthenpay-pay-button' ); ?></label>
				<textarea class="iftp-btn-field__control iftp-btn-code-input" id="iftp-btn-invoice-body" name="config[invoice_hook][body]" rows="16" spellcheck="false" aria-describedby="iftp-btn-invoice-body-help" data-iftp-tag-target data-iftp-invoice-key="body"><?php echo esc_textarea( $hook['body'] ); ?></textarea>
				<p class="iftp-btn-field__help" id="iftp-btn-invoice-body-help"><?php esc_html_e( 'Shape it the way the app\'s API asks. Tags fill in each payment: put text tags inside quotes ("{name}"); {amount_raw}, {unit_price} and {quantity} are plain numbers. For form fields, write one name=value per line.', 'ifthenpay-pay-button' ); ?></p>
				<?php ButtonsPage::print_tags( $tags ); ?>
			</div>

			<div class="iftp-btn-invoice__test">
				<button type="button" class="iftp-btn-btn iftp-btn-btn--secondary" data-iftp-test-invoice="<?php echo esc_attr( (string) $button->id ); ?>" <?php disabled( $is_new ); ?>><?php esc_html_e( 'Send a test', 'ifthenpay-pay-button' ); ?></button>
				<p class="iftp-btn-field__help" role="status" data-iftp-invoice-result><?php echo $is_new ? esc_html__( 'Save the button first to send a test.', 'ifthenpay-pay-button' ) : esc_html__( 'Sends what\'s above, saved or not, with this button\'s latest paid payment (or a made-up one). It may create a real invoice, so use the app\'s test mode if it has one.', 'ifthenpay-pay-button' ); ?></p>
				<pre class="iftp-btn-code" data-iftp-invoice-reply hidden></pre>
			</div>

			<?php if ( array() !== $log ) : ?>
				<div class="iftp-btn-invoice__log">
					<h3 class="iftp-btn-invoice__log-title"><?php esc_html_e( 'Last sent', 'ifthenpay-pay-button' ); ?></h3>
					<ul class="iftp-btn-invoice__log-list">
						<?php foreach ( $log as $entry ) : ?>
							<li class="iftp-btn-invoice__log-item<?php echo $entry['ok'] ? ' is-ok' : ' is-error'; ?>">
								<span class="iftp-btn-invoice__log-dot" aria-hidden="true"></span>
								<span class="iftp-btn-invoice__log-ref"><?php echo esc_html( $entry['ref'] ); ?></span>
								<span class="iftp-btn-invoice__log-code"><?php echo esc_html( $entry['code'] > 0 ? (string) $entry['code'] : __( 'Not sent', 'ifthenpay-pay-button' ) ); ?></span>
								<span class="iftp-btn-invoice__log-message"><?php echo esc_html( $entry['message'] ); ?></span>
								<time class="iftp-btn-invoice__log-time" datetime="<?php echo esc_attr( gmdate( 'c', $entry['time'] ) ); ?>"><?php echo esc_html( Dates::local( (string) get_option( 'date_format' ) . ' H:i', $entry['time'] ) ); ?></time>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>
		</div>

		<p class="iftp-btn-field__help iftp-btn-invoice__alt">
			<?php esc_html_e( 'Prefer Zapier, Make or n8n? The webhook in the Connect tab sends every payment to them as it is. Both can be on.', 'ifthenpay-pay-button' ); ?>
		</p>
		<?php
		self::close_card();
	}

	/**
	 * What the link builder can carry: param => [label, starting merge tag].
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private static function bridge_params(): array {
		return array(
			PayLinks::PARAM_AMOUNT    => array( __( 'Amount', 'ifthenpay-pay-button' ), '{total}' ),
			'payer_name'              => array( __( 'Name', 'ifthenpay-pay-button' ), '{name}' ),
			'email'                   => array( __( 'Email', 'ifthenpay-pay-button' ), '{email}' ),
			'phone'                   => array( __( 'Phone', 'ifthenpay-pay-button' ), '{phone}' ),
			'nif'                     => array( __( 'Tax number', 'ifthenpay-pay-button' ), '{nif}' ),
			'note'                    => array( __( 'Note', 'ifthenpay-pay-button' ), '{message}' ),
			PayLinks::PARAM_REFERENCE => array( __( 'Reference', 'ifthenpay-pay-button' ), '{entry_id}' ),
		);
	}

	/**
	 * The params ticked to start with.
	 *
	 * @param Button $button The button.
	 * @return string[]
	 */
	private static function bridge_preselected( Button $button ): array {
		// A fixed amount ignores the link's, so I only tick Amount when the button takes one.
		return Button::MODE_FIXED === $button->mode() ? array( 'payer_name', 'email', PayLinks::PARAM_REFERENCE ) : array( PayLinks::PARAM_AMOUNT, 'payer_name', 'email', PayLinks::PARAM_REFERENCE );
	}

	/**
	 * The redirect link with the starting tags, so it's right before buttons.js takes over.
	 *
	 * @param Button $button The button.
	 */
	private function bridge_link( Button $button ): string {
		$base  = $this->links->url( $button );
		$parts = array();

		foreach ( self::bridge_params() as $param => $labels ) {
			if ( in_array( $param, self::bridge_preselected( $button ), true ) ) {
				// The tag stays raw, like in buttons.js, so the other plugin still finds it.
				$parts[] = $param . '=' . $labels[1];
			}
		}

		return $base . ( false === strpos( $base, '?' ) ? '?' : '&' ) . implode( '&', $parts );
	}

	/**
	 * The bridge: a link template for another plugin's redirect, and a webhook back to it.
	 *
	 * @param Button $button The button.
	 * @param bool   $is_new Whether it's not saved yet.
	 */
	private function render_bridge( Button $button, bool $is_new ): void {
		$params      = self::bridge_params();
		$base        = $is_new ? '' : $this->links->url( $button );
		$preselected = self::bridge_preselected( $button );

		self::open_card( 'iftp-btn-ec-bridge', __( 'Connect another plugin', 'ifthenpay-pay-button' ), __( 'For a form or booking plugin ifthenpay has no integration with: it sends the payer here after submit, and hears back when they pay.', 'ifthenpay-pay-button' ) );
		?>
		<ol class="iftp-btn-bridge__steps">
			<li><?php esc_html_e( 'In the other plugin, set "redirect after submit" to the link below.', 'ifthenpay-pay-button' ); ?></li>
			<li><?php esc_html_e( 'Swap each {tag} for that plugin\'s own merge tag for the field. Leave out any you don\'t need.', 'ifthenpay-pay-button' ); ?></li>
			<li><?php esc_html_e( 'The reference comes back in Payments, the receipt and the webhook, so you can match the payment to its entry.', 'ifthenpay-pay-button' ); ?></li>
		</ol>

		<?php if ( $is_new ) : ?>
			<p class="iftp-btn-field__help"><?php esc_html_e( 'Save the button first; its link builder appears here.', 'ifthenpay-pay-button' ); ?></p>
		<?php else : ?>
			<div class="iftp-btn-builder" data-iftp-builder data-base="<?php echo esc_attr( $base ); ?>">
				<?php foreach ( $params as $param => $param_labels ) : ?>
					<div class="iftp-btn-builder__row">
						<label class="iftp-btn-builder__check">
							<input type="checkbox" data-iftp-builder-use="<?php echo esc_attr( $param ); ?>" <?php checked( in_array( $param, $preselected, true ) ); ?> />
							<span><?php echo esc_html( $param_labels[0] ); ?></span>
							<code><?php echo esc_html( $param ); ?></code>
						</label>
						<label class="screen-reader-text" for="iftp-btn-tag-<?php echo esc_attr( $param ); ?>">
							<?php
							/* translators: %s: a field, e.g. "Email" */
							echo esc_html( sprintf( __( 'Merge tag for %s', 'ifthenpay-pay-button' ), $param_labels[0] ) );
							?>
						</label>
						<input type="text" class="iftp-btn-field__control iftp-btn-builder__tag" id="iftp-btn-tag-<?php echo esc_attr( $param ); ?>" value="<?php echo esc_attr( $param_labels[1] ); ?>" spellcheck="false" data-iftp-builder-tag="<?php echo esc_attr( $param ); ?>" />
					</div>
				<?php endforeach; ?>
				<?php ButtonsPage::print_copy_field( __( 'Redirect link', 'ifthenpay-pay-button' ), $this->bridge_link( $button ), 'iftp-btn-builder-out' ); ?>
				<p class="iftp-btn-field__help" data-iftp-builder-warning hidden><?php esc_html_e( 'This button\'s amount is fixed, so the amount in the link is ignored. Switch Amount to "From the link" to take the form\'s total.', 'ifthenpay-pay-button' ); ?></p>
			</div>

			<label class="iftp-btn-np__toggle">
				<input type="hidden" name="config[skip_form]" value="0" />
				<input type="checkbox" class="iftp-btn-switch" name="config[skip_form]" value="1" <?php checked( $button->config['skip_form'] ); ?> />
				<span class="iftp-btn-np__toggle-text">
					<span class="iftp-btn-np__toggle-title"><?php esc_html_e( 'Go straight to ifthenpay', 'ifthenpay-pay-button' ); ?></span>
					<span class="iftp-btn-np__toggle-hint"><?php esc_html_e( 'When the link already fills in everything required, the payer skips the form.', 'ifthenpay-pay-button' ); ?></span>
				</span>
			</label>

			<div class="iftp-btn-field">
				<label class="iftp-btn-field__label" for="iftp-btn-webhook-url"><?php esc_html_e( 'Webhook', 'ifthenpay-pay-button' ); ?> <span class="iftp-btn-field__optional"><?php esc_html_e( '(optional)', 'ifthenpay-pay-button' ); ?></span></label>
				<span class="iftp-btn-inline">
					<input type="url" class="iftp-btn-field__control" id="iftp-btn-webhook-url" name="config[webhook_url]" value="<?php echo esc_attr( $button->config['webhook_url'] ); ?>" placeholder="https://hooks.zapier.com/…" aria-describedby="iftp-btn-webhook-help" />
					<button type="button" class="iftp-btn-btn iftp-btn-btn--secondary" data-iftp-test-webhook="<?php echo esc_attr( (string) $button->id ); ?>" <?php disabled( '' === $button->config['webhook_url'] ); ?>><?php esc_html_e( 'Send a test', 'ifthenpay-pay-button' ); ?></button>
				</span>
				<p class="iftp-btn-field__help" id="iftp-btn-webhook-help"><?php esc_html_e( 'We POST a JSON event here when a payment is paid, fails or is cancelled. Zapier, Make and n8n take it as it is.', 'ifthenpay-pay-button' ); ?></p>
				<p class="iftp-btn-field__help" data-iftp-test-result role="status"></p>
			</div>
			<input type="hidden" name="config[webhook_secret]" value="<?php echo esc_attr( $button->config['webhook_secret'] ); ?>" />
			<details class="iftp-btn-details">
				<summary><?php esc_html_e( 'Verify the webhook signature', 'ifthenpay-pay-button' ); ?></summary>
				<p class="iftp-btn-field__help"><?php esc_html_e( 'Each request carries X-Iftp-Signature: t={timestamp},v1={signature}. The signature is the HMAC-SHA256 of "{timestamp}.{body}" with this secret.', 'ifthenpay-pay-button' ); ?></p>
				<?php ButtonsPage::print_copy_field( __( 'Signing secret', 'ifthenpay-pay-button' ), $button->config['webhook_secret'], 'iftp-btn-webhook-secret' ); ?>
				<label class="iftp-btn-check">
					<input type="checkbox" name="rotate_secret" value="1" />
					<?php esc_html_e( 'Make a new secret when I save (the old one stops working)', 'ifthenpay-pay-button' ); ?>
				</label>
			</details>
			<details class="iftp-btn-details">
				<summary><?php esc_html_e( 'For developers: signed links', 'ifthenpay-pay-button' ); ?></summary>
				<p class="iftp-btn-field__help"><?php esc_html_e( 'A signed link locks its amount and reference, so nobody can edit them in the address bar. Build one in PHP:', 'ifthenpay-pay-button' ); ?></p>
				<pre class="iftp-btn-code"><code><?php echo esc_html( "iftp_btn_payment_url( {$button->id}, array(\n\t'amount'    => 49.90,\n\t'reference' => 'ORDER-1042',\n\t'email'     => 'ana@example.com',\n\t'expires'   => time() + DAY_IN_SECONDS,\n) );" ); ?></code></pre>
			</details>
		<?php endif; ?>
		<?php
		self::close_card();
	}

	/**
	 * The preview: the demo page in a frame. The button sits on a made-up site, and clicking it opens the checkout, so
	 * both can be tried right here. editor.js posts the form to the frame, so it always shows what's being edited.
	 *
	 * @param int $id The saved button's ID, or 0 when it isn't saved yet.
	 */
	private function render_preview( int $id ): void {
		?>
		<section class="iftp-btn-preview iftp-btn-demoframe" aria-labelledby="iftp-btn-preview-title" data-iftp-demo data-url="<?php echo esc_url( DemoPage::url( $id ) ); ?>">
			<div class="iftp-btn-preview__head">
				<h2 class="iftp-btn-preview__title" id="iftp-btn-preview-title"><?php esc_html_e( 'Preview', 'ifthenpay-pay-button' ); ?></h2>
				<button type="button" class="iftp-btn-btn iftp-btn-btn--secondary iftp-btn-btn--icon" data-iftp-demo-open aria-label="<?php esc_attr_e( 'Open the preview in a new tab', 'ifthenpay-pay-button' ); ?>" title="<?php esc_attr_e( 'Open in a new tab', 'ifthenpay-pay-button' ); ?>"><?php echo ButtonsPage::icon( 'external' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?></button>
			</div>
			<p class="iftp-btn-preview__note"><?php esc_html_e( 'Click the button to try the checkout too. A payment made here is a test, marked TEST- in your entries.', 'ifthenpay-pay-button' ); ?></p>
			<div class="iftp-btn-demoframe__fit">
				<iframe class="iftp-btn-demoframe__frame" name="iftp-btn-demo-frame" title="<?php esc_attr_e( 'Demo page with the pay button', 'ifthenpay-pay-button' ); ?>" data-iftp-demo-frame></iframe>
			</div>
		</section>
		<?php
	}

	/**
	 * Every way to place a saved button.
	 *
	 * @param Button $button The button.
	 */
	private function render_share( Button $button ): void {
		?>
		<section class="iftp-btn-placeit" aria-labelledby="iftp-btn-placeit-title">
			<h2 class="iftp-btn-preview__title" id="iftp-btn-placeit-title"><?php esc_html_e( 'Place it', 'ifthenpay-pay-button' ); ?></h2>
			<?php ButtonsPage::print_copy_field( __( 'Shortcode', 'ifthenpay-pay-button' ), sprintf( '[%1$s id="%2$d"]', Shortcode::TAG, $button->id ), 'iftp-btn-placeit-sc' ); ?>
			<?php ButtonsPage::print_copy_field( __( 'Pay link', 'ifthenpay-pay-button' ), $this->links->url( $button ), 'iftp-btn-placeit-link' ); ?>
			<p class="iftp-btn-placeit__qr">
				<button type="button" class="iftp-btn-btn iftp-btn-btn--secondary" data-iftp-qr="<?php echo esc_attr( $this->links->url( $button ) ); ?>" data-iftp-qr-name="<?php echo esc_attr( $button->title ); ?>"><?php echo ButtonsPage::icon( 'qr' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed SVG. ?> <?php esc_html_e( 'QR code for the pay link', 'ifthenpay-pay-button' ); ?></button>
			</p>
			<p class="iftp-btn-field__help"><?php esc_html_e( 'In the block editor, add the "ifthenpay Pay Button" block and pick this button.', 'ifthenpay-pay-button' ); ?></p>
		</section>
		<?php
	}
}
