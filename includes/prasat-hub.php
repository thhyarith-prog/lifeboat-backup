<?php
/**
 * Prasat Digital hub: one "Prasat Digital" admin menu for every Prasat Digital plugin, with an
 * overview page. Every plugin ships this same file; the newest copy defines the class and the
 * others register with it, so the menu appears once however many are installed.
 *
 * Keep this file identical in every Prasat Digital plugin.
 *
 * @package Prasat_Hub
 * @version 1.2.0
 */

defined( 'ABSPATH' ) || exit;

/*
 * The newest copy on the site wins, whichever plugin WordPress happens to load first. (Copies older
 * than 1.1.0 can't do this, so a fix here still needs every Prasat Digital plugin to be updated.)
 */
if ( ! class_exists( 'Prasat_Hub', false ) && ! defined( 'PRASAT_HUB_PICKED' ) ) {
	define( 'PRASAT_HUB_PICKED', true );
	$prasat_pick = array( '1.1.0', '' );
	foreach ( array_merge( (array) get_option( 'active_plugins', array() ), is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array() ) as $prasat_copy ) {
		if ( ! preg_match( '~^(bastion-security|lifeboat-backup|slipstream|compass|featherweight)/~', (string) $prasat_copy, $prasat_m ) ) {
			continue;
		}
		$prasat_copy = WP_PLUGIN_DIR . '/' . $prasat_m[1] . '/includes/prasat-hub.php';
		$prasat_head = is_readable( $prasat_copy ) ? (string) file_get_contents( $prasat_copy, false, null, 0, 1600 ) : '';
		if ( preg_match( '/@version (\d[\d.]*)/', $prasat_head, $prasat_m ) && version_compare( $prasat_m[1], $prasat_pick[0], '>' ) ) {
			$prasat_pick = array( $prasat_m[1], $prasat_copy );
		}
	}
	if ( $prasat_pick[1] ) {
		require_once $prasat_pick[1];
	}
	unset( $prasat_pick, $prasat_copy, $prasat_head, $prasat_m );
}

if ( ! class_exists( 'Prasat_Hub', false ) ) {

	final class Prasat_Hub {

		const SLUG    = 'prasat-digital';
		const VERSION = '1.2.0';
		const CAP     = 'manage_options';
		const SITE    = 'https://www.prasatdigital.com';
		const PLUGINS = 'https://www.prasatdigital.com/plugins';
		const FOUNDER = 'Thyyarith';
		const MOTTO   = 'Every website deserves to stand strong, load fast and stay safe.';

		/** @var array id => [ 'assets' => URL of that plugin's assets/ folder ] */
		private static $registered = array();

		/** A plugin announces itself; the first call wires up the menu. */
		public static function register( $id, array $args ) {
			self::$registered[ $id ] = $args;
			if ( ! has_action( 'admin_menu', array( __CLASS__, 'menu' ) ) ) {
				add_action( 'admin_menu', array( __CLASS__, 'menu' ), 9 );
				add_action( 'admin_menu', array( __CLASS__, 'tidy' ), 999 );
				add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
				add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );
				add_action( 'admin_head', array( __CLASS__, 'menu_icon_style' ) );
				add_filter( 'admin_footer_text', array( __CLASS__, 'footer_credit' ), 20 );
				add_action( 'wp_ajax_prasat_site_check', array( __CLASS__, 'ajax_check' ) );
				add_action( 'wp_ajax_prasat_ai_optimize', array( __CLASS__, 'ajax_ai_optimize' ) );
				add_action( 'wp_ajax_prasat_ai_key', array( __CLASS__, 'ajax_ai_key' ) );
				add_action( 'wp_ajax_prasat_ai_fix', array( __CLASS__, 'ajax_ai_fix' ) );
			}
		}

		/* ======================================================== site check */

		const CHECK_OPTION = 'prasat_site_check';
		const WEIGHTS      = array( 'critical' => 20, 'high' => 10, 'medium' => 5, 'low' => 2 );

		/**
		 * One finding in the common format every plugin's health() returns:
		 * { id, status pass|warn|fail|info, severity critical|high|medium|low, title, detail, fix_url, fix_label, bad_title }.
		 * title says what is right ("The site is backed up"); bad_title replaces it when it isn't.
		 */
		public static function item( $id, $status, $severity, $title, $detail = '', $fix_url = '', $fix_label = '', $bad_title = '' ) {
			return compact( 'id', 'status', 'severity', 'title', 'detail', 'fix_url', 'fix_label', 'bad_title' );
		}

		private static function normalize( $raw, $plugin ) {
			if ( ! is_array( $raw ) || empty( $raw['id'] ) || empty( $raw['title'] ) ) {
				return null;
			}
			$status   = isset( $raw['status'] ) && in_array( $raw['status'], array( 'pass', 'warn', 'fail', 'info' ), true ) ? $raw['status'] : 'warn';
			$severity = isset( $raw['severity'] ) && isset( self::WEIGHTS[ $raw['severity'] ] ) ? $raw['severity'] : 'low';
			$url      = isset( $raw['fix_url'] ) ? esc_url_raw( (string) $raw['fix_url'] ) : '';
			if ( $url && 0 !== strpos( $url, admin_url() ) && 0 !== strpos( $url, 'https://' ) ) {
				$url = '';
			}
			return array(
				'plugin'    => $plugin,
				'id'        => sanitize_key( $raw['id'] ),
				'status'    => $status,
				'severity'  => $severity,
				'title'     => wp_strip_all_tags( (string) ( ! empty( $raw['bad_title'] ) && in_array( $status, array( 'fail', 'warn' ), true ) ? $raw['bad_title'] : $raw['title'] ) ),
				'detail'    => isset( $raw['detail'] ) ? wp_strip_all_tags( (string) $raw['detail'] ) : '',
				'fix_url'   => $url,
				'fix_label' => ! empty( $raw['fix_label'] ) ? wp_strip_all_tags( (string) $raw['fix_label'] ) : __( 'Fix', 'default' ),
			);
		}

		/** WordPress-level checks the hub runs itself; a plugin's item with the same id wins. */
		private static function core_checks() {
			require_once ABSPATH . 'wp-admin/includes/update.php';
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$out  = array();
			$core = get_core_updates();
			$cu   = is_array( $core ) && isset( $core[0]->response ) && 'upgrade' === $core[0]->response;
			$out[] = self::item( 'core_update', $cu ? 'fail' : 'pass', 'high', 'WordPress is up to date', $cu ? sprintf( 'Version %s is available.', $core[0]->current ) : 'You run the latest WordPress.', admin_url( 'update-core.php' ), 'Update', 'WordPress needs an update' );
			$pu   = get_site_transient( 'update_plugins' );
			$np   = isset( $pu->response ) ? count( (array) $pu->response ) : 0;
			$out[] = self::item( 'plugin_updates', $np ? 'fail' : 'pass', 'high', 'Plugins are up to date', $np ? sprintf( 1 === $np ? '%d plugin has an update waiting. Outdated plugins are the most common way sites get hacked.' : '%d plugins have updates waiting. Outdated plugins are the most common way sites get hacked.', $np ) : 'All plugins are current.', admin_url( 'update-core.php' ), 'Update', 'Plugins need updates' );
			$tu   = get_site_transient( 'update_themes' );
			$nt   = isset( $tu->response ) ? count( (array) $tu->response ) : 0;
			$out[] = self::item( 'theme_updates', $nt ? 'warn' : 'pass', 'low', 'Themes are up to date', $nt ? sprintf( 1 === $nt ? '%d theme has an update waiting.' : '%d themes have updates waiting.', $nt ) : 'All themes are current.', admin_url( 'update-core.php' ), 'Update', 'Themes need updates' );
			// The last day each PHP version gets security fixes (php.net/supported-versions).
			$ends = array( '8.2' => '2026-12-31', '8.3' => '2027-12-31', '8.4' => '2028-12-31', '8.5' => '2029-12-31' );
			$v    = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
			$php  = isset( $ends[ $v ] ) ? time() < strtotime( $ends[ $v ] . ' 23:59:59 UTC' ) : version_compare( $v, '8.2', '>' );
			$out[] = self::item( 'php', $php ? 'pass' : 'warn', 'medium', 'Supported PHP version', $php ? sprintf( 'PHP %s still gets security fixes.', PHP_VERSION ) : sprintf( 'PHP %s no longer gets security fixes. Ask your host for a newer version.', PHP_VERSION ), '', '', 'PHP is out of date' );
			$https = 0 === strpos( home_url(), 'https://' );
			$out[] = self::item( 'https', $https ? 'pass' : 'fail', 'high', 'Site uses HTTPS', $https ? 'Visitors connect securely.' : 'Without HTTPS, browsers mark the site "Not secure" and passwords travel unencrypted.', admin_url( 'options-general.php' ), '', 'The site does not use HTTPS' );
			$debug = defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY );
			$out[] = self::item( 'debug_display', $debug ? 'fail' : 'pass', 'medium', 'Errors are hidden from visitors', $debug ? 'WP_DEBUG shows PHP errors on the pages, which reveals file paths to attackers. Turn it off in wp-config.php.' : 'PHP errors are not shown on the site.', '', '', 'Errors are shown to visitors' );
			$admin = get_user_by( 'login', 'admin' );
			$out[] = self::item( 'admin_username', $admin ? 'warn' : 'pass', 'medium', 'No user called "admin"', $admin ? '"admin" is the first username bots try. Create a new administrator with another name and delete this one.' : 'Good: bots have to guess the username too.', admin_url( 'users.php' ), '', 'There is a user called "admin"' );
			$public = (bool) get_option( 'blog_public' );
			$out[] = self::item( 'blog_public', $public ? 'pass' : 'fail', 'critical', 'Search engines may show the site', $public ? 'Google and others can list your pages.' : '"Discourage search engines" is ticked, so the site is hidden from Google.', admin_url( 'options-reading.php' ), '', 'The site is hidden from search engines' );
			$inactive = 0;
			foreach ( array_keys( get_plugins() ) as $file ) {
				$inactive += is_plugin_active( $file ) ? 0 : 1;
			}
			$out[] = self::item( 'inactive_plugins', $inactive ? 'warn' : 'pass', 'low', 'No unused plugins left installed', $inactive ? sprintf( 1 === $inactive ? '%d plugin is installed but switched off. Delete it if you don\'t need it: its code can still be attacked.' : '%d plugins are installed but switched off. Delete the ones you don\'t need: their code can still be attacked.', $inactive ) : 'Every installed plugin is in use.', admin_url( 'plugins.php?plugin_status=inactive' ), 'Review', 'Unused plugins are installed' );
			$waiting = (int) wp_count_comments()->moderated;
			$out[] = self::item( 'comment_backlog', $waiting > 500 ? 'fail' : ( $waiting > 20 ? 'warn' : 'pass' ), $waiting > 500 ? 'high' : 'medium', 'Comments are kept under control', $waiting > 20 ? sprintf( '%s comments are waiting for approval, most likely spam.', number_format_i18n( $waiting ) ) : 'No pile of waiting comments.', admin_url( 'edit-comments.php?comment_status=moderated' ), 'Review', 'Comments are piling up' );
			$backup = false;
			foreach ( array( 'updraftplus/updraftplus.php', 'backwpup/backwpup.php', 'duplicator/duplicator.php', 'all-in-one-wp-migration/all-in-one-wp-migration.php', 'jetpack/jetpack.php', 'lifeboat-backup/lifeboat-backup.php' ) as $b ) {
				$backup = $backup || is_plugin_active( $b );
			}
			$out[] = self::item( 'backup_plugin', $backup ? 'pass' : 'fail', 'critical', 'The site is backed up', $backup ? 'A backup plugin is active.' : 'No backup plugin is active. If the site breaks or gets hacked there is nothing to restore.', self::plugin_url( 'lifeboat' ), 'Get Lifeboat', 'The site is not backed up' );
			$late  = self::cron_late();
			$out[] = self::item( 'cron_late', $late ? 'fail' : 'pass', 'high', 'Background tasks run on time', $late ? sprintf( 'Nothing has run for %s, so automatic backups, scans and clean-ups wait. %sAsk your host for a cron job that opens %s every 15 minutes, or look for a plugin or firewall rule that blocks it.', human_time_diff( time() - $late ), defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'WordPress\'s own timer is switched off in wp-config.php (DISABLE_WP_CRON). ' : '', site_url( 'wp-cron.php?doing_wp_cron' ) ) : 'Automatic backups, scans and clean-ups start when they should.', '', '', 'Background tasks have stopped' );
			return $out;
		}

		/**
		 * Seconds the family's scheduled work is late, or 0. WordPress runs its schedule when somebody
		 * visits, so on a quiet site being late is normal. It counts when a task still waits 15 minutes
		 * after a visit that should have started it, or after a whole day.
		 */
		public static function cron_late() {
			$first = 0;
			foreach ( (array) _get_cron_array() as $at => $hooks ) {
				if ( $at > time() - HOUR_IN_SECONDS ) {
					break;
				}
				if ( is_array( $hooks ) && preg_grep( '/^(bastion|lifeboat|slipstream|compass|featherweight)_/', array_keys( $hooks ) ) ) {
					$first = (int) $at;
					break;
				}
			}
			if ( ! $first ) {
				return 0;
			}
			$late = time() - $first;
			if ( $late > DAY_IN_SECONDS ) {
				return $late;
			}
			$seen = get_option( 'prasat_late' );
			if ( ! is_array( $seen ) || ! isset( $seen['due'], $seen['seen'] ) || $seen['due'] !== $first ) {
				update_option( 'prasat_late', array( 'due' => $first, 'seen' => time() ), false );
				return 0;
			}
			return time() - $seen['seen'] > 15 * MINUTE_IN_SECONDS ? $late : 0;
		}

		private static function more_time( $seconds ) {
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( $seconds ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			}
		}

		/** Ask every installed Prasat plugin for its findings, add WordPress checks, score it, keep it. */
		public static function run_check() {
			self::more_time( 180 );
			$pu = get_site_transient( 'update_plugins' );
			if ( ! $pu || ! isset( $pu->last_checked ) || $pu->last_checked < time() - HOUR_IN_SECONDS ) {
				// WordPress asks at most every 12 hours; "Check my website" should not call old news current.
				foreach ( array( 'update_plugins', 'update_themes' ) as $t ) {
					$old = get_site_transient( $t );
					if ( is_object( $old ) && isset( $old->last_checked ) ) {
						$old->last_checked = 0;
						set_site_transient( $t, $old );
					}
				}
				wp_version_check( array(), true );
				wp_update_plugins();
				wp_update_themes();
			}
			$items = array();
			$seen  = array();
			foreach ( array_keys( self::catalog() ) as $id ) {
				if ( empty( self::$registered[ $id ]['health'] ) || ! is_callable( self::$registered[ $id ]['health'] ) ) {
					continue;
				}
				try {
					$found = (array) call_user_func( self::$registered[ $id ]['health'] );
				} catch ( Throwable $e ) {
					$found = array( self::item( 'check_failed', 'warn', 'low', sprintf( 'Couldn\'t check %s', self::catalog()[ $id ]['name'] ), $e->getMessage() ) );
				}
				foreach ( $found as $raw ) {
					$it = self::normalize( $raw, $id );
					if ( $it && ! isset( $seen[ $it['id'] ] ) ) {
						$seen[ $it['id'] ] = true;
						$items[]           = $it;
					}
				}
			}
			foreach ( self::core_checks() as $raw ) {
				$it = self::normalize( $raw, 'wordpress' );
				if ( $it && ! isset( $seen[ $it['id'] ] ) ) {
					$seen[ $it['id'] ] = true;
					$items[]           = $it;
				}
			}
			$items  = apply_filters( 'prasat_site_check_items', $items );
			$fixers = self::fixers();
			foreach ( $items as $i => $it ) {
				$items[ $i ]['auto'] = in_array( $it['status'], array( 'fail', 'warn' ), true ) && isset( $fixers[ $it['id'] ] ); // Smart AI Optimize can try this one.
			}
			$score = self::score( $items );
			$order = array( 'fail' => 0, 'warn' => 1, 'info' => 2, 'pass' => 3 );
			$sev   = array( 'critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3 );
			usort(
				$items,
				function ( $a, $b ) use ( $order, $sev ) {
					return $order[ $a['status'] ] <=> $order[ $b['status'] ] ?: $sev[ $a['severity'] ] <=> $sev[ $b['severity'] ];
				}
			);
			$result = array(
				'time'    => time(),
				'score'   => $score,
				'grade'   => $score >= 90 ? 'A' : ( $score >= 75 ? 'B' : ( $score >= 60 ? 'C' : ( $score >= 40 ? 'D' : 'F' ) ) ),
				'items'   => $items,
				'missing' => self::missing_products(),
			);
			// "Job 2 of 4": the urgent jobs since the last time none was left, so finished ones still count.
			$urgent = array();
			foreach ( $items as $it ) {
				if ( in_array( $it['status'], array( 'fail', 'warn' ), true ) && in_array( $it['severity'], array( 'critical', 'high' ), true ) ) {
					$urgent[] = $it['id'];
				}
			}
			$before           = get_option( self::CHECK_OPTION );
			$round            = is_array( $before ) && ! empty( $before['round'] ) && ! empty( $before['urgent'] ) ? array_intersect( (array) $before['round'], array_column( $items, 'id' ) ) : array();
			$result['urgent'] = $urgent;
			$result['round']  = array_values( array_unique( array_merge( $round, $urgent ) ) );
			update_option( self::CHECK_OPTION, $result, false );
			do_action( 'prasat_site_check_done', $result );
			return $result;
		}

		/**
		 * 0–100: each finding weighs by severity; a warning earns half. A failing critical item caps
		 * the score at 49, a failing high item at 79, so a serious problem is never hidden by many
		 * small passes.
		 */
		public static function score( array $items ) {
			$total = 0;
			$got   = 0;
			$cap   = 100;
			foreach ( $items as $it ) {
				if ( 'info' === $it['status'] ) {
					continue;
				}
				$w      = self::WEIGHTS[ $it['severity'] ];
				$total += $w;
				$got   += 'pass' === $it['status'] ? $w : ( 'warn' === $it['status'] ? $w / 2 : 0 );
				if ( 'fail' === $it['status'] ) {
					$cap = min( $cap, 'critical' === $it['severity'] ? 49 : ( 'high' === $it['severity'] ? 79 : 100 ) );
				}
			}
			return $total ? (int) min( $cap, round( 100 * $got / $total ) ) : 100;
		}

		/** Prasat plugins that would cover areas this site doesn't have yet. */
		private static function missing_products() {
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$out = array();
			foreach ( self::catalog() as $id => $p ) {
				if ( ! is_plugin_active( $p['file'] ) ) {
					$out[] = array( 'id' => $id, 'name' => $p['name'], 'desc' => $p['desc'], 'url' => self::plugin_url( $id ) );
				}
			}
			return $out;
		}

		public static function ajax_check() {
			check_ajax_referer( 'prasat_site_check', 'nonce' );
			if ( ! current_user_can( self::CAP ) ) {
				wp_send_json_error( null, 403 );
			}
			wp_send_json_success( self::run_check() );
		}

		/**
		 * What a premium AI summary may see: scores and findings, never URLs, names, emails or IPs.
		 * The premium add-on (Prasat relay) hooks prasat_site_check_ai; nothing here calls it.
		 */
		public static function ai_payload( array $result ) {
			global $wp_version;
			return array(
				'score'   => $result['score'],
				'grade'   => $result['grade'],
				'wp'      => $wp_version,
				'php'     => PHP_VERSION,
				'locale'  => get_locale(),
				'items'   => array_map(
					function ( $i ) {
						return array_intersect_key( $i, array_flip( array( 'plugin', 'id', 'status', 'severity', 'title' ) ) );
					},
					$result['items']
				),
			);
		}

		/* ================================================= Smart AI Optimize */

		const AI_KEY_OPTION  = 'prasat_premium_key';
		const AI_PLAN_OPTION = 'prasat_ai_plan';
		const AI_RELAY       = 'https://prasat-ai-relay.riththon.workers.dev';

		/** Relay address; a site can point elsewhere with define( 'PRASAT_AI_RELAY', '...' ) for testing. */
		private static function ai_relay() {
			return untrailingslashit( defined( 'PRASAT_AI_RELAY' ) ? PRASAT_AI_RELAY : self::AI_RELAY );
		}

		/** True when this site has a Premium key (Smart AI features are switched on). */
		public static function has_premium() {
			return '' !== (string) get_option( self::AI_KEY_OPTION, '' );
		}

		/**
		 * Sends JSON to the Prasat AI relay with the site's Premium key, for any Prasat plugin.
		 *
		 * @return array|WP_Error The decoded answer, or an error whose code is the relay's
		 *                        (no_key, invalid_premium_key, busy, unreachable, ai_unavailable…).
		 */
		public static function ai_request( $path, array $body, $timeout = 60 ) {
			$key = (string) get_option( self::AI_KEY_OPTION, '' );
			if ( '' === $key ) {
				return new WP_Error( 'no_key', 'Add your Premium key on the Prasat Digital dashboard first.' );
			}
			$res = wp_remote_post(
				self::ai_relay() . '/' . ltrim( $path, '/' ),
				array(
					'timeout' => $timeout,
					'headers' => array(
						'Authorization' => 'Bearer ' . $key,
						'Content-Type'  => 'application/json',
					),
					'body'    => wp_json_encode( $body ),
				)
			);
			if ( is_wp_error( $res ) ) {
				return new WP_Error( 'unreachable', 'Could not reach Smart AI. Please try again shortly.' );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$data = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( 200 === $code && is_array( $data ) ) {
				return $data;
			}
			$err = is_array( $data ) && ! empty( $data['error'] ) ? sanitize_key( $data['error'] ) : 'ai_unavailable';
			return new WP_Error( $err, 'Smart AI could not finish (' . $err . ').', array( 'status' => $code ) );
		}

		private static function ai_ready() {
			$ai = apply_filters( 'prasat_site_check_ai', array( 'available' => false ) );
			return '' !== (string) get_option( self::AI_KEY_OPTION, '' ) || ! empty( $ai['available'] );
		}

		/** Saves or removes the Premium key (kept server-side, never printed back to the page). */
		public static function ajax_ai_key() {
			check_ajax_referer( 'prasat_site_check', 'nonce' );
			if ( ! current_user_can( self::CAP ) ) {
				wp_send_json_error( null, 403 );
			}
			$key = isset( $_POST['key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['key'] ) ) ) : '';
			if ( '' === $key ) {
				delete_option( self::AI_KEY_OPTION );
				delete_option( self::AI_PLAN_OPTION );
				wp_send_json_success( array( 'hasKey' => false ) );
			}
			if ( ! preg_match( '/^[A-Za-z0-9._~-]{16,200}$/', $key ) ) {
				wp_send_json_error( array( 'code' => 'bad_key_format' ), 400 );
			}
			update_option( self::AI_KEY_OPTION, $key, false );
			wp_send_json_success( array( 'hasKey' => true ) );
		}

		/** Runs a fresh check, sends the safe summary of it to the Prasat relay, stores the plan. */
		public static function ajax_ai_optimize() {
			check_ajax_referer( 'prasat_site_check', 'nonce' );
			if ( ! current_user_can( self::CAP ) ) {
				wp_send_json_error( null, 403 );
			}
			$key = (string) get_option( self::AI_KEY_OPTION, '' );
			if ( '' === $key ) {
				wp_send_json_error( array( 'code' => 'no_key' ), 400 );
			}
			$check = self::run_check();
			self::more_time( 180 );
			$res   = wp_remote_post(
				self::ai_relay() . '/v1/optimize',
				array(
					'timeout' => 150,
					'headers' => array(
						'Authorization' => 'Bearer ' . $key,
						'Content-Type'  => 'application/json',
					),
					'body'    => wp_json_encode( self::ai_payload( $check ) ),
				)
			);
			if ( is_wp_error( $res ) ) {
				wp_send_json_error( array( 'code' => 'unreachable', 'check' => $check ), 502 );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$body = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( 200 !== $code || ! is_array( $body ) || ! isset( $body['summary'] ) ) {
				$err = is_array( $body ) && ! empty( $body['error'] ) ? sanitize_key( $body['error'] ) : 'ai_unavailable';
				wp_send_json_error( array( 'code' => $err, 'check' => $check ), 502 );
			}
			$steps = array();
			foreach ( array_slice( isset( $body['steps'] ) && is_array( $body['steps'] ) ? $body['steps'] : array(), 0, 8 ) as $st ) {
				if ( ! is_array( $st ) ) {
					continue;
				}
				$steps[] = array(
					'item_id' => isset( $st['item_id'] ) ? sanitize_text_field( $st['item_id'] ) : '',
					'title'   => isset( $st['title'] ) ? sanitize_text_field( $st['title'] ) : '',
					'why'     => isset( $st['why'] ) ? sanitize_text_field( $st['why'] ) : '',
					'how'     => isset( $st['how'] ) ? sanitize_text_field( $st['how'] ) : '',
					'effort'  => isset( $st['effort'] ) && in_array( $st['effort'], array( 'quick', 'medium', 'involved' ), true ) ? $st['effort'] : 'medium',
					'risk'    => isset( $st['risk'] ) && in_array( $st['risk'], array( 'safe', 'backup-first', 'expert' ), true ) ? $st['risk'] : 'backup-first',
				);
			}
			$plan = array(
				'time'    => time(),
				'score'   => $check['score'],
				'summary' => sanitize_textarea_field( $body['summary'] ),
				'steps'   => $steps,
				'model'   => isset( $body['model'] ) ? sanitize_text_field( $body['model'] ) : '',
				'provider' => isset( $body['provider'] ) ? sanitize_key( $body['provider'] ) : '',
			);
			update_option( self::AI_PLAN_OPTION, $plan, false );
			wp_send_json_success( array( 'plan' => $plan, 'check' => $check ) );
		}

		/* ============================================ Smart AI Optimize: fixes */

		const AI_FIX_OPTION = 'prasat_ai_fixes';

		/**
		 * Automatic fixes the active Prasat plugins offer, by check id. A plugin registers
		 * 'fixes' => callable returning [ check_id => [ 'apply' => callable, 'undo' => callable ] ].
		 * apply() returns [ 'ok' => bool, 'did' => text, 'undo' => data, 'skip' => bool ] or WP_Error;
		 * undo( data ) returns true or WP_Error.
		 */
		private static function fixers() {
			$out = array();
			foreach ( self::$registered as $pid => $args ) {
				if ( empty( $args['fixes'] ) || ! is_callable( $args['fixes'] ) ) {
					continue;
				}
				try {
					$list = (array) call_user_func( $args['fixes'] );
				} catch ( Throwable $e ) {
					continue;
				}
				foreach ( $list as $id => $f ) {
					$id = sanitize_key( $id );
					if ( is_array( $f ) && ! empty( $f['apply'] ) && is_callable( $f['apply'] ) && ! isset( $out[ $id ] ) ) {
						$f['plugin'] = $pid;
						$out[ $id ]  = $f;
					}
				}
			}
			return $out;
		}

		/** The backup plugin (Lifeboat) registers 'backup' => [ 'start' => callable, 'status' => callable( id ) ]. */
		private static function backup_provider() {
			foreach ( self::$registered as $args ) {
				if ( ! empty( $args['backup']['start'] ) && is_callable( $args['backup']['start'] ) && ! empty( $args['backup']['status'] ) && is_callable( $args['backup']['status'] ) ) {
					return $args['backup'];
				}
			}
			return null;
		}

		private static function backup_state( $r ) {
			$r = is_array( $r ) ? $r : array();
			return array(
				'status'  => isset( $r['status'] ) && in_array( $r['status'], array( 'running', 'done', 'failed' ), true ) ? $r['status'] : 'failed',
				'id'      => isset( $r['id'] ) ? sanitize_text_field( (string) $r['id'] ) : '',
				'percent' => isset( $r['percent'] ) ? max( 0, min( 100, (int) $r['percent'] ) ) : 0,
				'message' => isset( $r['message'] ) ? sanitize_text_field( (string) $r['message'] ) : '',
			);
		}

		/** Fix history for the page: newest first, without the private undo data. */
		public static function fix_log( $public = true ) {
			$log = get_option( self::AI_FIX_OPTION, array() );
			$log = is_array( $log ) ? $log : array();
			if ( ! $public ) {
				return $log;
			}
			return array_map(
				function ( $e ) {
					unset( $e['undo'] );
					return $e;
				},
				$log
			);
		}

		/**
		 * The "fix it" half of Smart AI Optimize, in stages the page calls one after another:
		 * backup → backup_status (until done) → apply; and undo for one applied fix. Undo needs no
		 * Premium key: a customer who stops paying can still take changes back.
		 */
		public static function ajax_ai_fix() {
			check_ajax_referer( 'prasat_site_check', 'nonce' );
			if ( ! current_user_can( self::CAP ) ) {
				wp_send_json_error( null, 403 );
			}
			$stage = isset( $_POST['stage'] ) ? sanitize_key( wp_unslash( $_POST['stage'] ) ) : '';
			if ( 'undo' !== $stage && ! self::has_premium() ) {
				wp_send_json_error( array( 'code' => 'no_key' ), 400 );
			}
			self::more_time( 180 );
			$backup = self::backup_provider();
			$ready  = 'prasat_ai_backup_' . get_current_user_id(); // "a backup has just finished"

			if ( 'backup' === $stage ) {
				if ( ! $backup ) {
					wp_send_json_success( array( 'status' => 'none' ) );
				}
				delete_transient( $ready );
				$state = self::backup_state( call_user_func( $backup['start'] ) );
				if ( 'done' === $state['status'] ) {
					set_transient( $ready, 1, 15 * MINUTE_IN_SECONDS );
				}
				wp_send_json_success( $state );
			}

			if ( 'backup_status' === $stage ) {
				$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
				$state = $backup ? self::backup_state( call_user_func( $backup['status'], $id ) ) : array( 'status' => 'none' );
				if ( 'done' === $state['status'] ) {
					set_transient( $ready, 1, 15 * MINUTE_IN_SECONDS );
				}
				wp_send_json_success( $state );
			}

			if ( 'apply' === $stage || 'undo' === $stage ) {
				// One at a time: a second click or tab would make the same changes (and pay for the same AI) twice.
				require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
				if ( ! WP_Upgrader::create_lock( 'prasat_ai_fix', 5 * MINUTE_IN_SECONDS ) ) {
					wp_send_json_error( array( 'code' => 'already_running' ), 409 );
				}
				register_shutdown_function( array( 'WP_Upgrader', 'release_lock' ), 'prasat_ai_fix' ); // However this request ends.
			}

			if ( 'apply' === $stage ) {
				if ( $backup && ! get_transient( $ready ) ) {
					wp_send_json_error( array( 'code' => 'backup_required' ), 409 );
				}
				delete_transient( $ready );
				$check   = self::run_check();
				$fixers  = self::fixers();
				$applied = array();
				foreach ( $check['items'] as $it ) {
					if ( ! in_array( $it['status'], array( 'fail', 'warn' ), true ) || empty( $fixers[ $it['id'] ] ) ) {
						continue;
					}
					$f = $fixers[ $it['id'] ];
					self::more_time( 180 );
					try {
						$r = call_user_func( $f['apply'] );
					} catch ( Throwable $e ) {
						$r = new WP_Error( 'fix_failed', $e->getMessage() );
					}
					if ( is_array( $r ) && ! empty( $r['skip'] ) ) {
						continue;
					}
					$ok    = is_array( $r ) && ! empty( $r['ok'] );
					$entry = array(
						'key'      => strtolower( wp_generate_password( 10, false ) ),
						'id'       => $it['id'],
						'plugin'   => $f['plugin'],
						'title'    => $it['title'],
						'time'     => time(),
						'ok'       => $ok,
						'did'      => wp_strip_all_tags( is_wp_error( $r ) ? $r->get_error_message() : ( isset( $r['did'] ) ? (string) $r['did'] : '' ) ),
						'undo'     => $ok && isset( $r['undo'] ) ? $r['undo'] : null,
						'undoable' => $ok && ! empty( $f['undo'] ) && is_callable( $f['undo'] ),
						'undone'   => false,
					);
					// Saved after every fix: if the next one is cut off, this one still shows up with its Undo.
					update_option( self::AI_FIX_OPTION, array_slice( array_merge( array( $entry ), self::fix_log( false ) ), 0, 20 ), false );
					if ( $ok ) {
						$applied[] = $entry['key'];
					}
				}
				$after = $applied ? self::run_check() : $check;
				wp_send_json_success(
					array(
						'applied' => count( $applied ),
						'before'  => $check['score'],
						'check'   => $after,
						'fixes'   => self::fix_log(),
					)
				);
			}

			if ( 'undo' === $stage ) {
				$key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
				$log = self::fix_log( false );
				foreach ( $log as $i => $e ) {
					if ( $e['key'] !== $key ) {
						continue;
					}
					$fixers = self::fixers();
					if ( empty( $e['undoable'] ) || ! empty( $e['undone'] ) || empty( $fixers[ $e['id'] ]['undo'] ) || ! is_callable( $fixers[ $e['id'] ]['undo'] ) ) {
						wp_send_json_error( array( 'code' => 'cannot_undo' ), 400 );
					}
					try {
						$r = call_user_func( $fixers[ $e['id'] ]['undo'], $e['undo'] );
					} catch ( Throwable $ex ) {
						$r = new WP_Error( 'undo_failed', $ex->getMessage() );
					}
					if ( is_wp_error( $r ) ) {
						wp_send_json_error( array( 'code' => 'undo_failed', 'message' => wp_strip_all_tags( $r->get_error_message() ) ), 500 );
					}
					$log[ $i ]['undone'] = time();
					update_option( self::AI_FIX_OPTION, $log, false );
					wp_send_json_success( array( 'check' => self::run_check(), 'fixes' => self::fix_log() ) );
				}
				wp_send_json_error( array( 'code' => 'cannot_undo' ), 404 );
			}

			wp_send_json_error( array( 'code' => 'bad_stage' ), 400 );
		}

		/** A plugin's section on prasatdigital.com/plugins (the page opens that plugin's details). */
		public static function plugin_url( $id = '' ) {
			return self::PLUGINS . ( $id && isset( self::catalog()[ $id ] ) ? '#' . $id : '' );
		}

		/** URL of a family icon (prasat, bastion, lifeboat, slipstream, compass, featherweight). */
		public static function icon_url( $id ) {
			$assets = self::assets_url();
			return $assets ? $assets . 'img/icon-' . sanitize_key( $id ) . '.png' : '';
		}

		/** True on the hub and on every Prasat Digital plugin screen. */
		private static function on_family_page() {
			$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore
			if ( '' === $page ) {
				return false;
			}
			if ( self::SLUG === $page ) {
				return true;
			}
			foreach ( self::catalog() as $p ) {
				if ( 0 === strpos( $page, $p['page'] ) ) {
					return true;
				}
			}
			return false;
		}

		/** Replaces "Thank you for creating with WordPress" on our screens. */
		public static function footer_credit( $text ) {
			if ( ! self::on_family_page() ) {
				return $text;
			}
			// The overview page already shows the motto in its own card.
			$motto = self::on_page() ? '' : '<em>&ldquo;' . esc_html( self::MOTTO ) . '&rdquo;</em> &middot; ';
			return '<span class="pd-foot-credit">' . $motto . 'Made by <a href="' . esc_url( self::SITE ) . '" target="_blank" rel="noopener">Prasat Digital</a> &middot; Founded by <strong>' . esc_html( self::FOUNDER ) . '</strong></span>';
		}

		/** The colour app icon in the admin menu: full size and full opacity, like other app icons. */
		public static function menu_icon_style() {
			if ( ! self::icon_url( 'prasat' ) ) {
				return;
			}
			echo '<style id="prasat-menu-icon">#adminmenu .toplevel_page_' . esc_attr( self::SLUG ) . ' .wp-menu-image img{width:20px;height:20px;padding:7px 0 0;opacity:1;border-radius:5px}</style>' . "\n";
		}

		/** Every product in the family, in menu order. */
		public static function catalog() {
			return array(
				'bastion'       => array(
					'name' => 'Bastion Security',
					'tag'  => 'Firewall · Login · Scan',
					'desc' => 'Firewall that runs before WordPress, brute-force protection, two-factor login, malware scanning and an activity log.',
					'file' => 'bastion-security/bastion-security.php',
					'page' => 'bastion',
					'icon' => '<path d="M12 2.5 4.5 5.5v5.7c0 4.7 3.2 8.9 7.5 10.3 4.3-1.4 7.5-5.6 7.5-10.3V5.5L12 2.5z"/><path d="m8.8 12 2.2 2.2 4.3-4.4"/>',
				),
				'lifeboat'      => array(
					'name' => 'Lifeboat Backup',
					'tag'  => 'Backup · Restore · Protect',
					'desc' => 'Automatic, encrypted backups to Google Drive, OneDrive, Dropbox, Box and MEGA, with one-click restore and rollback of bad updates.',
					'file' => 'lifeboat-backup/lifeboat-backup.php',
					'page' => 'lifeboat',
					'icon' => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="4"/><path d="M5.64 5.64l3.53 3.53M14.83 14.83l3.53 3.53M18.36 5.64l-3.53 3.53M9.17 14.83l-3.53 3.53"/>',
				),
				'slipstream'    => array(
					'name' => 'Slipstream',
					'tag'  => 'Cache · Optimize · Speed',
					'desc' => 'Page cache with preloading, deferred or delayed JavaScript, lazy media, YouTube click-to-load, CDN and database clean-up.',
					'file' => 'slipstream/slipstream.php',
					'page' => 'slipstream',
					'icon' => '<path d="M3 7h11a3 3 0 1 0-3-3"/><path d="M3 12h16a3 3 0 1 1-3 3"/><path d="M3 17h7"/>',
				),
				'compass'       => array(
					'name' => 'Compass',
					'tag'  => 'Search · Social · Schema',
					'desc' => 'SEO titles and descriptions with a live Google preview, keyphrase checks, business schema, sitemap, redirects and a 404 monitor.',
					'file' => 'compass/compass.php',
					'page' => 'compass',
					'icon' => '<circle cx="12" cy="12" r="9.5"/><path d="m15.8 8.2-2.1 5.5-5.5 2.1 2.1-5.5z"/>',
				),
				'featherweight' => array(
					'name' => 'Featherweight',
					'tag'  => 'WebP · WebM · Lighter pages',
					'desc' => 'Converts every image to WebP and every video to WebM and serves them to visitors. Originals are never deleted.',
					'file' => 'featherweight/featherweight.php',
					'page' => 'featherweight',
					'icon' => '<path d="M20.2 3.8a6 6 0 0 0-8.5 0L5 10.5V19h8.5l6.7-6.7a6 6 0 0 0 0-8.5z"/><path d="M16 8 2 22"/><path d="M17.5 15H9"/>',
				),
			);
		}

		public static function icon( $id, $size = 26 ) {
			$c = self::catalog();
			return isset( $c[ $id ] ) ? '<svg viewBox="0 0 24 24" width="' . (int) $size . '" height="' . (int) $size . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $c[ $id ]['icon'] . '</svg>' : '';
		}

		/** The Prasat mark (stepped temple) for the admin menu; WordPress recolours it per admin theme. */
		private static function menu_icon() {
			$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="8 7 48 40"><g fill="black"><rect x="25" y="9" width="14" height="6"/><rect x="20" y="18" width="24" height="6"/><rect x="15" y="27" width="34" height="6"/><rect x="10" y="36" width="44" height="6"/></g></svg>';
			return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore
		}

		public static function menu() {
			$icon = self::icon_url( 'prasat' );
			add_menu_page( 'Prasat Digital', 'Prasat Digital', self::CAP, self::SLUG, array( __CLASS__, 'render' ), $icon ? $icon : self::menu_icon(), 80 );
		}

		/** "Overview" first, then the products in family order. */
		public static function tidy() {
			global $submenu;
			if ( empty( $submenu[ self::SLUG ] ) ) {
				return;
			}
			$order = array_merge( array( self::SLUG ), array_values( wp_list_pluck( self::catalog(), 'page' ) ) );
			$items = $submenu[ self::SLUG ];
			usort(
				$items,
				function ( $a, $b ) use ( $order ) {
					$x = array_search( $a[2], $order, true );
					$y = array_search( $b[2], $order, true );
					return ( false === $x ? 99 : $x ) - ( false === $y ? 99 : $y );
				}
			);
			foreach ( $items as &$it ) {
				if ( self::SLUG === $it[2] ) {
					$it[0] = __( 'Overview', 'default' );
				}
			}
			unset( $it );
			$submenu[ self::SLUG ] = $items; // phpcs:ignore -- reordering our own menu.
		}

		/** URL of a registered plugin's assets/ folder that has the UI kit. */
		private static function assets_url() {
			$own = '/' . basename( dirname( __DIR__ ) ) . '/assets/'; // The styles that belong to this copy of the hub.
			foreach ( self::$registered as $r ) {
				if ( ! empty( $r['assets'] ) && false !== strpos( trailingslashit( $r['assets'] ), $own ) ) {
					return trailingslashit( $r['assets'] );
				}
			}
			foreach ( self::$registered as $r ) {
				if ( ! empty( $r['assets'] ) ) {
					return trailingslashit( $r['assets'] );
				}
			}
			return '';
		}

		private static function on_page() {
			return isset( $_GET['page'] ) && self::SLUG === $_GET['page']; // phpcs:ignore
		}

		public static function body_class( $c ) {
			return self::on_page() ? $c . ' pd-body' : $c;
		}

		public static function assets() {
			if ( self::on_page() && self::assets_url() ) {
				wp_enqueue_style( 'prasat-hub-ui', self::assets_url() . 'prasat-ui.css', array(), self::VERSION );
				wp_enqueue_script( 'prasat-hub-ui', self::assets_url() . 'prasat-ui.js', array(), self::VERSION, true );
				wp_add_inline_script(
					'prasat-hub-ui',
					'window.PrasatCheck=' . wp_json_encode(
						array(
							'ajax'  => admin_url( 'admin-ajax.php' ),
							'nonce' => wp_create_nonce( 'prasat_site_check' ),
							'last'  => get_option( self::CHECK_OPTION ) ?: null,
							'ai'    => self::ai_ready(),
							'plan'  => get_option( self::AI_PLAN_OPTION ) ?: null,
							'fixes' => self::fix_log(),
							'backup' => (bool) self::backup_provider(),
							'names' => array_merge( wp_list_pluck( self::catalog(), 'name' ), array( 'wordpress' => 'WordPress' ) ),
						)
					) . ';',
					'before'
				);
				wp_add_inline_script( 'prasat-hub-ui', self::check_js() );
				wp_add_inline_style( 'prasat-hub-ui', self::check_css() );
			}
		}

		/** Everything the dashboard shows, gathered from each active Prasat plugin's dashboard(). */
		private static function collect_dashboard() {
			$out = array( 'tiles' => array(), 'activity' => array(), 'charts' => array(), 'jobs' => array() );
			$areas = array( 'bastion' => 'Security', 'lifeboat' => 'Backups', 'slipstream' => 'Speed', 'compass' => 'Search', 'featherweight' => 'Images' );
			foreach ( self::catalog() as $id => $p ) {
				$cb   = isset( self::$registered[ $id ]['dashboard'] ) ? self::$registered[ $id ]['dashboard'] : null;
				$data = null;
				if ( $cb && is_callable( $cb ) && is_plugin_active( $p['file'] ) ) {
					try {
						$data = (array) call_user_func( $cb );
					} catch ( Throwable $e ) {
						$data = null;
					}
				}
				if ( ! $data ) {
					$out['tiles'][] = array( 'area' => $areas[ $id ], 'value' => '—', 'plugin' => $id, 'label' => '', 'sub' => is_plugin_active( $p['file'] ) ? 'Update it to see its numbers here.' : 'Not installed on this site', 'tone' => 'muted', 'url' => is_plugin_active( $p['file'] ) ? admin_url( 'admin.php?page=' . $p['page'] ) : self::plugin_url( $id ) );
					continue;
				}
				foreach ( array( 'tiles', 'activity', 'charts', 'jobs' ) as $k ) {
					foreach ( isset( $data[ $k ] ) ? (array) $data[ $k ] : array() as $row ) {
						if ( is_array( $row ) ) {
							$row['plugin'] = $id;
							$out[ $k ][]   = $row;
						}
					}
				}
			}
			usort(
				$out['activity'],
				function ( $a, $b ) {
					return ( isset( $b['time'] ) ? $b['time'] : 0 ) <=> ( isset( $a['time'] ) ? $a['time'] : 0 );
				}
			);
			$out['activity'] = array_slice( $out['activity'], 0, 6 );
			return $out;
		}

		private static function check_css() {
			return 'body.pd-body{background:#F3F6FC}.prasat-hub{--pd-sub:#3B4A6B;--pd-hair:#D5DDEC;color:var(--pd-sub);font-size:15px;line-height:1.55}.pd-app.prasat-hub :is(h1,h2,h3,strong){color:var(--pd-navy)}.pd-app.prasat-hub a:not(.button){color:#3730A3}'
				. '.pd-app.prasat-hub :is(a,button,summary):focus-visible{outline:3px solid #6366F1;outline-offset:3px;border-radius:6px}.pd-app.prasat-hub .button{min-height:44px;font-size:14px;border-radius:10px}'
				// Header: the mark, the name and the plugins.
				. '.pd-top{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:6px 32px;margin:18px 0 0}.pd-top__id{display:flex;align-items:center;gap:12px;color:var(--pd-navy);font-size:19px;font-weight:700;letter-spacing:-.01em}.pd-top__id svg{fill:var(--pd-navy);flex:none}'
				. '.pd-top nav{display:flex;flex-wrap:wrap;gap:4px;margin:0 -12px}.pd-app.prasat-hub .pd-top nav a{display:inline-flex;align-items:center;min-height:44px;padding:0 12px;color:var(--pd-navy);font-size:14px;text-decoration:none;border-bottom:3px solid transparent}.pd-app.prasat-hub .pd-top nav a:hover{border-color:#A5B4FC}.pd-app.prasat-hub .pd-top nav a[aria-current]{font-weight:700;border-color:#4338CA}'
				// The one answer, and the one job beside it.
				. '.pd-one{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(420px,100%),1fr));gap:36px clamp(28px,4vw,64px);align-items:center;margin:clamp(24px,3.4vw,44px) 0 clamp(32px,4vw,52px)}.pd-one__say{display:flex;flex-direction:column;align-items:flex-start;gap:22px;min-width:0}'
				. '.pd-app.prasat-hub h1{margin:0;padding:0;font-size:clamp(34px,4.3vw,58px);line-height:1.06;font-weight:700;letter-spacing:-.035em;text-wrap:balance}.pd-one__need{color:#4338CA}.pd-one__sub{margin:0;max-width:46ch;font-size:17px}'
				. '.pd-ai{display:flex;flex-direction:column;align-items:flex-start;gap:12px;width:100%}.pd-ai__go{display:flex;flex-wrap:wrap;align-items:center;gap:10px 14px}.pd-ai__tag{font-size:13px;font-weight:600;color:var(--pd-sub)}.pd-ai:has(.pd-ai__keyline:not([hidden])) .pd-ai__tag{display:none}'
				. '.pd-ai-btn{min-height:54px;padding:0 28px;border:0;border-radius:999px;background:linear-gradient(90deg,#1B74A9 0%,#2B3FE0 32%,#8A2BE2 66%,#D12A6E 100%);color:#fff;font:600 17px var(--pd-font);display:inline-flex;align-items:center;justify-content:center;gap:12px;cursor:pointer;transition:filter .15s ease}.pd-ai-btn:hover{filter:brightness(1.1)}.pd-app.prasat-hub .pd-ai-btn:focus-visible{border-radius:999px}.pd-ai-btn svg{flex:none;fill:#fff}'
				. '.pd-ai-btn[aria-busy=true]{cursor:progress}.pd-app .pd-ai-btn[aria-busy=true]::before{margin-right:0}.pd-ai-btn[aria-busy=true] svg{display:none}'
				. '.pd-ai__note{width:100%;max-width:460px;box-sizing:border-box;background:#fff;border:1px solid var(--pd-hair);border-radius:14px;padding:16px 18px}.pd-ai__note p,.pd-ai__keyline,.pd-ai__msg{margin:0;font-size:14px}.pd-ai__msg:empty{display:none}.pd-ai__msg{color:var(--pd-navy);font-weight:600}'
				. '.pd-ai__key{display:grid;gap:6px;margin-top:12px}.pd-ai__key label{font-size:14px;font-weight:600;color:var(--pd-navy)}.pd-ai__key span{display:flex;gap:8px}.pd-app .pd-ai__key input{flex:1;min-width:0;min-height:44px;border-radius:10px}.pd-ai__remove{background:none;border:0;padding:6px 0;color:#3730A3;text-decoration:underline;cursor:pointer;font:inherit}'
				. '.pd-step{box-sizing:border-box;min-width:0;min-height:380px;display:flex;flex-direction:column;gap:18px;padding:clamp(22px,3vw,36px);border-radius:20px;background:var(--pd-navy);color:#fff}.pd-step__top{display:flex;align-items:flex-start;justify-content:space-between;gap:20px;min-height:80px}.pd-step__place{padding-top:6px;font-weight:600;color:#B8C7EA}'
				. '.pd-step__mark{flex:none;width:96px;height:80px}.pd-step__mark rect{fill:#33477A;transition:fill .3s ease}.pd-step__mark rect.is-lit{fill:#5EEAD4}.pd-step .pd-loader{margin:0}.pd-step .pd-loader .pd-t{fill:#5EEAD4}'
				. '.pd-step__text{display:flex;flex-direction:column;gap:12px}.pd-app.prasat-hub .pd-step h2{margin:0;color:#fff;font-size:clamp(23px,2.3vw,30px);line-height:1.2;letter-spacing:-.015em;text-wrap:balance;overflow-wrap:anywhere}.pd-step__text p{margin:0;overflow-wrap:anywhere}.pd-step__why{font-size:17px;color:#D7E0F5}.pd-step__by{color:#B8C7EA}.pd-step__note{color:#5EEAD4;font-weight:600}.pd-step__note.is-open{color:#FCD34D}.pd-step__text p:empty{display:none}'
				. '.pd-step__do{margin-top:auto;display:flex;flex-wrap:wrap;gap:12px}.pd-app.prasat-hub .pd-step .button{min-height:48px;padding:0 22px;font-size:16px;background:var(--pd-navy);border-color:#5B6F9E;color:#fff}.pd-app.prasat-hub .pd-step .button:hover{background:#1E3158}.pd-app.prasat-hub .pd-step .pd-step__go{background:#5EEAD4;border-color:#5EEAD4;color:var(--pd-navy);font-weight:700}.pd-app.prasat-hub .pd-step .pd-step__go:hover{background:#99F6E4;border-color:#99F6E4;color:var(--pd-navy)}.pd-app.prasat-hub .pd-step :is(a,button):focus-visible{outline-color:#A5B4FC;border-radius:10px}'
				// How each part is doing.
				. '.prasat-hub .notice{margin:0 0 12px}.pd-parts{margin:32px 0 36px}.pd-parts__head{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px 24px;margin-bottom:18px}.pd-app.prasat-hub .pd-parts__head h2{margin:0;font-size:20px;font-weight:700}.pd-parts__score{display:flex;flex-wrap:wrap;align-items:center;gap:8px 18px}.pd-check__status{margin:0}'
				. '.pd-parts__grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(190px,100%),1fr));gap:24px 28px}.pd-part{display:flex;flex-direction:column;gap:6px;min-width:0;border-top:3px solid var(--pd-navy);padding-top:14px}.pd-part.t-bad{border-color:var(--pd-bad)}.pd-part.t-warn{border-color:var(--pd-warn)}.pd-part.t-muted{border-color:#A9B5CC}'
				. '.pd-app.prasat-hub .pd-part h3{margin:0;font-size:16px;font-weight:700}.pd-part p{margin:0;font-size:15px}.pd-part a{margin-top:auto;min-height:44px;display:inline-flex;align-items:center;font-weight:600}.pd-jobs{display:grid;gap:16px;margin:0 0 32px}.pd-app .pd-job{margin:0;display:grid;gap:8px}.pd-job .pd-loader{margin:0}'
				// The details, folded away until somebody wants them.
				. '.pd-more{border-top:1px solid var(--pd-hair)}.pd-more:last-of-type{border-bottom:1px solid var(--pd-hair)}.pd-more>summary{display:flex;flex-wrap:wrap;align-items:center;gap:4px 14px;min-height:60px;cursor:pointer;list-style:none;font-size:17px;font-weight:700;color:var(--pd-navy)}.pd-more>summary::-webkit-details-marker{display:none}.pd-more>summary::before{content:"";flex:none;width:8px;height:8px;margin:0 4px 0 2px;border:solid #4338CA;border-width:0 2.5px 2.5px 0;transform:rotate(-45deg);transition:transform .15s ease}.pd-more[open]>summary::before{transform:rotate(45deg)}.pd-more>summary span{font-size:14px;font-weight:400;color:var(--pd-sub)}.pd-more__body{padding:4px 0 28px}'
				. '.pd-app .pd-card__head{display:flex;flex-wrap:wrap;align-items:baseline;justify-content:space-between;gap:4px 12px;margin-bottom:10px}.pd-app .pd-card__head :is(h2,h3){margin:0;font-size:16px;font-weight:700;letter-spacing:0;text-transform:none;color:var(--pd-navy)}.pd-card__head span{font-size:14px;color:var(--pd-sub)}'
				. '.pd-fix__list,.pd-feed{margin:0;padding:0;list-style:none}.pd-check__row{display:grid;grid-template-columns:20px minmax(0,1fr) auto;gap:12px;align-items:start;padding:12px 0;border-top:1px solid var(--pd-hair);margin:0}.pd-check__row .pd-tick{margin-top:3px}.pd-tick--info{background:var(--pd-indigo)}'
				. '.pd-check__title{display:block;font-weight:600;color:var(--pd-navy)}.pd-check__detail{display:block;font-size:14px;margin-top:2px;overflow-wrap:anywhere}.pd-check__meta{display:flex;gap:6px;margin-top:6px;flex-wrap:wrap}.pd-check__meta .pd-badge{font-size:12px}.pd-app.prasat-hub .pd-check__group h3{margin:20px 0 8px;font-size:15px;font-weight:700;letter-spacing:0;text-transform:none}.pd-check__group:first-child h3{margin-top:4px}.pd-check__passed summary{cursor:pointer;font-weight:600;color:var(--pd-navy);padding:12px 0}'
				. '.pd-facts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.pd-app .pd-facts .pd-card{margin:0;border-color:var(--pd-hair)}.pd-facts__wide,.pd-facts>.pd-card:first-of-type:nth-last-of-type(2){grid-column:1/-1}.pd-facts p{margin:0}.pd-feed li{display:grid;grid-template-columns:8px minmax(0,1fr) auto;gap:12px;align-items:center;padding:10px 0;border-top:1px solid var(--pd-hair);margin:0;overflow-wrap:anywhere}.pd-feed li:first-child{border-top:0}.pd-feed time{font-size:14px;white-space:nowrap}'
				. '.pd-feed__dot{width:8px;height:8px;border-radius:50%;background:var(--pd-indigo)}.f-ok .pd-feed__dot{background:var(--pd-ok)}.f-warn .pd-feed__dot{background:var(--pd-warn)}.f-bad .pd-feed__dot{background:var(--pd-bad)}'
				. '.pd-chart__bars{height:120px;display:flex;align-items:flex-end;gap:12px;border-bottom:1px solid var(--pd-hair)}.pd-chart__bars span{flex:1;min-height:2px;border-radius:6px 6px 0 0;background:#C7D2FE}.pd-chart__bars span:last-child{background:var(--pd-indigo)}.c-bad .pd-chart__bars span{background:#FECACA}.c-bad .pd-chart__bars span:last-child{background:var(--pd-bad)}.pd-chart__days{display:flex;gap:12px;font-size:13px;margin-top:6px}.pd-chart__days span{flex:1;min-width:0;text-align:center}'
				. '.pd-foot{display:flex;flex-wrap:wrap;justify-content:space-between;gap:10px 32px;margin:28px 0 12px;font-size:14px}.pd-foot p{margin:0;max-width:62ch}.pd-foot ul{display:flex;flex-wrap:wrap;gap:0 20px;margin:0;padding:0;list-style:none}.pd-foot li{margin:0}.pd-foot a{display:inline-flex;align-items:center;min-height:32px}'
				// Smart AI plan, what it fixed, and the question it asks first.
				. '.pd-app .pd-plan{margin:0 0 36px;border-color:var(--pd-hair);border-radius:20px;padding:clamp(18px,2.4vw,28px)}.pd-plan__summary{font-size:16px;color:var(--pd-navy);margin:0 0 8px}.pd-plan__summary:empty,.pd-plan__busy:empty,.pd-fixed__note:empty{display:none}.pd-plan__busy .pd-loader{margin:10px 0}'
				. '.pd-fixed{background:var(--pd-ok-bg);border-radius:12px;padding:14px 16px;margin:0 0 14px}.pd-app.prasat-hub .pd-fixed h3{margin:0 0 4px;font-size:15px;font-weight:700;letter-spacing:0;text-transform:none}.pd-fixed__note{margin:0 0 6px;font-size:14px}.pd-fixed__list{margin:0;padding:0;list-style:none}.pd-fixed__row{display:grid;grid-template-columns:20px minmax(0,1fr) auto;gap:10px;align-items:center;padding:8px 0;margin:0;border-top:1px solid rgba(12,29,63,.1)}.pd-fixed__row:first-child{border-top:0}.pd-fixed__did{display:block;color:var(--pd-navy);font-weight:600;overflow-wrap:anywhere}.pd-fixed__when{display:block;font-size:14px}.pd-fixed__row.is-undone .pd-fixed__did{font-weight:400;color:var(--pd-sub);text-decoration:line-through}'
				. '.pd-plan__steps{margin:0;padding:0;list-style:none;counter-reset:pd-step}.pd-plan__steps li{counter-increment:pd-step;display:grid;grid-template-columns:28px minmax(0,1fr) auto;gap:12px;align-items:start;padding:14px 0;border-top:1px solid var(--pd-hair);margin:0}.pd-plan__steps li::before{content:counter(pd-step);width:26px;height:26px;border-radius:50%;background:var(--pd-navy);color:#fff;display:grid;place-items:center;font-size:13px;font-weight:700}'
				. '.pd-plan__title{display:block;font-weight:700;color:var(--pd-navy)}.pd-plan__why,.pd-plan__how{display:block;margin-top:3px}.pd-plan__how{color:var(--pd-navy)}.pd-plan__tags{display:flex;gap:6px;margin-top:8px;flex-wrap:wrap}'
				. '.pd-ask{box-sizing:border-box;max-width:520px;width:calc(100% - 32px);border:0;border-radius:20px;padding:24px;color:var(--pd-sub);box-shadow:0 24px 60px rgba(12,29,63,.35)}.pd-ask::backdrop{background:rgba(12,29,63,.55)}.pd-app .pd-ask h2{margin:0 0 8px;font-size:20px}.pd-ask p{margin:0 0 10px}.pd-ask ul{margin:0 0 16px;padding:0;list-style:none}.pd-ask li{display:flex;gap:10px;align-items:flex-start;margin:0;padding:9px 0;border-top:1px solid var(--pd-hair);color:var(--pd-navy);font-weight:600}.pd-ask li .pd-tick{margin-top:3px}'
				. '@media (max-width:782px){.pd-top nav{margin:0 -8px}.pd-app.prasat-hub .pd-top nav a{padding:0 8px}.pd-facts{grid-template-columns:minmax(0,1fr)}}@media (max-width:600px){.pd-step{min-height:0}.pd-check__row,.pd-plan__steps li{grid-template-columns:20px minmax(0,1fr)}.pd-plan__steps li{grid-template-columns:28px minmax(0,1fr)}.pd-check__row .button,.pd-plan__steps li .button{grid-column:2;justify-self:start}.pd-chart__bars,.pd-chart__days{gap:6px}.pd-ai-btn{width:100%}.pd-ai__go{width:100%}}'
				. 'html[lang^="km"] .pd-app.prasat-hub h1{letter-spacing:0;line-height:1.35}'
				. '@media (forced-colors:active){.pd-step{border:1px solid CanvasText}.pd-step__mark rect{fill:Canvas;stroke:CanvasText}.pd-step__mark rect.is-lit{fill:Highlight}}';
		}

		/** The dashboard's behaviour; builds every node with textContent, so findings can't inject markup. */
		private static function check_js() {
			return <<<'JS'
(function(){var C=window.PrasatCheck,card=document.getElementById('pd-site-check');
document.querySelectorAll('.pd-job[data-pct]').forEach(function(j){if(!window.PrasatUI)return;var l=PrasatUI.loader('fill',{label:j.getAttribute('data-title')});l.set(+j.getAttribute('data-pct'),j.getAttribute('data-text'));j.insertBefore(l.el,j.querySelector('.pd-job__bar'));});
function store(area,k,v){try{if(v===undefined)return area==='local'?localStorage.getItem(k):sessionStorage.getItem(k);var s=area==='local'?localStorage:sessionStorage;if(v===null)s.removeItem(k);else s.setItem(k,v);}catch(e){}return null;}
document.querySelectorAll('.pd-more[id]').forEach(function(d){if(store('local',d.id)==='1')d.open=true;d.addEventListener('toggle',function(){store('local',d.id,d.open?'1':null);});});
if(!C||!card)return;
function q(s){return document.querySelector(s);}
var need=q('.pd-one__need'),sub=q('.pd-one__sub'),status=q('.pd-check__status'),run=q('.pd-check__run'),out=q('.pd-check__results'),count=q('.pd-more__count');
var place=q('.pd-step__place'),mark=q('.pd-step__mark'),note1=q('.pd-step__note'),title=q('.pd-step__title'),why=q('.pd-step__why'),by=q('.pd-step__by'),go=q('.pd-step__go'),goLabel=go.querySelector('.pd-step__label'),goNew=go.querySelector('.screen-reader-text'),later=q('.pd-step__later'),check1=q('.pd-step__check');
var SEV={critical:'Critical',high:'High',medium:'Medium',low:'Low'},WORDS=['No','One','Two','Three','Four','Five','Six','Seven','Eight','Nine','Ten'];
function el(t,c,txt){var e=document.createElement(t);if(c)e.className=c;if(txt!=null)e.textContent=txt;return e;}
function word(n){return WORDS[n]||String(n);}
function ago(ts){var s=Math.round(Date.now()/1000-ts);if(s<90)return 'just now';if(s<5400)return Math.round(s/60)+' minutes ago';if(s<129600)return Math.round(s/3600)+' hours ago';return Math.round(s/86400)+' days ago';}
function name(it){return (C.names&&C.names[it.plugin])||it.plugin;}
function big(it){return it.severity==='critical'||it.severity==='high';}
function split(r){var todo=r.items.filter(function(i){return i.status==='fail'||i.status==='warn';});return {todo:todo,now:todo.filter(big),wait:todo.filter(function(i){return !big(i);}),passed:r.items.filter(function(i){return i.status==='pass';})};}
function link(a,url){a.href=url;var out=a.host!==location.host;if(out){a.target='_blank';a.rel='noopener';}else{a.removeAttribute('target');a.removeAttribute('rel');}return out;}
function row(it){var li=el('li','pd-check__row'),tick=el('span','pd-tick'+(it.status==='fail'?' pd-tick--bad':it.status==='warn'?' pd-tick--warn':it.status==='info'?' pd-tick--info':''),it.status==='pass'?'✓':(it.status==='info'?'i':'!'));tick.setAttribute('aria-hidden','true');
var body=el('div');body.appendChild(el('span','pd-check__title',it.title));if(it.detail)body.appendChild(el('span','pd-check__detail',it.detail));
if(it.status!=='pass'&&it.status!=='info'){var meta=el('span','pd-check__meta');meta.appendChild(el('span','pd-badge'+(big(it)?' pd-badge--bad':' pd-badge--warn'),SEV[it.severity]||''));meta.appendChild(el('span','pd-badge',name(it)));body.appendChild(meta);}
li.appendChild(tick);li.appendChild(body);if(it.fix_url&&it.status!=='pass'){var a=el('a','button',it.fix_label||'Fix');a.appendChild(el('span','screen-reader-text',': '+it.title+(link(a,it.fix_url)?' (opens in a new tab)':'')));if(it.status!=='info')a.addEventListener('click',function(){went(it);});li.appendChild(a);}return li;}
var jobs=[],at=0,done=0,total=0,urgent=false;
/* One job at a time: the urgent ones first; the small ones only when nothing urgent is left. */
function step(){var it=jobs[at];mark.hidden=false;var lit=total?Math.max(done?1:0,Math.floor(4*done/total)):4;mark.querySelectorAll('rect').forEach(function(t,i){t.classList.toggle('is-lit',i>=4-lit);});mark.setAttribute('aria-label',total?done+' of '+total+' urgent jobs done':'No urgent jobs');
go.hidden=!it||!it.fix_url;later.hidden=jobs.length<2;check1.hidden=!!(it&&it.fix_url);
if(!it){place.textContent='All done';title.textContent=C.last.items.length?'Everything checked is in good shape':'Nothing was checked';why.textContent='Prasat looked at '+C.last.items.length+' things and found nothing to do.';by.textContent='';check1.textContent='Check again';return;}
place.textContent=urgent?'Job '+(done+at+1)+' of '+total:'Small job '+(at+1)+' of '+jobs.length;
title.textContent=it.title;why.textContent=it.detail;by.textContent='Found by '+name(it)+(it.auto?' · AI can do this one for you':'');
if(it.fix_url){goLabel.textContent=it.fix_label&&it.fix_label!=='Fix'?it.fix_label:'Fix this';goNew.textContent=link(go,it.fix_url)?' (opens in a new tab)':'';}else check1.textContent='I did this, check again';}
function show(r){if(!r||!r.items)return;var s=split(r),n=s.now.length,w=s.wait.length,auto=s.todo.filter(function(i){return i.auto;}).length,keep=jobs[at]&&jobs[at].id;
urgent=n>0;jobs=urgent?s.now:s.wait;total=Math.max(n,(r.round||[]).length);done=total-n;at=0;jobs.forEach(function(j,i){if(j.id===keep)at=i;});
need.textContent=n?word(n)+(n===1?' thing needs you.':' things need you.'):(w?'Nothing urgent.':'Nothing needs you.');
var t=[];if(w)t.push(n?word(w)+' smaller '+(w===1?'thing':'things')+' can wait.':word(w)+' small '+(w===1?'thing is':'things are')+' left, when you have time.');
if(auto)t.push('AI can fix '+(auto===s.todo.length?(auto===1?'it':'all '+auto):auto+' of the '+s.todo.length)+' for you now: '+(C.backup?'it makes a backup first, and you can undo each change.':'you see the list first, and you can undo each change.'));else if(s.todo.length)t.push('AI can write you a step-by-step plan.');
if(!t.length)t.push('Come back any time, or check again after you change something.');sub.textContent=t.join(' ');
run.hidden=false;run.textContent='Check again';status.textContent='';status.appendChild(document.createTextNode('Score '));status.appendChild(el('strong',null,r.score+' of 100'));status.appendChild(document.createTextNode(', checked '+ago(r.time)));
step();out.parentNode.hidden=false;if(count)count.textContent=(s.todo.length?s.todo.length+' to do, ':'')+s.passed.length+' passed';out.textContent='';
function group(h,list){if(!list.length)return;var g=el('div','pd-check__group');g.appendChild(el('h3',null,h));var ul=el('ul','pd-fix__list');list.forEach(function(i){ul.appendChild(row(i));});g.appendChild(ul);out.appendChild(g);}
group('Needs you',s.now);group(n?'Can wait':'Small things',s.wait);
group('Not covered yet',(r.missing||[]).map(function(m){return {status:'info',severity:'low',plugin:m.id,title:m.name,detail:m.desc,fix_url:m.url||'https://www.prasatdigital.com/plugins',fix_label:'Learn more'};}));
if(s.passed.length){var d=el('details','pd-check__passed');d.appendChild(el('summary',null,s.passed.length+(s.passed.length===1?' check passed':' checks passed')));var ul=el('ul','pd-fix__list');s.passed.forEach(function(i){ul.appendChild(row(i));});d.appendChild(ul);out.appendChild(d);}}
later.addEventListener('click',function(){at=(at+1)%jobs.length;note1.textContent='';step();});
/* Which job was opened, so coming back to this page checks it by itself. */
function went(it){store('session','prasatWent',JSON.stringify({id:it.id,title:it.title}));}
go.addEventListener('click',function(){if(jobs[at])went(jobs[at]);});
function back(){var w=store('session','prasatWent');if(!w||!C.last||run.getAttribute('aria-busy')==='true'||(ai&&ai.getAttribute('aria-busy')==='true'))return;store('session','prasatWent',null);try{w=JSON.parse(w);}catch(e){return;}if(w&&w.id)check(w);}
function check(w){if(run.getAttribute('aria-busy')==='true')return;[run,check1].forEach(function(b){b.setAttribute('aria-busy','true');});note1.textContent='';var was=place.textContent;place.textContent=w?'Checking whether that is done…':'Checking your website…';
var L=window.PrasatUI?PrasatUI.loader('build',{size:'lg'}):null;if(L){mark.hidden=true;mark.parentNode.insertBefore(L.el,mark);}
return post('prasat_site_check',{}).then(function(j){if(L)L.el.remove();mark.hidden=false;[run,check1].forEach(function(b){b.removeAttribute('aria-busy');});var had=document.activeElement===check1;
if(!j||!j.success||!j.data||!j.data.items){place.textContent=was;note1.className='pd-step__note is-open';note1.textContent='The check could not finish. Please reload the page and try again.';return;}
C.last=j.data;show(j.data);var it=w&&findItem(w.id),open=it&&(it.status==='fail'||it.status==='warn');note1.className='pd-step__note'+(open?' is-open':'');note1.textContent=w?(open?'Not finished yet.':'✓ Done: '+(it?it.title:w.title)):'';
if(open){jobs.forEach(function(x,i){if(x.id===w.id)at=i;});step();}if(had&&check1.hidden)(go.hidden?later:go).focus();});}
run.addEventListener('click',function(){check();});check1.addEventListener('click',function(){check(jobs[at]);});
var ai=q('.pd-ai-btn'),note=document.getElementById('pd-ai-note'),msg=q('.pd-ai__msg'),keyline=q('.pd-ai__keyline'),kf=q('.pd-ai__key'),plan=document.getElementById('pd-ai-plan');
if(C.last)show(C.last);
var ERR={no_key:'Add your Premium key first.',invalid_premium_key:'That Premium key was not accepted. Check it and save it again.',bad_key_format:'That does not look like a Premium key.',busy:'Smart AI Optimize is busy right now. Please try again in a minute.',relay_not_configured:'Smart AI Optimize is not switched on yet.',relay_key_invalid:'Smart AI Optimize is not switched on yet.',refused:'The AI could not make a plan for this report.',unreachable:'Could not reach Smart AI Optimize. Please try again shortly.',already_running:'Smart AI Optimize is already working, maybe in another tab. Please wait a few minutes.',backup_required:'A fresh backup is needed first. Click "Optimize with AI" again.'};
var EFF={quick:'Under 5 min',medium:'Under 30 min',involved:'Takes longer'},RISK={safe:['Safe','pd-badge--ok'],'backup-first':['Back up first','pd-badge--warn'],expert:['Ask a developer','pd-badge--bad']};
function post(a,extra){var b=new FormData();b.append('action',a);b.append('nonce',C.nonce);for(var k in extra)b.append(k,extra[k]);return fetch(C.ajax,{method:'POST',credentials:'same-origin',body:b}).then(function(r){return r.json();}).catch(function(){return {success:false,data:{code:'unreachable'}};});}
function say(t){if(msg)msg.textContent=t||'';}
function findItem(id){var it=null;(C.last&&C.last.items||[]).forEach(function(i){if(i.id===id)it=i;});return it;}
function renderPlan(p){if(!plan||!p)return;plan.hidden=false;plan.querySelector('.pd-plan__busy').textContent='';plan.querySelector('.pd-plan__summary').textContent=p.summary||'';plan.querySelector('.pd-plan__meta').textContent='Made '+ago(p.time)+(p.model?' · by '+(p.provider==='deepseek'?'DeepSeek':'Claude'):'');
var ol=plan.querySelector('.pd-plan__steps');ol.textContent='';(p.steps||[]).forEach(function(st){var li=el('li'),b=el('div');b.appendChild(el('span','pd-plan__title',st.title));if(st.why)b.appendChild(el('span','pd-plan__why',st.why));if(st.how)b.appendChild(el('span','pd-plan__how',st.how));
var tags=el('span','pd-plan__tags');tags.appendChild(el('span','pd-badge',EFF[st.effort]||''));var r=RISK[st.risk]||RISK['backup-first'];tags.appendChild(el('span','pd-badge '+r[1],r[0]));b.appendChild(tags);li.appendChild(b);
var it=findItem(st.item_id);if(it&&it.fix_url){var a=el('a','button',it.fix_label||'Open');a.href=it.fix_url;if(a.host!==location.host){a.target='_blank';a.rel='noopener';}li.appendChild(a);}ol.appendChild(li);});}
var lab=ai?ai.querySelector('.pd-ai-btn__label'):null,doneT=0;function label(t){if(lab)lab.textContent=t;}
var fixed=plan?plan.querySelector('.pd-fixed'):null;
function renderFixes(list,text){if(!fixed)return;var ul=fixed.querySelector('.pd-fixed__list'),rows=(list||[]).slice(0,8);ul.textContent='';if(text!=null)fixed.querySelector('.pd-fixed__note').textContent=text;if(!rows.length){fixed.hidden=!text;return;}fixed.hidden=false;plan.hidden=false;
rows.forEach(function(e){var good=e.ok&&!e.undone,li=el('li','pd-fixed__row'+(e.ok?'':' is-failed')+(e.undone?' is-undone':'')),t=el('span','pd-tick'+(good?'':' pd-tick--warn'),good?'✓':(e.undone?'↺':'!'));t.setAttribute('aria-hidden','true');li.appendChild(t);
var b=el('div');b.appendChild(el('span','pd-fixed__did',e.did||e.title));b.appendChild(el('span','pd-fixed__when',(e.undone?'Undone ':e.ok?'':'Not changed · ')+ago(e.undone||e.time)));li.appendChild(b);
if(e.undoable&&!e.undone){var u=el('button','button pd-fixed__undo','Undo');u.type='button';u.setAttribute('aria-label','Undo: '+(e.did||e.title));u.addEventListener('click',function(){undo(e.key,u);});li.appendChild(u);}ul.appendChild(li);});}
function undo(key,btn){if(btn.getAttribute('aria-busy')==='true')return;btn.setAttribute('aria-busy','true');post('prasat_ai_fix',{stage:'undo',key:key}).then(function(j){var d=j&&j.data||{};if(j&&j.success){C.fixes=d.fixes;if(d.check){C.last=d.check;show(d.check);}renderFixes(d.fixes);say('Change undone.');var h=document.getElementById('pd-fixed-t');if(h)h.focus();}else{btn.removeAttribute('aria-busy');say(d.message||ERR[d.code]||'Could not undo that change.');}});}
function stage(t,sub){label(t);var b=plan.querySelector('.pd-plan__busy');b.textContent='';if(window.PrasatUI){var L=PrasatUI.loader('glow',{text:sub});b.appendChild(L.el);}else b.textContent=sub;}
function optimize(){if(ai.getAttribute('aria-busy')==='true')return;clearTimeout(doneT);ai.setAttribute('aria-busy','true');say('');plan.hidden=false;plan.querySelector('.pd-plan__summary').textContent='';plan.querySelector('.pd-plan__steps').textContent='';plan.querySelector('.pd-plan__meta').textContent='';if(fixed)fixed.querySelector('.pd-fixed__note').textContent='';
plan.scrollIntoView({behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'auto':'smooth',block:'nearest'});
stage('Checking…','Looking at your website first…');
post('prasat_site_check',{}).then(function(j){var d=j&&j.data;if(!j||!j.success||!d||!d.items){return stopped('The check could not finish, so nothing was changed. Please try again.');}C.last=d;show(d);
var can=d.items.filter(function(i){return i.auto;});if(!can.length)return makePlan();
ask(can,function(go){if(go==='all')return startFixes();if(go==='plan')return makePlan();stopped('Nothing was changed.');});});}
function stopped(t){label('Optimize with AI');plan.querySelector('.pd-plan__busy').textContent='';if(C.plan)renderPlan(C.plan);renderFixes(C.fixes);if(!C.plan&&!(C.fixes&&C.fixes.length))plan.hidden=true;say(t);ai.removeAttribute('aria-busy');ai.focus();}
function ask(items,then){var d=document.createElement('dialog');if(!d.showModal){then(window.confirm('Fix '+items.length+(items.length===1?' thing':' things')+' for you now? You can undo each change.')?'all':'plan');return;}
d.className='pd-ask';d.setAttribute('aria-labelledby','pd-ask-t');var h=el('h2',null,items.length===1?'Fix this for you?':'Fix these '+items.length+' things for you?');h.id='pd-ask-t';d.appendChild(h);
d.appendChild(el('p',null,(C.backup?'Lifeboat saves a backup of your database first. ':'No backup plugin is active. ')+'You can undo each change afterwards. What needs a person stays in the plan.'));
var ul=el('ul');items.forEach(function(i){var li=el('li'),t=el('span','pd-tick pd-tick--warn','!');t.setAttribute('aria-hidden','true');li.appendChild(t);li.appendChild(el('span',null,i.title));ul.appendChild(li);});d.appendChild(ul);
var bar=el('div','pd-actions'),pick='';[['all',C.backup?'Back up and fix':'Fix','button button-primary'],['plan','Only write the plan','button'],['','Cancel','button button-link']].forEach(function(o){var b=el('button',o[2],o[1]);b.type='button';b.addEventListener('click',function(){pick=o[0];d.close();});bar.appendChild(b);});d.appendChild(bar);
d.addEventListener('close',function(){d.remove();then(pick);});card.closest('.pd-app').appendChild(d);d.showModal();}
function startFixes(){if(!C.backup)return applyFixes('No backup plugin is active, so only changes that can be undone were made.');stage('Backing up…','Lifeboat is saving a backup of your database before anything changes…');
post('prasat_ai_fix',{stage:'backup'}).then(function(j){var d=j&&j.data||{};if(!j||!j.success){if(d.code==='no_key'){note.hidden=false;}return stopped(ERR[d.code]||'The backup could not start, so nothing was changed.');}
if(d.status==='none')return applyFixes('No backup plugin is active, so only changes that can be undone were made.');if(d.status==='done')return applyFixes('');if(d.status==='running')return waitBackup(d.id,Date.now());
renderFixes(C.fixes,'The backup could not start'+(d.message?' ('+d.message+')':'')+', so nothing was changed.');makePlan();});}
function waitBackup(id,t0,lost){setTimeout(function(){post('prasat_ai_fix',{stage:'backup_status',id:id}).then(function(j){var d=j&&j.data||{};if(d.code==='unreachable'&&(lost||0)<10)return waitBackup(id,t0,(lost||0)+1);if(d.status==='done')return applyFixes('');
if(d.status==='running'&&Date.now()-t0<900000){stage('Backing up…','Lifeboat is saving a backup before anything changes…'+(d.percent?' '+d.percent+'%':''));return waitBackup(id,t0);}
renderFixes(C.fixes,'The backup did not finish'+(d.message?' ('+d.message+')':'')+', so nothing was changed.');makePlan();});},2500);}
function applyFixes(first){stage('Fixing…','Making the fixes that are safe to make…');post('prasat_ai_fix',{stage:'apply'}).then(function(j){var d=j&&j.data||{};if(j&&j.success){C.fixes=d.fixes;if(d.check){C.last=d.check;show(d.check);}
var t=d.applied?((first||'Lifeboat backed up your database first.')+(d.check.score>d.before?' Score '+d.before+' → '+d.check.score+'.':(d.check.score===79||d.check.score===49?' The score stays at '+d.check.score+' until the '+(d.check.score===49?'critical':'high-priority')+' points are done.':''))+' Each change can be undone.'):'Nothing could be fixed automatically this time.';renderFixes(d.fixes,t);}else if(d.code==='unreachable'){renderFixes(C.fixes);return stopped('The connection was lost, so some changes may have been made. Reload this page to see them.');}else renderFixes(C.fixes,(ERR[d.code]||'The fixes could not run.')+' Nothing was changed.');makePlan();});}
function makePlan(){stage('Writing your plan…','The AI is writing a plan for what is left…');var busy=plan.querySelector('.pd-plan__busy');
post('prasat_ai_optimize',{}).then(function(j){var d=j&&j.data||{};if(d.check){C.last=d.check;show(d.check);}if(j&&j.success){C.plan=d.plan;renderPlan(d.plan);say('Done. Your plan is below.');label('Done');doneT=setTimeout(function(){label('Optimize with AI');},2400);}else{label('Optimize with AI');busy.textContent='';if(C.plan)renderPlan(C.plan);else if(!C.fixes||!C.fixes.length)plan.hidden=true;say(ERR[d.code]||'Smart AI Optimize could not finish. Please try again.');if(d.code==='invalid_premium_key'||d.code==='no_key'){note.hidden=false;}}}).then(function(){ai.removeAttribute('aria-busy');});}
if(ai)ai.addEventListener('click',function(){if(C.ai){optimize();return;}note.hidden=false;var inp=document.getElementById('pd-ai-key');if(inp)inp.focus();});
if(kf)kf.addEventListener('submit',function(e){e.preventDefault();var inp=document.getElementById('pd-ai-key'),btn=kf.querySelector('button');btn.setAttribute('aria-busy','true');post('prasat_ai_key',{key:inp.value}).then(function(j){if(j&&j.success){C.ai=true;inp.value='';note.hidden=true;keyline.hidden=false;say('Key saved. Click "Optimize with AI".');ai.focus();}else{say(ERR[j&&j.data&&j.data.code]||'Could not save the key.');}}).then(function(){btn.removeAttribute('aria-busy');});});
var rm=document.querySelector('.pd-ai__remove');if(rm)rm.addEventListener('click',function(){post('prasat_ai_key',{key:''}).then(function(j){if(j&&j.success){C.ai=false;C.plan=null;keyline.hidden=true;if(plan&&!(C.fixes&&C.fixes.length))plan.hidden=true;else if(plan){plan.querySelector('.pd-plan__summary').textContent='';plan.querySelector('.pd-plan__steps').textContent='';plan.querySelector('.pd-plan__meta').textContent='';}say('Premium key removed. You can still undo changes.');ai.focus();}});});
if(C.plan)renderPlan(C.plan);
if(C.fixes&&C.fixes.length)renderFixes(C.fixes);
back();window.addEventListener('pageshow',function(e){if(e.persisted)back();});document.addEventListener('visibilitychange',function(){if(document.visibilityState==='visible')back();});
})();
JS;
		}

		public static function render() {
			if ( ! current_user_can( self::CAP ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'default' ) );
			}
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$installed = get_plugins();
			$dash      = self::collect_dashboard();
			$last      = get_option( self::CHECK_OPTION );
			$checked   = is_array( $last ) && ! empty( $last['items'] );
			$new_tab   = '<span class="screen-reader-text"> (opens in a new tab)</span>';
			$lines     = array();
			$extra     = array();
			foreach ( $dash['tiles'] as $t ) {
				if ( ! isset( $lines[ $t['plugin'] ] ) ) {
					$lines[ $t['plugin'] ] = $t; // A plugin's first tile is its main one.
				} else {
					$extra[] = $t;
				}
			}
			$days = array();
			for ( $i = 6; $i >= 0; $i-- ) {
				$days[] = 0 === $i ? 'Today' : wp_date( 'D', time() - $i * DAY_IN_SECONDS );
			}
			?>
			<div class="wrap pd-app prasat-hub">
				<header class="pd-top">
					<div class="pd-top__id"><svg width="34" height="28" viewBox="8 7 48 40" aria-hidden="true" focusable="false"><rect x="25" y="9" width="14" height="6"/><rect x="20" y="18" width="24" height="6"/><rect x="15" y="27" width="34" height="6"/><rect x="10" y="36" width="44" height="6"/></svg><span>Prasat Digital</span></div>
					<nav aria-label="Prasat plugins">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ); ?>" aria-current="page">Overview</a>
						<?php foreach ( self::catalog() as $p ) : ?>
							<?php if ( is_plugin_active( $p['file'] ) ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $p['page'] ) ); ?>"><?php echo esc_html( strtok( $p['name'], ' ' ) ); ?></a><?php endif; ?>
						<?php endforeach; ?>
					</nav>
				</header>
				<div class="pd-one">
					<div class="pd-one__say">
						<h1>Your site is running. <span class="pd-one__need"><?php echo $checked ? '' : 'Let&rsquo;s see what it needs.'; ?></span></h1>
						<p class="pd-one__sub"><?php echo $checked ? '' : 'Start with a check. It only looks: nothing on your site is changed.'; ?></p>
						<div class="pd-ai">
							<div class="pd-ai__go">
								<button type="button" class="pd-ai-btn">
									<svg width="26" height="22" viewBox="0 0 26 22" aria-hidden="true" focusable="false"><path d="M14 4c.7 5.4 2.7 7.4 8 8-5.3.6-7.3 2.6-8 8-.7-5.4-2.7-7.4-8-8 5.3-.6 7.3-2.6 8-8z"/><path d="M5 1c.3 2.2 1 2.9 3.2 3.2C6 4.5 5.3 5.2 5 7.4 4.7 5.2 4 4.5 1.8 4.2 4 3.9 4.7 3.2 5 1z"/></svg>
									<span class="pd-ai-btn__label">Optimize with AI</span>
								</button>
								<span class="pd-ai__tag">Part of Prasat Premium</span>
							</div>
							<div class="pd-ai__note" id="pd-ai-note" tabindex="-1" hidden>
								<p>Smart AI Optimize is part of Prasat Premium. Add your Premium key to turn it on. <a href="<?php echo esc_url( self::SITE ); ?>" target="_blank" rel="noopener">Get Premium<?php echo $new_tab; // phpcs:ignore ?></a></p>
								<form class="pd-ai__key">
									<label for="pd-ai-key">Premium key</label>
									<span><input type="password" id="pd-ai-key" autocomplete="off" spellcheck="false" required minlength="16"><button type="submit" class="button">Save key</button></span>
								</form>
							</div>
							<p class="pd-ai__keyline"<?php echo '' === (string) get_option( self::AI_KEY_OPTION, '' ) ? ' hidden' : ''; ?>>Premium key added · <button type="button" class="pd-ai__remove">Remove</button></p>
							<p class="pd-ai__msg" role="status" aria-live="polite"></p>
						</div>
					</div>
					<section class="pd-step" id="pd-site-check" aria-labelledby="pd-step-t">
						<div class="pd-step__top">
							<span class="pd-step__place" role="status"><?php echo $checked ? '' : 'First step'; ?></span>
							<svg class="pd-step__mark" viewBox="8 7 48 40" role="img" aria-label="Not checked yet"><rect x="25" y="9" width="14" height="6"/><rect x="20" y="18" width="24" height="6"/><rect x="15" y="27" width="34" height="6"/><rect x="10" y="36" width="44" height="6"/></svg>
						</div>
						<div class="pd-step__text" aria-live="polite">
							<p class="pd-step__note"></p>
							<h2 class="pd-step__title" id="pd-step-t"><?php echo $checked ? '' : 'Check your website'; ?></h2>
							<p class="pd-step__why"><?php echo $checked ? '' : 'One click looks at security, backups, speed, search, images and WordPress itself.'; ?></p>
							<p class="pd-step__by"></p>
						</div>
						<div class="pd-step__do">
							<a class="button pd-step__go" href="#" hidden><span class="pd-step__label"></span><span class="screen-reader-text"></span></a>
							<button type="button" class="button pd-step__go pd-step__check"<?php echo $checked ? ' hidden' : ''; ?>>Check my website</button>
							<button type="button" class="button pd-step__later" hidden>Not now</button>
						</div>
					</section>
				</div>

				<section class="pd-card pd-plan" id="pd-ai-plan" aria-labelledby="pd-plan-t" hidden>
					<div class="pd-card__head"><h2 id="pd-plan-t">Your Smart AI plan</h2><span class="pd-plan__meta"></span></div>
					<div class="pd-plan__busy"></div>
					<div class="pd-fixed" hidden>
						<h3 id="pd-fixed-t" tabindex="-1">Fixed for you</h3>
						<p class="pd-fixed__note"></p>
						<ul class="pd-fixed__list"></ul>
					</div>
					<p class="pd-plan__summary"></p>
					<ol class="pd-plan__steps"></ol>
				</section>

				<hr class="wp-header-end"><?php /* WordPress puts notices here: below the answer, so it stays the first thing people see. */ ?>

				<?php if ( $dash['jobs'] ) : ?>
					<div class="pd-jobs">
						<?php foreach ( $dash['jobs'] as $j ) : ?>
							<section class="pd-card pd-job" data-pct="<?php echo (int) $j['percent']; ?>" data-title="<?php echo esc_attr( $j['title'] ); ?>" data-text="<?php echo esc_attr( isset( $j['text'] ) ? $j['text'] : '' ); ?>">
								<div class="pd-card__head"><h2><?php echo esc_html( $j['title'] ); ?></h2><a href="<?php echo esc_url( $j['url'] ); ?>">Open<span class="screen-reader-text">: <?php echo esc_html( $j['title'] ); ?></span></a></div>
								<div class="pd-progress pd-job__bar" data-pd-loader="1"><span style="width:<?php echo (int) $j['percent']; ?>%"></span></div>
							</section>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<section class="pd-parts" aria-labelledby="pd-parts-t">
					<div class="pd-parts__head">
						<h2 id="pd-parts-t">How each part is doing</h2>
						<div class="pd-parts__score"><p class="pd-check__status" role="status"></p><button type="button" class="button pd-check__run" hidden>Check again</button></div>
					</div>
					<div class="pd-parts__grid">
						<?php foreach ( self::catalog() as $id => $p ) : ?>
							<?php
							$t     = isset( $lines[ $id ] ) ? $lines[ $id ] : array();
							$on    = is_plugin_active( $p['file'] );
							$tone  = $on && isset( $t['tone'] ) && in_array( $t['tone'], array( 'ok', 'warn', 'bad' ), true ) ? $t['tone'] : 'muted';
							$short = strtok( $p['name'], ' ' );
							?>
							<div class="pd-part t-<?php echo esc_attr( $tone ); ?>">
								<h3><?php echo esc_html( $p['name'] ); ?></h3>
								<?php if ( $on ) : ?>
									<p><?php echo esc_html( self::part_line( $t ) ); ?></p>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $p['page'] ) ); ?>">Open <?php echo esc_html( $short ); ?></a>
								<?php elseif ( isset( $installed[ $p['file'] ] ) ) : ?>
									<p>Installed, but switched off.</p>
									<?php if ( current_user_can( 'activate_plugins' ) ) : ?>
										<a href="<?php echo esc_url( wp_nonce_url( admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $p['file'] ) ), 'activate-plugin_' . $p['file'] ) ); ?>">Switch on <?php echo esc_html( $short ); ?></a>
									<?php endif; ?>
								<?php else : ?>
									<p><?php echo esc_html( 'Not on this site. ' . $p['tag'] . '.' ); ?></p>
									<a href="<?php echo esc_url( self::plugin_url( $id ) ); ?>" target="_blank" rel="noopener">See <?php echo esc_html( $short ) . $new_tab; // phpcs:ignore ?></a>
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
					</div>
				</section>

				<details class="pd-more" id="pd-more-checks"<?php echo $checked ? '' : ' hidden'; ?>>
					<summary>All checks <span class="pd-more__count"></span></summary>
					<div class="pd-more__body pd-check__results"></div>
				</details>
				<details class="pd-more" id="pd-more-numbers">
					<summary>Numbers and activity <span>Last 7 days</span></summary>
					<div class="pd-more__body pd-facts">
						<?php foreach ( $extra as $t ) : ?>
							<p class="pd-facts__wide"><?php echo esc_html( self::part_line( $t ) ); ?><?php if ( ! empty( $t['url'] ) ) : ?> <a href="<?php echo esc_url( $t['url'] ); ?>">Open <?php echo esc_html( strtolower( isset( $t['area'] ) ? $t['area'] : 'it' ) ); ?></a><?php endif; ?></p>
						<?php endforeach; ?>
						<?php foreach ( $dash['charts'] as $c ) : ?>
							<?php
							$vals = array_map( 'intval', array_slice( array_pad( (array) $c['values'], -7, 0 ), -7 ) );
							$max  = max( 1, max( $vals ) );
							?>
							<section class="pd-card<?php echo isset( $c['tone'] ) && 'bad' === $c['tone'] ? ' c-bad' : ''; ?>">
								<div class="pd-card__head"><h3><?php echo esc_html( $c['title'] ); ?></h3><span><?php echo esc_html( isset( $c['summary'] ) ? $c['summary'] : '' ); ?></span></div>
								<div class="pd-chart__bars" role="img" aria-label="<?php echo esc_attr( $c['title'] . ': ' . implode( ', ', $vals ) ); ?>">
									<?php foreach ( $vals as $v ) : ?><span style="height:<?php echo (int) round( 110 * $v / $max ); ?>px" title="<?php echo esc_attr( number_format_i18n( $v ) ); ?>"></span><?php endforeach; ?>
								</div>
								<div class="pd-chart__days" aria-hidden="true"><?php foreach ( $days as $d ) : ?><span><?php echo esc_html( $d ); ?></span><?php endforeach; ?></div>
							</section>
						<?php endforeach; ?>
						<section class="pd-card pd-facts__wide">
							<div class="pd-card__head"><h3>Recent activity</h3><?php if ( isset( self::$registered['bastion'] ) ) : ?><a href="<?php echo esc_url( admin_url( 'admin.php?page=bastion-activity' ) ); ?>">Open the activity log</a><?php endif; ?></div>
							<?php if ( ! $dash['activity'] ) : ?>
								<p class="pd-check__status">Nothing yet. Security events, backups and updates appear here.</p>
							<?php else : ?>
								<ul class="pd-feed">
									<?php foreach ( $dash['activity'] as $a ) : ?>
										<?php $tone = isset( $a['tone'] ) && in_array( $a['tone'], array( 'ok', 'warn', 'bad' ), true ) ? $a['tone'] : 'brand'; ?>
										<li class="f-<?php echo esc_attr( $tone ); ?>"><span class="pd-feed__dot" aria-hidden="true"></span><span><?php echo esc_html( $a['text'] ); ?></span><time datetime="<?php echo esc_attr( gmdate( 'c', (int) $a['time'] ) ); ?>"><?php echo esc_html( human_time_diff( (int) $a['time'] ) ); ?> ago</time></li>
									<?php endforeach; ?>
								</ul>
							<?php endif; ?>
						</section>
					</div>
				</details>

				<footer class="pd-foot">
					<p>&ldquo;<?php echo esc_html( self::MOTTO ); ?>&rdquo; Made by Prasat Digital, founded by <?php echo esc_html( self::FOUNDER ); ?>.</p>
					<ul aria-label="Help and support">
						<li><a href="<?php echo esc_url( self::SITE ); ?>" target="_blank" rel="noopener">prasatdigital.com<?php echo $new_tab; // phpcs:ignore ?></a></li>
						<li><a href="https://t.me/prasatdigitalcambodia" target="_blank" rel="noopener">Telegram<?php echo $new_tab; // phpcs:ignore ?></a></li>
						<li><a href="https://www.facebook.com/prasatdigitalcambodia" target="_blank" rel="noopener">Facebook<?php echo $new_tab; // phpcs:ignore ?></a></li>
						<li><a href="tel:+85516777366">016 777 366</a></li>
					</ul>
				</footer>
			</div>
			<?php
		}

		/** One plain sentence about a plugin: its own 'line', or its number, label and note in a row. */
		private static function part_line( array $t ) {
			if ( ! empty( $t['line'] ) ) {
				return $t['line'];
			}
			$out = trim( ( isset( $t['value'] ) && '—' !== $t['value'] ? $t['value'] . ' ' : '' ) . ( isset( $t['label'] ) ? $t['label'] : '' ) );
			return $out . ( '' !== $out ? '. ' : '' ) . ( isset( $t['sub'] ) ? $t['sub'] : '' );
		}
	}
}
