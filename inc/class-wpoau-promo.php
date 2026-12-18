<?php
/**
 * Seasonal campaign banner shared by Free and Pro.
 *
 * @package Online_Active_Users
 */

defined( 'ABSPATH' ) || exit;

/** Displays and manages the seasonal campaign. */
final class WPOAU_Promo {
	const META   = 'wpoau_promo_dismissed';
	const ACTION = 'wpoau_promo_dismiss';

	/** Register campaign hooks. */
	public static function init(): void {
		add_action( 'admin_notices', array( __CLASS__, 'render' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'render' ) );
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'dismiss' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/** Enqueue banner assets. */
	public static function assets(): void {
		wp_enqueue_style( 'wpoau-admin-hub', plugin_dir_url( WPOAU_PLUGIN_FILE ) . 'assets/css/admin-hub.css', array(), WPOAU_VERSION );
		wp_enqueue_script( 'wpoau-promo', plugin_dir_url( WPOAU_PLUGIN_FILE ) . 'assets/js/promo.js', array(), WPOAU_VERSION, true );
	}

	/**
	 * Validate campaign CTA URLs.
	 *
	 * @param string $url Campaign URL.
	 */
	public static function valid_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		return is_array( $parts )
			&& 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) )
			&& 'webizito.com' === strtolower( (string) ( $parts['host'] ?? '' ) )
			&& 0 === strpos( (string) ( $parts['path'] ?? '' ), '/' )
			&& ! isset( $parts['user'] )
			&& ! isset( $parts['pass'] )
			&& ! isset( $parts['port'] );
	}

	/**
	 * Build a dismissal key unique to the campaign revision.
	 *
	 * @param array $campaign Campaign data.
	 */
	public static function key( array $campaign ): string {
		return sanitize_key( $campaign['id'] ?? 'global-seasonal' ) . '@' . max( 1, (int) ( $campaign['revision'] ?? 1 ) );
	}

	/**
	 * Determine whether a campaign is in its schedule.
	 *
	 * @param array                  $campaign Campaign data.
	 * @param DateTimeImmutable|null $now Test clock.
	 */
	public static function active( array $campaign, ?DateTimeImmutable $now = null ): bool {
		$now      = $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$timezone = $campaign['timezone'] ?? 'UTC';
		foreach ( array( 'starts_at', 'expires_at' ) as $field ) {
			$value = $campaign[ $field ] ?? '';
			if ( '' === $value ) {
				continue;
			}
			$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $value, new DateTimeZone( $timezone ) );
			if ( ! $date || ( 'starts_at' === $field && $now < $date ) || ( 'expires_at' === $field && $now > $date ) ) {
				return false;
			}
		}
		return true;
	}

	/** Return the current user's dismissed revision keys. */
	public static function dismissed(): array {
		$value = get_user_meta( get_current_user_id(), self::META, true );
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}

	/** Return the visible campaign, if any. */
	public static function card(): ?array {
		if ( ! current_user_can( 'manage_options' ) ) {
			return null;
		}
		$feed     = WPOAU_Offer_Feed::current();
		$campaign = is_array( $feed ) && ! empty( $feed['enabled'] ) ? ( $feed['campaigns'][0] ?? null ) : null;
		if ( ! is_array( $campaign ) || ! self::active( $campaign ) || in_array( self::key( $campaign ), self::dismissed(), true ) ) {
			return null;
		}
		return $campaign;
	}

	/**
	 * Return the active plugin-list promotion without applying user dismissal.
	 *
	 * @return array{url:string,label:string}|null
	 */
	public static function plugin_offer(): ?array {
		$feed     = WPOAU_Offer_Feed::current();
		$campaign = is_array( $feed ) && ! empty( $feed['enabled'] ) ? ( $feed['campaigns'][0] ?? null ) : null;
		if ( ! is_array( $campaign ) || ! self::active( $campaign ) ) {
			return null;
		}
		$labels = array(
			'black-friday' => __( 'Black Friday Sale!', 'online-active-users' ),
			'cyber-monday' => __( 'Cyber Monday Sale!', 'online-active-users' ),
			'christmas'    => __( 'Merry Christmas Deal', 'online-active-users' ),
			'new-year'     => __( 'New Year Deal', 'online-active-users' ),
		);
		$url    = $campaign['coupon_code'] ? add_query_arg( 'wpoau_coupon', $campaign['coupon_code'], $campaign['cta_url'] ) : $campaign['cta_url'];
		return array(
			'url'   => $url,
			'label' => $labels[ $campaign['theme'] ] ?? trim( $campaign['cta_text'] ),
		);
	}

	/** Store a dismissed campaign revision. */
	public static function dismiss(): void {
		check_admin_referer( self::ACTION );
		if ( current_user_can( 'manage_options' ) ) {
			$key = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
			if ( 1 === preg_match( '/^[a-z0-9_-]{1,60}@\d{1,6}$/D', $key ) ) {
				$keys = array_unique( array_merge( self::dismissed(), array( $key ) ) );
				update_user_meta( get_current_user_id(), self::META, array_slice( $keys, -50 ) );
			}
		}
		$referer = wp_get_referer();
		wp_safe_redirect( $referer ? $referer : admin_url() );
		exit;
	}

	/** Render the banner. */
	public static function render(): void {
		$campaign = self::card();
		if ( ! $campaign ) {
			return;
		}
		$coupon  = $campaign['coupon_code'];
		$cta_url = $coupon ? add_query_arg( 'wpoau_coupon', $coupon, $campaign['cta_url'] ) : $campaign['cta_url'];
		$labels  = array(
			'black-friday' => __( 'Black Friday special', 'online-active-users' ),
			'cyber-monday' => __( 'Cyber Monday special', 'online-active-users' ),
			'christmas'    => __( 'Season of savings', 'online-active-users' ),
			'new-year'     => __( 'New year offer', 'online-active-users' ),
			'custom'       => __( 'Limited-time offer', 'online-active-users' ),
		);
		$theme   = $campaign['theme'];
		?>
		<section class="wpoau-campaign wpoau-campaign--<?php echo esc_attr( $theme ); ?>">
			<div class="wpoau-campaign__content">
				<div class="wpoau-campaign__message">
					<span class="wpoau-campaign__eyebrow"><?php echo esc_html( $labels[ $theme ] ?? $labels['custom'] ); ?></span>
					<h2><?php echo esc_html( $campaign['headline'] ); ?></h2>
					<?php
					if ( '' !== $campaign['description'] ) :
						?>
						<p><?php echo esc_html( $campaign['description'] ); ?></p><?php endif; ?>
				</div>
			</div>
			<div class="wpoau-campaign__actions">
				<?php if ( $coupon ) : ?>
					<div class="wpoau-campaign__coupon">
						<span><?php esc_html_e( 'Use code', 'online-active-users' ); ?></span>
						<code><?php echo esc_html( $coupon ); ?></code>
						<button class="wpoau-campaign__copy-button" type="button" data-coupon="<?php echo esc_attr( $coupon ); ?>" data-copy-label="<?php esc_attr_e( 'Copy', 'online-active-users' ); ?>" data-copied-label="<?php esc_attr_e( 'Copied!', 'online-active-users' ); ?>"><?php esc_html_e( 'Copy', 'online-active-users' ); ?></button>
					</div>
				<?php endif; ?>
				<a class="wpoau-campaign__cta" href="<?php echo esc_url( $cta_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $campaign['cta_text'] ); ?> <span aria-hidden="true">&rarr;</span></a>
			</div>
			<form class="wpoau-campaign__dismiss" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<input type="hidden" name="key" value="<?php echo esc_attr( self::key( $campaign ) ); ?>">
				<button type="submit" aria-label="<?php esc_attr_e( 'Dismiss promotion', 'online-active-users' ); ?>">&times;</button>
			</form>
		</section>
		<?php
	}
}

WPOAU_Promo::init();
