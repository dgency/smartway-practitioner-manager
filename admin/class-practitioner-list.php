<?php
/**
 * List table of practitioner applications (All Practitioner page).
 *
 * @package Smartway_Practitioner_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Paginated, sortable list read with SPM_Applications::query() (one page of rows plus a COUNT).
 *
 * The table sits in one POST form to admin-post.php (action spm_bulk). That handler runs bulk actions, and
 * for search, date filter and the page box it only redirects back to this GET screen, so nothing changes
 * state without a nonce, the capability and an explicit bulk action.
 *
 * Approve/Reopen row buttons submit small hidden forms printed after the table (print_row_forms()),
 * linked with the HTML form attribute, because forms cannot be nested.
 */
class SPM_Practitioner_List extends WP_List_Table {

	/**
	 * all | pending.
	 *
	 * @var string
	 */
	protected $list_mode = 'all';

	/**
	 * Sanitized filters of this request (see SPM_Admin_Menu::sanitize_filters()).
	 *
	 * @var array
	 */
	protected $filters = array();

	/**
	 * Hidden row forms to print after the table: key => array( action, id, confirm ).
	 *
	 * @var array
	 */
	protected $row_forms = array();

	/**
	 * Constructor.
	 *
	 * @param array $args Optional 'screen'.
	 */
	public function __construct( $args = array() ) {
		parent::__construct(
			array(
				'singular' => 'spm_application',
				'plural'   => 'spm_applications',
				'ajax'     => false,
				'screen'   => isset( $args['screen'] ) ? $args['screen'] : null,
			)
		);
		$this->filters = SPM_Admin_Menu::sanitize_filters( wp_unslash( $_GET ), $this->list_mode ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Sanitized filters.
	 *
	 * @return array
	 */
	public function get_filters() {
		return $this->filters;
	}

	/**
	 * Whether a search or date filter is active.
	 *
	 * @return bool
	 */
	public function has_filters() {
		return '' !== $this->filters['s'] || '' !== $this->filters['date_from'] || '' !== $this->filters['date_to'] || '' !== $this->filters['flag'];
	}

	/**
	 * Columns.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'cb'            => '<input type="checkbox" />',
			'id'            => __( 'ID', 'smartway-practitioner-manager' ),
			'name'          => __( 'Full name', 'smartway-practitioner-manager' ),
			'email'         => __( 'Email', 'smartway-practitioner-manager' ),
			'phone'         => __( 'Phone', 'smartway-practitioner-manager' ),
			'profession'    => __( 'Profession', 'smartway-practitioner-manager' ),
			'business_name' => __( 'Practice name', 'smartway-practitioner-manager' ),
			'submitted_at'  => __( 'Registered', 'smartway-practitioner-manager' ),
			'status'        => __( 'Status', 'smartway-practitioner-manager' ),
			'updated_at'    => __( 'Last updated', 'smartway-practitioner-manager' ),
		);
	}

	/**
	 * Sortable columns (keys are SPM_Applications::query() orderby values).
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'id'            => array( 'id', true ),
			'name'          => array( 'name', false ),
			'email'         => array( 'email', false ),
			'profession'    => array( 'profession', false ),
			'business_name' => array( 'business_name', false ),
			'submitted_at'  => array( 'submitted_at', true ),
			'status'        => array( 'status', false ),
			'updated_at'    => array( 'updated_at', true ),
		);
	}

	/**
	 * Primary column (row actions, responsive toggle).
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'name';
	}

	/**
	 * Bulk actions.
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		return array(
			'approve' => __( 'Approve', 'smartway-practitioner-manager' ),
			'decline' => __( 'Decline', 'smartway-practitioner-manager' ),
		);
	}

	/**
	 * Loads one page of rows.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$per_page = max( 1, min( 100, (int) $this->get_items_per_page( SPM_Admin_Menu::PER_PAGE, 20 ) ) );
		$paged    = $this->get_pagenum();
		$args     = array(
			'status'    => $this->filters['status'],
			'search'    => $this->filters['s'],
			'date_from' => $this->filters['date_from'],
			'date_to'   => $this->filters['date_to'],
			'flag'      => $this->filters['flag'],
			'orderby'   => '' !== $this->filters['orderby'] ? $this->filters['orderby'] : 'submitted_at',
			'order'     => '' !== $this->filters['order'] ? strtoupper( $this->filters['order'] ) : 'DESC',
			'per_page'  => $per_page,
			'paged'     => $paged,
		);

		$result = $this->run_query( $args );
		$total  = $result['total'];

		// After approvals the last page can disappear: show the new last page instead of an empty one.
		if ( empty( $result['items'] ) && $total > 0 && $paged > 1 ) {
			$args['paged'] = (int) ceil( $total / $per_page );
			$result        = $this->run_query( $args );
			$total         = $result['total'];
		}

		$this->items = $result['items'];
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	/**
	 * SPM_Applications::query() with a safe shape.
	 *
	 * @param array $args Query args.
	 * @return array items (objects), total (int).
	 */
	protected function run_query( array $args ) {
		$result = class_exists( 'SPM_Applications' ) ? SPM_Applications::query( $args ) : array();
		$items  = ( is_array( $result ) && isset( $result['items'] ) && is_array( $result['items'] ) ) ? $result['items'] : array();
		$items  = array_values( array_filter( array_map( array( $this, 'to_object' ), $items ) ) );
		return array(
			'items' => $items,
			'total' => ( is_array( $result ) && isset( $result['total'] ) ) ? (int) $result['total'] : 0,
		);
	}

	/**
	 * Row as object.
	 *
	 * @param mixed $row Row.
	 * @return object|null
	 */
	protected function to_object( $row ) {
		if ( is_array( $row ) ) {
			$row = (object) $row;
		}
		return ( is_object( $row ) && isset( $row->id ) ) ? $row : null;
	}

	/**
	 * Status views: All | Pending | Approved | Declined with counts.
	 *
	 * @return array
	 */
	protected function get_views() {
		$counts = SPM_Admin_Menu::get_counts();
		$views  = array();
		$items  = array( 'all' => __( 'All', 'smartway-practitioner-manager' ) ) + SPM_Admin_Menu::status_labels();
		foreach ( $items as $key => $label ) {
			$status  = 'all' === $key ? '' : $key;
			$count   = 'all' === $key ? $counts['total'] : $counts[ $key ];
			$current = $status === $this->filters['status'];
			$views[ $key ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( SPM_Admin_Menu::url( array( 'status' => $status ) ) ),
				$current ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $count ) )
			);
		}
		return $views;
	}

	/**
	 * Bulk selector (named spm_bulk_action so it never collides with admin-post's "action"),
	 * plus the "Email applicants" checkbox that applies to Decline.
	 *
	 * @param string $which top | bottom.
	 * @return void
	 */
	protected function bulk_actions( $which = '' ) {
		$actions = $this->get_bulk_actions();
		if ( empty( $actions ) ) {
			return;
		}
		$suffix = 'top' === $which ? '' : '2';
		$id     = 'spm-bulk-action-' . ( 'top' === $which ? 'top' : 'bottom' );
		$labels = array(
			/* translators: %d: number of selected applications */
			'approve' => __( 'Approve %d selected application(s)? Each applicant gets the practitioner role (wholesale prices) and the approval email.', 'smartway-practitioner-manager' ),
			/* translators: %d: number of selected applications */
			'decline' => __( 'Decline %d selected application(s)? No reason is sent with a bulk decline.', 'smartway-practitioner-manager' ),
		);

		echo '<label for="' . esc_attr( $id ) . '" class="screen-reader-text">' . esc_html__( 'Select bulk action', 'smartway-practitioner-manager' ) . '</label>';
		echo '<select name="spm_bulk_action' . esc_attr( $suffix ) . '" id="' . esc_attr( $id ) . '" class="spm-bulk-select">';
		echo '<option value="">' . esc_html__( 'Bulk actions', 'smartway-practitioner-manager' ) . '</option>';
		foreach ( $actions as $key => $label ) {
			$confirm = isset( $labels[ $key ] ) ? $labels[ $key ] : '';
			echo '<option value="' . esc_attr( $key ) . '" data-confirm="' . esc_attr( $confirm ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		echo '<label class="spm-bulk-notify" data-spm-notify-for="spm_bulk_action' . esc_attr( $suffix ) . '">';
		echo '<input type="checkbox" name="spm_bulk_notify' . esc_attr( $suffix ) . '" value="1"' . checked( SPM_Admin_Menu::decline_email_default(), true, false ) . ' /> ';
		echo esc_html__( 'Email applicants', 'smartway-practitioner-manager' ) . '</label>';
		submit_button( __( 'Apply', 'smartway-practitioner-manager' ), 'action', 'spm_doaction' . $suffix, false, array( 'id' => 'spm-doaction' . $suffix ) );
	}

	/**
	 * Date filter (From / To) above the table.
	 *
	 * @param string $which top | bottom.
	 * @return void
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		echo '<div class="alignleft actions spm-date-filter">';
		echo '<label for="spm-date-from">' . esc_html__( 'From', 'smartway-practitioner-manager' ) . '</label> ';
		echo '<input type="date" id="spm-date-from" name="date_from" value="' . esc_attr( $this->filters['date_from'] ) . '" /> ';
		echo '<label for="spm-date-to">' . esc_html__( 'To', 'smartway-practitioner-manager' ) . '</label> ';
		echo '<input type="date" id="spm-date-to" name="date_to" value="' . esc_attr( $this->filters['date_to'] ) . '" /> ';
		submit_button( __( 'Filter', 'smartway-practitioner-manager' ), '', 'spm_filter', false, array( 'id' => 'spm-filter-submit' ) );
		if ( '' !== $this->filters['flag'] ) {
			echo ' <span class="spm-flag">' . esc_html( 'any' === $this->filters['flag'] ? __( 'Needs a check', 'smartway-practitioner-manager' ) : SPM_Admin_Menu::flag_label( $this->filters['flag'] ) ) . '</span>';
		}
		if ( $this->has_filters() ) {
			$clear = SPM_Admin_Menu::list_url( $this->list_mode, array( 'status' => 'pending' === $this->list_mode ? '' : $this->filters['status'] ) );
			echo ' <a class="spm-clear-filters" href="' . esc_url( $clear ) . '">' . esc_html__( 'Clear filters', 'smartway-practitioner-manager' ) . '</a>';
		}
		echo '</div>';
	}

	/**
	 * Hidden fields of the list form (print inside the form, before the table).
	 *
	 * @return void
	 */
	public function hidden_fields() {
		echo '<input type="hidden" name="action" value="spm_bulk" />';
		echo SPM_Admin_Menu::nonce_fields( 'spm_bulk', 'spm_bulk_nonce' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in nonce_fields().
		echo '<input type="hidden" name="spm_page" value="' . esc_attr( 'pending' === $this->list_mode ? SPM_Admin_Menu::SLUG_PENDING : SPM_Admin_Menu::SLUG ) . '" />';
		echo '<input type="hidden" name="spm_status" value="' . esc_attr( $this->filters['status'] ) . '" />';
		echo '<input type="hidden" name="spm_orderby" value="' . esc_attr( $this->filters['orderby'] ) . '" />';
		echo '<input type="hidden" name="spm_order" value="' . esc_attr( $this->filters['order'] ) . '" />';
		echo '<input type="hidden" name="spm_flag" value="' . esc_attr( $this->filters['flag'] ) . '" />';
		echo '<input type="hidden" name="spm_cur_paged" value="' . (int) $this->get_pagenum() . '" />';
	}

	/**
	 * Empty state.
	 *
	 * @return void
	 */
	public function no_items() {
		if ( $this->has_filters() ) {
			esc_html_e( 'No applications match your search or dates.', 'smartway-practitioner-manager' );
			return;
		}
		if ( 'pending' === $this->filters['status'] ) {
			esc_html_e( 'No applications are waiting for review.', 'smartway-practitioner-manager' );
			return;
		}
		if ( '' !== $this->filters['status'] ) {
			esc_html_e( 'No applications with this status.', 'smartway-practitioner-manager' );
			return;
		}
		esc_html_e( 'No practitioner applications yet.', 'smartway-practitioner-manager' );
	}

	/* ---------------------------------------------------------------------
	 * Columns
	 * ------------------------------------------------------------------- */

	/**
	 * Checkbox.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_cb( $item ) {
		$id = (int) $item->id;
		return '<label class="screen-reader-text" for="spm-cb-' . $id . '">'
			/* translators: %s: application reference */
			. esc_html( sprintf( __( 'Select %s', 'smartway-practitioner-manager' ), $this->reference( $item ) ) )
			. '</label><input type="checkbox" id="spm-cb-' . $id . '" name="ids[]" value="' . $id . '" />';
	}

	/**
	 * Reference (PR-00012) linking to the details.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_id( $item ) {
		return '<a href="' . esc_url( SPM_Admin_Menu::view_url( $item->id, $this->list_mode ) ) . '">' . esc_html( $this->reference( $item ) ) . '</a>';
	}

	/**
	 * Full name (+ review flag). Row actions come from handle_row_actions().
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function column_name( $item ) {
		$name = $this->full_name( $item );
		$html = '<strong><a class="row-title" href="' . esc_url( SPM_Admin_Menu::view_url( $item->id, $this->list_mode ) ) . '">' . esc_html( $name ) . '</a></strong>';
		if ( ! empty( $item->flag ) ) {
			$html .= ' <span class="spm-flag" title="' . esc_attr( SPM_Admin_Menu::flag_help( $item->flag ) ) . '">' . esc_html( SPM_Admin_Menu::flag_label( $item->flag ) ) . '</span>';
		}
		return $html;
	}

	/**
	 * Other columns.
	 *
	 * @param object $item        Row.
	 * @param string $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'email':
				$email = isset( $item->email ) ? (string) $item->email : '';
				return '' === $email ? '—' : '<a href="' . esc_url( 'mailto:' . $email ) . '">' . esc_html( $email ) . '</a>';
			case 'phone':
			case 'profession':
			case 'business_name':
				$value = isset( $item->$column_name ) ? (string) $item->$column_name : '';
				return '' === $value ? '—' : esc_html( $value );
			case 'submitted_at':
				$date = SPM_Admin_Menu::registered_label( $item );
				return '' === $date ? '—' : esc_html( $date );
			case 'updated_at':
				$date = SPM_Admin_Menu::format_date( isset( $item->$column_name ) ? $item->$column_name : '' );
				return '' === $date ? '—' : esc_html( $date );
			case 'status':
				return SPM_Admin_Menu::status_badge( isset( $item->status ) ? $item->status : '' );
		}
		return '';
	}

	/**
	 * Row actions on the primary column.
	 *
	 * @param object $item        Row.
	 * @param string $column_name Column.
	 * @param string $primary     Primary column.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ) {
		if ( $primary !== $column_name ) {
			return '';
		}
		return $this->row_actions( $this->row_action_links( $item ) );
	}

	/**
	 * View · Approve · Decline (pending) / View · Revoke (approved) / View · Reopen (declined).
	 *
	 * @param object $item Row.
	 * @return array
	 */
	protected function row_action_links( $item ) {
		$view    = SPM_Admin_Menu::view_url( $item->id, $this->list_mode );
		$actions = array(
			'view' => '<a href="' . esc_url( $view ) . '">' . esc_html__( 'View', 'smartway-practitioner-manager' ) . '</a>',
		);
		switch ( (string) $item->status ) {
			case 'pending':
				$actions['approve'] = $this->form_button( 'approve', $item, __( 'Approve', 'smartway-practitioner-manager' ), 'button-link spm-link-button' );
				$actions['decline'] = '<a href="' . esc_url( $view . '#spm-decline' ) . '">' . esc_html__( 'Decline', 'smartway-practitioner-manager' ) . '</a>';
				break;
			case 'approved':
				$actions['revoke'] = '<a href="' . esc_url( $view . '#spm-revoke' ) . '">' . esc_html__( 'Revoke', 'smartway-practitioner-manager' ) . '</a>';
				break;
			case 'declined':
				$actions['reopen'] = $this->form_button( 'reopen', $item, __( 'Reopen', 'smartway-practitioner-manager' ), 'button-link spm-link-button' );
				break;
		}
		return $actions;
	}

	/**
	 * A submit button tied (form attribute) to a hidden row form printed after the table.
	 *
	 * @param string $action approve | reopen.
	 * @param object $item   Row.
	 * @param string $label  Button label.
	 * @param string $class  Button classes.
	 * @return string
	 */
	protected function form_button( $action, $item, $label, $class ) {
		$id  = (int) $item->id;
		$key = $action . '-' . $id;
		if ( ! isset( $this->row_forms[ $key ] ) ) {
			$who = $this->reference( $item ) . ' (' . $this->full_name( $item ) . ')';
			if ( 'approve' === $action ) {
				/* translators: %s: reference and name */
				$confirm = sprintf( __( 'Approve %s? The applicant gets the practitioner role (wholesale prices) and the approval email.', 'smartway-practitioner-manager' ), $who );
			} else {
				/* translators: %s: reference and name */
				$confirm = sprintf( __( 'Reopen %s? It moves back to pending. No email is sent.', 'smartway-practitioner-manager' ), $who );
			}
			$this->row_forms[ $key ] = array(
				'action'  => $action,
				'id'      => $id,
				'confirm' => $confirm,
			);
		}
		return '<button type="submit" form="spm-rf-' . esc_attr( $key ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button>';
	}

	/**
	 * Prints the hidden row forms. Call after the list form is closed.
	 *
	 * @return void
	 */
	public function print_row_forms() {
		if ( empty( $this->row_forms ) ) {
			return;
		}
		$post_url = admin_url( 'admin-post.php' );
		$referer  = SPM_Admin_Menu::current_uri();
		echo '<div class="spm-row-forms">';
		foreach ( $this->row_forms as $key => $form ) {
			echo '<form id="spm-rf-' . esc_attr( $key ) . '" class="spm-form spm-row-form" method="post" action="' . esc_url( $post_url ) . '" data-spm-confirm="' . esc_attr( $form['confirm'] ) . '" hidden>';
			echo '<input type="hidden" name="action" value="' . esc_attr( 'spm_' . $form['action'] ) . '" />';
			echo '<input type="hidden" name="id" value="' . (int) $form['id'] . '" />';
			echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'spm_action_' . (int) $form['id'] ) ) . '" />';
			echo '<input type="hidden" name="_wp_http_referer" value="' . esc_attr( $referer ) . '" />';
			echo '</form>';
		}
		echo '</div>';
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------- */

	/**
	 * PR-00012.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function reference( $item ) {
		if ( class_exists( 'SPM_Applications' ) ) {
			return (string) SPM_Applications::reference( $item );
		}
		return 'PR-' . str_pad( (string) (int) $item->id, 5, '0', STR_PAD_LEFT );
	}

	/**
	 * Full name, or the email, or a placeholder.
	 *
	 * @param object $item Row.
	 * @return string
	 */
	protected function full_name( $item ) {
		$name = class_exists( 'SPM_Applications' ) ? trim( (string) SPM_Applications::full_name( $item ) ) : '';
		if ( '' === $name ) {
			$name = isset( $item->email ) ? trim( (string) $item->email ) : '';
		}
		return '' !== $name ? $name : __( '(no name)', 'smartway-practitioner-manager' );
	}
}
