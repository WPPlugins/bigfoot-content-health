<?php
namespace Bigfoot\ContentHealth\Admin;

use Bigfoot\ContentHealth\Domain\ContentLifecycle;
use Bigfoot\ContentHealth\Domain\Finding;
use Bigfoot\ContentHealth\Domain\FindingStatus;
use Bigfoot\ContentHealth\Infrastructure\FindingRepository;
use Bigfoot\ContentHealth\Infrastructure\ReviewRepository;
use Bigfoot\ContentHealth\Infrastructure\ScanStateRepository;
use Bigfoot\ContentHealth\Scanning\CheckRegistry;
use Bigfoot\ContentHealth\Scanning\ScanCoordinator;
use Bigfoot\ContentHealth\Scanning\ScanService;
use Bigfoot\ContentHealth\Scanning\Scanner;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AdminMenu {
	private const PER_PAGE = 25;
	private const SCAN_SCRIPT_HANDLE = 'ibfbch-scan-runner';

	private array $scan_page_hooks = array();

	private Scanner $scanner;
	private FindingRepository $findings;
	private ReviewRepository $reviews;
	private ScanStateRepository $scan_state;
	private ScanService $scan_service;
	private ScanCoordinator $coordinator;
	private ContentLifecycle $lifecycle;
	private CheckRegistry $registry;

	public function __construct(
		Scanner $scanner,
		FindingRepository $findings,
		ReviewRepository $reviews,
		ScanStateRepository $scan_state,
		ScanService $scan_service,
		ContentLifecycle $lifecycle,
		CheckRegistry $registry,
		ScanCoordinator $coordinator
	) {
		$this->scanner      = $scanner;
		$this->findings     = $findings;
		$this->reviews      = $reviews;
		$this->scan_state   = $scan_state;
		$this->scan_service = $scan_service;
		$this->lifecycle    = $lifecycle;
		$this->registry     = $registry;
		$this->coordinator = $coordinator;
	}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scan_script' ) );
		add_action( 'admin_post_ibfbch_recheck', array( $this, 'handle_recheck' ) );
		add_action( 'admin_post_ibfbch_scan_step', array( $this, 'handle_scan_step' ) );
		add_action( 'admin_post_ibfbch_scan_cancel', array( $this, 'handle_scan_cancel' ) );
		add_action( 'wp_ajax_ibfbch_scan_step', array( $this, 'ajax_scan_step' ) );
		add_action( 'wp_ajax_ibfbch_scan_status', array( $this, 'ajax_scan_status' ) );
		add_action( 'wp_ajax_ibfbch_scan_cancel', array( $this, 'ajax_scan_cancel' ) );
		add_action( 'admin_post_ibfbch_mark_reviewed', array( $this, 'handle_mark_reviewed' ) );
		add_action( 'admin_post_ibfbch_accept_finding', array( $this, 'handle_accept_finding' ) );
	}

	public function add_menu(): void {
		$overview_hook = add_menu_page(
			__( 'Bigfoot Content Health', 'bigfoot-content-health' ),
			__( 'Content Health', 'bigfoot-content-health' ),
			'edit_pages',
			'ibfbch-content-health',
			array( $this, 'render_overview_page' ),
			'dashicons-visibility',
			58
		);

		$overview_submenu_hook = add_submenu_page(
			'ibfbch-content-health',
			__( 'Overview', 'bigfoot-content-health' ),
			__( 'Overview', 'bigfoot-content-health' ),
			'edit_pages',
			'ibfbch-content-health',
			array( $this, 'render_overview_page' )
		);

		$findings_hook = add_submenu_page(
			'ibfbch-content-health',
			__( 'Findings', 'bigfoot-content-health' ),
			__( 'Findings', 'bigfoot-content-health' ),
			'edit_pages',
			'ibfbch-findings',
			array( $this, 'render_findings_page' )
		);

		$inventory_hook = add_submenu_page(
			'ibfbch-content-health',
			__( 'All Content', 'bigfoot-content-health' ),
			__( 'All Content', 'bigfoot-content-health' ),
			'edit_pages',
			'ibfbch-content-inventory',
			array( $this, 'render_inventory_page' )
		);

		$this->scan_page_hooks = array_values( array_unique( array_filter(
			array( $overview_hook, $overview_submenu_hook, $findings_hook, $inventory_hook ),
			'is_string'
		) ) );
	}

	public function enqueue_scan_script( string $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, $this->scan_page_hooks, true ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( wp_register_script( self::SCAN_SCRIPT_HANDLE, false, array(), null, true ) ) {
			wp_enqueue_script( self::SCAN_SCRIPT_HANDLE );
		}
	}

	public function handle_recheck(): void {
		$this->scan_control_guard();
		$this->require_post();
		check_admin_referer( 'ibfbch_recheck' );
		$job = $this->coordinator->start();
		$this->scan_redirect( (string) $job['id'], $this->return_page() );
	}

	public function handle_scan_step(): void {
		$this->scan_control_guard();
		$this->require_post();
		check_admin_referer( 'ibfbch_scan' );
		$job_id = isset( $_POST['job_id'] ) ? sanitize_key( wp_unslash( $_POST['job_id'] ) ) : '';
		$job = $this->coordinator->step( $job_id );
		$this->scan_redirect( $job_id, $this->return_page() );
	}

	public function handle_scan_cancel(): void {
		$this->scan_control_guard();
		$this->require_post();
		check_admin_referer( 'ibfbch_scan' );
		$job_id = isset( $_POST['job_id'] ) ? sanitize_key( wp_unslash( $_POST['job_id'] ) ) : '';
		$this->coordinator->cancel( $job_id );
		$this->scan_redirect( $job_id, $this->return_page() );
	}

	public function ajax_scan_status(): void {
		$this->scan_ajax_guard( false );
		wp_send_json_success( $this->public_job( $this->coordinator->status() ) );
	}

	public function ajax_scan_step(): void {
		$this->scan_ajax_guard( true );
		$job_id = isset( $_POST['job_id'] ) ? sanitize_key( wp_unslash( $_POST['job_id'] ) ) : '';
		wp_send_json_success( $this->public_job( $this->coordinator->step( $job_id ) ) );
	}

	public function ajax_scan_cancel(): void {
		$this->scan_ajax_guard( true );
		$job_id = isset( $_POST['job_id'] ) ? sanitize_key( wp_unslash( $_POST['job_id'] ) ) : '';
		$this->coordinator->cancel( $job_id );
		wp_send_json_success( $this->public_job( $this->coordinator->status() ) );
	}

	private function require_post(): void {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bigfoot-content-health' ) );
		}
	}

	private function scan_ajax_guard( bool $execute ): void {
		if ( $execute ) {
			$this->scan_control_guard();
		} else {
			$this->guard();
		}
		check_ajax_referer( 'ibfbch_scan', 'nonce' );
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_send_json_error( array( 'error' => 'method' ), 405 );
		}
	}

	private function public_job( ?array $job ): array {
		if ( null === $job ) {
			return array( 'phase' => 'idle' );
		}
		// Never expose URLs, staged findings, saved content, lease tokens or IDs
		// other than the opaque job reference needed for subsequent requests.
		return array(
			'open_count' => 'completed' === ( $job['phase'] ?? '' ) ? count( $this->findings->active() ) : 0,
			'id' => (string) ( $job['id'] ?? '' ),
			'phase' => (string) ( $job['phase'] ?? 'idle' ),
			'processed' => (int) ( $job['processed'] ?? 0 ),
			'total' => (int) ( $job['manifest_total'] ?? 0 ),
			'validated' => (int) ( $job['validated'] ?? 0 ),
			'revision' => (int) ( $job['revision'] ?? 0 ),
			'repair_attempt' => (int) ( $job['repair_attempt'] ?? 0 ),
			'error' => (string) ( $job['error'] ?? '' ),
		);
	}

	private function return_page(): string {
		$page = isset( $_POST['return_page'] ) ? sanitize_key( wp_unslash( $_POST['return_page'] ) ) : 'ibfbch-content-health';
		return in_array( $page, array( 'ibfbch-content-health', 'ibfbch-findings', 'ibfbch-content-inventory' ), true )
			? $page : 'ibfbch-content-health';
	}

	private function scan_redirect( string $job_id, string $return_page ): void {
		$job = $this->coordinator->status();
		$args = array( 'page' => $return_page );
		if ( is_array( $job ) && $job_id === ( $job['id'] ?? '' ) && 'completed' === ( $job['phase'] ?? '' ) ) {
			$args['ibfbch_scanned'] = '1';
			$args['ibfbch_findings'] = count( $this->findings->active() );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public function handle_mark_reviewed(): void {
		$this->guard();
		$post_id = isset( $_GET['post_id'] ) ? absint( $_GET['post_id'] ) : 0;
		check_admin_referer( 'ibfbch_mark_reviewed_' . $post_id );

		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bigfoot-content-health' ) );
		}
		$this->reviews->mark_reviewed( $post_id );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'            => 'ibfbch-content-inventory',
					'ibfbch_reviewed' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function handle_accept_finding(): void {
		$this->guard();
		$identity = isset( $_GET['finding'] ) ? sanitize_text_field( wp_unslash( $_GET['finding'] ) ) : '';
		check_admin_referer( 'ibfbch_accept_finding_' . $identity );
		$records = $this->findings->records();
		$record = $records[ $identity ] ?? null;
		$post_id = is_array( $record ) && is_array( $record['finding'] ?? null )
			? (int) ( $record['finding']['post_id'] ?? 0 ) : 0;
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bigfoot-content-health' ) );
		}
		$this->findings->accept( $identity );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'             => 'ibfbch-findings',
					'ibfbch_accepted'  => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function render_overview_page(): void {
		$this->guard();
		$inventory = $this->scanner->inventory();
		$active    = $this->findings->active();
		$inv       = $this->inventory_counts( $inventory );
		$prio      = $this->priority_counts( $active );
		$review    = $this->review_counts( $inventory );
		$status    = $this->findings->status_counts();
		?>
		<div class="wrap ibfbch-admin-wrap">
			<h1><?php echo esc_html__( 'Bigfoot Content Health — Overview', 'bigfoot-content-health' ); ?></h1>
			<?php $this->render_notice(); ?>
			<?php $this->render_scan_bar( 'ibfbch-content-health' ); ?>
			<p><?php echo esc_html__( 'A factual overview of editorial workload and content state. Bigfoot Content Health does not calculate an overall score.', 'bigfoot-content-health' ); ?></p>

			<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;max-width:1000px;margin:20px 0;">
				<?php $this->overview_card( __( 'All Content', 'bigfoot-content-health' ), array(
					__( 'Total', 'bigfoot-content-health' ) => $inv['total'],
					__( 'Pages', 'bigfoot-content-health' ) => $inv['page'],
					__( 'Posts', 'bigfoot-content-health' ) => $inv['post'],
					__( 'Current', 'bigfoot-content-health' ) => $inv['current'],
					__( 'Historical', 'bigfoot-content-health' ) => $inv['historical'],
				) ); ?>
				<?php $this->overview_card( __( 'Active findings', 'bigfoot-content-health' ), array(
					__( 'Total', 'bigfoot-content-health' ) => count( $active ),
					__( 'High', 'bigfoot-content-health' ) => $prio['high'],
					__( 'Warning', 'bigfoot-content-health' ) => $prio['warning'],
					__( 'Info', 'bigfoot-content-health' ) => $prio['info'],
				) ); ?>
				<?php $this->overview_card( __( 'Accepted findings', 'bigfoot-content-health' ), array(
					__( 'Total', 'bigfoot-content-health' ) => $status[ FindingStatus::ACCEPTED ],
				) ); ?>
				<?php $this->overview_card( __( 'Review', 'bigfoot-content-health' ), array(
					__( 'Reviewed', 'bigfoot-content-health' ) => $review['reviewed'],
					__( 'Not reviewed', 'bigfoot-content-health' ) => $review['not_reviewed'],
				) ); ?>
			</div>

			<p>
				<a class="button button-primary" href="<?php echo esc_url( add_query_arg( 'page', 'ibfbch-findings', admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( 'View findings', 'bigfoot-content-health' ); ?></a>
				<a class="button" href="<?php echo esc_url( add_query_arg( 'page', 'ibfbch-content-inventory', admin_url( 'admin.php' ) ) ); ?>"><?php echo esc_html__( 'View all content', 'bigfoot-content-health' ); ?></a>
			</p>
		</div>
		<?php
	}

	public function render_findings_page(): void {
		$this->guard();
		$status   = $this->requested_status();
		$records  = $this->findings->records_for_status( $status );
		$counts   = $this->finding_filter_counts( $records );
		$filtered = $this->filter_finding_records( $records );
		$this->sort_finding_records( $filtered );
		$page     = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		$total    = count( $filtered );
		$rows     = array_slice( $filtered, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		?>
		<div class="wrap ibfbch-admin-wrap">
			<h1><?php echo esc_html__( 'Bigfoot Content Health — Findings', 'bigfoot-content-health' ); ?></h1>
			<?php $this->render_scan_bar( 'ibfbch-findings' ); ?>
			<?php $this->render_notice(); ?>
			<p><?php echo esc_html__( 'Open findings are the active work queue. Accepted findings stay documented but are hidden from the active list. Resolved findings are confirmed by a later recheck.', 'bigfoot-content-health' ); ?></p>

			<form method="get">
				<input type="hidden" name="page" value="ibfbch-findings">
				<?php $this->render_findings_filters( $counts, $status ); ?>
			</form>

			<table class="widefat striped">
				<thead><tr>
					<th><?php $this->sort_link( 'content', __( 'Content', 'bigfoot-content-health' ) ); ?></th>
					<th><?php echo esc_html__( 'Type', 'bigfoot-content-health' ); ?></th>
					<th><?php $this->sort_link( 'finding_type', __( 'Finding type', 'bigfoot-content-health' ) ); ?></th>
					<th><?php $this->sort_link( 'priority', __( 'Priority', 'bigfoot-content-health' ) ); ?></th>
					<th><?php echo esc_html__( 'Published', 'bigfoot-content-health' ); ?></th>
					<th><?php $this->sort_link( 'modified', __( 'Modified', 'bigfoot-content-health' ) ); ?></th>
					<th><?php echo esc_html__( 'Action', 'bigfoot-content-health' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="7"><?php echo esc_html__( 'No findings match the current filters.', 'bigfoot-content-health' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $rows as $row ) : ?>
						<?php $finding = $row['finding']; $post = get_post( $finding->post_id ); if ( ! $post instanceof WP_Post ) { continue; } ?>
						<tr>
							<td><a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>"><?php echo esc_html( $this->content_title( $post ) ); ?></a><br><small><?php echo esc_html( $finding->message ); ?></small></td>
							<td><?php echo esc_html( $this->content_type_label( $post ) ); ?></td>
							<td><?php echo esc_html( $this->finding_label( $finding->check_id ) ); ?></td>
							<td><?php echo esc_html( $this->priority_label( $finding->severity ) ); ?></td>
							<td><?php echo esc_html( $this->format_gmt( $post->post_date_gmt ) ); ?></td>
							<td><?php echo esc_html( $this->format_gmt( $post->post_modified_gmt ) ); ?></td>
							<td><?php if ( FindingStatus::OPEN === $status && current_user_can( 'edit_post', $row['finding']->post_id ) ) : ?><a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'ibfbch_accept_finding', 'finding' => $row['identity'] ), admin_url( 'admin-post.php' ) ), 'ibfbch_accept_finding_' . $row['identity'] ) ); ?>"><?php echo esc_html__( 'Accept finding', 'bigfoot-content-health' ); ?></a><?php else : ?><?php echo esc_html( $this->status_label( $status ) ); ?><?php endif; ?></td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
				</tbody>
			</table>
			<?php $this->pagination( $page, $total, 'ibfbch-findings' ); ?>
		</div>
		<?php
	}

	public function render_inventory_page(): void {
		$this->guard();
		$all       = $this->scanner->inventory();
		$counts    = $this->inventory_counts( $all );
		$inventory = $this->filter_inventory( $all );
		$this->sort_inventory( $inventory );
		$page  = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		$total = count( $inventory );
		$rows  = array_slice( $inventory, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		?>
		<div class="wrap ibfbch-admin-wrap">
			<h1><?php echo esc_html__( 'Bigfoot Content Health — All Content', 'bigfoot-content-health' ); ?></h1>
			<?php $this->render_scan_bar( 'ibfbch-content-inventory' ); ?>
			<?php $this->render_notice(); ?>
			<p><?php echo esc_html__( 'Find all published pages and posts here, whether or not they currently have findings.', 'bigfoot-content-health' ); ?></p>

			<form method="get">
				<input type="hidden" name="page" value="ibfbch-content-inventory">
				<?php $this->render_inventory_filters( $counts ); ?>
			</form>

			<table class="widefat striped">
				<thead><tr>
					<th><?php $this->sort_link( 'content', __( 'Content', 'bigfoot-content-health' ) ); ?></th>
					<th><?php echo esc_html__( 'Type', 'bigfoot-content-health' ); ?></th>
					<th><?php echo esc_html__( 'Lifecycle', 'bigfoot-content-health' ); ?></th>
					<th><?php echo esc_html__( 'Published', 'bigfoot-content-health' ); ?></th>
					<th><?php $this->sort_link( 'modified', __( 'Modified', 'bigfoot-content-health' ) ); ?></th>
					<th><?php echo esc_html__( 'Reviewed', 'bigfoot-content-health' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $rows as $post ) : ?>
					<?php $state = $this->lifecycle->state_for( $post ); $reviewed = $this->reviews->reviewed_at( $post->ID ); ?>
					<tr>
						<td><a href="<?php echo esc_url( get_edit_post_link( $post->ID ) ); ?>"><?php echo esc_html( $this->content_title( $post ) ); ?></a></td>
						<td><?php echo esc_html( $this->content_type_label( $post ) ); ?></td>
						<td><?php echo esc_html( $this->lifecycle->label( $state ) ); ?></td>
						<td><?php echo esc_html( $this->format_gmt( $post->post_date_gmt ) ); ?></td>
						<td><?php echo esc_html( $this->format_gmt( $post->post_modified_gmt ) ); ?></td>
						<td><?php echo '' !== $reviewed ? esc_html( $this->format_gmt( $reviewed ) ) : esc_html__( 'Not reviewed', 'bigfoot-content-health' ); ?><?php if ( current_user_can( 'edit_post', $post->ID ) ) : ?><br><a href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'ibfbch_mark_reviewed', 'post_id' => $post->ID ), admin_url( 'admin-post.php' ) ), 'ibfbch_mark_reviewed_' . $post->ID ) ); ?>"><?php echo esc_html__( 'Mark reviewed', 'bigfoot-content-health' ); ?></a><?php endif; ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php $this->pagination( $page, $total, 'ibfbch-content-inventory' ); ?>
		</div>
		<?php
	}

	private function guard(): void {
		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bigfoot-content-health' ) );
		}
	}

	private function scan_control_guard(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'bigfoot-content-health' ) );
		}
	}

	private function render_scan_bar( string $return_page ): void {
		$last = $this->scan_state->last_scan_at();
		$label = '' === $last ? __( 'Never', 'bigfoot-content-health' ) : $this->format_gmt( $last );
		$job = $this->coordinator->status();
		$phase = is_array( $job ) ? (string) ( $job['phase'] ?? '' ) : '';
		$active = is_array( $job ) && ! in_array( $phase, array( 'completed', 'cancelled', 'failed' ), true );
		$can_scan = current_user_can( 'manage_options' );
		$nonce = wp_create_nonce( 'ibfbch_scan' );
		?>
		<div class="ibfbch-scan-bar" style="margin:12px 0;padding:12px;border:1px solid #c3c4c7;background:#fff;">
			<p><strong><?php echo esc_html__( 'Last scan:', 'bigfoot-content-health' ); ?></strong> <?php echo esc_html( $label ); ?></p>
			<p><strong><?php echo esc_html__( 'Before running a scan', 'bigfoot-content-health' ); ?></strong></p>
			<p><?php echo esc_html__( "This scan is started manually. Your WordPress server checks HTTP/HTTPS links found in published pages and posts, including links to external websites. Destination servers may receive your server's IP address, technical connection data, and the full requested URL, including any query parameters. The scan does not automatically modify content. Requests are not anonymized.", 'bigfoot-content-health' ); ?></p>
			<?php if ( ! $active && $can_scan ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="ibfbch_recheck">
					<input type="hidden" name="return_page" value="<?php echo esc_attr( $return_page ); ?>">
					<?php wp_nonce_field( 'ibfbch_recheck' ); ?>
					<button type="submit" class="button button-secondary"><?php echo esc_html__( 'Run recheck', 'bigfoot-content-health' ); ?></button>
				</form>
			<?php elseif ( $active ) : ?>
				<p id="ibfbch-scan-progress" role="status" aria-live="polite">
					<?php echo esc_html( sprintf( __( 'Recheck running …', 'bigfoot-content-health' ) . ' %1$d / %2$d', (int) $job['processed'], (int) $job['manifest_total'] ) ); ?>
				</p>
				<progress id="ibfbch-scan-meter" max="<?php echo esc_attr( max( 1, (int) $job['manifest_total'] ) ); ?>" value="<?php echo esc_attr( (int) $job['processed'] ); ?>" style="width:min(100%,460px);"></progress>
				<?php if ( 'paused_error' === $phase ) : ?>
					<p class="notice notice-warning"><?php echo esc_html__( 'Scan paused after an error. Continue to retry or cancel the scan.', 'bigfoot-content-health' ); ?></p>
				<?php endif; ?>
				<?php if ( $can_scan ) : ?>
				<div style="display:flex;gap:8px;margin-top:8px;">
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="ibfbch_scan_step">
						<input type="hidden" name="job_id" value="<?php echo esc_attr( $job['id'] ); ?>">
						<input type="hidden" name="return_page" value="<?php echo esc_attr( $return_page ); ?>">
						<?php wp_nonce_field( 'ibfbch_scan' ); ?>
						<button type="submit" class="button"><?php echo esc_html__( 'Continue scan', 'bigfoot-content-health' ); ?></button>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="ibfbch_scan_cancel">
						<input type="hidden" name="job_id" value="<?php echo esc_attr( $job['id'] ); ?>">
						<input type="hidden" name="return_page" value="<?php echo esc_attr( $return_page ); ?>">
						<?php wp_nonce_field( 'ibfbch_scan' ); ?>
						<button type="submit" class="button"><?php echo esc_html__( 'Cancel scan', 'bigfoot-content-health' ); ?></button>
					</form>
				</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
		if ( $active && $can_scan
			&& wp_script_is( self::SCAN_SCRIPT_HANDLE, 'registered' )
			&& wp_script_is( self::SCAN_SCRIPT_HANDLE, 'enqueued' )
		) {
			$script_data = wp_json_encode(
				array(
					'jobId'        => (string) $job['id'],
					'nonce'        => $nonce,
					'runningLabel' => __( 'Recheck running …', 'bigfoot-content-health' ),
					'doneLabel'    => __( 'Recheck completed.', 'bigfoot-content-health' ),
					'pausedLabel'  => __( 'Scan paused after an error. Continue to retry or cancel the scan.', 'bigfoot-content-health' ),
					'endpoint'     => admin_url( 'admin-ajax.php' ),
				),
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
			);

			if ( false !== $script_data ) {
				$runner = <<<'IBFBCH_JS'
(function () {
	'use strict';
	if (!window.fetch || !window.FormData) { return; }
	var config = __IBFBCH_DATA__;
	var jobId = config.jobId;
	var nonce = config.nonce;
	var runningLabel = config.runningLabel;
	var doneLabel = config.doneLabel;
	var pausedLabel = config.pausedLabel;
	var progress = document.getElementById('ibfbch-scan-progress');
	var meter = document.getElementById('ibfbch-scan-meter');
	var endpoint = config.endpoint;
	var retry = 0;
	function post(action) {
		var data = new FormData();
		data.append('action', action);
		data.append('job_id', jobId);
		data.append('nonce', nonce);
		return fetch(endpoint, {method: 'POST', body: data, credentials: 'same-origin'}).then(function (r) {
			if (!r.ok) { throw new Error('request failed'); }
			return r.json();
		}).then(function (payload) {
			if (!payload.success || !payload.data) { throw new Error('invalid response'); }
			return payload.data;
		});
	}
	function render(job) {
		if (job.id && job.id !== jobId) {
			if (progress) { progress.textContent = pausedLabel; }
			return false;
		}
		var phase = job.phase || '';
		if (progress) {
			progress.textContent = (phase === 'paused_error' || phase === 'failed')
				? pausedLabel
				: runningLabel + ' ' + Number(job.processed || 0) + ' / ' + Number(job.total || 0);
		}
		if (meter) {
			meter.max = Math.max(1, Number(job.total || 0));
			meter.value = Number(job.processed || 0);
		}
		if (phase === 'completed') {
			if (progress) { progress.textContent = doneLabel; }
			var url = new URL(window.location.href);
			url.searchParams.set('ibfbch_scanned', '1');
			url.searchParams.set('ibfbch_findings', String(Number(job.open_count || 0)));
			window.location.href = url.toString();
			return false;
		}
		return !['cancelled', 'failed', 'paused_error'].includes(phase);
	}
	function advance() {
		post('ibfbch_scan_step').then(function (job) {
			retry = 0;
			if (render(job)) { window.setTimeout(advance, 80); }
		}).catch(function () {
			if (progress) { progress.textContent = pausedLabel; }
			if (++retry <= 2) { window.setTimeout(advance, 1500); }
		});
	}
	advance();
}());
IBFBCH_JS;
				$attached = wp_add_inline_script(
					self::SCAN_SCRIPT_HANDLE,
					str_replace( '__IBFBCH_DATA__', $script_data, $runner ),
					'after'
				);
				if ( false === $attached ) {
					return;
				}
			}
		}
	}

	private function render_notice(): void {
		if ( isset( $_GET['ibfbch_scanned'] ) ) {
			$count = isset( $_GET['ibfbch_findings'] ) ? absint( $_GET['ibfbch_findings'] ) : 0;
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( 
				/* translators: %d: number of currently open findings after the scan. */
				__( 'Recheck completed. %d findings are currently open.', 'bigfoot-content-health' ), $count ) ) . '</p></div>';
		}
		if ( isset( $_GET['ibfbch_reviewed'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Content marked as reviewed. Existing findings remain unchanged.', 'bigfoot-content-health' ) . '</p></div>';
		}
		if ( isset( $_GET['ibfbch_accepted'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Finding accepted and removed from the active work queue.', 'bigfoot-content-health' ) . '</p></div>';
		}
	}

	private function overview_card( string $title, array $rows ): void {
		echo '<div style="background:#fff;border:1px solid #dcdcde;padding:16px;"><h2 style="margin-top:0;">' . esc_html( $title ) . '</h2><dl style="margin-bottom:0;">';
		foreach ( $rows as $label => $value ) {
			echo '<div style="display:flex;justify-content:space-between;gap:12px;"><dt>' . esc_html( $label ) . '</dt><dd style="margin:0;font-weight:600;">' . esc_html( (string) $value ) . '</dd></div>';
		}
		echo '</dl></div>';
	}

	private function requested_status(): string {
		$status = isset( $_GET['finding_status'] ) ? sanitize_key( $_GET['finding_status'] ) : FindingStatus::OPEN;
		return FindingStatus::is_valid( $status ) ? $status : FindingStatus::OPEN;
	}

	private function render_findings_filters( array $counts, string $status ): void {
		$type     = isset( $_GET['finding_type'] ) ? sanitize_key( $_GET['finding_type'] ) : '';
		$priority = isset( $_GET['priority'] ) ? sanitize_key( $_GET['priority'] ) : '';
		$content  = isset( $_GET['content'] ) ? sanitize_text_field( wp_unslash( $_GET['content'] ) ) : '';
		$status_counts = $this->findings->status_counts();
		?>
		<p class="search-box">
			<input type="search" name="content" value="<?php echo esc_attr( $content ); ?>" placeholder="<?php echo esc_attr__( 'Content title', 'bigfoot-content-health' ); ?>">
			<select name="finding_status"><?php foreach ( array( FindingStatus::OPEN, FindingStatus::ACCEPTED, FindingStatus::RESOLVED ) as $value ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $status, $value ); ?>><?php echo esc_html( sprintf( '%s (%d)', $this->status_label( $value ), $status_counts[ $value ] ) ); ?></option><?php endforeach; ?></select>
			<select name="finding_type"><option value=""><?php echo esc_html( sprintf( 
				/* translators: %d: total count of findings across all finding types. */
				__( 'All finding types (%d)', 'bigfoot-content-health' ), $counts['total'] ) ); ?></option><?php foreach ( $this->finding_type_ids() as $id ) : ?><option value="<?php echo esc_attr( $id ); ?>" <?php selected( $type, $id ); ?>><?php echo esc_html( sprintf( '%s (%d)', $this->finding_label( $id ), $counts['types'][ $id ] ?? 0 ) ); ?></option><?php endforeach; ?></select>
			<select name="priority"><option value=""><?php echo esc_html( sprintf( 
				/* translators: %d: total count of findings across all priorities. */
				__( 'All priorities (%d)', 'bigfoot-content-health' ), $counts['total'] ) ); ?></option><?php foreach ( array( 'high', 'warning', 'info' ) as $level ) : ?><option value="<?php echo esc_attr( $level ); ?>" <?php selected( $priority, $level ); ?>><?php echo esc_html( sprintf( '%s (%d)', $this->priority_label( $level ), $counts['priorities'][ $level ] ?? 0 ) ); ?></option><?php endforeach; ?></select>
			<?php submit_button( __( 'Filter', 'bigfoot-content-health' ), 'secondary', 'filter_action', false ); ?>
		</p>
		<?php
	}

	private function render_inventory_filters( array $counts ): void {
		$type  = isset( $_GET['content_type'] ) ? sanitize_key( $_GET['content_type'] ) : '';
		$state = isset( $_GET['lifecycle'] ) ? sanitize_key( $_GET['lifecycle'] ) : '';
		?>
		<p class="search-box">
			<select name="content_type"><option value=""><?php echo esc_html( sprintf( 
				/* translators: %d: number of published content items. */
				__( 'All content types (%d)', 'bigfoot-content-health' ), $counts['total'] ) ); ?></option><option value="page" <?php selected( $type, 'page' ); ?>><?php echo esc_html( sprintf( 
				/* translators: %d: count of published pages. */
				__( 'Pages (%d)', 'bigfoot-content-health' ), $counts['page'] ) ); ?></option><option value="post" <?php selected( $type, 'post' ); ?>><?php echo esc_html( sprintf( 
				/* translators: %d: count of published posts. */
				__( 'Posts (%d)', 'bigfoot-content-health' ), $counts['post'] ) ); ?></option></select>
			<select name="lifecycle"><option value=""><?php echo esc_html( sprintf( 
				/* translators: %d: count of published content items. */
				__( 'All lifecycle states (%d)', 'bigfoot-content-health' ), $counts['total'] ) ); ?></option><option value="current" <?php selected( $state, 'current' ); ?>><?php echo esc_html( sprintf( 
				/* translators: %d: count of items in the Current lifecycle. */
				__( 'Current (%d)', 'bigfoot-content-health' ), $counts['current'] ) ); ?></option><option value="historical" <?php selected( $state, 'historical' ); ?>><?php echo esc_html( sprintf( 
				/* translators: %d: count of items in the Historical lifecycle. */
				__( 'Historical (%d)', 'bigfoot-content-health' ), $counts['historical'] ) ); ?></option></select>
			<?php submit_button( __( 'Filter', 'bigfoot-content-health' ), 'secondary', 'filter_action', false ); ?>
		</p>
		<?php
	}

	private function finding_filter_counts( array $records ): array {
		$counts = array( 'total' => count( $records ), 'types' => array(), 'priorities' => array() );
		foreach ( $records as $row ) {
			$finding = $row['finding'];
			$counts['types'][ $finding->check_id ] = ( $counts['types'][ $finding->check_id ] ?? 0 ) + 1;
			$counts['priorities'][ $finding->severity ] = ( $counts['priorities'][ $finding->severity ] ?? 0 ) + 1;
		}
		return $counts;
	}

	private function inventory_counts( array $inventory ): array {
		$counts = array( 'total' => count( $inventory ), 'page' => 0, 'post' => 0, 'current' => 0, 'historical' => 0 );
		foreach ( $inventory as $post ) {
			if ( isset( $counts[ $post->post_type ] ) ) { $counts[ $post->post_type ]++; }
			$state = $this->lifecycle->state_for( $post );
			if ( isset( $counts[ $state ] ) ) { $counts[ $state ]++; }
		}
		return $counts;
	}

	private function priority_counts( array $findings ): array {
		$counts = array( 'high' => 0, 'warning' => 0, 'info' => 0 );
		foreach ( $findings as $finding ) {
			if ( isset( $counts[ $finding->severity ] ) ) { $counts[ $finding->severity ]++; }
		}
		return $counts;
	}

	private function review_counts( array $inventory ): array {
		$reviewed = 0;
		foreach ( $inventory as $post ) { if ( '' !== $this->reviews->reviewed_at( $post->ID ) ) { $reviewed++; } }
		return array( 'reviewed' => $reviewed, 'not_reviewed' => count( $inventory ) - $reviewed );
	}

	private function filter_finding_records( array $records ): array {
		$content  = isset( $_GET['content'] ) ? sanitize_text_field( wp_unslash( $_GET['content'] ) ) : '';
		$type     = isset( $_GET['finding_type'] ) ? sanitize_key( $_GET['finding_type'] ) : '';
		$priority = isset( $_GET['priority'] ) ? sanitize_key( $_GET['priority'] ) : '';
		return array_values( array_filter( $records, function ( array $row ) use ( $content, $type, $priority ): bool {
			$finding = $row['finding'];
			$post    = get_post( $finding->post_id );
			if ( ! $post instanceof WP_Post ) { return false; }
			if ( '' !== $type && $finding->check_id !== $type ) { return false; }
			if ( '' !== $priority && $finding->severity !== $priority ) { return false; }
			if ( '' !== $content && false === stripos( $this->content_title( $post ), $content ) ) { return false; }
			return true;
		} ) );
	}

	private function filter_inventory( array $inventory ): array {
		$type  = isset( $_GET['content_type'] ) ? sanitize_key( $_GET['content_type'] ) : '';
		$state = isset( $_GET['lifecycle'] ) ? sanitize_key( $_GET['lifecycle'] ) : '';
		return array_values( array_filter( $inventory, function ( WP_Post $post ) use ( $type, $state ): bool {
			if ( '' !== $type && $post->post_type !== $type ) { return false; }
			if ( '' !== $state && $this->lifecycle->state_for( $post ) !== $state ) { return false; }
			return true;
		} ) );
	}

	private function sort_finding_records( array &$records ): void {
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( $_GET['orderby'] ) : 'modified';
		$order   = isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( $_GET['order'] ) ) ? 'asc' : 'desc';
		$weights = array( 'info' => 1, 'warning' => 2, 'high' => 3 );
		usort( $records, function ( array $a, array $b ) use ( $orderby, $order, $weights ): int {
			$fa = $a['finding']; $fb = $b['finding']; $pa = get_post( $fa->post_id ); $pb = get_post( $fb->post_id ); if ( ! $pa || ! $pb ) { return 0; }
			switch ( $orderby ) {
				case 'content': $cmp = strcasecmp( $this->content_title( $pa ), $this->content_title( $pb ) ); break;
				case 'finding_type': $cmp = strcasecmp( $this->finding_label( $fa->check_id ), $this->finding_label( $fb->check_id ) ); break;
				case 'priority': $cmp = ( $weights[ $fa->severity ] ?? 0 ) <=> ( $weights[ $fb->severity ] ?? 0 ); break;
				default: $cmp = strcmp( $pa->post_modified_gmt, $pb->post_modified_gmt );
			}
			return 'asc' === $order ? $cmp : -$cmp;
		} );
	}

	private function sort_inventory( array &$inventory ): void {
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( $_GET['orderby'] ) : 'modified';
		$order   = isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( $_GET['order'] ) ) ? 'asc' : 'desc';
		usort( $inventory, function ( WP_Post $a, WP_Post $b ) use ( $orderby, $order ): int {
			$cmp = 'content' === $orderby ? strcasecmp( $this->content_title( $a ), $this->content_title( $b ) ) : strcmp( $a->post_modified_gmt, $b->post_modified_gmt );
			return 'asc' === $order ? $cmp : -$cmp;
		} );
	}

	private function sort_link( string $key, string $label ): void {
		$current       = isset( $_GET['orderby'] ) ? sanitize_key( $_GET['orderby'] ) : '';
		$current_order = isset( $_GET['order'] ) ? sanitize_key( $_GET['order'] ) : 'desc';
		$order         = ( $current === $key && 'asc' === $current_order ) ? 'desc' : 'asc';
		$indicator     = $current === $key ? ( 'asc' === $current_order ? ' ↑' : ' ↓' ) : '';
		$url           = add_query_arg( array( 'orderby' => $key, 'order' => $order, 'paged' => 1 ) );
		echo '<a href="' . esc_url( $url ) . '"><span>' . esc_html( $label . $indicator ) . '</span></a>';
	}

	private function pagination( int $page, int $total, string $slug ): void {
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages <= 1 ) { return; }
		$base = add_query_arg( array( 'page' => $slug, 'paged' => '%#%' ), admin_url( 'admin.php' ) );
		echo '<div class="tablenav"><div class="tablenav-pages">';
		echo wp_kses_post( paginate_links( array( 'base' => $base, 'format' => '', 'current' => $page, 'total' => $pages, 'prev_text' => '&lsaquo;', 'next_text' => '&rsaquo;' ) ) );
		echo '</div></div>';
	}

	private function content_title( WP_Post $post ): string {
		$title = trim( get_the_title( $post ) );
		if ( '' !== $title ) { return $title; }
		return 'page' === $post->post_type
			? sprintf( 
				/* translators: %d: ID of the untitled page. */
				__( '(Untitled page, ID %d)', 'bigfoot-content-health' ), $post->ID )
			: sprintf( 
				/* translators: %d: ID of the untitled post. */
				__( '(Untitled post, ID %d)', 'bigfoot-content-health' ), $post->ID );
	}

	private function content_type_label( WP_Post $post ): string {
		return 'page' === $post->post_type ? __( 'Page', 'bigfoot-content-health' ) : __( 'Post', 'bigfoot-content-health' );
	}

	private function finding_type_ids(): array {
		return array( 'freshness', 'broken-link', 'redirect', 'could-not-verify', 'missing-alt-text', 'dead-pdf' );
	}

	private function finding_label( string $id ): string {
		$labels = array(
			'freshness'        => __( 'Freshness', 'bigfoot-content-health' ),
			'broken-link'      => __( 'Broken link', 'bigfoot-content-health' ),
			'redirect'         => __( 'Redirect', 'bigfoot-content-health' ),
			'could-not-verify' => __( 'Could not verify', 'bigfoot-content-health' ),
			'missing-alt-text' => __( 'Missing alt text', 'bigfoot-content-health' ),
			'dead-pdf'         => __( 'Dead PDF', 'bigfoot-content-health' ),
		);
		return $labels[ $id ] ?? $this->registry->label_for( $id );
	}

	private function priority_label( string $priority ): string {
		$labels = array( 'high' => __( 'High', 'bigfoot-content-health' ), 'warning' => __( 'Warning', 'bigfoot-content-health' ), 'info' => __( 'Info', 'bigfoot-content-health' ) );
		return $labels[ $priority ] ?? $priority;
	}

	private function status_label( string $status ): string {
		$labels = array( FindingStatus::OPEN => __( 'Open', 'bigfoot-content-health' ), FindingStatus::ACCEPTED => __( 'Accepted', 'bigfoot-content-health' ), FindingStatus::RESOLVED => __( 'Resolved', 'bigfoot-content-health' ) );
		return $labels[ $status ] ?? $status;
	}

	private function format_gmt( string $gmt ): string {
		if ( '' === $gmt || '0000-00-00 00:00:00' === $gmt ) { return '—'; }
		return get_date_from_gmt( $gmt, get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
	}
}
