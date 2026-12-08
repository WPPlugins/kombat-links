<?php
/**
 * Plugin Name: Kombat Links
 * Plugin URI:  https://webdesign-profesional.com/kombat-links/
 * Description: Automatic internal linking for WordPress. Define keyword rules once and the plugin inserts the right links across all your posts and pages automatically.
 * Version:     1.0.2
 * Author:      Alin
 * Author URI:  https://webdesign-profesional.com
 * License:     GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: kombat-links
 * Domain Path: /languages
 * Requires at least: 5.0
 * Tested up to: 7.2
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'KMBTL_VERSION', '1.0.0' );
define( 'KMBTL_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'KMBTL_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// ---------------------------------------------------------------------------
// Activation / Deactivation / Uninstall
// ---------------------------------------------------------------------------

register_activation_hook( __FILE__, 'kmbtl_activate' );
register_deactivation_hook( __FILE__, 'kmbtl_deactivate' );

function kmbtl_activate() {
	if ( ! wp_next_scheduled( 'kmbtl_weekly_relink' ) ) {
		wp_schedule_event( time(), 'weekly', 'kmbtl_weekly_relink' );
	}
}

function kmbtl_deactivate() {
	wp_clear_scheduled_hook( 'kmbtl_weekly_relink' );
}

// ---------------------------------------------------------------------------
// Bootstrap
// ---------------------------------------------------------------------------

add_action( 'plugins_loaded', function () {
	new Kombat_Links();
} );

// ---------------------------------------------------------------------------
// Main class
// ---------------------------------------------------------------------------

class Kombat_Links {

	private $option_name   = 'kmbtl_link_rules';
	private $settings_name = 'kmbtl_settings';

	public function __construct() {
		// Admin
		add_action( 'admin_menu',            array( $this, 'add_admin_menu' ) );
		add_action( 'admin_init',            array( $this, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

		// Auto-link on post save
		add_filter( 'content_save_pre', array( $this, 'auto_add_links' ), 10, 1 );

		// Cron relink
		add_action( 'kmbtl_weekly_relink', array( $this, 'cron_relink_all' ) );

		// AJAX – logged-in only (wp_ajax_*)
		add_action( 'wp_ajax_kmbtl_add_rule',         array( $this, 'ajax_add_rule' ) );
		add_action( 'wp_ajax_kmbtl_delete_rule',       array( $this, 'ajax_delete_rule' ) );
		add_action( 'wp_ajax_kmbtl_get_suggestions',   array( $this, 'ajax_get_suggestions' ) );
		add_action( 'wp_ajax_kmbtl_get_rule_posts',    array( $this, 'ajax_get_rule_posts' ) );
		add_action( 'wp_ajax_kmbtl_relink_batch',      array( $this, 'ajax_relink_batch' ) );
		add_action( 'wp_ajax_kmbtl_count_posts',       array( $this, 'ajax_count_posts' ) );
		add_action( 'wp_ajax_kmbtl_remove_all_links',  array( $this, 'ajax_remove_all_links' ) );

		// i18n
		add_action( 'init', array( $this, 'load_textdomain' ) );
	}

	// -----------------------------------------------------------------------
	// i18n
	// -----------------------------------------------------------------------

	public function load_textdomain() {
	}

	// -----------------------------------------------------------------------
	// Settings registration
	// -----------------------------------------------------------------------

	public function register_settings() {
		register_setting(
			'kmbtl_settings_group',
			$this->settings_name,
			array(
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
			)
		);
	}

	public function sanitize_settings( $input ) {
		$clean = $this->default_settings();

		if ( isset( $input['max_links'] ) ) {
			$clean['max_links'] = absint( $input['max_links'] );
			$clean['max_links'] = max( 1, min( 10, $clean['max_links'] ) );
		}
		$clean['first_only']     = ! empty( $input['first_only'] ) ? 1 : 0;
		$clean['case_sensitive'] = ! empty( $input['case_sensitive'] ) ? 1 : 0;
		$clean['new_tab']        = ! empty( $input['new_tab'] ) ? 1 : 0;

		$allowed_types = array( 'both', 'post', 'page' );
		$clean['post_types'] = isset( $input['post_types'] ) && in_array( $input['post_types'], $allowed_types, true )
			? $input['post_types']
			: 'both';

		return $clean;
	}

	// -----------------------------------------------------------------------
	// Admin menu
	// -----------------------------------------------------------------------

	public function add_admin_menu() {
		add_menu_page(
			__( 'Kombat Links', 'kombat-links' ),
			__( 'Kombat Links', 'kombat-links' ),
			'manage_options',
			'kombat-links',
			array( $this, 'admin_page' ),
			'dashicons-admin-links',
			30
		);
	}

	// -----------------------------------------------------------------------
	// Enqueue assets
	// -----------------------------------------------------------------------

	public function enqueue_admin_assets( $hook ) {
		if ( 'toplevel_page_kombat-links' !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'kmbtl-admin',
			KMBTL_PLUGIN_URL . 'assets/admin.css',
			array(),
			KMBTL_VERSION
		);

		wp_enqueue_script(
			'kmbtl-admin',
			KMBTL_PLUGIN_URL . 'assets/admin.js',
			array( 'jquery' ),
			KMBTL_VERSION,
			true
		);

		wp_localize_script( 'kmbtl-admin', 'kmbtlAjax', array(
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'kmbtl_nonce' ),
			/* translators: Confirmation message before re-linking all posts */
			'confirm_relink'      => __( 'Apply link rules to all published posts and pages?', 'kombat-links' ),
			/* translators: Confirmation message before removing all smart links */
			'confirm_remove'      => __( 'Are you sure? This will remove ALL automatic links from every post and page!', 'kombat-links' ),
			'error_fields'        => __( 'Please enter both keyword and target URL.', 'kombat-links' ),
			'error_delete'        => __( 'Delete this rule?', 'kombat-links' ),
		) );
	}

	// -----------------------------------------------------------------------
	// Admin page
	// -----------------------------------------------------------------------

	public function admin_page() {
		$rules    = get_option( $this->option_name, array() );
		$settings = get_option( $this->settings_name, $this->default_settings() );
		?>
		<div class="wrap kmbtl-admin-wrap">
			<h1>
				<?php esc_html_e( 'Kombat Links', 'kombat-links' ); ?>
				<span style="font-size:13px;color:#999;font-weight:400;">v<?php echo esc_html( KMBTL_VERSION ); ?></span>
			</h1>
			<p class="kmbtl-subtitle"><?php esc_html_e( 'Automatic internal linking made simple', 'kombat-links' ); ?></p>

			<!-- Quick Stats -->
			<div class="kmbtl-stats">
				<div class="kmbtl-stat-box">
					<div class="kmbtl-stat-value"><?php echo absint( count( $rules ) ); ?></div>
					<div class="kmbtl-stat-label"><?php esc_html_e( 'Active Rules', 'kombat-links' ); ?></div>
				</div>
				<div class="kmbtl-stat-box">
					<div class="kmbtl-stat-value"><?php echo absint( $this->count_linked_posts() ); ?></div>
					<div class="kmbtl-stat-label"><?php esc_html_e( 'Posts Linked', 'kombat-links' ); ?></div>
				</div>
				<div class="kmbtl-stat-box">
					<div class="kmbtl-stat-value"><?php echo absint( $this->count_total_links() ); ?></div>
					<div class="kmbtl-stat-label"><?php esc_html_e( 'Total Links', 'kombat-links' ); ?></div>
				</div>
			</div>

			<!-- Add New Rule -->
			<div class="kmbtl-card">
				<h2><?php esc_html_e( 'Add New Link Rule', 'kombat-links' ); ?></h2>
				<p><?php esc_html_e( 'Choose a keyword and where it should link to.', 'kombat-links' ); ?></p>

				<div class="kmbtl-add-rule-form">
					<div class="kmbtl-form-row">
						<div class="kmbtl-form-group kmbtl-form-group--keyword">
							<label for="kmbtl-keyword"><?php esc_html_e( 'Keyword or Phrase', 'kombat-links' ); ?></label>
							<input type="text" id="kmbtl-keyword"
								placeholder="<?php esc_attr_e( 'e.g., wordpress development', 'kombat-links' ); ?>"
								class="kmbtl-input">
							<small><?php esc_html_e( 'Matches case-insensitively by default.', 'kombat-links' ); ?></small>
						</div>

						<div class="kmbtl-form-group kmbtl-form-group--target">
							<label for="kmbtl-target"><?php esc_html_e( 'Link Target', 'kombat-links' ); ?></label>
							<select id="kmbtl-target" class="kmbtl-select">
								<option value=""><?php esc_html_e( 'Select a page or post...', 'kombat-links' ); ?></option>
								<optgroup label="<?php esc_attr_e( 'Pages', 'kombat-links' ); ?>">
									<?php $this->render_pages_options(); ?>
								</optgroup>
								<optgroup label="<?php esc_attr_e( 'Posts', 'kombat-links' ); ?>">
									<?php $this->render_posts_options(); ?>
								</optgroup>
								<?php if ( class_exists( 'WooCommerce' ) ) : ?>
								<optgroup label="<?php esc_attr_e( 'Products', 'kombat-links' ); ?>">
									<?php $this->render_products_options(); ?>
								</optgroup>
								<?php endif; ?>
							</select>
						</div>

						<div class="kmbtl-form-group kmbtl-form-group--btn">
							<label>&nbsp;</label>
							<button id="kmbtl-add-rule" class="button button-primary button-large">
								<?php esc_html_e( 'Add Rule', 'kombat-links' ); ?>
							</button>
						</div>
					</div>
				</div>
			</div>

			<!-- Smart Suggestions -->
			<div class="kmbtl-card kmbtl-suggestions" style="display:none;">
				<h2><?php esc_html_e( 'Smart Suggestions', 'kombat-links' ); ?></h2>
				<p><?php esc_html_e( 'Pages that might be good link targets based on their titles:', 'kombat-links' ); ?></p>
				<div id="kmbtl-suggestions-list"></div>
			</div>

			<!-- Active Rules -->
			<div class="kmbtl-card">
				<h2><?php
					/* translators: %d = number of active link rules */
					printf( esc_html__( 'Active Link Rules (%d)', 'kombat-links' ), count( $rules ) );
				?></h2>

				<?php if ( empty( $rules ) ) : ?>
					<div class="kmbtl-empty-state">
						<p><?php esc_html_e( 'No rules yet. Add your first rule above!', 'kombat-links' ); ?></p>
						<button id="kmbtl-get-suggestions" class="button">
							<?php esc_html_e( 'Get Smart Suggestions', 'kombat-links' ); ?>
						</button>
					</div>
				<?php else : ?>
					<div class="kmbtl-rules-list">
						<?php foreach ( $rules as $id => $rule ) :
							$usage = $this->count_rule_usage( $rule['keyword'] );
						?>
							<div class="kmbtl-rule-item" data-id="<?php echo esc_attr( $id ); ?>">
								<div class="kmbtl-rule-content">
									<div class="kmbtl-rule-keyword">
										<strong>"<?php echo esc_html( $rule['keyword'] ); ?>"</strong>
									</div>
									<div class="kmbtl-rule-arrow">&rarr;</div>
									<div class="kmbtl-rule-target">
										<a href="<?php echo esc_url( $rule['url'] ); ?>" target="_blank" rel="noopener">
											<?php echo esc_html( $rule['title'] ); ?>
										</a>
										<small><?php echo esc_html( $rule['url'] ); ?></small>
									</div>
								</div>
								<div class="kmbtl-rule-actions">
									<?php if ( $usage > 0 ) : ?>
										<button class="kmbtl-rule-count kmbtl-view-posts"
											data-keyword="<?php echo esc_attr( $rule['keyword'] ); ?>"
											title="<?php esc_attr_e( 'Click to view linked posts', 'kombat-links' ); ?>">
											<?php printf(
												/* translators: %d = number of posts */
												esc_html__( '%d uses', 'kombat-links' ),
												absint( $usage )
											); ?>
										</button>
									<?php else : ?>
										<span class="kmbtl-rule-count kmbtl-rule-count-zero">
											<?php esc_html_e( '0 uses', 'kombat-links' ); ?>
										</span>
									<?php endif; ?>
									<button class="button kmbtl-delete-rule" data-id="<?php echo esc_attr( $id ); ?>">
										<?php esc_html_e( 'Delete', 'kombat-links' ); ?>
									</button>
								</div>
							</div>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
			</div>

			<!-- Settings -->
			<div class="kmbtl-card">
				<h2><?php esc_html_e( 'Settings', 'kombat-links' ); ?></h2>

				<form method="post" action="options.php">
					<?php settings_fields( 'kmbtl_settings_group' ); ?>

					<table class="form-table">
						<tr>
							<th scope="row">
								<label for="kmbtl-max-links"><?php esc_html_e( 'Maximum Links Per Post', 'kombat-links' ); ?></label>
							</th>
							<td>
								<input type="number" id="kmbtl-max-links"
									name="<?php echo esc_attr( $this->settings_name ); ?>[max_links]"
									value="<?php echo absint( $settings['max_links'] ); ?>"
									min="1" max="10" class="small-text">
								<p class="description">
									<?php esc_html_e( 'Limit links per post to avoid over-optimization (recommended: 3–5).', 'kombat-links' ); ?>
								</p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Link First Occurrence Only', 'kombat-links' ); ?></th>
							<td>
								<label>
									<input type="checkbox"
										name="<?php echo esc_attr( $this->settings_name ); ?>[first_only]"
										value="1" <?php checked( $settings['first_only'], 1 ); ?>>
									<?php esc_html_e( 'Only link the first occurrence of each keyword (recommended).', 'kombat-links' ); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Case Sensitive', 'kombat-links' ); ?></th>
							<td>
								<label>
									<input type="checkbox"
										name="<?php echo esc_attr( $this->settings_name ); ?>[case_sensitive]"
										value="1" <?php checked( $settings['case_sensitive'], 1 ); ?>>
									<?php esc_html_e( 'Match keywords exactly as typed (case sensitive).', 'kombat-links' ); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Open Links in New Tab', 'kombat-links' ); ?></th>
							<td>
								<label>
									<input type="checkbox"
										name="<?php echo esc_attr( $this->settings_name ); ?>[new_tab]"
										value="1" <?php checked( $settings['new_tab'], 1 ); ?>>
									<?php esc_html_e( 'Add target="_blank" to inserted links.', 'kombat-links' ); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Apply Links To', 'kombat-links' ); ?></th>
							<td>
								<fieldset>
									<legend class="screen-reader-text">
										<?php esc_html_e( 'Apply Links To', 'kombat-links' ); ?>
									</legend>
									<label style="display:block;margin-bottom:6px;">
										<input type="radio"
											name="<?php echo esc_attr( $this->settings_name ); ?>[post_types]"
											value="both" <?php checked( $settings['post_types'] ?? 'both', 'both' ); ?>>
										<?php esc_html_e( 'Both Pages & Posts', 'kombat-links' ); ?>
									</label>
									<label style="display:block;margin-bottom:6px;">
										<input type="radio"
											name="<?php echo esc_attr( $this->settings_name ); ?>[post_types]"
											value="post" <?php checked( $settings['post_types'] ?? 'both', 'post' ); ?>>
										<?php esc_html_e( 'Posts only', 'kombat-links' ); ?>
									</label>
									<label style="display:block;">
										<input type="radio"
											name="<?php echo esc_attr( $this->settings_name ); ?>[post_types]"
											value="page" <?php checked( $settings['post_types'] ?? 'both', 'page' ); ?>>
										<?php esc_html_e( 'Pages only', 'kombat-links' ); ?>
									</label>
								</fieldset>
								<p class="description">
									<?php esc_html_e( 'Choose where automatic link insertion is active.', 'kombat-links' ); ?>
								</p>
							</td>
						</tr>
					</table>

					<?php submit_button( __( 'Save Settings', 'kombat-links' ) ); ?>
				</form>
			</div>

			<!-- Bulk Actions -->
			<div class="kmbtl-card">
				<h2><?php esc_html_e( 'Bulk Actions', 'kombat-links' ); ?></h2>

				<div class="kmbtl-bulk-actions">
					<div>
						<button id="kmbtl-relink-all" class="button button-secondary button-large">
							<?php esc_html_e( 'Re-link All Posts', 'kombat-links' ); ?>
						</button>
						<p class="description">
							<?php esc_html_e( 'Apply all link rules to existing posts/pages.', 'kombat-links' ); ?>
						</p>

						<!-- Progress bar -->
						<div id="kmbtl-progress-wrap" style="display:none;margin-top:15px;">
							<div class="kmbtl-progress-info">
								<span id="kmbtl-progress-text"><?php esc_html_e( 'Preparing...', 'kombat-links' ); ?></span>
								<span id="kmbtl-progress-percent">0%</span>
							</div>
							<div class="kmbtl-progress-bar-outer">
								<div class="kmbtl-progress-bar-inner" id="kmbtl-progress-bar"></div>
							</div>
							<div id="kmbtl-progress-log" class="kmbtl-progress-log"></div>
						</div>

						<div id="kmbtl-relink-result" style="display:none;margin-top:10px;"></div>
					</div>

					<hr style="margin:20px 0;border:none;border-top:1px solid #eee;">

					<div>
						<button id="kmbtl-remove-all-links" class="button button-link-delete">
							<?php esc_html_e( 'Remove All Kombat Links', 'kombat-links' ); ?>
						</button>
						<p class="description">
							<?php esc_html_e( 'Strip all links created by Kombat Links from every post and page.', 'kombat-links' ); ?>
						</p>
					</div>
				</div>
			</div>
		</div>

		<!-- Modal: Posts where a link was inserted -->
		<div id="kmbtl-modal-overlay" class="kmbtl-modal-overlay" style="display:none;">
			<div class="kmbtl-modal" role="dialog" aria-modal="true" aria-labelledby="kmbtl-modal-title">
				<div class="kmbtl-modal-header">
					<h3 id="kmbtl-modal-title"><?php esc_html_e( 'Posts with this link', 'kombat-links' ); ?></h3>
					<button id="kmbtl-modal-close" class="kmbtl-modal-close" aria-label="<?php esc_attr_e( 'Close', 'kombat-links' ); ?>">
						&times;
					</button>
				</div>
				<div class="kmbtl-modal-body" id="kmbtl-modal-body">
					<div class="kmbtl-modal-loading"><?php esc_html_e( 'Loading...', 'kombat-links' ); ?></div>
				</div>
			</div>
		</div>
		<?php
	}

	// -----------------------------------------------------------------------
	// Dropdown helpers
	// -----------------------------------------------------------------------

	private function render_pages_options() {
		$pages = get_pages( array( 'sort_column' => 'post_title' ) );
		foreach ( $pages as $page ) {
			printf(
				'<option value="%s">%s</option>',
				esc_attr( get_permalink( $page->ID ) ),
				esc_html( $page->post_title )
			);
		}
	}

	private function render_posts_options() {
		$posts = get_posts( array( 'numberposts' => 100, 'post_type' => 'post', 'orderby' => 'title', 'order' => 'ASC' ) );
		foreach ( $posts as $post ) {
			printf(
				'<option value="%s">%s</option>',
				esc_attr( get_permalink( $post->ID ) ),
				esc_html( $post->post_title )
			);
		}
	}

	private function render_products_options() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		$products = get_posts( array( 'post_type' => 'product', 'numberposts' => 100, 'orderby' => 'title', 'order' => 'ASC' ) );
		foreach ( $products as $product ) {
			printf(
				'<option value="%s">%s</option>',
				esc_attr( get_permalink( $product->ID ) ),
				esc_html( $product->post_title )
			);
		}
	}

	// -----------------------------------------------------------------------
	// AJAX: Add rule
	// -----------------------------------------------------------------------

	public function ajax_add_rule() {
		check_ajax_referer( 'kmbtl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'kombat-links' ) );
		}

		$keyword = isset( $_POST['keyword'] ) ? sanitize_text_field( wp_unslash( $_POST['keyword'] ) ) : '';
		$url     = isset( $_POST['url'] )     ? esc_url_raw( wp_unslash( $_POST['url'] ) )             : '';

		if ( empty( $keyword ) || empty( $url ) ) {
			wp_send_json_error( __( 'Keyword and URL are required.', 'kombat-links' ) );
		}

		$post_id = url_to_postid( $url );
		$title   = $post_id ? get_the_title( $post_id ) : wp_parse_url( $url, PHP_URL_PATH );

		$rules   = get_option( $this->option_name, array() );
		$rule_id = md5( $keyword . $url );

		$rules[ $rule_id ] = array(
			'keyword' => $keyword,
			'url'     => $url,
			'title'   => sanitize_text_field( $title ),
			'created' => current_time( 'mysql' ),
		);

		update_option( $this->option_name, $rules );

		wp_send_json_success( array(
			'message' => __( 'Rule added successfully.', 'kombat-links' ),
			'rule'    => $rules[ $rule_id ],
			'id'      => $rule_id,
		) );
	}

	// -----------------------------------------------------------------------
	// AJAX: Delete rule
	// -----------------------------------------------------------------------

	public function ajax_delete_rule() {
		check_ajax_referer( 'kmbtl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'kombat-links' ) );
		}

		$rule_id = isset( $_POST['rule_id'] ) ? sanitize_text_field( wp_unslash( $_POST['rule_id'] ) ) : '';
		$rules   = get_option( $this->option_name, array() );

		if ( isset( $rules[ $rule_id ] ) ) {
			unset( $rules[ $rule_id ] );
			update_option( $this->option_name, $rules );
			wp_send_json_success( __( 'Rule deleted.', 'kombat-links' ) );
		} else {
			wp_send_json_error( __( 'Rule not found.', 'kombat-links' ) );
		}
	}

	// -----------------------------------------------------------------------
	// AJAX: Smart suggestions
	// -----------------------------------------------------------------------

	public function ajax_get_suggestions() {
		check_ajax_referer( 'kmbtl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'kombat-links' ) );
		}

		$suggestions = array();
		$pages       = get_pages( array( 'number' => 20 ) );

		foreach ( $pages as $page ) {
			$keywords = $this->extract_keywords( $page->post_title );
			if ( ! empty( $keywords ) ) {
				$suggestions[] = array(
					'keyword' => sanitize_text_field( $keywords[0] ),
					'url'     => get_permalink( $page->ID ),
					'title'   => $page->post_title,
				);
			}
		}

		wp_send_json_success( $suggestions );
	}

	// -----------------------------------------------------------------------
	// AJAX: Posts that contain a given rule's link
	// -----------------------------------------------------------------------

	public function ajax_get_rule_posts() {
		check_ajax_referer( 'kmbtl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'kombat-links' ) );
		}

		$keyword = isset( $_POST['keyword'] ) ? sanitize_text_field( wp_unslash( $_POST['keyword'] ) ) : '';
		if ( empty( $keyword ) ) {
			wp_send_json_error( __( 'Keyword missing.', 'kombat-links' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_type, post_modified
				 FROM {$wpdb->posts}
				 WHERE post_content LIKE %s
				 AND post_status = 'publish'
				 AND post_type IN ('post','page')
				 ORDER BY post_modified DESC",
				'%kmbtl-auto-link%'
			)
		);

		$posts = array();
		foreach ( $results as $p ) {
			$content = get_post_field( 'post_content', $p->ID );
			if ( preg_match( '/<a\s[^>]*class="kmbtl-auto-link"[^>]*>' . preg_quote( $keyword, '/' ) . '<\/a>/i', $content ) ) {
				$posts[] = array(
					'id'       => $p->ID,
					'title'    => $p->post_title,
					'type'     => $p->post_type,
					'url'      => get_permalink( $p->ID ),
					'edit_url' => get_edit_post_link( $p->ID ),
					'date'     => date_i18n( get_option( 'date_format' ), strtotime( $p->post_modified ) ),
				);
			}
		}

		wp_send_json_success( $posts );
	}

	// -----------------------------------------------------------------------
	// AJAX: Count posts (for progress bar)
	// -----------------------------------------------------------------------

	public function ajax_count_posts() {
		check_ajax_referer( 'kmbtl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'kombat-links' ) );
		}

		$settings   = get_option( $this->settings_name, $this->default_settings() );
		$post_types = $this->get_active_post_types( $settings );

		$query = new WP_Query( array(
			'post_type'      => $post_types,
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'no_found_rows'  => false,
		) );

		wp_send_json_success( array( 'total' => $query->found_posts ) );
	}

	// -----------------------------------------------------------------------
	// AJAX: Re-link in batches
	// -----------------------------------------------------------------------

	public function ajax_relink_batch() {
		check_ajax_referer( 'kmbtl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'kombat-links' ) );
		}

		$offset     = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
		$batch_size = 10;
		$settings   = get_option( $this->settings_name, $this->default_settings() );
		$post_types = $this->get_active_post_types( $settings );
		$rules      = get_option( $this->option_name, array() );

		if ( empty( $rules ) ) {
			wp_send_json_error( __( 'No rules defined.', 'kombat-links' ) );
		}

		$query = new WP_Query( array(
			'post_type'              => $post_types,
			'post_status'            => 'publish',
			'posts_per_page'         => $batch_size,
			'offset'                 => $offset,
			'fields'                 => 'ids',
			'no_found_rows'          => false,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		) );

		$post_ids     = $query->posts;
		$processed    = array();
		$linked_count = 0;

		foreach ( $post_ids as $post_id ) {
			$content     = get_post_field( 'post_content', $post_id );
			$new_content = $this->process_content( $content, $rules, $settings );
			$title       = get_the_title( $post_id );
			$type        = get_post_type( $post_id );

			if ( $new_content !== $content ) {
				wp_update_post( array(
					'ID'           => $post_id,
					'post_content' => $new_content,
				), false, false );
				$linked_count++;
				$processed[] = array( 'title' => $title, 'type' => $type, 'linked' => true );
			} else {
				$processed[] = array( 'title' => $title, 'type' => $type, 'linked' => false );
			}
		}

		wp_send_json_success( array(
			'processed'    => $processed,
			'batch_count'  => count( $post_ids ),
			'linked_count' => $linked_count,
			'done'         => count( $post_ids ) < $batch_size,
		) );
	}

	// -----------------------------------------------------------------------
	// AJAX: Remove all smart links
	// -----------------------------------------------------------------------

	public function ajax_remove_all_links() {
		check_ajax_referer( 'kmbtl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Permission denied.', 'kombat-links' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts}
				 WHERE post_content LIKE %s
				 AND post_status = 'publish'",
				'%kmbtl-auto-link%'
			)
		);

		$count = 0;
		foreach ( $posts as $post ) {
			$clean = preg_replace( '/<a\s[^>]*class="kmbtl-auto-link"[^>]*>(.*?)<\/a>/i', '$1', $post->post_content );
			if ( $clean !== $post->post_content ) {
				wp_update_post( array(
					'ID'           => $post->ID,
					'post_content' => $clean,
				), false, false );
				$count++;
			}
		}

		wp_send_json_success( array( 'removed' => $count ) );
	}

	// -----------------------------------------------------------------------
	// Auto-link on content save
	// -----------------------------------------------------------------------

	public function auto_add_links( $content ) {
		// Only act during an admin post save, not during import/CLI
		if ( ! is_admin() ) {
			return $content;
		}

		$settings   = get_option( $this->settings_name, $this->default_settings() );
		$post_types = $this->get_active_post_types( $settings );

		// Detect post type from the current save context
		$current_type = get_post_type();
		if ( ! $current_type ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Reading post_type in content_save_pre filter.
			$current_type = isset( $_POST['post_type'] ) ? sanitize_key( $_POST['post_type'] ) : '';
		}

		if ( ! $current_type || ! in_array( $current_type, $post_types, true ) ) {
			return $content;
		}

		$rules = get_option( $this->option_name, array() );
		if ( empty( $rules ) ) {
			return $content;
		}

		return $this->process_content( $content, $rules, $settings );
	}

	// -----------------------------------------------------------------------
	// Cron: re-link all posts weekly
	// -----------------------------------------------------------------------

	public function cron_relink_all() {
		$settings   = get_option( $this->settings_name, $this->default_settings() );
		$post_types = $this->get_active_post_types( $settings );
		$rules      = get_option( $this->option_name, array() );

		if ( empty( $rules ) ) {
			return;
		}

		$query = new WP_Query( array(
			'post_type'              => $post_types,
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		) );

		foreach ( $query->posts as $post_id ) {
			$content     = get_post_field( 'post_content', $post_id );
			$new_content = $this->process_content( $content, $rules, $settings );
			if ( $new_content !== $content ) {
				wp_update_post( array(
					'ID'           => $post_id,
					'post_content' => $new_content,
				), false, false );
			}
		}
	}

	// -----------------------------------------------------------------------
	// Core content processing
	// -----------------------------------------------------------------------

	private function process_content( $content, $rules, $settings ) {
		// Remove previously inserted links to avoid nesting on re-runs
		$content = preg_replace( '/<a\s[^>]*class="kmbtl-auto-link"[^>]*>(.*?)<\/a>/i', '$1', $content );

		$links_added = 0;
		$max_links   = intval( $settings['max_links'] );

		foreach ( $rules as $rule ) {
			if ( $links_added >= $max_links ) {
				break;
			}

			$keyword    = $rule['keyword'];
			$url        = $rule['url'];
			$target     = ! empty( $settings['new_tab'] ) ? ' target="_blank" rel="noopener noreferrer"' : '';
			$flags      = ! empty( $settings['case_sensitive'] ) ? '' : 'i';
			$kw_pattern = preg_quote( $keyword, '/' );

			// Skip rule if keyword not found at all
			if ( ! preg_match( "/{$kw_pattern}/{$flags}", $content ) ) {
				continue;
			}

			$already_linked = false;

			// Pattern: capture headings, existing <a> tags, or the keyword
			$pattern = "/(<h[1-6][^>]*>.*?<\/h[1-6]>)|(<a\s[^>]*>.*?<\/a>)|({$kw_pattern})/{$flags}s";

			$content = preg_replace_callback(
				$pattern,
				function ( $matches ) use ( $keyword, $url, $target, $settings, &$links_added, &$already_linked, $max_links ) {
					// Heading or existing link – leave untouched
					if ( ! empty( $matches[1] ) || ! empty( $matches[2] ) ) {
						return $matches[0];
					}

					if ( $links_added >= $max_links ) {
						return $matches[0];
					}

					if ( ! empty( $settings['first_only'] ) && $already_linked ) {
						return $matches[0];
					}

					$already_linked = true;
					$links_added++;

					return '<a href="' . esc_url( $url ) . '"' . $target . ' class="kmbtl-auto-link">' . $matches[0] . '</a>';
				},
				$content
			);
		}

		return $content;
	}

	// -----------------------------------------------------------------------
	// Helper: active post types
	// -----------------------------------------------------------------------

	private function get_active_post_types( $settings ) {
		$setting = $settings['post_types'] ?? 'both';
		if ( 'post' === $setting ) {
			return array( 'post' );
		}
		if ( 'page' === $setting ) {
			return array( 'page' );
		}
		return array( 'post', 'page' );
	}

	// -----------------------------------------------------------------------
	// Helper: extract bigrams from a title (for suggestions)
	// -----------------------------------------------------------------------

	private function extract_keywords( $title ) {
		$words    = explode( ' ', strtolower( sanitize_text_field( $title ) ) );
		$keywords = array();
		for ( $i = 0, $len = count( $words ) - 1; $i < $len; $i++ ) {
			$keywords[] = $words[ $i ] . ' ' . $words[ $i + 1 ];
		}
		return $keywords;
	}

	// -----------------------------------------------------------------------
	// Stats helpers (safe – no user input in queries)
	// -----------------------------------------------------------------------

	private function count_linked_posts() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT ID) FROM {$wpdb->posts}
				 WHERE post_content LIKE %s
				 AND post_status = 'publish'",
				'%kmbtl-auto-link%'
			)
		);
		return (int) $count;
	}

	private function count_total_links() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_content FROM {$wpdb->posts}
				 WHERE post_content LIKE %s
				 AND post_status = 'publish'",
				'%kmbtl-auto-link%'
			)
		);
		$total = 0;
		foreach ( $rows as $post_content ) {
			$total += substr_count( $post_content, 'kmbtl-auto-link' );
		}
		return $total;
	}

	private function count_rule_usage( $keyword ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_content FROM {$wpdb->posts}
				 WHERE post_content LIKE %s
				 AND post_status = 'publish'
				 AND post_type IN ('post','page')",
				'%kmbtl-auto-link%'
			)
		);
		$count = 0;
		foreach ( $rows as $content ) {
			if ( preg_match( '/<a\s[^>]*class="kmbtl-auto-link"[^>]*>' . preg_quote( $keyword, '/' ) . '<\/a>/i', $content ) ) {
				$count++;
			}
		}
		return $count;
	}

	// -----------------------------------------------------------------------
	// Default settings
	// -----------------------------------------------------------------------

	private function default_settings() {
		return array(
			'max_links'      => 3,
			'first_only'     => 1,
			'case_sensitive' => 0,
			'new_tab'        => 0,
			'post_types'     => 'both',
		);
	}
}
