<?php
/**
 * GG_One_Copy — one copy of each Gather Grove plugin at a time.
 *
 * The same plugin can be installed twice, in two folders with the same main
 * file name. WordPress loads the plugin being activated on top of the ones
 * already running: the new copy then read the running copy's constants, looked
 * for its own files in the other folder and died, so it could not be turned on.
 * And deleting a leftover copy ran the opt-in data wipe on the data the other
 * copy was using.
 *
 * Every main plugin file asks first, above everything else it does:
 *
 *     require_once __DIR__ . '/vendor/gather-grove-core/gg-one-copy.php';
 *     if ( ! GG_One_Copy::claim( __FILE__, defined( 'MY_PLUGIN_FILE' ), $takes_over ) ) {
 *         return;
 *     }
 *
 * and every uninstall routine asks before it deletes anything:
 *
 *     if ( GG_One_Copy::another_copy_installed( 'gather-grove-example' ) ) {
 *         return;
 *     }
 *
 * tooling/check-conventions.sh fails a plugin that skips either one.
 *
 * ⚠ Like GG_Core_Loader this contract is FROZEN: the first plugin to load wins
 * the class for the whole request, so it may be older than its caller. Only
 * ever add to it, never change what a method takes or returns.
 *
 * @package GatherGrove\Core
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'GG_One_Copy', false ) ) {

	/**
	 * Decides which copy of a plugin runs.
	 */
	final class GG_One_Copy {

		/** Followed by the main file name: the copy whose activation is unfinished. */
		public const PENDING_OPTION = 'gather_grove_finish_activation_';

		/**
		 * May this copy load? When another one already runs, the answer is no,
		 * and turning this one on then either replaces that copy or is refused.
		 *
		 * @param string $file       The calling copy's main file.
		 * @param bool   $running    Is another copy loaded already? Pass a
		 *                           defined() check on one of the plugin's own
		 *                           constants: an older copy knows no other sign.
		 * @param bool   $takes_over Does this copy replace a running one when it
		 *                           is turned on? False for the free builds.
		 */
		public static function claim( string $file, bool $running, bool $takes_over ): bool {
			$basename = plugin_basename( $file );

			if ( ! $running ) {
				if ( $takes_over ) {
					add_action( 'admin_init', static fn() => self::settle( $basename ), 1 );
				}
				return true;
			}

			if ( $takes_over ) {
				register_activation_hook(
					$file,
					static function () use ( $basename ): void {
						self::turn_off_others( $basename );
						update_option( self::PENDING_OPTION . basename( $basename, '.php' ), $basename );
					}
				);
				// Both were already on: a restored backup, a network-wide copy.
				add_action(
					'admin_init',
					static function () use ( $basename ): void {
						if ( is_plugin_active( $basename ) ) {
							self::turn_off_others( $basename );
						}
					}
				);
			} else {
				// Priority 0: the running copy may listen for this too, and turn
				// itself off before we could refuse.
				add_action( 'activate_' . $basename, static fn() => self::refuse( $file ), 0 );
			}

			return false;
		}

		/**
		 * Is another copy still installed, on or off? Then uninstalling this one
		 * must leave the data alone. During an uninstall the copy being deleted
		 * is still on disk, so one copy means it is the last.
		 *
		 * @param string      $slug        The main file name without .php.
		 * @param string|null $plugins_dir The plugins folder; null for the site's.
		 */
		public static function another_copy_installed( string $slug, ?string $plugins_dir = null ): bool {
			return count( (array) glob( ( $plugins_dir ?? WP_PLUGIN_DIR ) . '/*/' . $slug . '.php' ) ) > 1;
		}

		/**
		 * On the first admin request where this is the only copy loaded: finish
		 * the activation that could not run while the other one was.
		 *
		 * @param string $basename This copy's basename.
		 */
		private static function settle( string $basename ): void {
			self::turn_off_others( $basename );

			// Not on admin-ajax, which visitors reach too: this runs once, and
			// some listeners need someone who can activate plugins.
			$option = self::PENDING_OPTION . basename( $basename, '.php' );
			if ( wp_doing_ajax() || ! current_user_can( 'activate_plugins' ) || get_option( $option ) !== $basename ) {
				return;
			}

			delete_option( $option );
			// The hook WordPress fired before this copy could load.
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- WordPress's own activate_{plugin} hook.
			do_action( 'activate_' . $basename, false );
		}

		/**
		 * Turns off every active copy but this one. Silent: the deactivation
		 * hook would clear the cron events the remaining copy needs.
		 *
		 * @param string $keep Basename of the copy that stays on.
		 */
		private static function turn_off_others( string $keep ): void {
			$active = array_merge(
				(array) get_option( 'active_plugins', array() ),
				array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) )
			);
			$others = array_filter(
				$active,
				static fn( $plugin ): bool => is_string( $plugin ) && $plugin !== $keep && basename( $plugin ) === basename( $keep )
			);

			if ( array() !== $others ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
				deactivate_plugins( array_values( $others ), true );
			}
		}

		/**
		 * Stops the activation and says why.
		 *
		 * @param string $file The refused copy's main file.
		 */
		private static function refuse( string $file ): void {
			$header = get_file_data( $file, array( 'Name' => 'Plugin Name' ) );
			$name   = (string) $header['Name'];

			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: plugin name. */
						__( 'Another copy of %s is already on, so this one was not turned on. To use this copy instead, turn the other one off first.', 'gather-grove-core' ),
						$name
					)
				),
				esc_html(
					sprintf(
						/* translators: %s: plugin name. */
						__( '%s is already on', 'gather-grove-core' ),
						$name
					)
				),
				array( 'back_link' => true )
			);
		}
	}
}
