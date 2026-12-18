<?php
/**
 * Background promotional campaign feed.
 *
 * @package Online_Active_Users
 */

defined( 'ABSPATH' ) || exit;

/**
 * Fetches and validates the global promotional campaign.
 */
final class WPOAU_Offer_Feed {
	const CACHE     = 'wpoau_offer_feed_cache';
	const LOCK      = 'wpoau_offer_feed_lock';
	const HOOK      = 'wpoau_offer_feed_refresh';
	const URL       = 'https://webizito.com/wp-json/wpoau-campaigns/v1/offers';
	const MAX_BYTES = 65536;
	const MAX_AGE   = 300;

	/** Register refresh hooks. */
	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'schedule' ), 10, 0 );
		add_action( self::HOOK, array( __CLASS__, 'refresh' ) );
		register_deactivation_hook( WPOAU_PLUGIN_FILE, array( __CLASS__, 'deactivate' ) );
	}

	/**
	 * Schedule a background refresh.
	 *
	 * @param int $delay Seconds before the refresh runs.
	 */
	public static function schedule( int $delay = 30 ): void {
		if ( class_exists( 'WPOAU\Server\Offer_Campaigns' ) || wp_next_scheduled( self::HOOK ) ) {
			return;
		}
		if ( ! wp_schedule_single_event( time() + $delay, self::HOOK ) ) {
			error_log( 'WPOAU: Could not schedule promo campaign refresh.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}

	/** Clear pending refresh work. */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::HOOK );
		delete_option( self::LOCK );
	}

	/**
	 * Validate an untrusted feed response.
	 *
	 * @param mixed $data Decoded response.
	 * @return array|false
	 */
	public static function validate( $data ) {
		if ( ! is_array( $data ) || 2 !== ( $data['version'] ?? 0 ) || ! is_bool( $data['enabled'] ?? null ) || ! is_array( $data['campaigns'] ?? null ) || count( $data['campaigns'] ) > 1 ) {
			return false;
		}
		if ( ! $data['enabled'] ) {
			return empty( $data['campaigns'] ) ? array(
				'version'   => 2,
				'enabled'   => false,
				'campaigns' => array(),
			) : false;
		}
		$campaign = $data['campaigns'][0] ?? null;
		$url      = is_array( $campaign ) ? ( $campaign['cta_url'] ?? '' ) : '';
		if (
			! is_array( $campaign )
			|| ! is_string( $campaign['id'] ?? null ) || ! preg_match( '/^[a-z0-9_-]{1,60}$/D', $campaign['id'] )
			|| ! is_int( $campaign['revision'] ?? null ) || $campaign['revision'] < 1 || $campaign['revision'] > 999999
			|| ! is_string( $campaign['theme'] ?? null ) || ! in_array( $campaign['theme'], array( 'black-friday', 'cyber-monday', 'christmas', 'new-year', 'custom' ), true )
			|| ! is_string( $campaign['headline'] ?? null ) || '' === trim( $campaign['headline'] ) || strlen( $campaign['headline'] ) > 100 || sanitize_text_field( $campaign['headline'] ) !== $campaign['headline']
			|| ! is_string( $campaign['description'] ?? '' ) || strlen( $campaign['description'] ) > 180 || sanitize_text_field( $campaign['description'] ) !== $campaign['description']
			|| ! is_int( $campaign['discount_percent'] ?? null ) || $campaign['discount_percent'] < 0 || $campaign['discount_percent'] > 100
			|| ! is_string( $campaign['coupon_code'] ?? null ) || ( '' !== $campaign['coupon_code'] && ! preg_match( '/^[A-Z0-9_-]{1,32}$/D', $campaign['coupon_code'] ) )
			|| ! is_string( $campaign['cta_text'] ?? null ) || '' === trim( $campaign['cta_text'] ) || strlen( $campaign['cta_text'] ) > 40 || sanitize_text_field( $campaign['cta_text'] ) !== $campaign['cta_text']
			|| ! is_string( $campaign['starts_at'] ?? '' ) || strlen( $campaign['starts_at'] ) > 16
			|| ! is_string( $campaign['expires_at'] ?? '' ) || strlen( $campaign['expires_at'] ) > 16
			|| ! is_string( $campaign['timezone'] ?? '' ) || ! in_array( $campaign['timezone'], timezone_identifiers_list(), true )
			|| ! is_string( $url ) || ! WPOAU_Promo::valid_url( $url )
		) {
			return false;
		}
		return array(
			'version'   => 2,
			'enabled'   => true,
			'campaigns' => array( $campaign ),
		);
	}

	/** Refresh the campaign cache. */
	public static function refresh(): void {
		if ( class_exists( 'WPOAU\Server\Offer_Campaigns' ) ) {
			return;
		}
		$lock = (int) get_option( self::LOCK, 0 );
		if ( $lock && $lock < time() - 300 ) {
			delete_option( self::LOCK );
		}
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			self::schedule( 300 );
			return;
		}
		try {
			$response = wp_safe_remote_get(
				self::URL,
				array(
					'timeout'             => 4,
					'redirection'         => 0,
					'limit_response_size' => self::MAX_BYTES + 1,
					'reject_unsafe_urls'  => true,
					'sslverify'           => true,
					'user-agent'          => 'WPOAU-Promo-Campaign/3.0',
					'headers'             => array(
						'Accept'        => 'application/json',
						'Cache-Control' => 'no-cache',
					),
					'cookies'             => array(),
				)
			);
			$success  = ! is_wp_error( $response )
				&& 200 === (int) wp_remote_retrieve_response_code( $response )
				&& false !== stripos( (string) wp_remote_retrieve_header( $response, 'content-type' ), 'application/json' );
			$body     = $success ? wp_remote_retrieve_body( $response ) : '';
			$payload  = strlen( $body ) <= self::MAX_BYTES ? self::validate( json_decode( $body, true ) ) : false;
			if ( false !== $payload ) {
				update_option(
					self::CACHE,
					array(
						'fetched' => time(),
						'payload' => $payload,
					),
					false
				);
			}
		} finally {
			delete_option( self::LOCK );
			self::schedule( self::MAX_AGE );
		}
	}

	/** Return the validated current campaign. */
	public static function current(): ?array {
		$payload = null;
		if ( class_exists( 'WPOAU\Server\Offer_Campaigns' ) ) {
			$payload = \WPOAU\Server\Offer_Campaigns::feed_for_client();
		} else {
			$cache = get_option( self::CACHE, array() );
			if ( is_array( $cache ) && is_int( $cache['fetched'] ?? null ) && $cache['fetched'] >= time() - self::MAX_AGE ) {
				$payload = $cache['payload'] ?? null;
			}
		}
		$validated = self::validate( $payload );
		return false === $validated ? null : $validated;
	}
}

WPOAU_Offer_Feed::init();
