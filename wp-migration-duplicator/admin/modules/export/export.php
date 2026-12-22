<?php

/**
 * Export section of the plugin
 *
 * @link       
 * @since 1.1.2     
 *
 * @package  Wp_Migration_Duplicator  
 */
if (!defined('ABSPATH')) {
	exit;
}
class Wp_Migration_Duplicator_Export
{
	public $module_id = '';
    public static $status_arr=array();
	public $folders;
	public $exclude_items;
	public static $module_id_static = '';
	public $module_base = 'export';
	public $export_id = 0;
    public $action_modules=array('export'=>'export');

	/**
	 * Option for the export lock: the export that holds it, when it started, its last step, and
	 * whether it is still running. Kept after release, so an export can tell a newer one started.
	 */
	const EXPORT_LOCK_OPTION = 'wt_mgdp_export_lock';

	/**
	 * Seconds without a step after which a running export counts as abandoned (tab closed, PHP fatal).
	 * Filter: wt_mgdp_export_lock_timeout.
	 */
	const EXPORT_LOCK_TIMEOUT = 600;

	public $step_list = array(
		'start_export',
		'export_db',
                'split_db',
		'export_files',
	);
	public $ajax_action_list = array(
		'start_export',
		'stop_export',
		'export_db',
                'split_db',
		'export_files',
             
	);

	public function __construct()
	{
            	self::$status_arr=array(
			'not_started'=>0, //not started yet
			'finished'=>1, //at least one completed
			'disabled'=>2, //disabled
			'running'=>3, //cron on running, eg: at least one batch completed
			'uploading'=>4, //uploading exported file
			'downloading'=>5, //downloading the file to import
		);
		$this->module_id = Wp_Migration_Duplicator::get_module_id($this->module_base);
		add_action('wp_ajax_wt_mgdp_export', array($this, 'ajax_main'), 1);
				
		require_once  plugin_dir_path(__FILE__) . "wt-filetree.php";
		$wp_content = ABSPATH . 'wp-content';
		$this->folders =  new Wt_File_Tree($wp_content);
		$this->exclude_items = $this->get_exclude_items();

		add_filter('wt_mgdp_plugin_settings_tabhead', array($this, 'settings_tabhead'));
		add_action('wt_mgdp_plugin_out_settings_form', array($this, 'out_settings_form'));
		add_action('wt_mgdp_backups_head', array($this, 'backup_page_export_btn'), 10, 2);

		add_action('wt_migrator_exlcude_files', array($this, 'exclude_unwanted_modules'), 11, 0);
		add_action('wt_migrator_exlcude_files_cron', array($this, 'exclude_unwanted_modules_cron'), 11, 0);
		add_action('admin_enqueue_scripts', array($this, 'add_export_module_css'));
                add_action('wp_ajax_mgdp_plugin_save_schedule',array($this,'save_schedule'));
                add_action('wp_ajax_mgdp_plugin_save_settings',array($this,'wt_save_settings'));
                add_action('wp_ajax_mgdp_plugin_delete_schedule',array($this,'wt_delete_schedule'));
                add_action('wp_ajax_mgdp_get_file_size',array($this,'mgdp_get_file_size'));
                //hook for scheduling cron
		add_action('init', array($this, 'schedule_cron'));
                /* add interval time for cron */
		add_filter('cron_schedules', array($this, 'set_cron_interval'));
                /* Hook cron based on action types */
		$this->prepare_cron();

	}

	/**
	 * 	@since 1.1.2
	 *	Showing an export button on top of the backup list table
	 */
	public function backup_page_export_btn($backup_list, $offset)
	{
?>
		<button class="button button-primary wt_mgdp_create_backup" style="float:right;"><?php esc_html_e('Goto Export', 'wp-migration-duplicator'); ?></button>
		<script type="text/javascript">
			jQuery(document).ready(function() {
				jQuery(document).on('click', '.wt_mgdp_create_backup', function() {
					window.location.hash = "#wt-mgdp-export"; /* switching tab */
				});
			});
		</script>
<?php
	}

	/**
	 * 	@since 1.1.2 	Main ajax hook to handle all ajax requests
	 *	@since 1.1.5 	User role checking enabled
	 */
	public function ajax_main($data = array())
	{
   //cron
                if (isset($data['schedule_type']) && $data['schedule_type'] == 'cron') {
                    foreach ($data['data'] as $d_key => $d_value) {
                        if ($d_key == 'action') {
                            continue;
                            ;
                        }
                        $_POST[$d_key] = $d_value;
                    }
                }//cron
		$action = Wp_Migration_Duplicator_Security_Helper::sanitize_item(wp_unslash($_POST['sub_action'])); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		$out = array(
			'status' => false,
			'msg' => __('Error', 'wp-migration-duplicator'),
			'step_finished' => 0,
			'finished' => 0,
			'step' => $action,
			'sub_percent' => 0,
			'percent' => 0,
			'percent_label' => '',
			'sub_percent_label' => '',
		);
		/**
		 *	@since 1.1.5
		 *	User role checking enabled
		 */
		if (!Wp_Migration_Duplicator_Security_Helper::check_write_access(WT_MGDP_POST_TYPE, $this->module_id) && (!isset($data['schedule_type']) || $data['schedule_type']!= 'cron' )) {
			echo json_encode($out);
			exit();
		}
		$is_cron  = isset($data['schedule_type']) && 'cron' === $data['schedule_type'];
		$step_ran = false;
		if (in_array($action, $this->ajax_action_list) && method_exists($this, $action)) {
			$this->export_id = (isset($_POST['export_id']) ? intval($_POST['export_id']) : 0); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			// Exports share the migrator_database folder, so only one may run at a time.
			$is_step    = in_array($action, $this->step_list, true);
			$lock_state = $is_step ? $this->check_export_lock($action, $is_cron) : 'ok';
			if ('ok' === $lock_state) {
				$out      = $this->{$action}($out);
				$step_ran = true;
			} else {
				$out = $this->refuse_locked_export_step($out, $lock_state);
			}
		} else {
			//error
		}
		$current_step_index = (int) array_search($action, $this->step_list);
		$single_step_percent = (100 / count($this->step_list));
		$main_percent = $single_step_percent * $current_step_index;
		$out['percent'] = round($main_percent + (($out['sub_percent'] / 100) * $single_step_percent));
		$out['export_id'] = $this->export_id;

		if ($out['step_finished'] == 1) //step finished move to next step
		{
                        $step_array_key = array_search($out['step'], $this->step_list);
			if (isset($this->step_list[$step_array_key + 1])) //next step exists
			{
				$out['step'] = $this->step_list[$step_array_key + 1];
				$out['offset'] = 0;
				$out['limit'] = 1;
			} else {
				$out['finished'] = 1;
				$out['percent'] = 100;
				$out['sub_percent'] = 100;
				$out['percent_label'] = '<span class="export_complete" style="color:green;display:block ">' . __('Export completed', 'wp-migration-duplicator') . '</span>';
			}
		}
		if ($step_ran) {
			$this->update_export_lock_after_step($action, $out, $is_cron);
		}
                if (isset($data['schedule_type']) && $data['schedule_type'] == 'cron') {//cron
                    return $out;
                }
		echo json_encode($out);
		exit();
	}

	/**
	 * 	@since 1.1.2
	 *	Stop the current export
	 */
	private function stop_export($out)
	{
                $export_log = isset($_POST['export_id']) ? Wp_Migration_Duplicator::get_log_by_id(absint($_POST['export_id'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                $log_data = json_decode($export_log['log_data'], true);
                $backup_file_name = $log_data['backup_file'];
                $file_name = Wp_Migration_Duplicator::$backup_dir . '/' . $backup_file_name;
                if(file_exists($file_name)){
                    unlink($file_name);
                }
                $log_file_name = Wp_Migration_Duplicator::$backup_dir . '/' . "path_details".absint($_POST['export_id']).md5($backup_file_name).".json"; // phpcs:ignore WordPress.Security.NonceVerification.Missing
                if(file_exists($log_file_name)){
                    unlink($log_file_name);
                }
                // Delete all database export fragments to prevent credential exposure after an aborted export.
                // Not while another export is running: the folder holds that export's files now.
                $wt_mgdp_db_dir = Wp_Migration_Duplicator::$database_dir;
                if ( is_dir( $wt_mgdp_db_dir ) && ! $this->is_other_export_running() ) {
                    Wp_Migration_Duplicator::wt_mgt_delete_files( $wt_mgdp_db_dir );
                }

		//update log status
		$to_db_where_arr = array('id_wtmgdp_log' => isset($_POST['export_id']) ? absint($_POST['export_id']) : 0); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		Wp_Migration_Duplicator::delete_log($to_db_where_arr);
		$out['status'] = true;
		return $out;
	}

	/**
	 * Check, before an export step runs, that this export may use the shared work folder.
	 *
	 * Every export empties and refills wp-content/migrator_database, so two exports at once corrupt
	 * each other. A new export waits while another one holds the lock. A later step of an export
	 * that a newer export has replaced is refused, because its files in that folder are gone.
	 *
	 * @since 1.6.5
	 * @param string $action  Export step.
	 * @param bool   $is_cron Whether a scheduled export runs this step.
	 * @return string 'ok', 'busy' (another export is running) or 'lost' (a newer export started).
	 */
	private function check_export_lock( $action, $is_cron ) {
		$lock = $this->get_export_lock();
		if ( 'start_export' === $action ) {
			if ( $this->is_export_lock_active( $lock ) ) {
				return 'busy';
			}
			$this->save_export_lock( 0, time(), true, $is_cron ); // start_export creates the export ID.
			return 'ok';
		}
		if ( $this->export_id > 0 && $this->export_id === $lock['export_id'] ) {
			$this->save_export_lock( $this->export_id, $lock['started'], true, $is_cron );
			return 'ok';
		}
		return $this->check_export_lock_for_other_export( $lock, $is_cron );
	}

	/**
	 * Lock check for a later step of an export that does not hold the lock.
	 *
	 * @since 1.6.5
	 * @param array $lock    From get_export_lock().
	 * @param bool  $is_cron Whether a scheduled export runs this step.
	 * @return string 'ok' or 'lost'.
	 */
	private function check_export_lock_for_other_export( $lock, $is_cron ) {
		$export_log = Wp_Migration_Duplicator::get_log_by_id( $this->export_id );
		if ( empty( $export_log ) ) {
			return 'ok'; // Unknown export: the step reports that itself. Leave the lock alone.
		}
		$created_at = isset( $export_log['created_at'] ) ? (int) $export_log['created_at'] : 0;
		if ( $this->is_export_lock_active( $lock ) || $lock['started'] > $created_at ) {
			return 'lost';
		}
		// No lock yet, e.g. an export that began before this version: it takes the lock.
		$this->save_export_lock( $this->export_id, $created_at, true, $is_cron );
		return 'ok';
	}

	/**
	 * After a step: store the new export's ID, and release the lock once the export finished, was
	 * stopped, or a step failed. Cron retries a failed step, and that retry takes the lock back if
	 * no other export started meanwhile, so a schedule that keeps failing never blocks other backups.
	 *
	 * @since 1.6.5
	 * @param string $action  Export step or stop_export.
	 * @param array  $out     Step result.
	 * @param bool   $is_cron Whether a scheduled export ran this step.
	 */
	private function update_export_lock_after_step( $action, $out, $is_cron ) {
		$lock = $this->get_export_lock();
		if ( 'start_export' === $action && $lock['running'] && 0 === $lock['export_id'] ) {
			$lock['export_id'] = (int) $this->export_id;
			$this->save_export_lock( $lock['export_id'], $lock['started'], true, $is_cron );
		}
		$ended = empty( $out['status'] ) || ! empty( $out['finished'] ) || 'stop_export' === $action;
		if ( $ended && $lock['export_id'] === (int) $this->export_id ) {
			$this->save_export_lock( $lock['export_id'], $lock['started'], false, $is_cron );
		}
	}

	/**
	 * Response for a step the export lock did not allow.
	 *
	 * @since 1.6.5
	 * @param array  $out        Default step output.
	 * @param string $lock_state 'busy' or 'lost'.
	 * @return array
	 */
	private function refuse_locked_export_step( $out, $lock_state ) {
		$out['status'] = false;
		if ( 'lost' === $lock_state ) {
			$out['lock_lost'] = 1;
			$out['msg']       = esc_html__( 'This backup was stopped because another backup was started after it. Please start it again.', 'wp-migration-duplicator' );
			return $out;
		}
		$lock    = $this->get_export_lock();
		$wait    = $this->get_export_lock_timeout() - ( time() - $lock['heartbeat'] );
		$minutes = max( 1, (int) ceil( $wait / 60 ) );
		// translators: %d: minutes until a backup that stopped responding no longer blocks a new one.
		$msg        = __( 'Another backup is already running. Wait for it to finish, then try again. If it has stopped responding, you can start a new backup in %d minutes.', 'wp-migration-duplicator' );
		$out['msg'] = esc_html( sprintf( $msg, $minutes ) );
		return $out;
	}

	/**
	 * The export lock, with every field present.
	 *
	 * @since 1.6.5
	 * @return array export_id, started, heartbeat (timestamps) and running.
	 */
	private function get_export_lock() {
		$lock = get_option( self::EXPORT_LOCK_OPTION, array() );
		$lock = is_array( $lock ) ? $lock : array();
		return array(
			'export_id' => isset( $lock['export_id'] ) ? (int) $lock['export_id'] : 0,
			'started'   => isset( $lock['started'] ) ? (int) $lock['started'] : 0,
			'heartbeat' => isset( $lock['heartbeat'] ) ? (int) $lock['heartbeat'] : 0,
			'running'   => ! empty( $lock['running'] ),
		);
	}

	/**
	 * Store the export lock, with the current time as its last activity.
	 *
	 * @since 1.6.5
	 * @param int  $export_id Export holding the lock (0 while start_export creates it).
	 * @param int  $started   When that export started.
	 * @param bool $running   False once it finished, was stopped or failed.
	 * @param bool $is_cron   Whether it is a scheduled export.
	 */
	private function save_export_lock( $export_id, $started, $running, $is_cron ) {
		$lock = array(
			'export_id' => (int) $export_id,
			'started'   => (int) $started,
			'heartbeat' => time(),
			'running'   => (bool) $running,
			'cron'      => (bool) $is_cron,
		);
		update_option( self::EXPORT_LOCK_OPTION, $lock, false );
	}

	/**
	 * Whether the lock is held by an export that is still running and has run a step recently.
	 *
	 * @since 1.6.5
	 * @param array $lock From get_export_lock().
	 * @return bool
	 */
	private function is_export_lock_active( $lock ) {
		return $lock['running'] && ( time() - $lock['heartbeat'] ) < $this->get_export_lock_timeout();
	}

	/**
	 * @since 1.6.5
	 * @return int Seconds, see EXPORT_LOCK_TIMEOUT.
	 */
	private function get_export_lock_timeout() {
		$timeout = (int) apply_filters( 'wt_mgdp_export_lock_timeout', self::EXPORT_LOCK_TIMEOUT );
		return $timeout > 0 ? $timeout : self::EXPORT_LOCK_TIMEOUT;
	}

	/**
	 * Whether an export other than the current one is running.
	 *
	 * @since 1.6.5
	 * @return bool
	 */
	private function is_other_export_running() {
		$lock = $this->get_export_lock();
		return $this->is_export_lock_active( $lock ) && $lock['export_id'] !== (int) $this->export_id;
	}
        

	/**
	 * @since 1.1.4
	 * Get list of extensions to be excluded while exporting. via filter
	 * 
	 */
	private function get_exclude_extensions()
	{
		$to_exclude_extensions = array('DS_Store');
		$to_exclude_extensions = apply_filters('wt_mgdp_exclude_extensions', $to_exclude_extensions);
		$to_exclude_extensions = (!is_array($to_exclude_extensions) ? array() : $to_exclude_extensions);
		return $to_exclude_extensions;
	}

	/**
	 * Reduce a requested local backup name to a plain file name inside the backup folder.
	 *
	 * The name is appended to the backup folder path, so "../uploads/x" used to write the zip into
	 * the public uploads folder. Characters stay as before; only folder parts are removed.
	 *
	 * @since 1.6.5
	 * @param string $name Requested name, without the .zip extension.
	 * @return string File name, or '' when nothing usable is left.
	 */
	private static function sanitize_local_backup_name($name)
	{
		$name = Wp_Migration_Duplicator_Security_Helper::sanitize_item($name, 'text');
		$name = wp_basename($name); // Splits on both / and \, and is safe for multibyte names.
		if ('.' === $name || '..' === $name) {
			return '';
		}
		return $name;
	}

	/**
	 * @since 1.1.2
	 * Get list of items(files and folders) to be excluded while exporting. via filter
	 * 
	 */
	private function get_exclude_items()
	{
		/* filter to exclude items via filter only items that are directly under `wp-content` */
		$to_exclude_items = array('ai1wm-backups', 'updraft', 'uploads/backup-guard');
		$to_exclude_items = apply_filters('wt_mgdp_exclude_files', $to_exclude_items);
		$to_exclude_items = (!is_array($to_exclude_items) ? array() : $to_exclude_items);
		$must_exclude_items = array('.', '..', 'webtoffee_migrations');
		$to_exclude_items = array_unique(array_merge($to_exclude_items, $must_exclude_items));

		return $to_exclude_items;
	}

	/**
	* @since 1.1.2
	* Start export, checks files and DB count and also exports DB via `export_db` method, Ajax sub function
	* @since 1.1.4 file extension exclusion checking added
	*/
	private function start_export($out)
	{          
            $export_id=Webtoffe_logger::create_history_entry('', 'Export');
             /* setting history_id in Log section */
            if($export_id!=0) //first batch then create a history entry
            {
		Webtoffe_logger::$history_id=$export_id;
            }
            $memory = @size_format(ini_get('memory_limit'));
            $wp_memory = @size_format(wp_convert_hr_to_bytes(WP_MEMORY_LIMIT));                       
            $error_message = '---[ New export started at '.date('Y-m-d H:i:s').' ] PHP Memory: ' . $memory . ', WP Memory: ' . $wp_memory; // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
            Webtoffe_logger::write_log( 'Export','---[ New export started at '.date('Y-m-d H:i:s').' ] PHP Memory: ' . $memory . ', WP Memory: ' . $wp_memory ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
            Webtoffe_logger::write_log( 'Export','Backup process initiated..' );
            $export_type_array = array('files_and_db','files','db');
            $export_type = (isset($_POST['export_type']) && !empty($_POST['export_type'])&& in_array($_POST['export_type'], $export_type_array)) ? sanitize_text_field(wp_unslash($_POST['export_type'])) : 'files_and_db'; // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $tables_arr = array();
            if($export_type == 'db' || $export_type == 'files_and_db'){

            
            Webtoffe_logger::write_log( 'Export','Checking database connection' );
  
		global $wpdb;
		$mysqli = $this->get_mysqli();
		if (!$mysqli) {
                        Webtoffe_logger::write_log( 'Export','Failed to connect to MySQL. Please check the log file for more details.' );
			$out['status'] = false;
			$out['msg'] = __('Failed to connect to MySQL. Please check the log file for more details.', 'wp-migration-duplicator');
			return $out;
		}
                Webtoffe_logger::write_log( 'Export','Database connection successfully established' );
	
		$queryTables = $mysqli->query('SHOW TABLES');
		while ($row = $queryTables->fetch_row()) {
			$tables_arr[] = $row[0];
		}
                $exclude_table_list = array($wpdb->prefix.'wtmgdp_log',$wpdb->prefix.'wt_mgdp_action_history');
                $target_tables = array();
                $target_tables =array_diff($tables_arr,$exclude_table_list);
                $limit_tables_arr = self::wt_table_export_limit_desider($target_tables,$mysqli);
                $tables_arr = $limit_tables_arr;
                 Webtoffe_logger::write_log( 'Export','Database backup process initialized...' );
                //check db directory already exist
                $backup_folder_name = Wp_Migration_Duplicator::$database_dir;
                if (is_dir($backup_folder_name)) {
                    Webtoffe_logger::write_log( 'Export','Database backup directory already exist.' );
                    $dir = $backup_folder_name;
                    $di = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
                    $ri = new RecursiveIteratorIterator($di, RecursiveIteratorIterator::CHILD_FIRST);
                    foreach ( $ri as $file ) {
                            $file->isDir() ?  rmdir($file) : unlink($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
                    }
                    rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
                    Webtoffe_logger::write_log( 'Export','Old database backup directory removed.' );
                }
		//directories & files in wp-content
		$database_directory = Wp_Migration_Duplicator::$database_dir;
		if (!is_dir($database_directory)) {
			$oldmask = umask(0);
			$directory_status = mkdir($database_directory, 0755); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			umask($oldmask);
			if (!$directory_status) {
				$error_message = 'Unable to create database directory. Please check write permission for `wp-content` folder.';
                                Webtoffe_logger::write_log( 'Export',$error_message );
				Webtoffe_logger::error($error_message);
				$out['status'] = false;
				// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
				$out['msg'] = __($error_message, 'wp-migration-duplicator');
				return $out;
			} else {
				//add an index file to block directory listing
				$fh = fopen($database_directory . '/index.php', "w"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				if (is_resource($fh)) {
					fwrite($fh, '<?php // Silence is golden'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				}
				fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				// Deny direct HTTP access (Apache + IIS). Nginx: exposure window closed via cleanup on Stop/completion.
				$wt_mgdp_htfiles = array(
					'.htaccess'  => 'deny from all',
					'web.config' => '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<configuration><system.webServer><security><requestFiltering><denyUrlSequences><add sequence=".sql"/></denyUrlSequences></requestFiltering></security></system.webServer></configuration>',
				);
				foreach ( $wt_mgdp_htfiles as $wt_mgdp_htfile => $wt_mgdp_htcontent ) {
					if ( ! file_exists( $database_directory . '/' . $wt_mgdp_htfile ) ) {
						$wt_mgdp_htfh = @fopen( $database_directory . '/' . $wt_mgdp_htfile, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
						if ( is_resource( $wt_mgdp_htfh ) ) {
							fwrite( $wt_mgdp_htfh, $wt_mgdp_htcontent ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
							fclose( $wt_mgdp_htfh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
						}
					}
				}
			}
		}
                Webtoffe_logger::write_log( 'Export','Database backup directory successfully created' );

            }
		$to_exclude_items	=	$this->get_exclude_items();
		$exclude	=	(isset($_POST['exclude']) && is_array($_POST['exclude']) ? Wp_Migration_Duplicator_Security_Helper::sanitize_item($_POST['exclude'],'text_arr') : array()); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$to_exclude_items	= array_unique(array_merge($to_exclude_items, $exclude));
		/**
		 * @since 1.1.4  take all file extensions to exclude
		 */
		$to_exclude_extensions = $this->get_exclude_extensions();
		$file_arr = array();
		$dir_arr = array();
               
		$files = scandir(WP_CONTENT_DIR);
		foreach ($files as $file) {
			if (!in_array($file, $to_exclude_items)) {
				$full_path = WP_CONTENT_DIR . '/' . $file;
				if (is_dir($full_path)) {
					$dir_arr[] = $file;
				} else {
					if (!$this->is_need_to_exclude_extension($to_exclude_extensions, $file)) {
						$file_arr[] = $file;
					}
				}
			}
		}
               
                if($export_type == 'db'){
                    unset($dir_arr,$file_arr);
                    $file_arr = array();
                    $dir_arr= array();
                    if(!extension_loaded('zip')){
                        $dir_arr= array("migrator_database");
                    }
                }
		if (!is_dir(Wp_Migration_Duplicator::$backup_dir)) {
			$oldmask = umask(0);
			$backup_directory = mkdir(Wp_Migration_Duplicator::$backup_dir, 0775); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			umask($oldmask);
			if (!$backup_directory) {
				$error_message = 'Unable to create backup directory. Please check write permission for `wp-content` folder.';
                                Webtoffe_logger::write_log( 'Export',$error_message );
				Webtoffe_logger::error($error_message);
				$out['status'] = false;
				// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
				$out['msg'] = __($error_message, 'wp-migration-duplicator');
				return $out;
			} else {
				//add an index file to block directory listing
				$fh = fopen(Wp_Migration_Duplicator::$backup_dir . '/index.php', "w"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
				if (is_resource($fh)) {
					fwrite($fh, '<?php // Silence is golden'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				}
				fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}

                $itteration_file_path = array();
                $file_path = array();
                $dir_arrr = array();
                $exclude	=	(isset($_POST['exclude']) && is_array($_POST['exclude']) ? Wp_Migration_Duplicator_Security_Helper::sanitize_item($_POST['exclude'],'text_arr') : array()); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
                // Entries are relative to wp-content: no walking outside it.
                $exclude	=	Wp_Migration_Duplicator_Security_Helper::filter_safe_relative_paths($exclude);
                foreach ($dir_arr as $fkey => $file_name) {
                    $itteration_file_path[] = self::wt_gets_complete_file_path($file_name,$exclude);
                }
                foreach ($itteration_file_path as $key => $value) { 
                  if (is_array($value)) { 
                    $file_path = array_merge($file_path, ($value)); 
                  }
                }
                $dir_arrr = self::wt_split_file_path($file_path);
                
                $find = array();
		$replace = array();  
		$tme = time();
                $file_name = isset($_POST['local_filename']) && !empty($_POST['local_filename'])? self::sanitize_local_backup_name(wp_unslash($_POST['local_filename'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                $export_option = isset($_POST['export_option']) && !empty($_POST['export_option'])? Wp_Migration_Duplicator_Security_Helper::sanitize_item(wp_unslash($_POST['export_option']),'text') : 'local'; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

                $i=1;
                $candidate_name = $file_name;
                // Add " (1)", " (2)"... until the name is free, so an existing backup is never reused.
                while('' !== $file_name
                    && file_exists(Wp_Migration_Duplicator::$backup_dir . '/' . $candidate_name . '.zip')){
                 $candidate_name = $file_name." ($i)";
                 $file_name_new = $candidate_name;
                 $i++;
                }
				$randomstring = Wp_Migration_Duplicator_Security_Helper::generateRandomString();
                $backup_file_name = !empty($file_name_new) ?$file_name_new.'.zip':$randomstring.date('Y-m-d-h-i-sa', $tme) . '.zip'; // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
		$log_data = array('tables' => $tables_arr, 'files' => $file_arr, 'dirs' => $dir_arr, 'find' => $find, 'replace' => $replace, 'backup_file' => $backup_file_name ,'export_type' => $export_type,'export_location' => $export_option);

		$data_arr = array(
			'log_name' => date('Y-m-d h:i:s A'), // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
			'log_data' => json_encode($log_data),
			'status' => Wp_Migration_Duplicator::$status_incomplete,
			'log_type' => 'export',
			'created_at' => $tme,
			'updated_at' => $tme,
		);
                if(! empty( $target_tables )){
                    $db_import_help_data = array();
                   $target_tables_save=array();
                   $db_import_help_data['domain_name'] = get_option('siteurl');
                   $db_import_help_data['db_prefix'] = $wpdb->prefix;
                    $target_tables_save = str_replace($wpdb->prefix, 'webtoffee_', $target_tables);
                    $db_import_help_data['wt_tables'] = $target_tables_save;

                    $tbl_file_name = Wp_Migration_Duplicator::$database_dir."/webtofee_tables.json";
                   if( file_exists($tbl_file_name)){
                       @unlink($tbl_file_name);
                   }
                    $fp = fopen($tbl_file_name, "w"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                    if (is_resource($fp)) {
                        fwrite($fp, json_encode($db_import_help_data)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                    }
                     fclose($fp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                     unset($target_tables_save);unset($db_import_help_data);
                }
		$this->export_id = Wp_Migration_Duplicator::create_log($data_arr);
                if( file_exists(Wp_Migration_Duplicator::$backup_dir . '/path_details'.$this->export_id.md5($backup_file_name).'.json')){
                      @unlink(Wp_Migration_Duplicator::$backup_dir . '/path_details'.$this->export_id.md5($backup_file_name).'.json');
                  }
                $ffp = fopen(Wp_Migration_Duplicator::$backup_dir . '/path_details'.$this->export_id.md5($backup_file_name).'.json', "w"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                if (is_resource($ffp)) {
                    fwrite($ffp, json_encode($dir_arrr)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                }
                fclose($ffp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                if($export_type == 'db' || $export_type == 'files_and_db'){
                    Webtoffe_logger::write_log( 'Export','Database backup process started..' );
                }
		return $this->export_db($out);
	}

	private function is_need_to_exclude_extension($to_exclude_extensions, $file_path)
	{	
		
		$file_arr = explode('.', $file_path);
		$ext = end($file_arr);
		return in_array($ext, $to_exclude_extensions);
	}

	/**
	 * @since 1.1.2
	 * Checking the {file/its parent folder} is in the exclude list
	 * @param array $to_exclude_items list of items to exclude
	 * @param string $sub_real_path current file path
	 */
	private function is_need_to_exclude($to_exclude_items, $sub_real_path)
	{
		$is_need_to_exclude = 0;
		/* checking files in exclude list */
		$str_reminder1 = str_replace($to_exclude_items, '', $sub_real_path);
		if ($str_reminder1 != $sub_real_path) /* found then need to verfify its on front of the string */ {
			foreach ($to_exclude_items as $excl) {
				if (strpos($sub_real_path, $excl) === 0) {
					$is_need_to_exclude = 1; //skipping the file
				}
			}
		}
		return $is_need_to_exclude;
	}

	/**
	* @since 1.1.2
	* Export files recrusively, Ajax sub function
	* @param array $out array of output
	*/
	public function export_files($out)
	{

		$export_log = $this->get_check_export_log();
		if (!$export_log) {
                        Webtoffe_logger::write_log( 'Export','export_log error' );
			return $out; //error
		}
                
                $log_data = json_decode($export_log['log_data'], true);
                $backup_file_name = $log_data['backup_file'];
                
                if(file_exists(Wp_Migration_Duplicator::$backup_dir . '/path_details'.$this->export_id.md5($backup_file_name).'.json')){
                    $path_Array = json_decode(file_get_contents(Wp_Migration_Duplicator::$backup_dir . '/path_details'.$this->export_id.md5($backup_file_name).'.json'));
                }else{
                    Webtoffe_logger::write_log( 'Export','Path file missing.' );
		   return $out; //error
                }

		$offset = isset($_POST['offset']) ? intval($_POST['offset']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$limit = isset($_POST['limit']) ? intval($_POST['limit']) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

                set_time_limit(0); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
                ini_set('max_execution_time', -1); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
                ini_set('memory_limit', -1); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged

		$backup_file = Wp_Migration_Duplicator::$backup_dir . '/' . $backup_file_name;
                if ($offset == 0) { 
                         Webtoffe_logger::write_log( 'Export','Files and directories prepared for backup...' );
                         Webtoffe_logger::write_log( 'Export','Using PclZip module to create the backup' );
                } 

                $to_exclude_items =	$this->get_exclude_items();
                $exclude = (isset($_POST['exclude']) && is_array($_POST['exclude']) ? Wp_Migration_Duplicator_Security_Helper::sanitize_item($_POST['exclude'],'text_arr') : array()); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
                $to_exclude_items = array_unique(array_merge($to_exclude_items, $exclude));
                /**
                 * @since 1.2.2  take all file extensions to exclude
                 */
                $to_exclude_extensions = $this->get_exclude_extensions();
                
                if(!defined('PCLZIP_TEMPORARY_DIR') || PCLZIP_TEMPORARY_DIR == ''){
                    $temp_path = rtrim(sys_get_temp_dir(), '/').'/';
                    define('PCLZIP_TEMPORARY_DIR', $temp_path);
                }
				  
                if (!class_exists('PclZip')) {
                    include ABSPATH . 'wp-admin/includes/class-pclzip.php';
                }

                $archive = new PclZip($backup_file);
                        /* we take all files as one entry */
		$total_files = count($log_data['files']);
		$total_dirs = count($path_Array);

                if ($offset == 0) { 
                    Webtoffe_logger::write_log( 'Export','Starting compression process...' );
                    Webtoffe_logger::write_log( 'Export','Total files:'. $total_files .' Total directorys:'.$total_dirs);
                }
		$total_items = ($total_files > 0 ? 1 : 0) + count($path_Array);
		if ($offset == 0 && $total_files > 0) //first export files (if exists)
		{
			foreach ($log_data['files'] as $file) {
				$full_path = WP_CONTENT_DIR . '/' . $file;
				if (!in_array($file, $to_exclude_items)) {
                                    $fullfile_path = WP_CONTENT_DIR;
                                    $archive->add($full_path, PCLZIP_OPT_REMOVE_PATH, $fullfile_path);
					//$zip->addFile($full_path, $file);
				}
			}
			// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
			$out['sub_percent_label'] = __($total_files . " file(s) exported.", 'wp-migration-duplicator');
                        Webtoffe_logger::write_log( 'Export',$total_files . " files exported.");
		} else //export directories
		{
			if (count($path_Array) > 0) {
				//if file exists then real offset will be leasser than one
				$real_offset = ($total_files > 0 ? $offset - 1 : $offset);
                                $total_exported_directories = $real_offset + 1;
				if (isset($path_Array[$real_offset])) {
                                    $file_path = WP_CONTENT_DIR;
                                    $archive->add($path_Array[$real_offset], PCLZIP_OPT_REMOVE_PATH, $file_path);
                                              
				// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
                                    $out['sub_percent_label'] = __($total_exported_directories . " out of " . $total_dirs . " directory checkpoint exported.", 'wp-migration-duplicator');
                                    Webtoffe_logger::write_log( 'Export',$total_exported_directories . " out of " . $total_dirs . " directory checkpoint exported.");
					
				} else {
					$out['status'] = true;
					$out['step_finished'] = 1;
					return $out;
				}
			} else {
				$out['status'] = true;
				$out['step_finished'] = 1;
				return $out;
			}
		}
                
		$new_offset = $offset + $limit;
		if ($total_items <= $new_offset) {			
			$database_directory = Wp_Migration_Duplicator::$database_dir;
			if (file_exists($database_directory)) {
                                @unlink(Wp_Migration_Duplicator::$database_dir."/webtofee_tables.json");
                                @unlink(Wp_Migration_Duplicator::$backup_dir . '/path_details'.$this->export_id.md5($backup_file_name).'.json');
				Wp_Migration_Duplicator::wt_mgt_delete_files($database_directory);                             
                                 Webtoffe_logger::write_log( 'Export', " Database backup directory removed sucessfully");
			}
			//add an index file to block directory listing
			$to_db_arr = array('status' => Wp_Migration_Duplicator::$status_complete);
			$to_db_where_arr = array('id_wtmgdp_log' => $this->export_id);
			Wp_Migration_Duplicator::update_log($to_db_arr, $to_db_where_arr);

			$out['step_finished'] = 1;
			$out['backup_file'] = html_entity_decode(Wp_Migration_Duplicator_Admin::generate_backup_file_url($backup_file_name)); 
                        $msg = __('Export file processing completed','wp-migration-duplicator');
                        Webtoffe_logger::write_log( 'Export','Backup completed successfully!' );
                        $msg.='<span class="wt_mgdp_popup_close" style="line-height:10px;width:auto" onclick="popup_handler.hide_export_info_box();">X</span>';                           
                        $msg.='<span class="wt_mgdp_info_box_finished_text" style="font-size: 10px; display:block">';
                        $msg.=__('You can manage exports from Backups section.','wp-migration-duplicator');
                        $msg.='<a class="button button-secondary" style="margin-top:10px;" onclick="popup_handler.hide_export_info_box();" target="_blank" href="'.$out['backup_file'].'" >'.__('Download file','wp-migration-duplicator').'</a></span>';
                        
                        $out['msg']=$msg;
                                //content_url() . Wp_Migration_Duplicator::$backup_dir_name . "/" . $backup_file_name;
			$out['backup_file_name'] = $backup_file_name;
			// translators: 1: total files, 2: total directories
			$out['sub_percent_label'] = __(sprintf("%d files and %d directories exported", $total_files, $total_dirs), 'wp-migration-duplicator'); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
			// translators: 1: total files, 2: total directories, 3: total database tables
			$out['percent_label'] = __(sprintf("%d files, %d directories, %d database tables exported", $total_files, $total_dirs, count($log_data['tables'])), 'wp-migration-duplicator'); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
                        if(isset($_POST['export_option']) && $_POST['export_option'] == 'local'){ // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                          Webtoffe_logger::write_log( 'Export','---[ Export Ended at '.date('Y-m-d H:i:s').' ] --- ' ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
                          delete_option('wp_mgdp_log_id');                           
                        }
		} else {
			$out['percent_label'] = esc_html__("Exporting files and directories", 'wp-migration-duplicator');
		}
		$out['status'] = true;
		$out['step'] = 'export_files';
		$out['offset'] = $new_offset;
		$out['limit'] = $limit;
                $out['t_offset'] = 0;
		$out['t_limit'] = 0;
		$total_steps = ceil($total_items / $limit);
		$out['sub_percent'] = round((100 / $total_steps) * (($offset / $limit) + 1));
		$out['export_option'] = 'local';
		if (isset($out['backup_file']) && '' !=  $out['backup_file']) {
			return apply_filters('wtmgdp_export_output', $out);
		}
		return $out;
	}

	public function full_copy( $source, $target ) {
		if ( is_dir( $source ) ) {
			@mkdir( $target,0777 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			$d = dir( $source );
			while ( FALSE !== ( $entry = $d->read() ) ) {
				if ( $entry == '.' || $entry == '..' ) {
					continue;
				}
				$Entry = $source . '/' . $entry; 
				if ( is_dir( $Entry ) ) {
					$this->full_copy( $Entry, $target . '/' . $entry );
					continue;
				}
				copy( $Entry, $target . '/' . $entry );
			}

			$d->close();
		}else {
			copy( $source, $target );
		}
		return true;
	}

	/**
	* @since 1.1.2
	* Get export DB entry
	* @param array $out array of output
	* @return array $export_log export details
	*/
	private function get_check_export_log()
	{
		if ($this->export_id == 0) {
			return false; //error
		}
		$export_log = Wp_Migration_Duplicator::get_log_by_id($this->export_id);
		if (empty($export_log)) {
			return false; //no record found
		}
		return $export_log;
	}

	/**
	* @since 1.1.2
	* Get mysqli connection object
	* @return object $mysqli mysqli object
	*/
	private function get_mysqli()
	{
		$mysqli = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME); // phpcs:ignore WordPress.DB.RestrictedClasses.mysql__mysqli
		if ($mysqli->connect_errno) {
			$error = "Failed to connect to MySQL: " . $mysqli->connect_error;
			Webtoffe_logger::error($error);
			Webtoffe_logger::write_log( 'Export',$error );
			return false;
		}
		$mysqli->select_db(DB_NAME);
		$mysqli->query("SET NAMES 'utf8'");
		return $mysqli;
	}

	/**
	* @since 1.1.2
	* Export database,  Ajax sub function
	* @param array $out array format for output
	*/
	public function export_db($out)
	{
		global $wpdb;
		$export_log = $this->get_check_export_log();
		if (!$export_log) {
                    Webtoffe_logger::write_log( 'Export','export_log error' );
                    return $out; //error
		}          
                $log_data = json_decode($export_log['log_data'], true);
                if($log_data['export_type'] == 'db' || $log_data['export_type'] == 'files_and_db'){

                    $offset = isset($_POST['offset']) ? intval($_POST['offset']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                    $limit = isset($_POST['limit']) ? intval($_POST['limit']) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                    $t_offset = isset($_POST['t_offset']) ? intval($_POST['t_offset']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
                    $advanced_settings = get_option('wt_mgdp_cadvanced_settings', null);
                    $t_limit = isset($advanced_settings['db_record_per_req'])&& !empty($advanced_settings['db_record_per_req']) ? intval($advanced_settings['db_record_per_req']) : intval($_POST['t_limit']); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.InputNotValidated
//                      $t_limit = apply_filters('wt_mgdp_export_table_row_size',intval($_POST['t_limit']));
                    if($offset == 0){
                    Webtoffe_logger::write_log( 'Export','Limit: '.$limit.' Offset '.$offset );
                    }
                    $find = $log_data['find']; //taking find and replace from db
                    $replace = $log_data['replace'];
                    $exclude_table_list = array($wpdb->prefix.'wtmgdp_log',$wpdb->prefix.'wt_mgdp_action_history');
                    set_time_limit(0); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
                    ini_set('max_execution_time', -1); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
                    ini_set('memory_limit', -1); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
                    $upload = wp_upload_dir();
                    $upload_dir = $upload['basedir'];
                    $download_path = $upload_dir . '/.';
                    $mysqli = $this->get_mysqli();
                    if (!$mysqli) {
                            $out['status'] = false;
                            $error_message = 'Failed to connect to MySQL. Please check the log file for more details.';
                            Webtoffe_logger::write_log( 'Export',$error_message );
                            // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
                            $out['msg'] = __($error_message, 'wp-migration-duplicator');
                            Webtoffe_logger::error($error_message);
                            return $out;
                    }
                    $target_tables = $log_data['tables']; //taking table list from db

                    $total_tables = count($target_tables);
                    if($offset == 0){
                    Webtoffe_logger::write_log( 'Export','Total '.$total_tables. ' database tables checkpoints ready for export' );                
                    }
                    $out['total_tables'] = $total_tables;
                    if ($total_tables <= $offset) {
                            Webtoffe_logger::write_log( 'Export','Database export competed' );
                            $out['status'] = true;
                            $out['step_finished'] = 1;                      
                            return $out;
                    }

                    //$target_tables=array_diff($target_tables,$exclude_table_list);

                    //$list_arr = array_chunk($target_tables, $limit);
                    $list_arr = $target_tables;
                    $content = '';
                    $total_exported_tables = $offset;
                    $current_offset_pos = $offset;//($offset / $limit);
                    $file_name = "database.sql";
                    $database_directory = Wp_Migration_Duplicator::$database_dir;
                    $directory_error = false;
                    $directory_status = true;
                    if (!is_dir($database_directory)) {
                            $oldmask = umask(0);
                            $directory_status = mkdir($database_directory, 0755); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
                            umask($oldmask);
                            if ( $directory_status ) {
                                    // Deny direct HTTP access (Apache + IIS).
                                    $wt_mgdp_db_htfiles = array(
                                            '.htaccess'  => 'deny from all',
                                            'index.php'  => '<?php // Silence is golden',
                                            'web.config' => '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<configuration><system.webServer><security><requestFiltering><denyUrlSequences><add sequence=".sql"/></denyUrlSequences></requestFiltering></security></system.webServer></configuration>',
                                    );
                                    foreach ( $wt_mgdp_db_htfiles as $wt_mgdp_dbf => $wt_mgdp_dbc ) {
                                            if ( ! file_exists( $database_directory . '/' . $wt_mgdp_dbf ) ) {
                                                    $wt_mgdp_dbfh = @fopen( $database_directory . '/' . $wt_mgdp_dbf, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                                                    if ( is_resource( $wt_mgdp_dbfh ) ) {
                                                            fwrite( $wt_mgdp_dbfh, $wt_mgdp_dbc ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                                                            fclose( $wt_mgdp_dbfh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                                                    }
                                            }
                                    }
                            }
                    }
                    if ($directory_status) {
                            $fwrite_mode = ($offset == 0 ? "w" : "a");
                            $fp = fopen($database_directory . '/' . $file_name, $fwrite_mode); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                            if (!$fp) {

                                    $directory_error = true;
                            }
                    } else {
                            $directory_error = true;
                    }
                    if ($directory_error) {

                            $error_message = 'Unable to create backup directory. Please check write permission for `wp-content` folder.';
                            Webtoffe_logger::error($error_message);
                            Webtoffe_logger::write_log( 'Export',$error_message );
                            $out['status'] = false;
                            // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
                            $out['msg'] = __($error_message, 'wp-migration-duplicator');
                            return $out;
                    }  

//                    $autoloadFuncs = spl_autoload_functions();
//                    if(!empty($autoloadFuncs)){
//                        foreach($autoloadFuncs as $unregisterFunc)
//                        {
//                            if(is_callable($unregisterFunc)){
//                                spl_autoload_unregister($unregisterFunc);
//                            }
//                        }
//                    }

                    foreach ($list_arr as $offset_pos => $tb_arr) {
                            if ($offset_pos == $current_offset_pos) {
                                    foreach ($tb_arr as $table) {
                                            Webtoffe_logger::write_log( 'Export'," Table ".$table. " exporting .." );
                                            $sub_percent_tbl_label ='';
                                            $Texport = FALSE;
                                            $chunks_req	= $mysqli->query('SELECT count(*) FROM `'.$table.'`');                                        
                                            $chunks_res = mysqli_fetch_array($chunks_req); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_fetch_array
                                            $chunks = intval($chunks_res[0]);
                                            if ($chunks >= $t_offset) {
                                                 $limit_str = 'LIMIT '. $t_offset . ','.$t_limit ;
                                                 $this->wt_saveDatabaseFields($mysqli, $table, $fp, $limit_str,$chunks,$t_offset,$t_limit,$find, $replace);
                                            }    
                                            $new_t_offset = $t_offset + $t_limit;
                                            if ($chunks <= $new_t_offset) {
                                                    $total_exported_tables++;
                                                    $Texport = TRUE;
                                                    $new_t_offset = 0;
                                            }                                       
                                            if($new_t_offset > 0){
                                                $sub_percent_tbl_label_log = "Exporting table " .$table. " please wait.. ".$new_t_offset . " out of " . $chunks . " rows exported.";
                                                $sub_percent_tbl_label = "Table contains large volume of data please wait.. ";
                                             }
                                    }
                                    break;
                            }else{
                                 $Texport = TRUE;
                                 $new_t_offset = 0;
                            }
                    }

                    $new_offset = $offset;
//                    if(!empty($autoloadFuncs)){
//                      foreach($autoloadFuncs as $registerFunc)
//                        {
//                          if(is_callable($registerFunc)){
//                                spl_autoload_register($registerFunc);
//                          }
//
//                        }
//                    }
                    if($Texport == TRUE){
                      $new_offset = $offset + $limit;
                    }
                    if ($total_tables <= $new_offset) {
                            $out['step_finished'] = 1;
                    }

                    $out['status'] = true;
                    $out['step'] = 'export_db';
                    $out['offset'] = $new_offset;
                    $out['limit'] = $limit;
                    $out['t_offset'] = $new_t_offset;
                    $out['t_limit'] = $t_limit;
                    $total_steps = ceil($total_tables / $limit);
                    $out['sub_percent'] = round((100 / $total_steps) * (($offset / $limit) + 1));

                    $sub_percent_label = $new_offset . " out of " . $total_tables . " tables checkpoint exported.";
                    $sub_percent_label_log = $new_offset . " out of " . $total_tables . " tables checkpoint exported.";
                    if($sub_percent_tbl_label){
                        $sub_percent_label = $sub_percent_tbl_label;
                        $sub_percent_label_log = $sub_percent_label ." ". $sub_percent_tbl_label_log;
                    }
                    Webtoffe_logger::write_log( 'Export',$sub_percent_label_log );
                    $out['sub_percent_label'] = __($sub_percent_label, 'wp-migration-duplicator'); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
                    $out['percent_label'] = __("Exporting database", 'wp-migration-duplicator');
                    if ($total_tables <= $new_offset) {
                        Webtoffe_logger::write_log( 'Export',$sub_percent_label_log );
                        Webtoffe_logger::write_log( 'Export','Database backup process completed' );
                    }
                }else{
                    $out['step_finished'] = 1;
                    $out['status'] = true;
                    $out['step'] = 'export_db';
                    $out['offset'] = isset($new_offset) && !empty($new_offset) ? $new_offset :'';
                    $out['limit'] = isset($limit) && !empty($limit) ? $limit : '';
                    $out['t_offset'] = isset($new_t_offset) && !empty($new_t_offset) ? $new_t_offset : '';
                    $out['t_limit'] = isset($t_limit) && !empty($t_limit) ? $t_limit :'';
                }
		return $out;
	}
        
        public function wt_saveDatabaseFields(&$mysqli, $table, &$file1, $limit,$chunks,$t_offset,$t_limit,$find, $replace) {
          
            global $wpdb;        
            $saveDatabaseFields_row_size = apply_filters('wt_saveDatabaseFields_row_size',1000);
            $result	= $mysqli->query('SELECT * FROM `'.$table.'` ' . $limit);
            $fields_amount = $result->field_count;
            $rows_num = $mysqli->affected_rows;		
            $tal_counter = ($t_offset / $saveDatabaseFields_row_size);
            $tal_counter = ($tal_counter <= 0)? 1 : $tal_counter+1;
            $tbl_name = str_replace($wpdb->prefix, 'webtoffee_', $table);            
              if($t_offset == 0 &&($chunks<=0 || !isset($chunks) || empty($chunks)) ){
                  $time_smp = round(microtime(true) * 1000);
                  $tbl_file_name = str_replace($wpdb->prefix, '', $table);
                $file_name = $time_smp."_webtoffee_db_table_".$tbl_file_name."_".$tal_counter.".sql";
                $database_directory = Wp_Migration_Duplicator::$database_dir;
                $file = fopen($database_directory . '/' . $file_name, 'w'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                $res = $mysqli->query('SHOW CREATE TABLE ' . $table);
                $TableMLine = $res->fetch_row();
                $table = str_replace($wpdb->prefix, 'webtoffee_', $table);
                $TableMLine[1] = $TableMLine[1] = str_replace($wpdb->prefix, 'webtoffee_', $TableMLine[1]);
                $content = "\n\n" . "DROP TABLE IF EXISTS `$table` ;/*END*/ " . "\n\n" . "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";/*END*/\r\nSET time_zone = \"+00:00\";/*END*/\r\n\r\n\r\n/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;/*END*/\r\n/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;/*END*/\r\n/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;/*END*/\r\n/*!40101 SET NAMES utf8 */;/*END*/\r\n--\r\n-- Database: `" . DB_NAME . "`\r\n--\r\n\r\n\r\n" . "\n\n" . $TableMLine[1] . ";/*END*/\n\n";
                fwrite($file, "$content"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
    
               }
            
            for ($i = 0, $st_counter = 0 ,$row_counter = 0; $i < $fields_amount; $i++, $st_counter = 0) {
              while ($row = $result->fetch_row())	{
                  
                  if($row_counter==0){
                        $time_smp = round(microtime(true) * 1000);
                        $tbl_file_name = str_replace($wpdb->prefix, '', $table);
                        $file_name = $time_smp."_webtoffee_db_table_".$tbl_file_name."_".$tal_counter.".sql";
                        $database_directory = Wp_Migration_Duplicator::$database_dir;
			$file = fopen($database_directory . '/' . $file_name, 'w'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                  }
                 if($t_offset == 0 && $st_counter == 0){
                    $res = $mysqli->query('SHOW CREATE TABLE ' . $table);
                    $TableMLine = $res->fetch_row();
                    $table = str_replace($wpdb->prefix, 'webtoffee_', $table);
                    $TableMLine[1] = $TableMLine[1] = str_replace($wpdb->prefix, 'webtoffee_', $TableMLine[1]);
                    $content = "\n\n" . "DROP TABLE IF EXISTS `$table` ;/*END*/ " . "\n\n" . "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";/*END*/\r\nSET time_zone = \"+00:00\";/*END*/\r\n\r\n\r\n/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;/*END*/\r\n/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;/*END*/\r\n/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;/*END*/\r\n/*!40101 SET NAMES utf8 */;/*END*/\r\n--\r\n-- Database: `" . DB_NAME . "`\r\n--\r\n\r\n\r\n" . "\n\n" . $TableMLine[1] . ";/*END*/\n\n";
                    fwrite($file, "$content"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                }
                
                $table = str_replace($wpdb->prefix, 'webtoffee_', $table);
                fwrite($file, "\nINSERT INTO `" . $table . "` VALUES"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                
                fwrite($file, "\n("); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                for ($j = 0; $j < $fields_amount; $j++) {
                    
                  //$row[$j] = $this->webtoffee_serialize($find, $replace, $row[$j]); 
				  if(null !== $row[$j]){
                  $row[$j] = $mysqli->real_escape_string($row[$j]); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_real_escape_string
				  }

                  if (isset($row[$j])) 
                      fwrite($file, '"'.$row[$j].'"'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                  else
                      fwrite($file, '""'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

                  if ($j<($fields_amount-1))
                      fwrite($file, ','); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                }
                $row_counter=$row_counter+1;
                
                if($row_counter==$saveDatabaseFields_row_size || $st_counter+1==$rows_num){
                     fwrite($file, ");/*END*/"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                     $row_counter = 0;
                     $tal_counter =$tal_counter + 1;
                }else{
                    fwrite($file, ");/*END*/"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                }
                
//                  if ((($st_counter+1)%100==0 && $st_counter!=0) || $st_counter+1==$rows_num) {
//                     fwrite($file, "");
//                   } else fwrite($file, ",");

                
                $st_counter = $st_counter + 1;

              }
            }
//            if ($chunks <= $new_t_offset && $chunks > 0) { 
//              fwrite($file, ";/*END*/");
//            } 

          }
          
          public function split_db($out) {
          
              $export_log = $this->get_check_export_log();
              if (!$export_log) {
                    Webtoffe_logger::write_log( 'Export','export_log error' );
                    return $out; //error
		}          
                $log_data = json_decode($export_log['log_data'], true);
                $backup_file_name = $log_data['backup_file'];
              if($log_data['export_type'] == 'db' || $log_data['export_type'] == 'files_and_db'){         

                    $file_name = "database.sql";
                   $database_directory = Wp_Migration_Duplicator::$database_dir;     
                   if(file_exists(Wp_Migration_Duplicator::$backup_dir . '/path_details'.$this->export_id.md5($backup_file_name).'.json')){
                       $paths_array = json_decode(file_get_contents(Wp_Migration_Duplicator::$backup_dir . '/path_details'.$this->export_id.md5($backup_file_name).'.json'), true);
                   }else{
                       Webtoffe_logger::write_log( 'Export','Path file missing.' );
                      return $out; //error
                   }
                  // $paths_array[] = WP_CONTENT_DIR."/webtofee_tables.json";
                   if(file_exists($database_directory . '/' . $file_name)){

                           unlink($database_directory . '/' . $file_name);
                           $db_files = self::wt_gets_complete_file_path(basename($database_directory));
                           $db_dir_arrr = self::wt_split_file_path($db_files);
                           foreach ($db_dir_arrr as $key => $db_arr_value) {
                               $paths_array[] = $db_arr_value;
                           }

                   }else{
                      Webtoffe_logger::write_log( 'Export','DB file missing.' ); 
                   }
                    file_put_contents(Wp_Migration_Duplicator::$backup_dir . '/path_details'.$this->export_id.md5($backup_file_name).'.json', '');
                   $ffp = fopen(Wp_Migration_Duplicator::$backup_dir . '/path_details'.$this->export_id.md5($backup_file_name).'.json', "w"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                   if (is_resource($ffp)) {
                       fwrite($ffp, json_encode($paths_array)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                   }else{
                        Webtoffe_logger::write_log( 'Export','DB path write error .' );
                   }
                   fclose($ffp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                Webtoffe_logger::write_log( 'Export','DB split compleited.' );
              }

            $out['step_finished'] = 1;
            $out['status'] = true;
            $out['step'] = 'split_db';
            $out['offset'] = 0;
            $out['limit'] = 0;
            $out['t_offset'] = 0;
            $out['t_limit'] = 0;
            return $out;
        }


	/**
	 *  @since 1.1.2
	 * 	Export tab head filter callback
	 **/
	public function settings_tabhead($arr)
	{
		return array_merge(array('wt-mgdp-export' => __('Create Backup', 'wp-migration-duplicator')), $arr);
	}

	/**
	 *  @since 1.1.2
	 * 	Export page tab content filter callback
	 **/
	public function out_settings_form($arr)
	{
            if(Wp_Migration_Duplicator_Security_Helper::wt_mgdp_is_screen_allowed()){
		wp_enqueue_script($this->module_id, plugin_dir_url(__FILE__) . 'assets/js/main.js', array('jquery'), WP_MIGRATION_DUPLICATOR_VERSION); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.NotInFooter
                wp_enqueue_style('select2css', WT_MGDP_PLUGIN_URL. 'admin/css/select2.css', array(), WP_MIGRATION_DUPLICATOR_VERSION, 'all' );
                wp_enqueue_script('select2', WT_MGDP_PLUGIN_URL.'admin/js/select2.js', array('jquery'), WP_MIGRATION_DUPLICATOR_VERSION, false );
		
		$params = array(
			'nonces' => array(
				'main' => wp_create_nonce($this->module_id),
			),
			'ajax_url' => admin_url('admin-ajax.php'),
			'labels' => array(
				// translators: 1: troubleshooting guide link, 2: closing anchor tag
				'error' => sprintf(__('An unknown error has occurred! Refer to our %1$s troubleshooting guide %2$s for assistance.', 'wp-migration-duplicator'), '<a href="'.WT_MGDP_PLUGIN_DEBUG_BASIC_TROUBLESHOOT.'" target="_blank">', '</a>'),
				'success' => __('Success', 'wp-migration-duplicator'),
                                'calculation_error' => __('File size calculation error', 'wp-migration-duplicator'),
				'finished' => __('Finished', 'wp-migration-duplicator'),
				'sure' => __("You can't undo this action. Are you sure?", 'wp-migration-duplicator'),
				'saving' => __("Saving", 'wp-migration-duplicator'),
				'connecting' => __("Connecting", 'wp-migration-duplicator'),
				'stopped' => __("Stopped", 'wp-migration-duplicator'),
				'stopping' => __("Stopping", 'wp-migration-duplicator'),
				'failedtostop' => __("Failed to stop export", 'wp-migration-duplicator'),
				'startnewexport' => __("Start new export", 'wp-migration-duplicator'),
				'choose_profile' => __("Please choose FTP profile", 'wp-migration-duplicator'),
				'specify_path' => __("Specify the export path", 'wp-migration-duplicator'),
                                'invalid_time_hr'=>__('Please enter a valid time in hours(1-12).', 'wp-migration-duplicator'),
                                'invalid_time_mnt'=>__('Please enter a valid time in minutes(0-60).', 'wp-migration-duplicator'),
                                'invalid_import_option'=>__('Please select import option.', 'wp-migration-duplicator'),
				'zip_disable' => __("Before export Please enable ZipArchive extension in server", 'wp-migration-duplicator'),
                                'export_content_empty' => __("There is nothing to backup. Please select database and / or files to backup.", 'wp-migration-duplicator'),
			),
                    'timestamp'=>date('Y M d h:i:s A'), // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
		);
		wp_localize_script($this->module_id, $this->module_id, $params);
                $cron_settings = get_option('wt_mgdp_cron_settings', null);
                $advanced_settings = get_option('wt_mgdp_cadvanced_settings', null);
		$view_file = plugin_dir_path(__FILE__) . 'views/exporter.php';
		$params = array(
                    'cron_settings'=>$cron_settings,
                    'advanced_settings'=>$advanced_settings,
                );
		Wp_Migration_Duplicator_Admin::envelope_settings_tabcontent('wt-mgdp-export', $view_file, '', $params, 0);
            }
	}


	/**
	 * Exlcude unwanted files/folders
	 * @since 1.0.0
	 */
	function exclude_unwanted_modules()
	{
		$wp_content = ABSPATH . 'wp-content';
		echo '<div class="wt_exclude_folders" id ="wt_exclude_folders_deafult" >';
		$cron = false;
		$extensions = array();
		$allowed_tags = wp_kses_allowed_html( 'post' );

		$allowed_tags['input'] = array(
			'type'    => true,
			'name'    => true,
			'value'   => true,
			'checked' => true,
			'id'      => true,
			'class'   => true,
		);

		echo wp_kses( $this->folders->php_file_tree( $wp_content, $this->exclude_items, $extensions, $cron ), $allowed_tags );
		echo '</div>';
	}
        
        function exclude_unwanted_modules_cron()
	{
		$wp_content = ABSPATH . 'wp-content';
		echo '<div class="wt_exclude_folders" id ="wt_exclude_folders" >';
		$cron = true;
		$extensions = array();
		$allowed_tags = wp_kses_allowed_html( 'post' );

		$allowed_tags['input'] = array(
			'type'    => true,
			'name'    => true,
			'value'   => true,
			'checked' => true,
			'id'      => true,
			'class'   => true,
		);
		echo wp_kses( $this->folders->php_file_tree( $wp_content, $this->exclude_items, $extensions, $cron ), $allowed_tags );
		echo '</div>';
	}

	function add_export_module_css()
	{
            if(Wp_Migration_Duplicator_Security_Helper::wt_mgdp_is_screen_allowed()){
		wp_register_style($this->module_id, plugin_dir_url(__FILE__) . 'assets/css/export.css', __FILE__); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
		wp_enqueue_style($this->module_id);
            }
	}
         public static function wt_gets_complete_file_path($dir,$exclude=array()) {
               $path = WP_CONTENT_DIR . '/' . $dir;
               $fileData = array();
                $objects = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($path),
                    RecursiveIteratorIterator::SELF_FIRST
                );
                foreach ($objects as $file => $object) {
                    $basename = $object->getBasename();
                    if ($basename == '.' or $basename == '..') {
                        continue;
                    }
                    if ($object->isDir()) {
                        continue;
                    }
                    $fileData[] = $object->getPathname();
                }
                $exclude_fileData =array();
                if(!empty($exclude)){
                    foreach ($exclude as $key => $exclude_dir) {
                        $excude_path = WP_CONTENT_DIR . '/' . $exclude_dir;
                        if(is_dir($excude_path)){
                            $exclude_objects = new RecursiveIteratorIterator(
                                new RecursiveDirectoryIterator($excude_path),
                                RecursiveIteratorIterator::SELF_FIRST
                            );
                            foreach ($exclude_objects as $file => $object) {
                                $basename = $object->getBasename();
                                if ($basename == '.' or $basename == '..') {
                                    continue;
                                }
                                if ($object->isDir()) {
                                    continue;
                                }
                                $exclude_fileData[] = $object->getPathname();
                            }
                        }elseif (is_file($excude_path)) {
                            $exclude_fileData[] = $excude_path;
                        }
                    }
                }
                if(isset($exclude_fileData) && !empty($exclude_fileData)){
                    $fileData = array_diff($fileData, $exclude_fileData);
                }
		return $fileData;
	}
         public static function wt_split_file_path($fileData) {
             
            $arr_count = count($fileData);
            $size_over_array = array();
            $size_less_array = array();
            $new_path = array();
            $sum_size = 0;
             $advanced_settings = get_option('wt_mgdp_cadvanced_settings', null);
            $split_directory_size = isset($advanced_settings['data_size_per_req'])&& !empty($advanced_settings['data_size_per_req']) ? intval($advanced_settings['data_size_per_req'])*1024*1024 : 50000000;
            $split_directory_item_count = isset($advanced_settings['file_per_req'])&& !empty($advanced_settings['file_per_req']) ? intval($advanced_settings['file_per_req']): 1000;
            //$split_directory_size = apply_filters('wt_mgdp_export_directory_split_size',50000000);
//            $split_directory_item_count = apply_filters('wt_mgdp_export_directory_split_count',1000);
            foreach ($fileData as $key => $value) {
                if(file_exists($value)){
                    if (filesize($value) > $split_directory_size ) {
                        $size_over_array[] = $value;
                    } else {

                        $sum_size = $sum_size + filesize($value);
                        if ($sum_size < $split_directory_size && count($new_path)<$split_directory_item_count) {
                            $new_path[] = $value;
                            unset($fileData[$key]);
                        } else {
                            $size_less_array[] = $new_path;
                            unset($new_path, $sum_size);
                            $new_path[] = $value;
                            $sum_size = filesize($value);
                        }
                    }
                }
                if ($key + 1 >= $arr_count) {
                    $size_less_array[] = $new_path;
                }
            }
            foreach ($size_over_array as $o_key => $o_value) {
                Webtoffe_logger::write_log( 'Export','File '. basename($o_value). ' ignored.Size- '.esc_html( size_format(filesize($o_value),0)));
            }
             
            return $size_less_array;
    }
    
      public static function wt_table_export_limit_desider($tables,&$mysqli) {
          
          $table_array = array();
          $new_arr = array();
          $sum_size = 0;
          $arr_count = count($tables);
          $row_count = apply_filters('wt_mgdp_export_table_row_count',1000);
          foreach ($tables as $key => $table) {
           
              $result = $mysqli->query('SELECT COUNT(*) FROM `'.$table.'` ');
              $rows = mysqli_fetch_row($result); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_fetch_row
              $rowcount= $rows[0] ? $rows[0] :0;
                if ($rowcount >= $row_count ) {
                    $table_array[][] = $table;
                }else {
                    $sum_size = $sum_size + $rowcount;
                    if ($sum_size < $row_count) {
                        $new_arr[] = $table;
                    }else {
                        $table_array[] = $new_arr;
                        unset($new_arr, $sum_size);
                        $new_arr[] = $table;
                        $sum_size = $rowcount;
                    }

                } 
                 if ($key + 1 >= $arr_count) {
					$table_array[] = $new_arr;
					unset($new_arr);
                }
		  }
		  $table_array = array_filter($table_array);
            return $table_array;
          
      }
      
            public static function wt_gets_size($path) {
              $bytestotal = 0;
              if ($path !== false && $path != '' && file_exists($path) &&is_dir($path)) {
                  foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)) as $object) {
                      $bytestotal += $object->getSize();
                  }
  
              }
//              else{
//                  $bytestotal = filesize($path);
//              }
            return $bytestotal;
          }

          /**
	*  Save the cron data
	*
	*/
	public function mgdp_get_file_size()
	{
            // Nonce + capability check. The export UI (export module main.js)
            // already sends _wpnonce = wp_create_nonce( $this->module_id ) as
            // nonces.main, so legitimate admin requests are unaffected. Without
            // this, any logged-in user could recursively walk all of wp-content
            // per request (DoS), probe sizes outside wp-content via exclude[]=../..,
            // and learn the DB size (WPPS-581, same class as item 2 of the ticket).
            // Same check as this module's ajax_main(): manage_options unless the
            // plugin's role-access filter grants more roles; on Multisite, Super
            // Admin on the main site only (WPPS-586).
            if ( ! Wp_Migration_Duplicator_Security_Helper::check_write_access( WT_MGDP_POST_TYPE, $this->module_id ) ) {
                wp_send_json_error( null, 403 );
            }

            $content_dir_size = self::wt_gets_size(WP_CONTENT_DIR);
            $total_size=0;
                $to_exclude_items	=	$this->get_exclude_items();
		$exclude	=	(isset($_POST['data']['exclude']) && is_array($_POST['data']['exclude']) ? Wp_Migration_Duplicator_Security_Helper::sanitize_item($_POST['data']['exclude'],'text_arr') : array()); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		// Entries are relative to wp-content; refuse ../ so sizes outside it can't be probed.
		$exclude	=	Wp_Migration_Duplicator_Security_Helper::filter_safe_relative_paths($exclude);
                $content	=	(isset($_POST['data']['content']) && !empty($_POST['data']['content']) ? Wp_Migration_Duplicator_Security_Helper::sanitize_item($_POST['data']['content'],'text') : ''); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
                $to_exclude_items	= array_unique(array_merge($to_exclude_items, $exclude));
                 foreach ($to_exclude_items as $fkey => $file_name) {
                     if(preg_match('/[a-zA-Z]/', $file_name)){
                     $file_name = WP_CONTENT_DIR.'/'.$file_name;  
                     $total_size += self::wt_gets_size($file_name);
                     }
                }
                $size= $content_dir_size - $total_size;
                
                 $mysqli = $this->get_mysqli();
                $q = $mysqli->query("SHOW TABLE STATUS");  
                $db_size = 0;  
                while($row = mysqli_fetch_array($q)) {  // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_fetch_array
                    $db_size += $row["Data_length"] + $row["Index_length"];  
                }
                if ($content == 'files_and_db') {
                    $new_size = $size + $db_size;
                } elseif ($content == 'files') {
                    $new_size = $size;
                } elseif ($content == 'db') {
                    $new_size = $db_size;
                } else {
                    $new_size = 0;
                }
                $export_size = number_format($new_size / 1048576, 2) . ' MB ';
		if($export_size>0) //success
		{
                     wp_send_json_success(__($export_size.'(unzipped) data will get backed up.', 'wp-migration-duplicator')); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
	
                }else{

					wp_send_json_error(__('Error', 'wp-migration-duplicator'));
                    
                }
	}
      
          /**
	*  Save the cron data
	*
	*/
	public function wt_save_settings($out)
	{   
		$nonce = ( isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '' );
			if ( ! ( wp_verify_nonce( $nonce, $this->module_id ) ) || ! Wp_Migration_Duplicator_Security_Helper::current_user_can_migrate() ) {
					return;
			}   

		$settings_data=(isset($_POST['settings_data']) ? Wp_Migration_Duplicator_Admin::sanitize_array($_POST['settings_data']) : null ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
                
		if(!$settings_data)
		{
			return $out;
		}
		
                $advanced_settings = get_option('wt_mgdp_cadvanced_settings', null);

		if(update_option('wt_mgdp_cadvanced_settings', $settings_data) || $advanced_settings == $settings_data) //success
		{
                     wp_send_json_success(__('Settings saved success!', 'wp-migration-duplicator')); // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
	
                }else{
					wp_send_json_error(__('Error', 'wp-migration-duplicator'));
                    
                }
	}
        
	public function wt_delete_schedule()
	{     
			
			$nonce = ( isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '' );
			if ( ! ( wp_verify_nonce( $nonce, $this->module_id ) ) || ! Wp_Migration_Duplicator_Security_Helper::current_user_can_migrate() ) {
					return;
			}

			if(delete_option('wt_mgdp_cron_settings')) //success
			{
				wp_send_json_success(__('Cron Deleted Successfully!', 'wp-migration-duplicator'));
			}else{

				wp_send_json_error(__('Cron Deletion Failed!', 'wp-migration-duplicator'));
				
			}
	}
      
          /**
	*  Save the cron data
	*
	*/
	public function save_schedule($out)
	{  
		$nonce = ( isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '' );
			if ( ! ( wp_verify_nonce( $nonce, $this->module_id ) ) || ! Wp_Migration_Duplicator_Security_Helper::current_user_can_migrate() ) {
					return;
			} 

		$cron_data=(isset($_POST['schedule_data']) ? Wp_Migration_Duplicator_Admin::sanitize_array($_POST['schedule_data']) : null ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		if(!$cron_data)
		{
			return $out;
		}
		/* sanitize the file name */
		$cron_data['file_name']=(isset($cron_data['file_name']) ? sanitize_file_name($cron_data['file_name']) : '');

		$start_time=self::prepare_start_time($cron_data);
		if($start_time==0)
		{
			return $out;
		}
		$action_type='Export';

                $_POST['schedule_data']['cron_data']['export_option'] = str_replace("_schedule","",$_POST['schedule_data']['cron_data']['export_option']); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotValidated
		/* process form data */
		$form_data=(isset($_POST['schedule_data']['cron_data']) ? $_POST['schedule_data']['cron_data'] : array()); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash

		$display_data=array(
			'interval'=>(isset($_POST['schedule_data']['interval']) ? sanitize_text_field($_POST['schedule_data']['interval']) : ''), // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			'day_value'=>(isset($_POST['schedule_data']['day_vl']) ? sanitize_text_field($_POST['schedule_data']['day_vl']) : ''), // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			'date_value'=> (isset($_POST['schedule_data']['date_vl']) ? sanitize_text_field($_POST['schedule_data']['date_vl']) : ''), // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			'start_time'=>(isset($_POST['schedule_data']['start_time']) ? sanitize_text_field($_POST['schedule_data']['start_time']) : ''), // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotValidated
			'cloud_details'=>(isset($_POST['schedule_data']['cron_data']['export_option']) ? sanitize_text_field($_POST['schedule_data']['cron_data']['export_option']) : ''),  // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
                        'export_type'=>(isset($_POST['schedule_data']['cron_data']['export_type']) ? sanitize_text_field($_POST['schedule_data']['cron_data']['export_type']) : ''), // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		);

		$insert_data=array(
			'action_type'=>$action_type,
			'schedule_type'=>$cron_data['schedule_type'],
			'data'=> serialize($form_data),
			'start_time'=>$start_time,  //next cron start time
			'cron_data'=>maybe_serialize($cron_data),  //cron settings data Eg: Cron interval type
			'last_run'=>0, //first time, not started yet
			'history_id'=>0, //first time, not started yet, it will added on first run
			'status'=>self::$status_arr['not_started'], //not started yet status
			'next_offset'=>0,
                        'display_data'=>$display_data
		);

                $cron_settings = get_option('wt_mgdp_cron_settings', null);

		if(update_option('wt_mgdp_cron_settings', $insert_data) || $cron_settings == $insert_data) //success
		{
                     wp_send_json_success(__('Cron save success!', 'wp-migration-duplicator'));
	
                }else{
                    wp_send_json_error(__('Error', 'wp-migration-duplicator'));
                }
	}
        
            /**
	* 	Prepare start time timestamp
	*
	*/
	private static function prepare_start_time($cron_data, $last_start_time=0)
	{
		$time_vl=$cron_data['start_time'];
		$tme=time();
		//$m=date('n');
		$M=date('M'); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
		$y=date('Y'); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
		$d=date('d'); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
		//$t=date('t');
		$out=0;
		if($cron_data['interval']=='month')
		{
			if($cron_data['date_vl']=='last_day')
			{
				$time_stamp=strtotime("$time_vl Last day of +0 Month");
				if($time_stamp<$tme)
				{
					$out=strtotime("$time_vl Last day of +1 Month");
				}else
				{
					$out=$time_stamp;	
				}
			}else
			{		
				$date_vl=$cron_data['date_vl'];
				$time_stamp=strtotime("$time_vl $y-$M-$date_vl");
				if($time_stamp<$tme)
				{ 
					$out=strtotime("+1 Month", $time_stamp);
				}else
				{
					$out=$time_stamp;
				}
			}
		}elseif($cron_data['interval']=='week')
		{
			$day_vl=$cron_data['day_vl'];
			$time_stamp=strtotime("This week $day_vl $time_vl");
			if($time_stamp<$tme)
			{
				$out=strtotime("Next week $day_vl $time_vl");
			}else
			{
				$out=$time_stamp;	
			}
		}elseif($cron_data['interval']=='day')
		{
			$time_stamp=strtotime($time_vl);
			if($time_stamp<$tme)
			{
				$out=strtotime("+1 day $time_vl");
			}else
			{
				$out=$time_stamp;
			}
		}else
		{
			$custom_interval=$cron_data['custom_interval']; //in minutes
			$custom_interval_sec=( $custom_interval * 60 ); //in seconds
			if($last_start_time==0) //first time
			{
				$time_stamp=strtotime($time_vl);
				if($time_stamp < $tme) 
				{
                                    $out=strtotime("+1 day $time_vl");

				}else
				{	
					$out=$time_stamp;
				}
			}else
			{		
				$next_start_time=($last_start_time+$custom_interval_sec);
				if($next_start_time < $tme)
				{
					$interval_diff=($tme-$next_start_time);
					$out=$next_start_time+((ceil($interval_diff/$custom_interval_sec)-1)*$custom_interval_sec);
				}else
				{
					$out=$next_start_time;
				}
			}
		}
		return $out;
	}
        //cron
          /**
	* Schedule cron on action types.
	*
	*/
	public function schedule_cron()
	{		
		// Multisite sub-sites can't run scheduled backups (WPPS-586): a backup holds the whole network.
		// Drop any schedule saved before 1.6.4. is_cron_scheduled() then returns 0, so the loop below
		// clears the event too.
		if ( ! Wp_Migration_Duplicator_Security_Helper::is_plugin_available_on_site()
			&& false !== get_option( 'wt_mgdp_cron_settings', false ) ) {
			delete_option( 'wt_mgdp_cron_settings' );
		}
		foreach ($this->action_modules as $key => $value) 
		{
			if($this->is_cron_scheduled($key)) /* cron exists */
			{ 
				if(!wp_next_scheduled('wt_mgdp_do_cron_'.$key)) 
				{
		            $start_time=strtotime("now +1 minutes");
		            wp_schedule_event($start_time, 'wt_mgdp_cron_interval', 'wt_mgdp_do_cron_'.$key);
				}
			}else
			{
				if(wp_next_scheduled('wt_mgdp_do_cron_'.$key)) //its already scheduled then remove
				{
					wp_clear_scheduled_hook('wt_mgdp_do_cron_'.$key);
				}
			}
		}
	}
        
	/**
	* Checks any cron is available in the database
	*/
	private function is_cron_scheduled($action_type='')
	{
		if ( ! Wp_Migration_Duplicator_Security_Helper::is_plugin_available_on_site() ) {
			return 0;
		}
                  $cron_count=0;
                  $cron_settings = get_option('wt_mgdp_cron_settings', null);
                  if(isset($cron_settings['start_time']) && !empty($cron_settings['start_time'])){
                      $cron_count = 1;
                  }

		return $cron_count;
	}
        
        /**
	* 	Registering new time interval for cron
	*/
	public function set_cron_interval($schedules)
	{		
		if($this->is_cron_scheduled()) /* cron exists */
		{
			$schedules['wt_mgdp_cron_interval'] = array(
		        'interval' => (5), //1 minute
		        'display'  =>__('Every minute', 'wp-migration-duplicator'),
		    );
		}
		return $schedules;
	}
        
        
            	/**
	* Hook cron on action types. Declare action for cron
	*
	*/
	public function prepare_cron()
	{   
		foreach ($this->action_modules as $key => $value) 
		{
			if($this->is_cron_scheduled($key)) /* cron exists */
			{
				$method_name='do_cron_'.$key;

				if(method_exists($this, $method_name)) /* method exists */
				{
					add_action('wt_mgdp_do_cron_'.$key, array($this, $method_name));
				}
			}
		}
	}
        
        /**
	*	Initiate export cron
	*/
	public function do_cron_export()
	{
		$this->do_cron('export');
	}
        
        
        
        /**
	*  Do the cron
	*/
	public function do_cron($action_type, $cron_id=0)
	{
		global $wpdb;
		if($action_type=='')
		{
			return '';
		}
		// Cron runs with no user, so capability checks never apply here. Sub-sites must not run it (WPPS-586).
		if ( ! Wp_Migration_Duplicator_Security_Helper::is_plugin_available_on_site() ) {
			return '';
		}

		/* modules associated with action types */
		$action_modules=$this->action_modules;
		
		/* checking corresponding module exists */
		if(!isset($action_modules[$action_type]))
		{
			return '';
		}

		$tb=$wpdb->prefix.'wt_mgdp_cron';
		$tme=time();
		$is_parallel=0; //allow parallel cron on single request
		$limit_sql=($is_parallel==0 ? ' LIMIT 1' : '');

		$cron_list=array();
                        //$wpdb->get_results($qry, ARRAY_A);	
                $cron_list[] = get_option('wt_mgdp_cron_settings', null);    
		//if cron found
		if($cron_list && ($cron_list[0]['start_time'] <= $tme))
		{ 		
			if(!defined( 'WT_IEW_CRON' )) /* cron is running, this is used in log module to add prefix to identify cron log */
			{
			    define ( 'WT_IEW_CRON', true );
			}

			foreach($cron_list as $cron_listv) 
			{
                                // Class-safe parser: the option can be planted (e.g. by a database restore), and
                                // native unserialize() would instantiate any class named in it.
                                $out['data'] = Wp_Migration_Duplicator_Security_Helper::wt_unserialize_safe(
                                    $cron_listv['data']
                                );
                                if (!is_array($out['data'])) {
                                    Webtoffe_logger::write_log(
                                        'Export',
                                        'Scheduled backup skipped: its saved settings could not be read.'
                                    );
                                    continue;
                                }
                                $out['details']  = $cron_list;
                                $out['schedule_type']  = 'cron';
                                
                                  $new_out = $this->ajax_main($out);
                                if (!empty($new_out['lock_lost'])) {
                                    $this->restart_cron_export($cron_listv, $out['data']);
                                    continue;
                                }

                                if($new_out['status']== 1)  {
                                    $out['data']['export_id'] = $new_out['export_id'];
                                    $out['data']['sub_action'] = $new_out['step'];
                                    $out['data']['offset'] = $new_out['offset'];
                                    $out['data']['limit'] = $new_out['limit'];
                                    $out['data']['t_offset'] = $new_out['t_offset'];
                                    $out['data']['t_limit'] = $new_out['t_limit'];
                                    $cron_listv['data']=maybe_serialize($out['data']);
                                    $cron_listv['status']=self::$status_arr['running'];
                                    update_option('wt_mgdp_cron_settings', $cron_listv);
                                }
                                 if($new_out['finished']== 1)  {
                                     Webtoffe_logger::write_log( 'Export','Zip file successfully Uploaded to FTP/SFTP ' );
                                     Webtoffe_logger::write_log( 'Export','---[ Export Ended at '.date('Y-m-d H:i:s').' ] --- ' ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
                                     delete_option('wp_mgdp_log_id'); 
                                    unset($update_data,$update_data);
                                    $out['data']['export_id'] = '0';
                                    $out['data']['sub_action'] = 'start_export';
                                    $out['data']['offset'] = '0';
                                    $out['data']['limit'] = '1';
                                    $out['data']['t_offset'] = '0';
                                    $out['data']['t_limit'] = '10000';
//                                    $update_data['data']=maybe_serialize($out['data']);
                                    $cron_listv['data']=maybe_serialize($out['data']);
//                                    $update_data_type[]='%s';
                                    $this->prepare_for_next_run($cron_listv, $out);

                                }
         
			}
		}
	}
	/**
	 * Start a scheduled export again from the beginning, on the next cron run.
	 *
	 * Used when a newer export started while this one was paused between cron runs: that export
	 * emptied the shared migrator_database folder, so this one can't be completed. The next run
	 * waits until the other export has released the lock.
	 *
	 * @since 1.6.5
	 * @param array $cron_listv Saved schedule (wt_mgdp_cron_settings).
	 * @param array $form_data  The schedule's export settings.
	 */
	private function restart_cron_export( $cron_listv, $form_data ) {
		Webtoffe_logger::write_log(
			'Export',
			'Scheduled backup restarted: another backup was started while it was running.'
		);
		$restart = array(
			'export_id'  => '0',
			'sub_action' => 'start_export',
			'offset'     => '0',
			'limit'      => '1',
			't_offset'   => '0',
			't_limit'    => '10000',
		);
		$cron_listv['data'] = maybe_serialize( array_merge( $form_data, $restart ) );
		update_option( 'wt_mgdp_cron_settings', $cron_listv );
	}

             /**
	*	Prepare for next cron (Not batch)
	*	@param array $update_data data to be updated in cron table
	*	@param array $update_data_type for data be updated in cron table
	*	@param array $cron_listv cron DB record
	*	@param array $action_module_out output from action module Eg: export response from export module
	*/
	private function prepare_for_next_run($cron_listv, $action_module_out)
	{
		//update the status and reset the offset
		$cron_listv['status']=self::$status_arr['finished']; //waiting for next run
		$cron_listv['next_offset']=0; //reset the offset
		//add next start time based on interval type
		$cron_data=Wp_Migration_Duplicator_Security_Helper::wt_unserialize_safe($cron_listv['cron_data']);
		$prev_start_time=$cron_listv['start_time'];
		$cron_listv['start_time']=self::prepare_start_time($cron_data, $prev_start_time);
                $cron_listv['last_run']= $prev_start_time;
                update_option('wt_mgdp_cron_settings', $cron_listv);
								
	}
        

}
new Wp_Migration_Duplicator_Export();
