<?php
/**
 * The applications list table (SPEC §9, F3).
 *
 * @package Performant\DealerApplications
 */

namespace Performant\DealerApplications\Admin;

use Performant\DealerApplications\Applications;
use Performant\DealerApplications\Approval;
use Performant\DealerApplications\Mailer;
use Performant\DealerApplications\Settings;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( \WP_List_Table::class ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Newest first, 20 a page, filtered by the `status` query arg. Every value is escaped on output.
 */
final class ApplicationsTable extends \WP_List_Table {

	public const PER_PAGE = 20;

	private const STATUSES = array( 'pending', 'approved', 'declined' );

	/**
	 * Row counts by status.
	 *
	 * @var array<string,int>
	 */
	private array $counts = array();

	/**
	 * Set up the table.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'application',
				'plural'   => 'applications',
				'ajax'     => false,
			)
		);
	}

	/**
	 * The status being shown: pending, approved, declined, or '' for all.
	 */
	public static function current_status(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only filter, checked against a fixed list.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( (string) $_GET['status'] ) ) : '';
		return in_array( $status, self::STATUSES, true ) ? $status : '';
	}

	/**
	 * Columns, in order.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return array(
			'cb'      => '<input type="checkbox" />',
			'name'    => __( 'Name', 'performant-dealer-applications' ),
			'company' => __( 'Company', 'performant-dealer-applications' ),
			'email'   => __( 'Email', 'performant-dealer-applications' ),
			'phone'   => __( 'Phone', 'performant-dealer-applications' ),
			'message' => __( 'Message', 'performant-dealer-applications' ),
			'status'  => __( 'Status', 'performant-dealer-applications' ),
			'date'    => __( 'Date', 'performant-dealer-applications' ),
		);
	}

	/**
	 * Load one page of rows and the counts for the views and the pager.
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'name' );
		$this->counts          = Applications::counts();
		$status                = self::current_status();
		$total                 = $this->counts[ '' === $status ? 'all' : $status ];

		$this->items = Applications::list( '' === $status ? null : $status, $this->get_pagenum(), self::PER_PAGE );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => self::PER_PAGE,
			)
		);
	}

	/**
	 * The "All | Pending | Approved | Declined" links.
	 *
	 * @return array<string,string>
	 */
	protected function get_views(): array {
		$labels  = array(
			''         => __( 'All', 'performant-dealer-applications' ),
			'pending'  => __( 'Pending', 'performant-dealer-applications' ),
			'approved' => __( 'Approved', 'performant-dealer-applications' ),
			'declined' => __( 'Declined', 'performant-dealer-applications' ),
		);
		$current = self::current_status();
		$views   = array();
		foreach ( $labels as $status => $label ) {
			$url              = add_query_arg( array( 'page' => ApplicationsScreen::SLUG ), admin_url( 'admin.php' ) );
			$url              = '' === $status ? $url : add_query_arg( 'status', $status, $url );
			$count            = $this->counts[ '' === $status ? 'all' : $status ] ?? 0;
			$views[ $status ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( $url ),
				$current === $status ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $count ) )
			);
		}
		return $views;
	}

	/**
	 * Views are keyed by status; WP_List_Table wants string keys, and '' is fine for "All".
	 */
	public function views(): void {
		$views = $this->get_views();
		echo '<ul class="subsubsub">';
		$parts = array();
		foreach ( $views as $key => $link ) {
			$parts[] = '<li class="' . esc_attr( '' === $key ? 'all' : (string) $key ) . '">' . $link . '</li>';
		}
		echo implode( ' | ', $parts ); // phpcs:ignore WordPress.Security.EscapeOutput -- each link was escaped above.
		echo '</ul>';
	}

	/**
	 * The bulk actions.
	 *
	 * @return array<string,string>
	 */
	protected function get_bulk_actions(): array {
		return array(
			'decline' => __( 'Decline', 'performant-dealer-applications' ),
			'delete'  => __( 'Delete', 'performant-dealer-applications' ),
		);
	}

	/**
	 * The Export CSV button, above the list, for the status being shown.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		$args = array( 'action' => CsvExport::ACTION );
		if ( '' !== self::current_status() ) {
			$args['status'] = self::current_status();
		}
		$url = wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), CsvExport::ACTION );
		echo '<div class="alignleft actions"><a href="' . esc_url( $url ) . '" class="button">' . esc_html__( 'Export CSV', 'performant-dealer-applications' ) . '</a></div>';
	}

	/**
	 * Text when there is nothing to list.
	 */
	public function no_items(): void {
		if ( '' === self::current_status() ) {
			esc_html_e( 'No applications yet. Put the form on a page with the Dealer application block.', 'performant-dealer-applications' );
			return;
		}
		esc_html_e( 'No applications with this status.', 'performant-dealer-applications' );
	}

	/**
	 * Checkbox column.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_cb( $item ): string {
		return '<input type="checkbox" name="ids[]" value="' . esc_attr( (string) $item['id'] ) . '" />';
	}

	/**
	 * Name, with the row actions.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_name( $item ): string {
		$url     = wp_nonce_url(
			add_query_arg(
				array(
					'action' => ApplicationsScreen::DELETE_ACTION,
					'id'     => $item['id'],
				),
				admin_url( 'admin-post.php' )
			),
			ApplicationsScreen::DELETE_ACTION
		);
		$actions = array(
			'delete' => '<a href="' . esc_url( $url ) . '" class="submitdelete">' . esc_html__( 'Delete', 'performant-dealer-applications' ) . '</a>',
		);
		return esc_html( (string) $item['name'] ) . $this->row_actions( $actions );
	}

	/**
	 * Email as a mailto link.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_email( $item ): string {
		$email = (string) $item['email'];
		return '<a href="' . esc_url( 'mailto:' . $email ) . '">' . esc_html( $email ) . '</a>';
	}

	/**
	 * The first 200 characters, with the full text in a details element when it is longer.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_message( $item ): string {
		$message = (string) $item['message'];
		if ( mb_strlen( $message ) <= 200 ) {
			$html = nl2br( esc_html( $message ) );
		} else {
			$html = '<details><summary>' . esc_html( mb_substr( $message, 0, 200 ) ) . '…</summary>'
				. nl2br( esc_html( $message ) ) . '</details>';
		}
		return $html . $this->answers( $item['extra'] ?? null );
	}

	/**
	 * One "Label: answer" line per stored extra answer (F9), both parts escaped.
	 *
	 * @param mixed $extra The row's decoded answers, or null.
	 */
	private function answers( $extra ): string {
		if ( ! is_array( $extra ) || array() === $extra ) {
			return '';
		}
		$html = '';
		foreach ( $extra as $answer ) {
			if ( ! is_array( $answer ) ) {
				continue;
			}
			$html .= '<div class="perfda-answer"><strong>' . esc_html( (string) ( $answer['label'] ?? '' ) ) . ':</strong> '
				. nl2br( esc_html( (string) ( $answer['value'] ?? '' ) ) ) . '</div>';
		}
		return $html;
	}

	/**
	 * Status label.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_status( $item ): string {
		$label = esc_html( ucfirst( (string) $item['status'] ) );
		if ( 'failed' === ( $item['mail_status'] ?? '' ) ) {
			$label .= $this->email_failed( (int) $item['id'] );
		}
		return 'pending' === $item['status'] ? $label . $this->decision_controls( (int) $item['id'] ) : $label;
	}

	/**
	 * "Email not sent" with the Send again action, which submits the row's own form (see row_forms()).
	 *
	 * @param int $id Application id.
	 */
	private function email_failed( int $id ): string {
		return '<br /><span class="perfda-mail-failed">' . esc_html__( 'Email not sent', 'performant-dealer-applications' ) . '</span>'
			. $this->row_actions(
				array(
					'resend' => '<button type="submit" class="button-link" form="' . esc_attr( 'perfda-resend-' . $id ) . '">'
						. esc_html__( 'Send again', 'performant-dealer-applications' ) . '</button>',
				),
				true
			);
	}

	/**
	 * The role select, the decline note and the Approve and Decline buttons of a pending row. They
	 * belong to a separate form (see row_forms()) because the list's own form cannot be nested.
	 *
	 * @param int $id Application id.
	 */
	private function decision_controls( int $id ): string {
		$roles = Settings::trade_roles();
		$form  = esc_attr( 'perfda-decide-' . $id );
		$names = wp_roles()->get_names();
		$html  = '<p class="description">' . esc_html__( 'Choose a trade role in Settings first.', 'performant-dealer-applications' ) . '</p>';
		if ( $roles ) {
			$options = '';
			foreach ( $roles as $role ) {
				$options .= '<option value="' . esc_attr( $role ) . '">' . esc_html( translate_user_role( (string) ( $names[ $role ] ?? $role ) ) ) . '</option>';
			}
			$html = '<p><label class="screen-reader-text" for="perfda-role-' . $id . '">' . esc_html__( 'Trade role', 'performant-dealer-applications' ) . '</label>'
				. '<select id="perfda-role-' . $id . '" name="perfda_role" form="' . $form . '">' . $options . '</select></p>';
		}
		return $html
			. '<p><label for="perfda-note-' . $id . '">' . esc_html__( 'Message to the applicant (optional, sent with Decline)', 'performant-dealer-applications' ) . '</label><br />'
			. '<textarea id="perfda-note-' . $id . '" name="perfda_note" form="' . $form . '" rows="2" maxlength="' . Approval::NOTE_MAX . '"></textarea></p>'
			. '<p><button type="submit" class="button button-primary" form="' . $form . '" name="action" value="' . esc_attr( Approval::APPROVE_ACTION ) . '"' . ( $roles ? '' : ' disabled' ) . '>'
			. esc_html__( 'Approve', 'performant-dealer-applications' ) . '</button> '
			. '<button type="submit" class="button" form="' . $form . '" name="action" value="' . esc_attr( Approval::DECLINE_ACTION ) . '">'
			. esc_html__( 'Decline', 'performant-dealer-applications' ) . '</button></p>';
	}

	/**
	 * One small form per pending row, printed after the list's own form.
	 */
	public function row_forms(): void {
		foreach ( $this->items as $item ) {
			$id = (int) $item['id'];
			if ( 'failed' === ( $item['mail_status'] ?? '' ) ) {
				echo '<form id="' . esc_attr( 'perfda-resend-' . $id ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
					. '<input type="hidden" name="action" value="perfda_resend" />'
					. '<input type="hidden" name="perfda_id" value="' . esc_attr( (string) $id ) . '" />'
					. '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( Mailer::resend_nonce_action( $id ) ) ) . '" /></form>';
			}
			if ( 'pending' !== $item['status'] ) {
				continue;
			}
			echo '<form id="' . esc_attr( 'perfda-decide-' . $id ) . '" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
				. '<input type="hidden" name="perfda_id" value="' . esc_attr( (string) $id ) . '" />'
				. '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( Approval::nonce_action( $id ) ) ) . '" /></form>';
		}
	}

	/**
	 * Date in the site's time zone.
	 *
	 * @param array<string,mixed> $item A row.
	 */
	protected function column_date( $item ): string {
		$time = strtotime( (string) $item['created_at'] . ' UTC' );
		if ( false === $time ) {
			return '';
		}
		return esc_html( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time ) );
	}

	/**
	 * Plain text columns.
	 *
	 * @param array<string,mixed> $item        A row.
	 * @param string              $column_name Column key.
	 */
	protected function column_default( $item, $column_name ): string {
		return esc_html( (string) ( $item[ $column_name ] ?? '' ) );
	}
}
