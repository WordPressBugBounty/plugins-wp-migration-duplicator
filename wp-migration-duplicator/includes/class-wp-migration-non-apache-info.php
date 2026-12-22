<?php
if (!defined('ABSPATH')) {
	exit;
}
if (!class_exists('Wt_Mgdb_Inform_Server_Secure')) {

	class Wt_Mgdb_Inform_Server_Secure
	{

		/**
		 * config options 
		 */
		public $plugin			 = "";
		public $banner_message		 = "";
		public $banner_css_class   = "";
		public $should_show_server_info	 = '';
		public $ajax_action_name         = '';
		public $plugin_title             = 'WebToffee WP Backup and Migration';

		public function __construct($plugin)
		{

			$this->plugin					 = $plugin;
			$this->should_show_server_info	 = 'wt_' . $this->plugin . '_show_server_info';

			require_once WP_PLUGIN_DIR . '/wp-migration-duplicator/includes/class-wt-security-helper.php';
			if (!$this->wt_get_display_server_info() && class_exists('Wp_Migration_Duplicator_Security_Helper')) {
				if (Wp_Migration_Duplicator_Security_Helper::wt_mgdp_is_screen_allowed()) {
					$this->banner_css_class = 'wt_' . $this->plugin . '_show_server_info';
					add_action('admin_notices', array($this, 'show_banner'));
					add_action('admin_print_footer_scripts', array($this, 'add_banner_scripts')); /* add banner scripts */
				}
			}
			$this->ajax_action_name = $this->plugin . '_process_show_server_info_action';
			add_action('wp_ajax_' . $this->ajax_action_name, array($this, 'process_server_info__action')); /* process banner user action */
			add_action('init', array($this, 'load_messages'));
		}

		public function load_messages()
		{
			// translators: %s is the plugin title
			$this->banner_message = sprintf( __( "The <b>%s</b> plugin uploads the imported file into <b>wp-content/webtoffee_migrations</b> folder. Please ensure that public access restrictions are set in your server for this folder.", 'wp-migration-duplicator' ), $this->plugin_title );
		}

		/**
		 * 	Prints the banner 
		 */
		public function show_banner()
		{

?>
			<div class="<?php echo esc_attr($this->banner_css_class); ?> notice-warning notice is-dismissible">

				<p>
					<?php echo wp_kses_post($this->banner_message); ?>
				</p>
				<p>
					<?php if ((strpos($_SERVER['SERVER_SOFTWARE'], 'nginx') !== false)) : // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.InputNotValidated ?>
				<h4><?php esc_html_e( 'Incase of Nginx server, copy the below code into your server config file to restrict public access to the wp-content folder or contact the server team to assist accordingly.', 'wp-migration-duplicator' ); ?></h4>
				<code>
					#Deny access to wp-content folders<br />
					location ~* ^/(wp-content)/(.*?)\.(zip|gz|tar|csv|bzip2|7z)$ { deny all; }<br />
					location ~ ^/wp-content/webtoffee_migrations { deny all; }<br />
					location ~ ^/wp-content/migrator_database { deny all; }
				</code>
			<?php endif; ?>
			</p>
			</div>
		<?php
		}

		/**
		 * 	Ajax hook to process user action on the banner
		 */
		public function process_server_info__action()
		{
			check_ajax_referer($this->plugin);
			// This file also loads when the Pro plugin is active, which may ship an older helper class.
			$can_dismiss = method_exists('Wp_Migration_Duplicator_Security_Helper', 'current_user_can_migrate')
				? Wp_Migration_Duplicator_Security_Helper::current_user_can_migrate()
				: current_user_can('manage_options');
			if (!$can_dismiss) {
				wp_send_json_error(null, 403);
			}
			if (isset($_POST['wt_action_type']) && 'dismiss' == $_POST['wt_action_type']) {
				$this->wt_set_display_server_info(1);
			}
			exit();
		}

		/**
		 * 	Add banner JS to admin footer
		 */
		public function add_banner_scripts()
		{
			$ajax_url	 = admin_url('admin-ajax.php');
			$nonce		 = wp_create_nonce($this->plugin);
		?>
			<script type="text/javascript">
				(function($) {
					"use strict";

					/* prepare data object */
					var data_obj = {
						_wpnonce: '<?php echo esc_attr($nonce); ?>',
						action: '<?php echo esc_attr($this->ajax_action_name); ?>',
						wt_action_type: 'dismiss',
					};

					$(document).on('click', '.<?php echo esc_attr($this->banner_css_class); ?> .notice-dismiss', function(e) {
						e.preventDefault();
						$.ajax({
							url: '<?php echo esc_url($ajax_url); ?>',
							data: data_obj,
							type: 'POST',
						});

					});

				})(jQuery)
			</script>
<?php
		}

		public function wt_get_display_server_info()
		{

			if ((strpos($_SERVER['SERVER_SOFTWARE'], 'Apache') !== false) || (strpos($_SERVER['SERVER_SOFTWARE'], 'LiteSpeed') !== false)) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.InputNotValidated
				return true;
			} else {
				return (bool) get_option($this->should_show_server_info);
			}
		}

		public function wt_set_display_server_info($display = false)
		{
			update_option($this->should_show_server_info, $display ? 1 : 0);
		}
	}
}
