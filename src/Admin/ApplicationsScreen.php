<?php
/**
 * WooCommerce → Dealer Applications: the list and delete (SPEC §9, F3, F6).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Admin;

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\Approval;
use Performant\DealerApplications\Settings;

/**
 * One submenu with two tabs. Row delete goes through admin-post.php; bulk delete posts back to the
 * screen. Both check the nonce and the capability before touching a row.
 */
final class ApplicationsScreen {

	public const SLUG          = 'perfda-applications';
	public const DELETE_ACTION = 'perfda_delete';

	/**
	 * Hook the menu and the delete handlers. Called only in the admin.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_post_' . self::DELETE_ACTION, array( self::class, 'handle_delete' ) );
	}

	/**
	 * Add the submenu.
	 */
	public static function add_menu(): void {
		$hook = add_submenu_page(
			'woocommerce',
			__( 'Dealer Applications', 'performant-dealer-applications' ),
			__( 'Dealer Applications', 'performant-dealer-applications' ),
			Settings::capability(),
			self::SLUG,
			array( self::class, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'handle_bulk' ) );
		}
	}

	/**
	 * Bulk delete or decline from the list's form.
	 */
	public static function handle_bulk(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in bulk_and_redirect().
		$action = '';
		foreach ( array( 'action', 'action2' ) as $key ) {
			$posted = isset( $_POST[ $key ] ) ? sanitize_key( wp_unslash( (string) $_POST[ $key ] ) ) : '';
			if ( in_array( $posted, array( 'delete', 'decline' ), true ) ) {
				$action = $posted;
			}
		}
		if ( '' === $action ) {
			return;
		}
		$ids   = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_map( 'absint', wp_unslash( $_POST['ids'] ) ) : array();
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['_wpnonce'] ) ) : '';
		// phpcs:enable
		self::bulk_and_redirect( $action, $ids, wp_verify_nonce( $nonce, 'bulk-applications' ) );
	}

	/**
	 * Decline the ids, or die with 403 when the nonce or capability fails.
	 *
	 * @param string    $action delete or decline.
	 * @param int[]     $ids    Application ids.
	 * @param int|false $valid  Result of wp_verify_nonce().
	 */
	private static function bulk_and_redirect( string $action, array $ids, $valid ): void {
		if ( 'delete' === $action ) {
			self::delete_and_redirect( $ids, $valid );
		}
		if ( ! $valid || ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-dealer-applications' ), '', array( 'response' => 403 ) );
		}
		$declined = Approval::decline_many( $ids );
		Approval::flash(
			'success',
			sprintf(
				/* translators: %d: number of applications declined. */
				_n( '%d application declined.', '%d applications declined.', $declined, 'performant-dealer-applications' ),
				$declined
			)
		);
		wp_safe_redirect( add_query_arg( 'page', self::SLUG, admin_url( 'admin.php' ) ), 303 );
		exit;
	}

	/**
	 * Row delete, from admin-post.php.
	 */
	public static function handle_delete(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified in delete_and_redirect().
		$ids   = isset( $_REQUEST['id'] ) ? array( absint( wp_unslash( $_REQUEST['id'] ) ) ) : array();
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['_wpnonce'] ) ) : '';
		// phpcs:enable
		self::delete_and_redirect( $ids, wp_verify_nonce( $nonce, self::DELETE_ACTION ) );
	}

	/**
	 * Delete the ids, or die with 403 when the nonce or capability fails.
	 *
	 * @param int[]     $ids   Application ids.
	 * @param int|false $valid Result of wp_verify_nonce().
	 */
	private static function delete_and_redirect( array $ids, $valid ): void {
		if ( ! $valid || ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-dealer-applications' ), '', array( 'response' => 403 ) );
		}
		$deleted = 0;
		foreach ( array_unique( array_filter( $ids ) ) as $id ) {
			if ( Applications::delete( $id ) ) {
				++$deleted;
			}
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::SLUG,
					'perfda_gone' => $deleted,
					'status'      => ApplicationsTable::current_status(),
				),
				admin_url( 'admin.php' )
			),
			303
		);
		exit;
	}

	/**
	 * Print the screen.
	 */
	public static function render(): void {
		if ( ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-dealer-applications' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only tab choice.
		$tab = isset( $_GET['tab'] ) && 'settings' === $_GET['tab'] && current_user_can( 'manage_options' ) ? 'settings' : 'applications';

		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html__( 'Dealer Applications', 'performant-dealer-applications' ) . '</h1><hr class="wp-header-end">';
		self::tabs( $tab );
		if ( 'settings' === $tab ) {
			SettingsScreen::render();
		} else {
			self::render_list();
		}
		echo '</div>';
	}

	/**
	 * The tab links; Settings only for users who can manage options.
	 *
	 * @param string $current The open tab.
	 */
	private static function tabs( string $current ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$base = add_query_arg( 'page', self::SLUG, admin_url( 'admin.php' ) );
		$tabs = array(
			'applications' => array( __( 'Applications', 'performant-dealer-applications' ), $base ),
			'settings'     => array( __( 'Settings', 'performant-dealer-applications' ), add_query_arg( 'tab', 'settings', $base ) ),
		);
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as $key => $tab ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( $tab[1] ),
				$key === $current ? ' nav-tab-active' : '',
				esc_html( $tab[0] )
			);
		}
		echo '</nav>';
	}

	/**
	 * Notices, views and the table.
	 */
	private static function render_list(): void {
		$flash = Approval::take_flash();
		if ( $flash ) {
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				esc_attr( $flash['type'] ),
				esc_html( $flash['message'] )
			);
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only prints a count.
		if ( isset( $_GET['perfda_gone'] ) ) {
			$gone = absint( wp_unslash( $_GET['perfda_gone'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$text = sprintf(
				/* translators: %d: number of applications deleted. */
				_n( '%d application deleted.', '%d applications deleted.', $gone, 'performant-dealer-applications' ),
				$gone
			);
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
		}
		if ( Applications::is_full() ) {
			echo '<div class="notice notice-warning"><p>'
				. sprintf(
					/* translators: %s: the most applications the table holds, formatted. */
					esc_html__( 'You have %s applications, so the form is closed. Delete declined applications to open it again.', 'performant-dealer-applications' ),
					esc_html( number_format_i18n( Applications::CAP ) )
				)
				. '</p></div>';
		}

		$table = new ApplicationsTable();
		$table->prepare_items();
		$table->views();
		echo '<form method="post">';
		$table->display();
		echo '</form>';
		$table->row_forms();
	}
}
