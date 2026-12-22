<?php

/**
 * Import section of the plugin
 *
 * @link       
 * @since 1.1.2     
 *
 * @package  Wp_Migration_Duplicator  
 */
if (!defined('ABSPATH')) {
    exit;
}
class Wp_Migration_Duplicator_Import
{
    public $module_id = '';
    public static $module_id_static = '';
    public $module_base = 'import';
    public $step_list = array(
        'fetch_file',
        'start_import',
        'merge_db',
        'import_db',
        'finalize_migration'
    );
    public $ajax_action_list = array(
        'fetch_file',
        'start_import',
        'merge_db',
        'import_db',
        'finalize_migration',
        'delete',
        'upload_import_file',
        'delete_import_file'
    );
    public $button_click_enabled = false;
    public $attachment_url;
    public $export_id = 0;

    public function __construct()
    {
        $this->module_id = Wp_Migration_Duplicator::get_module_id($this->module_base);
        add_action('wp_ajax_wt_mgdp_import', array($this, 'ajax_main'), 1);

        add_filter('wt_mgdp_plugin_settings_tabhead', array($this, 'settings_tabhead'));
        add_action('wt_mgdp_plugin_out_settings_form', array($this, 'out_settings_form'));
        add_action('wt_mgdp_backups_action_column', array($this, 'restore_backup_btn'), 10, 3);
        add_action('wt_mgdp_backups_table_top', array($this, 'restore_notice'), 10, 2);
        add_action('wp_ajax_mgdp_plugin_save_import_settings', array($this, 'wt_save_import_settings'));

    }

    /**
     * 	@since 1.1.2
     *	Showing a notice on top of the backup list table
     */
    public function restore_notice($backup_list, $offset)
    {
        ?>
        <div class="wt_warn_box">
            <?php esc_html_e('Restoring the backups will overwrite all files in the system, including existing backups. This action will take you to the system state.', 'wp-migration-duplicator'); ?>
            <br />
            <?php esc_html_e('Do not restore unless you are sure about what you are doing.', 'wp-migration-duplicator'); ?>
        </div>
        <?php
    }


    /**
     *  Save the cron data
     *
     */
    public function wt_save_import_settings($out)
    {
        $nonce = (isset($_REQUEST['_wpnonce']) ? sanitize_text_field(wp_unslash($_REQUEST['_wpnonce'])) : '');
        if (!(wp_verify_nonce($nonce, $this->module_id)) || !Wp_Migration_Duplicator_Security_Helper::current_user_can_migrate()) {
            return;
        }

        $settings_data = (isset($_POST['settings_data']) ? Wp_Migration_Duplicator_Admin::sanitize_array($_POST['settings_data']) : null);// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash

        if (!$settings_data) {
            return $out;
        }

        $advanced_settings = get_option('wt_mgdp_advanced_import_settings', null);

        if (update_option('wt_mgdp_advanced_import_settings', $settings_data) || $advanced_settings == $settings_data) //success
        {
            wp_send_json_success(__('Settings saved success!', 'wp-migration-duplicator'));

        } else {
            $error_message = "error";
            wp_send_json_error($error_message);
        }
    }

    /**
     * 	@since 1.1.2
     *	Showing a restore button on restore list table (if file exists)
     */
    public function restore_backup_btn($backup, $file_exists, $file_url)
    {
        if ($file_exists && $backup['status'] == Wp_Migration_Duplicator::$status_complete) {
            ?>
            <button data-file-url="<?php echo esc_attr($file_url); ?>" data-id="<?php echo esc_attr($backup['id_wtmgdp_log']); ?>"
                title="<?php esc_attr_e('Restore', 'wp-migration-duplicator'); ?>"
                class="button button-secondary wt_mgdp_restore_backup" style=""><span class="dashicons dashicons-backup"
                    style="margin-top:4px; color: black"></span></button>
            <?php
        }
        if (!$this->button_click_enabled) {
            ?>
            <script type="text/javascript">
                jQuery(document).ready(function () {
                    jQuery('.wt_mgdp_restore_backup').unbind('click').click(function () {
                        if (confirm('<?php esc_attr_e('Are you sure?', 'wp-migration-duplicator'); ?>')) {
                            var file_url = jQuery(this).attr('data-file-url');
                            if (jQuery.trim(file_url) == "") {
                                alert('<?php esc_attr_e('Error', 'wp-migration-duplicator'); ?>');
                                return false;
                            }
                            window.location.hash = "#wt-mgdp-import"; /* switching tab */
                            jQuery('[name="attachment_url"]').val(file_url);
                            jQuery('.wt_mgdp_import_attachment_url').html(file_url);
                            jQuery('[name="wt_mgdp_import_btn"]').trigger('click');
                        }
                    });
                });
            </script>
            <?php
            $this->button_click_enabled = true;
        }
    }

    /**
     * All the possible Export Methods
     * @since 1.1.8
     */

    public static function get_possible_import_methods()
    {
        $import_methods = array(
            'local' => __('Local', 'wp-migration-duplicator')
        );

        return apply_filters('wt_mgdb_import_options', $import_methods);
    }

    /**
     * @since 1.0.0
     * Main ajax hook to handle all ajax requests
     */
    public function ajax_main()
    {
        $nonce = (isset($_REQUEST['_wpnonce']) ? sanitize_text_field(wp_unslash($_REQUEST['_wpnonce'])) : '');
        if (!(wp_verify_nonce($nonce, $this->module_id)) || !Wp_Migration_Duplicator_Security_Helper::current_user_can_migrate()) {
            return;
        }

        ini_set('memory_limit', '-1'); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
        set_time_limit(0); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
        $action = isset($_POST['sub_action']) ? sanitize_text_field(wp_unslash($_POST['sub_action'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $out = array(
            'status' => false,
            'msg' => __('Error', 'wp-migration-duplicator'),
            'step_finished' => 0,
            'finished' => 0,
            'step' => $action,
            'label' => '',
            'sub_label' => '',
        );
        if (!Wp_Migration_Duplicator_Security_Helper::check_write_access(WT_MGDP_PLUGIN_FILENAME, $this->module_id)) {
            echo json_encode($out);
            exit();
        }
        if (in_array($action, $this->ajax_action_list) && method_exists($this, $action)) {
            $this->export_id = (isset($_POST['export_id']) ? intval($_POST['export_id']) : 0); // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $out = $this->{$action}($out);
        } else {
            //error
        }
        if (!isset($out['offset'])) {
            $out['offset'] = 0;
        }
        if (!isset($out['limit'])) {
            $out['limit'] = 1;
        }
        if ($out['step_finished'] == 1) //step finished move to next step
        {
            $step_array_key = array_search($action, $this->step_list);
            if (isset($this->step_list[$step_array_key + 1])) //next step exists
            {
                $out['offset'] = 0;
                $out['step'] = $this->step_list[$step_array_key + 1];
            } else {
                $out['finished'] = 1;
                $out['label'] = '<span style="color:green; font-weight:bold;">' . __('Import completed.', 'wp-migration-duplicator') . '</span>';
            }
        }
        echo json_encode($out);
        exit();
    }

    /**
     * @since 1.1.2
     * import database
     */
    private function import_db($out)
    {
        ini_set('mysql.connect_timeout', 3000); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
        ini_set('default_socket_timeout', 3000); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
        if (file_exists(Wp_Migration_Duplicator::$backup_dir . '/import_db_path_details.json')) {
            $path_Array = json_decode(file_get_contents(Wp_Migration_Duplicator::$backup_dir . '/import_db_path_details.json'), true);
        } else {
            Webtoffe_logger::write_log('Import', 'Path file missing.');
            return $out; //error
        }
        $offset = isset($_POST['offset']) ? intval($_POST['offset']) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $limit = isset($_POST['limit']) ? intval($_POST['limit']) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $total_checkpoints = count($path_Array);
        global $wpdb;
        //Webtoffe_logger::write_log( 'Import','$offset'. serialize($_POST) );
        /*  check backup file exists
        $upload = wp_upload_dir();
        $db_directory_old = $upload['basedir'] ."/" . 'database.sql';
        $db_directory_new = Wp_Migration_Duplicator::$database_dir . "/" . 'database.sql';
        $filename = '';
        $file_found = false;
        if ( file_exists( $db_directory_new ) ) {
            $filename = $db_directory_new;
        } else if( file_exists( $db_directory_old ) ) {
            $filename = $db_directory_old;
        } else {
                        Webtoffe_logger::write_log( 'Import','Database backup file is missing. Unable to import database' );
            $out['msg'] = __('Database backup file is missing. Unable to import database', 'wp-migration-duplicator');
            $out['sub_label'] = '<br /><span style="color:red;">' . $out['msg'] . '</span>';
            return $out;
        } */
        /*  check DB connection is possible */

        $connection = @mysqli_connect(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_connect
        @mysqli_query($connection, "SET FOREIGN_KEY_CHECKS = 0;"); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
        @mysqli_query($connection, "SET SESSION sql_mode = ''"); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
        @mysqli_query($connection, "set session wait_timeout=40000"); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
        // @mysqli_query($this->dbh, "SET wait_timeout = ".mysqli_real_escape_string($this->dbh, $GLOBALS['DB_MAX_TIME']));
        //@mysqli_query($this->dbh, "SET max_allowed_packet = ".mysqli_real_escape_string($this->dbh, $GLOBALS['DB_MAX_PACKETS']));

        $mysql_version = substr(mysqli_get_server_info($connection), 0, 3); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_get_server_info

        $find = array();
        $replace = array();
        $tbl_file_name = Wp_Migration_Duplicator::$database_dir . "/webtofee_tables.json";

        if (file_exists($tbl_file_name)) {
            $import_db_help = json_decode(file_get_contents($tbl_file_name), true);
            if (isset($import_db_help['domain_name']) && !empty($import_db_help['domain_name'])) {
                if ($import_db_help['domain_name'] != get_option('siteurl')) {
                    $find[] = $import_db_help['domain_name'];
                    $replace[] = get_option('siteurl');
                    if (isset($import_db_help['db_prefix']) && !empty($import_db_help['db_prefix'])) {

                        $find[] = $import_db_help['db_prefix'] . 'capabilities';
                        $replace[] = $wpdb->prefix . 'capabilities';

                        $find[] = $import_db_help['db_prefix'] . 'user_level';
                        $replace[] = $wpdb->prefix . 'user_level';

                        $find[] = $import_db_help['db_prefix'] . 'user-settings';
                        $replace[] = $wpdb->prefix . 'user-settings';

                        $find[] = $import_db_help['db_prefix'] . 'user-settings-time';
                        $replace[] = $wpdb->prefix . 'user-settings-time';

                        $find[] = $import_db_help['db_prefix'] . 'dashboard_quick_press_last_post_id';
                        $replace[] = $wpdb->prefix . 'dashboard_quick_press_last_post_id';

                        $find[] = $import_db_help['db_prefix'] . 'user_roles';
                        $replace[] = $wpdb->prefix . 'user_roles';


                        $find = Wp_Migration_Duplicator_Admin::sanitize_array($find);
                        $replace = Wp_Migration_Duplicator_Admin::sanitize_array($replace);
                    }
                }
            }

        }
        if (mysqli_connect_errno()) { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_connect_errno
            Webtoffe_logger::write_log('Import', 'Unable to connect to database.');
            $out['msg'] = __('Unable to connect to database.', 'wp-migration-duplicator');
            $out['sub_label'] = '<br /><span style="color:red;">' . $out['msg'] . '</span>';
            return $out;
        }
        if ($offset == 0) {
            Webtoffe_logger::write_log('Import', 'Database connection established.');
            if (count($path_Array) > 0) {
                Webtoffe_logger::write_log('Import', 'Database import started...');
            }
        }



        if (count($path_Array) > 0) {
            $real_offset = $offset;
            $total_imported_checkpoints = $real_offset + 1;
            if (isset($path_Array[$real_offset]) && is_array($path_Array[$real_offset])) {
                foreach ($path_Array[$real_offset] as $f_key => $filename) {

                    // The path list is a file on disk, so only open (and later delete) SQL parts inside the
                    // database folder (WPPS-586).
                    if (!$this->is_database_part_file($filename)) {
                        Webtoffe_logger::write_log('Import', 'Database backup file is missing or outside the database folder; skipped.');
                        continue;
                    }
                    if (!file_exists($filename)) {
                        Webtoffe_logger::write_log('Import', 'Database backup file is missing. ');
                        continue;
                    }
                    $templine = '';
                    $error_count = 0;
                    $non_error_count = 0;
                    $fp = fopen($filename, 'r'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                    // Loop through each line
                    while (($line = fgets($fp)) !== false) {
                        // Skip it if it's a comment
                        if (((substr($line, 0, 2) == '--') && (!strstr($line, ')'))) || $line == '')
                            continue;

                        // Add this line to the current segment
                        $templine .= $line;
                        if ($mysql_version >= 5.5) {
                            $templine = str_replace('utf8mb4_unicode_520_ci', 'utf8mb4_unicode_ci', $templine);
                        }

                        // If it has a semicolon at the end, it's the end of the query
                        if (substr(trim($line), -8, 8) == ';/*END*/') {
                            if (strstr($templine, ',;/*END*/')) {
                                $templine = str_replace(',;/*END*/', ';/*END*/', $templine);
                            }
                            $templine = trim($templine);
                            // Apply find/replace on the complete statement so that
                            // serialized column values get length-safe replacement (IS-1085).
                            if (!empty($find) && !empty($replace)) {
                                $templine = $this->replace_in_sql_statement($find, $replace, $templine);
                            } else {
                                $templine = str_replace('wt_webtoffee_', $wpdb->prefix, $templine);
                            }
                            // Validate the statement against the allowlist before execution.
                            $stmt_for_validation = preg_replace( '/\s*;\/\*END\*\/\s*$/', '', $templine );
                            $validation = $this->is_safe_backup_statement( $stmt_for_validation );
                            if ( ! $validation['safe'] ) {
                                $error_count++;
                                Webtoffe_logger::write_log(
                                    'Import',
                                    'Rejected statement [' . $validation['reason'] . ']: ' . substr( $templine, 0, 80 ) . ' in ' . $filename
                                );
                                $templine = '';
                                continue;
                            }
                            // Perform the query
                            if (!mysqli_query($connection, trim($templine))) { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
                                $error_count++;
                                Webtoffe_logger::error($connection->error);
                                Webtoffe_logger::error($filename);
                                if ($error_count == 1) {
                                    //Webtoffe_logger::write_log( 'Import',$templine );
                                    Webtoffe_logger::write_log('Import', 'Filename:- ' . $filename . '----Row skipped---' . serialize($connection->error));
                                }
                            } else {
                                $non_error_count++;
                            }
                            // Reset temp variable to empty
                            $templine = '';
                        }
                    }


                    fclose($fp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                    unlink($filename); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink
                }
                if ($non_error_count == 0) {
                    Webtoffe_logger::write_log('Import', 'checkpoint ' . $total_imported_checkpoints . ' import failed.');
                    // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
                    $out['msg'] = __('checkpoint ' . $total_imported_checkpoints . ' import failed.', 'wp-migration-duplicator');
                    $out['sub_label'] = '<br /><span style="color:red;">' . $out['msg'] . '</span>';
                } else {
                    if ($error_count > 0) {
                        Webtoffe_logger::write_log('Import', 'Some queries in checkpoint ' . $total_imported_checkpoints . ' not executed properly');
                        // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
                        $out['msg'] = __('Some queries in checkpoint ' . $total_imported_checkpoints . ' not executed properly', 'wp-migration-duplicator');
                        // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
                        $out['sub_label'] = '<br />' . $out['msg'] . '<br />' . __('Checkpoint ' . $total_imported_checkpoints . ' Import completed.', 'wp-migration-duplicator');
                    } else {
                        Webtoffe_logger::write_log('Import', $total_imported_checkpoints . " out of " . $total_checkpoints . ' Checkpoint imported.');
                        // phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText
                        $out['msg'] = __($total_imported_checkpoints . " out of " . $total_checkpoints . ' Checkpoints imported.', 'wp-migration-duplicator');
                        $out['sub_label'] = '<br />' . $out['msg'];
                        $out['label'] = '';
                    }
                }
            }
        }
        @mysqli_query($connection, "SET FOREIGN_KEY_CHECKS = 1;"); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
        @mysqli_close($connection); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_close
        $new_offset = $offset + $limit;

        if ($total_checkpoints <= $new_offset) {
            if (isset($_POST['attachment_url']) && !empty($_POST['attachment_url'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
                $uploaded_name = $this->get_uploaded_import_file_name($_POST['attachment_url']); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
                if ('' !== $uploaded_name) {
                    $file_path = Wp_Migration_Duplicator::$backup_dir . '/' . $uploaded_name;
                    if (file_exists($file_path)) {
                        unlink($file_path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink
                    }
                }
            }
            $out['step_finished'] = 1;
        }

        $out['status'] = true;
        $out['step'] = 'import_db';
        $out['offset'] = $new_offset;
        $out['limit'] = $limit;


        return $out;
    }


    /**
     * Validate a SQL statement against the strict allowlist before execution.
     *
     * Accepts only the statement types that the plugin's own export writes
     * (export.php:921–967). Anything else — including dangerous statements
     * and all statement types not in the allowlist — is rejected.
     *
     * @param string $stmt Statement with the dump delimiter already stripped.
     * @return array { safe: bool, reason: string }
     */
    private function is_safe_backup_statement( $stmt ) {
        $stmt = $this->strip_leading_sql_comments( $stmt );
        $stmt = ltrim( $stmt );

        // ── Exact-match allowlist ──────────────────────────────────────────
        // These are verbatim strings the exporter writes (export.php:921).
        // Any trailing content after the match (beyond optional whitespace or
        // a bare semicolon) is treated as an injection attempt.
        $exact_allowed = array(
            'SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO"',
            'SET time_zone = "+00:00"',
            '/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */',
            '/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */',
            '/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */',
            '/*!40101 SET NAMES utf8 */',
        );
        foreach ( $exact_allowed as $allowed ) {
            if ( 0 === strpos( $stmt, $allowed ) ) {
                $remainder = ltrim( substr( $stmt, strlen( $allowed ) ) );
                if ( '' === $remainder || ';' === $remainder ) {
                    return array( 'safe' => true, 'reason' => '' );
                }
                return array( 'safe' => false, 'reason' => 'Trailing content after exact-match statement' );
            }
        }

        // ── DROP TABLE IF EXISTS `table` ───────────────────────────────────
        if ( preg_match( '/^DROP TABLE IF EXISTS\s+`([^`]+)`\s*;?\s*$/i', $stmt, $m ) ) {
            $table = $m[1];
            if ( false !== strpos( $table, '.' ) || false !== strpos( $table, ',' ) ) {
                return array( 'safe' => false, 'reason' => 'DROP TABLE: multi-table or database-qualified identifier' );
            }
            return array( 'safe' => true, 'reason' => '' );
        }

        // ── CREATE TABLE `table` (...) ─────────────────────────────────────
        // Note: CREATE VIEW is intentionally NOT allowlisted. The exporter runs
        // SHOW CREATE TABLE over SHOW TABLES, which includes database views, so a
        // backup taken from a site that uses DB views will contain CREATE ... VIEW
        // ... AS SELECT ... statements; those are rejected here and skipped on
        // restore. This is a known, accepted limitation — WP/WC core create no
        // views, and safely allowlisting a VIEW's arbitrary AS SELECT body is not
        // worth the added attack surface for a CVE fix (WPPS-581). Revisit with a
        // dedicated validated branch only if a customer needs view restoration.
        if ( preg_match( '/^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?`([^`]+)`\s*\(/i', $stmt, $m ) ) {
            if ( false !== strpos( $m[1], '.' ) ) {
                return array( 'safe' => false, 'reason' => 'CREATE TABLE: database-qualified identifier' );
            }
            // Generic token scan over the whole statement (column list + partition
            // clause): catches an un-backticked SELECT / LOAD_FILE / INTO OUTFILE /
            // DATA DIRECTORY and the "... TABLE orig" copy bypass.
            $scan = $this->scan_statement_body( $stmt );
            if ( ! $scan['safe'] ) {
                return $scan;
            }
            // Structural check of the table-options tail (everything after the
            // column-definition list). scan_statement_body() drops backtick
            // contents, so it cannot see `load_file`(...) / `sleep`(...) and has no
            // engine allowlist; the tail check closes CREATE TABLE ... VALUES(...)
            // and ENGINE=MERGE UNION=(...) cross-database reads (WPPS-581).
            return $this->validate_create_table_tail( $stmt );
        }

        // ── INSERT INTO `table` VALUES (...) ──────────────────────────────
        if ( preg_match( '/^INSERT INTO\s+`([^`]+)`\s+VALUES\s*\(/i', $stmt, $m ) ) {
            if ( false !== strpos( $m[1], '.' ) ) {
                return array( 'safe' => false, 'reason' => 'INSERT INTO: database-qualified identifier' );
            }
            $scan = $this->scan_statement_body( $stmt );
            if ( ! $scan['safe'] ) {
                return $scan;
            }
            return $this->validate_insert_values( $stmt );
        }

        return array( 'safe' => false, 'reason' => 'Statement type not in allowlist' );
    }

    /**
     * Strip leading single-line (-- ...) SQL comments only.
     *
     * Leading BLOCK comments are deliberately NOT stripped. Stripping them would
     * make the validator inspect a different string than MySQL/MariaDB executes:
     * line 354 runs the original $templine, and MariaDB executes an executable
     * comment like /*M!100000 ... *\/ (and all engines execute /*!NNNNN ... *\/ ).
     * An earlier version stripped any /* not followed by '!' as a plain comment,
     * which let a leading /*M! ... *\/ payload hide a malicious INTO OUTFILE from
     * the validator while MariaDB still ran it (WPPS-581). We now leave every
     * leading /* in place:
     *   - the six exact-allowlisted /*!40101 ... *\/ statements still match in
     *     is_safe_backup_statement() via strpos at offset 0 (no stripping needed);
     *   - any other statement beginning with /* (plain, /*M!, /*!NNNNN with a body,
     *     etc.) fails every allowlist pattern and is rejected.
     * The import loop (line 321) already skips standalone -- comment lines, but a
     * -- comment can still lead an accumulated multi-line $templine, so we keep the
     * -- strip: MySQL ignores the rest of that line too, so the views stay in sync.
     *
     * @param string $stmt Raw statement text.
     * @return string Statement with leading single-line comments removed.
     */
    private function strip_leading_sql_comments( $stmt ) {
        $stmt    = ltrim( $stmt );
        $changed = true;
        while ( $changed ) {
            $changed = false;
            if ( '--' === substr( $stmt, 0, 2 ) ) {
                $nl   = strpos( $stmt, "\n" );
                $stmt = ( false === $nl ) ? '' : ltrim( substr( $stmt, $nl + 1 ) );
                $changed = true;
            }
        }
        return $stmt;
    }

    /**
     * Walk a SQL statement tracking quote state and reject any dangerous token
     * or MySQL comment construct that appears outside a quoted literal.
     *
     * Rejects #, --, and non-conditional block comments outright (the plugin's
     * own export never emits them). Conditional version comments ( /*!NNNNN ... *\/ )
     * are walked in-line using the same quote-tracking loop so that their
     * interior is subject to all the same checks — a *\/ inside a quoted
     * string inside a version comment does NOT close it, and TABLE / SELECT /
     * LOAD_FILE / stray-semicolon rules apply uniformly. This keeps partitioned
     * tables and MySQL 8.0.30+ invisible columns importable while closing the
     * version-comment bypasses.
     *
     * At end of statement, an unclosed quoted string or unclosed version
     * comment is rejected.
     *
     * Also rejected (WPPS-581 review): parentheses that don't balance inside a
     * version comment, more ")" than "(", and a backticked name used as a
     * function call (`load_file`(...)) anywhere SHOW CREATE TABLE wouldn't
     * print one.
     *
     * @param string $stmt Statement with the dump delimiter already stripped.
     * @return array { safe: bool, reason: string }
     */
    private function scan_statement_body( $stmt ) {
        $len                = strlen( $stmt );
        $state              = 'none'; // none | single | double | backtick
        $in_version_comment = false;
        // Where MySQL would close the active version comment — the first raw */ after the
        // opener, ignoring quotes and backslash escapes. Set when a version comment opens;
        // on close, must equal $i or the scanner's and MySQL's views of the boundary disagree
        // (the per-character */ checks miss \*/ because the backslash-escape consumes the *).
        $vc_raw_end         = -1;
        // Paren depth outside quotes, and the depth when the active version comment opened.
        // A version comment's parens must balance inside that comment: MySQL skips the body
        // when its version is newer than the server, so an unbalanced ( or ) there would make
        // matching_paren() (which counts them) and the server disagree about where the
        // column list ends — e.g. (`c` longtext /*!99999 ( */ ) VALUES ROW(...) /*!99999 ) */.
        $depth              = 0;
        $vc_entry_depth     = 0;
        // Offset in $unquoted where the current top-level (depth 1) list item starts.
        $item_start         = 0;
        // True while the last significant token was a backticked identifier, so a "(" now
        // would make it a function call. $bt_at_vc_open keeps the value from before the
        // active version comment: the server may skip that comment, so on close the two
        // possible views are OR-ed together.
        $bt_pending         = false;
        $bt_at_vc_open      = false;
        $unquoted           = '';
        $i                  = 0;
        while ( $i < $len ) {
            $ch = $stmt[ $i ];
            if ( 'none' === $state ) {
                // Close the active version comment on a bare */ (outside quotes).
                if ( $in_version_comment && '*' === $ch && $i + 1 < $len && '/' === $stmt[ $i + 1 ] ) {
                    if ( $i !== $vc_raw_end ) {
                        return array( 'safe' => false, 'reason' => 'Comment terminator inside quoted string in version comment' );
                    }
                    if ( $depth !== $vc_entry_depth ) {
                        return array( 'safe' => false, 'reason' => 'Unbalanced parentheses inside version comment' );
                    }
                    $bt_pending         = ( $bt_pending || $bt_at_vc_open );
                    $in_version_comment = false;
                    $i += 2;
                    continue;
                }
                // Stray */ with no comment open — MySQL raises a syntax error; we reject for clarity.
                if ( ! $in_version_comment && '*' === $ch && $i + 1 < $len && '/' === $stmt[ $i + 1 ] ) {
                    return array( 'safe' => false, 'reason' => 'Stray comment terminator' );
                }
                // # line comment — reject (not in our export output; also catches # inside a version comment).
                if ( '#' === $ch ) {
                    return array( 'safe' => false, 'reason' => 'MySQL # comment outside quoted string' );
                }
                // -- line comment (MySQL requires whitespace/EOF after the dashes).
                if ( '-' === $ch && $i + 1 < $len && '-' === $stmt[ $i + 1 ] ) {
                    $after = $i + 2 < $len ? $stmt[ $i + 2 ] : "\n";
                    if ( ' ' === $after || "\t" === $after || "\n" === $after || "\r" === $after ) {
                        return array( 'safe' => false, 'reason' => 'MySQL -- comment outside quoted string' );
                    }
                }
                // Block comment opener — conditional /*!NNNNN is entered inline; plain /* ... */ is rejected,
                // with a narrow exception for MariaDB's old-temporal marker ( /* mariadb-5.3 *\/ ).
                if ( '/' === $ch && $i + 1 < $len && '*' === $stmt[ $i + 1 ] ) {
                    // MariaDB prints this marker for old-format temporal columns when show_old_temporals is on.
                    // Nothing executable inside — allow exactly this string and advance.
                    if ( '/* mariadb-5.3 */' === substr( $stmt, $i, 17 ) ) {
                        $i += 17;
                        continue;
                    }
                    $is_conditional = ( $i + 2 < $len && '!' === $stmt[ $i + 2 ] );
                    if ( ! $is_conditional ) {
                        return array( 'safe' => false, 'reason' => 'MySQL block comment outside quoted string' );
                    }
                    if ( $in_version_comment ) {
                        return array( 'safe' => false, 'reason' => 'Nested version comment' );
                    }
                    // Advance past "/*!" and the version digits (plus one optional whitespace).
                    // Range comparison avoids the ctype extension (not available on all minimal hosts).
                    $j = $i + 3;
                    while ( $j < $len && $stmt[ $j ] >= '0' && $stmt[ $j ] <= '9' ) {
                        $j++;
                    }
                    if ( $j < $len && ( ' ' === $stmt[ $j ] || "\t" === $stmt[ $j ] ) ) {
                        $j++;
                    }
                    // Record where MySQL would end this comment — the first raw */ after the
                    // opener. MySQL's skip ignores quotes and backslashes, so plain strpos
                    // matches its behaviour. On close we require $i to land here exactly; any
                    // mismatch means a */ was hidden inside quoted content (e.g. '\*/') and
                    // our scanner and MySQL disagree about the boundary.
                    $vc_raw_end = strpos( $stmt, '*/', $j );
                    if ( false === $vc_raw_end ) {
                        return array( 'safe' => false, 'reason' => 'Unclosed version comment at end of statement' );
                    }
                    $in_version_comment = true;
                    $vc_entry_depth     = $depth;
                    $bt_at_vc_open      = $bt_pending;
                    $i                  = $j;
                    continue;
                }
                if ( '"' === $ch ) {
                    $state      = 'double';
                    $bt_pending = false;
                } elseif ( "'" === $ch ) {
                    $state      = 'single';
                    $bt_pending = false;
                } elseif ( '`' === $ch ) {
                    $state      = 'backtick';
                    $bt_pending = false;
                } elseif ( ';' === $ch ) {
                    return array( 'safe' => false, 'reason' => 'Stray semicolon outside quoted string (possible stacked statement)' );
                } else {
                    if ( '(' === $ch ) {
                        // A backticked name followed by "(" is a function call to the server
                        // (`load_file`('/etc/passwd'), `sleep`(5)), but this scanner drops
                        // backtick contents, so check_dangerous_tokens() never sees the name.
                        // SHOW CREATE TABLE never quotes function names, so only allow the
                        // shapes it prints: the name after CREATE TABLE / KEY / INDEX /
                        // REFERENCES, and an index prefix length like `post_name`(191) inside
                        // an index definition.
                        if ( $bt_pending ) {
                            $is_name_position = (bool) preg_match( '/(?:\bKEY|\bINDEX|\bREFERENCES(?:\s*\.)?|^CREATE\s+TABLE(?:\s+IF\s+NOT\s+EXISTS)?)\s*$/i', $unquoted );
                            $item_text        = ltrim( (string) substr( $unquoted, $item_start ) );
                            $in_key_item      = (bool) preg_match( '/^(?:(?:PRIMARY|UNIQUE|FULLTEXT|SPATIAL)\s+)?(?:KEY|INDEX)\b|^UNIQUE\b/i', $item_text );
                            $is_prefix_len    = $in_key_item && (bool) preg_match( '/\G\(\s*\d+\s*\)/', $stmt, $pm, 0, $i );
                            if ( ! $is_name_position && ! $is_prefix_len ) {
                                return array( 'safe' => false, 'reason' => 'Backtick-quoted function call' );
                            }
                        }
                        $depth++;
                        if ( 1 === $depth ) {
                            $item_start = strlen( $unquoted ) + 1;
                        }
                    } elseif ( ')' === $ch ) {
                        $depth--;
                        if ( $depth < 0 || ( $in_version_comment && $depth < $vc_entry_depth ) ) {
                            return array( 'safe' => false, 'reason' => 'Unbalanced parentheses' );
                        }
                    } elseif ( ',' === $ch && 1 === $depth ) {
                        $item_start = strlen( $unquoted ) + 1;
                    }
                    // Whitespace (as MySQL defines it) keeps a pending backticked name live.
                    if ( false === strpos( " \t\n\r\x0B\x0C", $ch ) ) {
                        $bt_pending = false;
                    }
                    $unquoted .= $ch;
                }
            } elseif ( 'double' === $state ) {
                // LOAD-BEARING STOP LIST — any character the rules below check for inside
                // a double-quoted string MUST be in this list, or strcspn() will skip over
                // it and the corresponding bypass comes back. Today the rules check: the
                // closing ", the backslash escape, and (inside a version comment) * so the
                // */ comment-terminator check fires. Keep the /*!99999 ' */ regression tests
                // in the plan if you add a new rule here.
                $skip = strcspn( $stmt, $in_version_comment ? "\"\\*" : "\"\\", $i );
                if ( $skip > 0 ) {
                    $i += $skip;
                    continue;
                }
                // MySQL ends a version comment at the first */ even inside a quoted string.
                // Reject so the scanner's view of the comment boundary matches MySQL's.
                // Check runs BEFORE the backslash skip because MySQL ignores backslashes in this path.
                if ( $in_version_comment && '*' === $ch && $i + 1 < $len && '/' === $stmt[ $i + 1 ] ) {
                    return array( 'safe' => false, 'reason' => 'Comment terminator inside quoted string in version comment' );
                }
                if ( '\\' === $ch ) {
                    $i++; // skip escaped character
                } elseif ( '"' === $ch ) {
                    $state = 'none';
                }
            } elseif ( 'single' === $state ) {
                // See LOAD-BEARING STOP LIST comment on the 'double' branch above.
                $skip = strcspn( $stmt, $in_version_comment ? "'\\*" : "'\\", $i );
                if ( $skip > 0 ) {
                    $i += $skip;
                    continue;
                }
                if ( $in_version_comment && '*' === $ch && $i + 1 < $len && '/' === $stmt[ $i + 1 ] ) {
                    return array( 'safe' => false, 'reason' => 'Comment terminator inside quoted string in version comment' );
                }
                if ( '\\' === $ch ) {
                    $i++;
                } elseif ( "'" === $ch ) {
                    $state = 'none';
                }
            } elseif ( 'backtick' === $state ) {
                // See LOAD-BEARING STOP LIST comment on the 'double' branch above.
                // Backtick identifiers don't honour backslash escapes in MySQL.
                $skip = strcspn( $stmt, $in_version_comment ? '`*' : '`', $i );
                if ( $skip > 0 ) {
                    $i += $skip;
                    continue;
                }
                if ( $in_version_comment && '*' === $ch && $i + 1 < $len && '/' === $stmt[ $i + 1 ] ) {
                    return array( 'safe' => false, 'reason' => 'Comment terminator inside identifier in version comment' );
                }
                if ( '`' === $ch ) {
                    $state      = 'none';
                    $bt_pending = true;
                }
            }
            $i++;
        }

        if ( 'none' !== $state ) {
            return array( 'safe' => false, 'reason' => 'Unclosed quoted string at end of statement' );
        }
        if ( $in_version_comment ) {
            return array( 'safe' => false, 'reason' => 'Unclosed version comment at end of statement' );
        }

        return $this->check_dangerous_tokens( $unquoted );
    }

    /**
     * Check a piece of text (unquoted SQL body or conditional-comment interior)
     * for dangerous tokens. Used by scan_statement_body() and recursively on
     * conditional-comment interiors.
     *
     * @param string $text Text to check — must already be outside quoted strings.
     * @return array { safe: bool, reason: string }
     */
    private function check_dangerous_tokens( $text ) {
        $upper = strtoupper( $text );

        // Substring checks (case-insensitive).
        $dangerous = array(
            'SELECT',
            'LOAD_FILE',
            'INTO OUTFILE',
            'INTO DUMPFILE',
            'SLEEP(',
            'BENCHMARK(',
        );
        foreach ( $dangerous as $token ) {
            if ( false !== strpos( $upper, $token ) ) {
                return array( 'safe' => false, 'reason' => 'Dangerous token "' . $token . '" present' );
            }
        }
        // Whitespace-tolerant forms of the same tokens: INTO<tab>OUTFILE, SLEEP (5),
        // BENCHMARK\n(...). Additive to the substring list above, never a replacement.
        if ( preg_match( '/\bINTO\s+(?:OUTFILE|DUMPFILE)\b|\b(?:SLEEP|BENCHMARK)\s+\(/', $upper, $dm ) ) {
            return array( 'safe' => false, 'reason' => 'Dangerous token "' . preg_replace( '/\s+/', ' ', $dm[0] ) . '" present' );
        }

        // Word-boundary check: DIRECTORY (DATA DIRECTORY / INDEX DIRECTORY — can write files on disk).
        if ( preg_match( '/\bDIRECTORY\b/', $upper ) ) {
            return array( 'safe' => false, 'reason' => 'Dangerous keyword "DIRECTORY" (DATA/INDEX DIRECTORY file write)' );
        }

        // Word-boundary check: more than one occurrence of TABLE keyword.
        // CREATE TABLE statements have exactly one; a second TABLE is the
        // MySQL 8.0.19+ "CREATE TABLE new (...) TABLE orig" copy bypass.
        // INSERT statements have zero occurrences, so this is also safe for INSERT.
        if ( preg_match_all( '/\bTABLE\b/', $upper ) > 1 ) {
            return array( 'safe' => false, 'reason' => 'Extra TABLE keyword (possible CREATE TABLE ... TABLE copy bypass)' );
        }

        return array( 'safe' => true, 'reason' => '' );
    }

    /**
     * Return the index of the ')' that closes the '(' at $open, tracking quote
     * state so parentheses inside '...', "...", or `...` are ignored. Parens
     * inside /*! ... *\/ version comments ARE counted, because MySQL executes a
     * version comment's body as live SQL — matching its paren bookkeeping keeps
     * the scanner's view of the column-list boundary aligned with the server's.
     *
     * @param string $stmt Statement text.
     * @param int    $open Index of the opening parenthesis.
     * @return int|false Index of the matching ')', or false if unbalanced.
     */
    private function matching_paren( $stmt, $open ) {
        $len   = strlen( $stmt );
        $depth = 0;
        $state = 'none'; // none | single | double | backtick
        for ( $i = $open; $i < $len; $i++ ) {
            $ch = $stmt[ $i ];
            if ( 'single' === $state ) {
                if ( '\\' === $ch ) { $i++; continue; }
                if ( "'" === $ch ) { $state = 'none'; }
                continue;
            }
            if ( 'double' === $state ) {
                if ( '\\' === $ch ) { $i++; continue; }
                if ( '"' === $ch ) { $state = 'none'; }
                continue;
            }
            if ( 'backtick' === $state ) {
                // Backtick identifiers don't honour backslash escapes in MySQL.
                if ( '`' === $ch ) { $state = 'none'; }
                continue;
            }
            // none
            if ( "'" === $ch ) { $state = 'single'; continue; }
            if ( '"' === $ch ) { $state = 'double'; continue; }
            if ( '`' === $ch ) { $state = 'backtick'; continue; }
            if ( '(' === $ch ) { $depth++; continue; }
            if ( ')' === $ch ) {
                $depth--;
                if ( 0 === $depth ) {
                    return $i;
                }
            }
        }
        return false;
    }

    /**
     * Validate the table-options tail of a CREATE TABLE statement — everything
     * after the column-definition list's closing ')'. The exporter only ever
     * emits storage/charset options there (ENGINE, DEFAULT CHARSET, COLLATE,
     * AUTO_INCREMENT, ROW_FORMAT, COMMENT, ...) plus an optional partitioning
     * clause. We reject anything that turns the tail into data/subquery/foreign
     * storage, which is where the backtick-function and MERGE bypasses live:
     *   - CREATE TABLE ... VALUES (`load_file`('/etc/hostname'))  → arbitrary read
     *   - ENGINE=MERGE UNION=(`otherdb`.`secret`)                 → cross-DB read
     *   - CREATE TABLE ... AS SELECT / ... SELECT                 → arbitrary read
     *   - ENGINE=FEDERATED ... CONNECTION='...'                   → remote table
     *
     * The WHOLE tail is checked, partition clause included: CREATE TABLE accepts
     * "[IGNORE|REPLACE] [AS] query" AFTER the partition options, so an earlier
     * version that only checked the options before PARTITION BY let
     * "PARTITION BY HASH(`id`) PARTITIONS 1 VALUES ROW(1, `load_file`(...))"
     * through (and a skipped /*!99999 PARTITION BY *\/ opened the same hole).
     * Partition definitions only use VALUES as VALUES LESS THAN / VALUES IN,
     * which stay allowed.
     *
     * @param string $stmt CREATE TABLE statement, dump delimiter already stripped.
     * @return array { safe: bool, reason: string }
     */
    private function validate_create_table_tail( $stmt ) {
        if ( ! preg_match( '/^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?`[^`]+`\s*\(/i', $stmt, $m, PREG_OFFSET_CAPTURE ) ) {
            return array( 'safe' => false, 'reason' => 'CREATE TABLE: unrecognised header' );
        }
        // The matched header is anchored at offset 0 and ends with the column-list '('.
        $open  = strlen( $m[0][0] ) - 1;
        $close = $this->matching_paren( $stmt, $open );
        if ( false === $close ) {
            return array( 'safe' => false, 'reason' => 'CREATE TABLE: unbalanced column-definition parentheses' );
        }

        $tail = substr( $stmt, $close + 1 );

        // Neutralise quoted literals/identifiers and comment markers so option
        // keywords can be matched without false hits inside COMMENT='...' text or
        // a `column`-style name, while keeping version-comment bodies visible
        // (MySQL executes them). Each quoted run becomes \x01 rather than a space,
        // so ENGINE='MERGE' can't borrow the next bare word as its engine name.
        // All three quote kinds MUST be matched in ONE left-to-right pass so the
        // leftmost opening quote wins, as in MySQL's lexer. Separate passes (single,
        // then double, then backtick) let a ' inside a "..." literal open a fake
        // string that hid the rest of the tail up to the next ' (WPPS-581 re-review):
        //   COMMENT="'" ENGINE=MERGE UNION=(`otherdb`.`secret`) COMMENT='x'
        $clean = preg_replace( '/\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*"|`[^`]*`/s', "\x01", $tail ); // '...' "..." `...`
        $clean = preg_replace( '#/\*!\d*#', ' ', $clean );                   // /*!NNNNN opener
        $clean = str_replace( array( '/*', '*/' ), ' ', $clean );            // bare comment markers
        $options = strtoupper( $clean );

        // A table value constructor (MariaDB "VALUES (...)", MySQL "VALUES ROW(...)")
        // copies arbitrary expressions into the new table. Partition definitions are
        // the only legitimate VALUES in a tail, always as VALUES LESS THAN / VALUES IN.
        if ( preg_match( '/\bVALUES\b(?!\s+(?:LESS\s+THAN|IN)\b)/', $options ) ) {
            return array( 'safe' => false, 'reason' => 'CREATE TABLE tail: forbidden "VALUES" (table value constructor)' );
        }

        // Keywords that never appear in a legitimate table-options tail and that
        // turn a CREATE TABLE into a read/copy of other data.
        $forbidden = array(
            'SELECT'     => 'CREATE TABLE ... SELECT',
            'UNION'      => 'MERGE UNION table list',
            'CONNECTION' => 'FEDERATED remote table',
            'LIKE'       => 'CREATE TABLE ... LIKE copy',
        );
        foreach ( $forbidden as $kw => $desc ) {
            if ( preg_match( '/\b' . $kw . '\b/', $options ) ) {
                return array( 'safe' => false, 'reason' => 'CREATE TABLE tail: forbidden "' . $kw . '" (' . $desc . ')' );
            }
        }
        // A bare AS introduces AS SELECT / AS (subquery); no table option uses it.
        if ( preg_match( '/\bAS\b/', $options ) ) {
            return array( 'safe' => false, 'reason' => 'CREATE TABLE tail: forbidden "AS"' );
        }

        // Storage-engine allowlist: engines that only store the table's own rows on the
        // local server. Anything else (MERGE/MRG_MYISAM, FEDERATED, CONNECT, SPIDER, S3,
        // BLACKHOLE, ...) is rejected. MySQL's grammar makes "=" optional (ENGINE MERGE)
        // and lets the name be quoted (ENGINE='CONNECT'), so every ENGINE keyword must be
        // followed by a bare allowlisted name. \bENGINE\b doesn't match SECONDARY_ENGINE
        // or ENGINE_ATTRIBUTE.
        $allowed_engines = array( 'INNODB', 'MYISAM', 'ARIA', 'MEMORY', 'HEAP', 'CSV', 'ARCHIVE', 'SEQUENCE', 'ROCKSDB', 'TOKUDB' );
        if ( preg_match_all( '/\bENGINE\b\s*=?\s*([A-Z0-9_]*)/', $options, $em ) ) {
            foreach ( $em[1] as $engine ) {
                if ( ! in_array( $engine, $allowed_engines, true ) ) {
                    return array( 'safe' => false, 'reason' => 'CREATE TABLE tail: disallowed storage engine "' . $engine . '"' );
                }
            }
        }

        return array( 'safe' => true, 'reason' => '' );
    }

    /**
     * Validate that the VALUES(...) content of an INSERT statement consists
     * solely of comma-separated double-quoted string literals — the only format
     * the plugin's exporter produces (export.php:953–967).
     *
     * @param string $stmt INSERT statement with the dump delimiter already stripped.
     * @return array { safe: bool, reason: string }
     */
    private function validate_insert_values( $stmt ) {
        $values_pos = stripos( $stmt, 'VALUES' );
        if ( false === $values_pos ) {
            return array( 'safe' => false, 'reason' => 'INSERT: VALUES keyword not found' );
        }

        $paren_open = strpos( $stmt, '(', $values_pos );
        if ( false === $paren_open ) {
            return array( 'safe' => false, 'reason' => 'INSERT: opening paren after VALUES not found' );
        }

        $paren_close = strrpos( $stmt, ')' );
        if ( false === $paren_close || $paren_close <= $paren_open ) {
            return array( 'safe' => false, 'reason' => 'INSERT: closing paren not found' );
        }

        $values_content = substr( $stmt, $paren_open + 1, $paren_close - $paren_open - 1 );
        $vc             = ltrim( $values_content );

        while ( '' !== $vc ) {
            if ( '"' === $vc[0] ) {
                // Consume double-quoted string, respecting \\ and \" escapes.
                // Stop list matches the two characters the loop below checks for; keep in
                // sync if a new rule is added. See LOAD-BEARING STOP LIST note in
                // scan_statement_body().
                $j    = 1;
                $vlen = strlen( $vc );
                while ( $j < $vlen ) {
                    $j += strcspn( $vc, "\"\\", $j );
                    if ( $j >= $vlen ) {
                        break;
                    }
                    if ( '\\' === $vc[ $j ] ) {
                        $j += 2;
                        continue;
                    }
                    if ( '"' === $vc[ $j ] ) {
                        $j++;
                        break;
                    }
                    $j++;
                }
                $vc = ltrim( substr( $vc, $j ) );
                // After the string, expect a comma or end of content.
                if ( '' !== $vc && ',' !== $vc[0] ) {
                    return array( 'safe' => false, 'reason' => 'INSERT VALUES: unexpected character after quoted string: ' . substr( $vc, 0, 10 ) );
                }
                if ( '' !== $vc && ',' === $vc[0] ) {
                    $vc = ltrim( substr( $vc, 1 ) );
                }
            } else {
                return array(
                    'safe'   => false,
                    'reason' => 'INSERT VALUES: non-string token (function call, bare integer, or subquery): ' . substr( $vc, 0, 20 ),
                );
            }
        }

        return array( 'safe' => true, 'reason' => '' );
    }

    /**
     * fetch the file
     * @since 1.1.8
     */

    public function fetch_file($out)
    {
        $import_id = Webtoffe_logger::create_history_entry('', 'Import');
        /* setting history_id in Log section */
        if ($import_id != 0) //first batch then create a history entry
        {
            Webtoffe_logger::$history_id = $import_id;
        }
        $memory = @size_format(ini_get('memory_limit'));
        $wp_memory = @size_format(WP_MEMORY_LIMIT);
        Webtoffe_logger::write_log('Import', '---[ New import started at ' . date('Y-m-d H:i:s') . ' ] PHP Memory: ' . $memory . ', WP Memory: ' . $wp_memory); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date

        $options = Wp_Migration_Duplicator::get_webtoffee_migrator_option();
        $error_message = __('The specified file could not be found on your server ', 'wp-migration-duplicator');
        $import_result = array(
            'status' => false,
            'file' => '',
            'message' => $error_message
        );
        $import_method = isset($_POST['import_method']) ? Wp_Migration_Duplicator_Security_Helper::sanitize_item($_POST['import_method']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $attachment_url = isset($_POST['attachment_url']) ? Wp_Migration_Duplicator_Security_Helper::sanitize_item($_POST['attachment_url']) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        if ($attachment_url) {
            $import_result['status'] = true;
            $import_result['file'] = $attachment_url;
            $import_result['message'] = __('File has fetched from the server, now importing the file....', 'wp-migration-duplicator');
            Webtoffe_logger::write_log('Import', 'File fetched from the server, Import initiated....');

        }
        $import_result = apply_filters('wt_migrator_get_import_attachment_url', $import_result, $import_method);
        $import_file = (isset($import_result['file']) ? $import_result['file'] : '');

        if ($import_result['status'] === false) {
            $error_message = (isset($import_result['message']) ? $import_result['message'] : '');
            Webtoffe_logger::error($error_message);
            $out['msg'] = $error_message;
            if (!isset($out['msg']) || empty($out['msg'])) {
                $error_message = (isset($import_result['msg']) ? $import_result['msg'] : '');
                Webtoffe_logger::error($error_message);
                $out['msg'] = $error_message;
            }
            Webtoffe_logger::write_log('Import', $error_message);
            $out['sub_label'] = '<br /><span style="color:red;">' . $out['msg'] . '</span>';
            $out['status'] = false;
            return $out;
        }
        $options['import_attachment_url'] = $import_file;

        Wp_Migration_Duplicator::update_webtoffee_migrator_option($options);
        $out['step_finished'] = 1;
        $out['status'] = true;
        $out['msg'] = (isset($import_result['message']) ? $import_result['message'] : '');
        $out['label'] = (isset($import_result['message']) ? $import_result['message'] : '');
        $out['sub_label'] = '<br/>' . (isset($import_result['message']) ? $import_result['message'] : '');
        return $out;
    }

    /**
     * Top-level folders of a backup's wp-content content, used to recognise a wrapper folder.
     *
     * @return array
     */
    private static function known_content_dirs()
    {
        return array('migrator_database', 'plugins', 'themes', 'uploads', 'mu-plugins');
    }

    /**
     * WordPress's own wp-content folders that hold plugins/ or themes/ subfolders (languages/plugins,
     * upgrade-temp-backup/themes...). A backup that holds only one of them is not wrapped.
     *
     * @return array Lower-case folder names.
     */
    private static function non_wrapper_dirs()
    {
        return array('languages', 'upgrade', 'upgrade-temp-backup');
    }

    /**
     * Check every entry of a backup zip before it is extracted into wp-content (WPPS-586).
     *
     * Rejects absolute paths, drive letters, ".." segments, and anything aimed at the plugin's own working
     * folder (webtoffee_migrations), whose files later import steps read. There is deliberately no allowlist of
     * top-level folders: the export packs everything in wp-content (drop-ins, languages, plugin data folders),
     * and restoring those must keep working.
     *
     * Also detects one wrapper folder, for zips repackaged as "mybackup/plugins/...".
     *
     * @param PclZip $archive Archive to inspect.
     * @return array { safe: bool, reason: string, wrapper: string }
     */
    private function check_archive_entries($archive)
    {
        $result = array('safe' => false, 'reason' => '', 'wrapper' => '');
        $entries = $archive->listContent();
        if (!is_array($entries)) {
            $result['reason'] = 'Unable to read the zip file list.';
            return $result;
        }

        $paths = array();
        foreach ($entries as $entry) {
            $name = isset($entry['filename']) ? str_replace('\\', '/', (string) $entry['filename']) : '';
            if ('' === $name || false !== strpos($name, "\0")) {
                $result['reason'] = 'Empty or invalid entry name.';
                return $result;
            }
            if ('/' === $name[0] || preg_match('#^[A-Za-z]:#', $name)) {
                $result['reason'] = 'Absolute path: ' . $name;
                return $result;
            }
            $segments = array();
            foreach (explode('/', $name) as $segment) {
                if ('..' === $segment) {
                    $result['reason'] = 'Parent directory segment: ' . $name;
                    return $result;
                }
                if ('' !== $segment && '.' !== $segment) {
                    $segments[] = $segment;
                }
            }
            if (!empty($segments)) {
                $paths[] = $segments;
            }
        }

        $wrapper = $this->find_wrapper_folder($paths);

        // Check the top-level folder of every entry, and for entries inside a wrapper also the folder below it,
        // which flattening would move to the top. Checking only the folder below the wrapper would let a zip
        // wrapped in "webtoffee_migrations/" through: that folder always exists, so the zip is extracted into it.
        $work_dir = strtolower(basename(Wp_Migration_Duplicator::$backup_dir));
        foreach ($paths as $segments) {
            $top_folders = array($segments[0]);
            if ('' !== $wrapper && $wrapper === $segments[0] && count($segments) > 1) {
                $top_folders[] = $segments[1];
            }
            foreach ($top_folders as $folder) {
                if ($work_dir === strtolower($folder)) {
                    $result['reason'] = 'Entry targets the plugin working folder: ' . implode('/', $segments);
                    return $result;
                }
            }
        }

        $result['safe'] = true;
        $result['wrapper'] = $wrapper;
        return $result;
    }

    /**
     * Find a wrapper folder: one top-level folder that holds every entry of the zip, with a known content folder
     * directly inside it (zips repackaged as "mybackup/plugins/...").
     *
     * Every entry must be inside it: the plugin's own backups also hold wp-content files such as index.php at
     * the top level, so a backup that only lacks plugins/, themes/ and uploads/ is not mistaken for a wrapped
     * one. Folders listed in non_wrapper_dirs() are never wrappers.
     *
     * @param array $paths Entry paths, each split into segments.
     * @return string Wrapper folder name, or '' if the zip is not wrapped.
     */
    private function find_wrapper_folder($paths)
    {
        $known = self::known_content_dirs();
        $wrapper = '';
        $holds_known_dir = false;
        foreach ($paths as $segments) {
            if ('__macosx' === strtolower($segments[0])) {
                continue; // Resource forks added when the zip is made with macOS "Compress".
            }
            if ('' === $wrapper) {
                $wrapper = $segments[0];
            } elseif ($wrapper !== $segments[0]) {
                return ''; // More than one item at the top level.
            }
            if (count($segments) >= 2 && in_array($segments[1], $known, true)) {
                $holds_known_dir = true;
            }
        }
        if ('' === $wrapper || !$holds_known_dir || in_array($wrapper, $known, true)
            || in_array(strtolower($wrapper), self::non_wrapper_dirs(), true)) {
            return '';
        }
        return $wrapper;
    }

    /**
     * Recursively merge $src directory (or file) into $dest, moving files.
     * Used to flatten a wrapper folder from a zip without clobbering existing folders.
     */
    function rrmerge($src, $dest)
    {
        if (is_dir($src)) {
            if (!is_dir($dest)) {
                mkdir($dest, 0755, true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
            }
            foreach (scandir($src) as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $this->rrmerge($src . '/' . $item, $dest . '/' . $item);
            }
            rmdir($src); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
        } else {
            rename($src, $dest); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
        }
    }

    /**
     * 	@since 1.1.8
     * 	start the import (Import files and directories)
     *
     */
    private function start_import($out)
    {
        $options = Wp_Migration_Duplicator::get_webtoffee_migrator_option();
        $extract_to = WP_CONTENT_DIR;
        $attachment_url = Wp_Migration_Duplicator_Security_Helper::sanitize_item($options['import_attachment_url']);
        $parse_url = parse_url($attachment_url);
        $real_url = Wp_Migration_Duplicator::$backup_dir . '/' . basename($parse_url['path']);

        if ('.zip' !== strtolower(substr($real_url, -4))) {
            Webtoffe_logger::write_log('Import', 'Please upload Zip file');
            $out['msg'] = __("Please upload Zip file", 'wp-migration-duplicator');
            $out['sub_label'] = '<br /><span style="color:red;">' . $out['msg'] . '</span>';
            return $out;
        }
        $backup_folder_name = Wp_Migration_Duplicator::$database_dir;
        if (is_dir($backup_folder_name)) {
            Webtoffe_logger::write_log('Import', 'Database backup directory already exist.');
            $dir = $backup_folder_name;
            $di = new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS);
            $ri = new RecursiveIteratorIterator($di, RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($ri as $file) {
                $file->isDir() ? rmdir($file) : unlink($file); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
            }
            rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
            Webtoffe_logger::write_log('Import', 'Old database backup directory removed.');
        }

        /* extracting zip file */

        Webtoffe_logger::write_log('Import', 'Using PclZip module for zip file extracton');
        if (!class_exists('PclZip')) {
            include ABSPATH . 'wp-admin/includes/class-pclzip.php';
        }
        $archive = new PclZip($real_url);

        // Check every entry before writing anything (WPPS-586). PCLZIP_OPT_EXTRACT_DIR_RESTRICTION is not
        // enough: it compares paths as text, so "wp-content/../x" still counts as inside wp-content.
        $archive_check = $this->check_archive_entries($archive);
        if (!$archive_check['safe']) {
            Webtoffe_logger::write_log('Import', 'Backup file rejected: ' . $archive_check['reason']);
            $out['status'] = false;
            $out['step_finished'] = 0;
            $out['label'] = __('Something went wrong!', 'wp-migration-duplicator');
            $out['msg'] = __('This backup file contains unsafe paths and was not imported.', 'wp-migration-duplicator');
            $out['sub_label'] = '<br /><span style="color:red;">' . $out['msg'] . '</span>';
            return $out;
        }
        // Flatten only into a name that is free in wp-content. Flattening moves the whole folder's contents into
        // wp-content and deletes it, so an existing folder (another plugin's, or a leftover from an earlier import
        // that may hold older SQL parts) must never be flattened. Extracting without flattening would leave the
        // backup's files and database in wp-content/<wrapper>, and the import would report success without
        // restoring anything, so stop here before anything is written.
        $wrapper = $archive_check['wrapper'];
        if ('' !== $wrapper && file_exists($extract_to . '/' . $wrapper)) {
            Webtoffe_logger::write_log('Import', "Backup file rejected: its files are inside a folder named '$wrapper', and wp-content/$wrapper already exists.");
            $out['status'] = false;
            $out['step_finished'] = 0;
            $out['label'] = __('Something went wrong!', 'wp-migration-duplicator');
            $out['msg'] = sprintf(
                // translators: %1$s: name of the folder that holds everything in the backup zip, %2$s: that folder's path in wp-content.
                esc_html__('The backup files are inside a folder named "%1$s", and %2$s already exists. Remove or rename %2$s, then import again.', 'wp-migration-duplicator'),
                esc_html($wrapper),
                esc_html('wp-content/' . $wrapper)
            );
            $out['sub_label'] = '<br /><span style="color:red;">' . $out['msg'] . '</span>';
            return $out;
        }

        if ($archive->extract(PCLZIP_OPT_PATH, $extract_to) == 0) {
            $error_message = "Cannot open " . $real_url . " for writing.";
            Webtoffe_logger::write_log('Import', $error_message);
            $out['status'] = false;
            $out['step_finished'] = 0;
            $out['label'] = __('Something went wrong!', 'wp-migration-duplicator');
            $out['msg'] = __('Something went wrong! Can\'t open zip file.', 'wp-migration-duplicator');
            $out['sub_label'] = '<br />' . __('Can\'t open zip file.', 'wp-migration-duplicator');
        } else {
            Webtoffe_logger::write_log('Import', 'Zip file extracted suceessfully');

            /**
             * Some zips (esp. when re-packaged/downloaded) wrap everything inside
             * an extra top-level folder, usually named after the zip file, e.g.
             * extract_to/yourbackup/migrator_database/*, extract_to/yourbackup/plugins/*, etc.
             * Detect that and flatten it so the real content (migrator_database, plugins,
             * themes, uploads, mu-plugins) ends up directly under wp-content, where the
             * rest of the import pipeline (and WordPress itself) expects it.
             *
             * NOTE: detection must not rely on migrator_database alone - a files-only
             * export (no DB at all) can still be wrapped, so we check for ANY of the
             * known top-level content folders.
             */
            // The wrapper is detected from the zip listing (check_archive_entries()). Checking wp-content on disk
            // never worked: a live site always has plugins/, themes/ and uploads/ there.
            if ('' !== $wrapper) {
                $wrapper_dir = $extract_to . '/' . $wrapper;
                if (is_dir($wrapper_dir)) {
                    Webtoffe_logger::write_log('Import', "Wrapper folder detected at $wrapper_dir. Flattening into $extract_to.");
                    foreach (scandir($wrapper_dir) as $item) {
                        if ($item === '.' || $item === '..') {
                            continue;
                        }
                        $src = $wrapper_dir . '/' . $item;
                        $dest = $extract_to . '/' . $item;
                        if (file_exists($dest)) {
                            // destination already exists (e.g. plugins/themes folder) - merge recursively
                            $this->rrmerge($src, $dest);
                        } else {
                            rename($src, $dest); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
                        }
                    }
                    $this->rrmdir($wrapper_dir);
                }
            }

            $out['status'] = true;
            $out['step_finished'] = 1;
            $out['label'] = __('Files import completed', 'wp-migration-duplicator');
            $out['sub_label'] = '<br />' . __('Files import completed.', 'wp-migration-duplicator');

        }


        return $out;
    }

    /**
     *  @since 1.1.2
     * 	Import tab head filter callback
     **/
    public function settings_tabhead($arr)
    {
        $out = array();
        $added = 0;
        foreach ($arr as $k => $v) {
            $out[$k] = $v;
            if ($k == 'wt-mgdp-export') //add after export
            {
                $out['wt-mgdp-import'] = __('Import/Restore', 'wp-migration-duplicator');
                $added = 1;
            }
        }
        if ($added == 0) //no export menu, then add it as first item
        {
            $out = array_merge(array('wt-mgdp-import' => __('Import/Restore', 'wp-migration-duplicator')), $arr);
        }
        return $out;
    }

    /**
     *  @since 1.1.2
     * 	Import page tab content filter callback
     **/
    public function out_settings_form($arr)
    {
        if (Wp_Migration_Duplicator_Security_Helper::wt_mgdp_is_screen_allowed()) {
            // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.NotInFooter
            wp_enqueue_script($this->module_id, plugin_dir_url(__FILE__) . 'assets/js/main.js', array('jquery'), WP_MIGRATION_DUPLICATOR_VERSION);
            // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.NotInFooter
            wp_enqueue_script($this->module_id . '-dropzone', plugin_dir_url(__FILE__) . 'assets/js/dropzone.min.js', array('jquery'), WP_MIGRATION_DUPLICATOR_VERSION);
            wp_enqueue_style('select2css', WT_MGDP_PLUGIN_URL . 'admin/css/select2.css', array(), WP_MIGRATION_DUPLICATOR_VERSION, 'all');
            wp_enqueue_script('select2', WT_MGDP_PLUGIN_URL . 'admin/js/select2.js', array('jquery'), WP_MIGRATION_DUPLICATOR_VERSION, false);
            /* enque media library */
            //wp_enqueue_media();
            $params = array(
                'nonces' => array(
                    'main' => wp_create_nonce($this->module_id),
                ),
                'ajax_url' => admin_url('admin-ajax.php'),
                'labels' => array(
                    // translators: 1: troubleshooting guide link, 2: closing anchor tag
                    'error' => sprintf(__('An unknown error has occurred! Refer to our %1$s troubleshooting guide %2$s for assistance.', 'wp-migration-duplicator'), '<a href="' . WT_MGDP_PLUGIN_DEBUG_BASIC_TROUBLESHOOT . '" target="_blank">', '</a>'),
                    'success' => __('Success', 'wp-migration-duplicator'),
                    'finished' => __('Finished', 'wp-migration-duplicator'),
                    'sure' => __("You can't undo this action. Are you sure?", 'wp-migration-duplicator'),
                    'saving' => __("Saving", 'wp-migration-duplicator'),
                    'connecting' => __("Connecting....", 'wp-migration-duplicator'),
                    'backupfilenotempty' => __("Please upload a backup file.", 'wp-migration-duplicator'),
                    'onlyzipfile' => __("Please upload a zip file.", 'wp-migration-duplicator'),
                    'noprofile' => __("Please select FTP profile.", 'wp-migration-duplicator'),
                    'pathrequired' => __("Please specify the path.", 'wp-migration-duplicator'),
                    'nofilename' => __("Please specify the file name.", 'wp-migration-duplicator'),
                    'zip_disable' => __("Before import Please enable ZipArchive extension in server", 'wp-migration-duplicator'),
                    'sure' => __("You can't undo this action. Are you sure?", 'wp-migration-duplicator'),
                    'choosed_template' => __('Choosed template: ', 'wp-migration-duplicator'),
                    'choose_import_method' => __('Please select an import method.', 'wp-migration-duplicator'),
                    'choose_template' => __('Please select an import template.', 'wp-migration-duplicator'),
                    'step' => __('Step', 'wp-migration-duplicator'),
                    'choose_ftp_profile' => __('Please select an FTP profile.', 'wp-migration-duplicator'),
                    'choose_import_from' => __('Please choose import from.', 'wp-migration-duplicator'),
                    'choose_a_file' => __('Please choose an import file.', 'wp-migration-duplicator'),
                    'select_an_import_template' => __('Please select an import template.', 'wp-migration-duplicator'),
                    'validating_file' => __('Creating temp file and validating.', 'wp-migration-duplicator'),
                    'processing_file' => __('Processing input file...', 'wp-migration-duplicator'),
                    'column_not_in_the_list' => __('This column is not present in the import list. Please tick the checkbox to include.', 'wp-migration-duplicator'),
                    'uploading' => __('The file upload is in progress. Please wait until it is completed.', 'wp-migration-duplicator'),
                    'outdated' => __('You are using an outdated browser. Please upgarde your browser.', 'wp-migration-duplicator'),
                    'server_error' => __('An error occured.', 'wp-migration-duplicator'),
                    //'invalid_file'=>sprintf(__('Invalid file type. Only %s are allowed'), implode(", ", array_values($this->allowed_import_file_type))),
                    'drop_upload' => __('Drop files here or click to upload', 'wp-migration-duplicator'),
                    // translators: 1: dashicons icon
                    'upload_done' => sprintf(__('%s Upload Completed.', 'wp-migration-duplicator'), '<span class="dashicons dashicons-yes-alt" style="color:#3fa847;"></span>'),
                    // translators: 1: opening bold tag, 2: closing bold tag    
                    'upload_done_msg' => sprintf(__('Please click on the %1$s Import %2$s button to proceed.', 'wp-migration-duplicator'), '<b>', '</b>'),
                    'remove' => __('Remove', 'wp-migration-duplicator'),
                )
            );
            wp_localize_script($this->module_id, $this->module_id, $params);
            $offset = (isset($_GET['offset']) ? intval($_GET['offset']) : 0); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $limit = 20;
            $backup_list = Wp_Migration_Duplicator::get_logs($offset, $limit);
            $total_list = Wp_Migration_Duplicator::get_log_total();
            $advanced_import_settings = get_option('wt_mgdp_advanced_import_settings', null);
            $view_file = plugin_dir_path(__FILE__) . 'views/importer.php';
            $params = array(
                'backup_list' => $backup_list,
                'total_list' => $total_list,
                'offset' => $offset,
                'limit' => $limit,
                'advanced_import_settings' => $advanced_import_settings
            );
            Wp_Migration_Duplicator_Admin::envelope_settings_tabcontent('wt-mgdp-import', $view_file, '', $params, 0);
        }
    }

    private function merge_db($out)
    {
        $db_path = WP_CONTENT_DIR . '/migrator_database';
        $dir_arrr = array();
        if (is_dir($db_path)) {
            $import_db_path = glob($db_path . '/*' . '.sql');
            $dir_arrr = self::wt_split_file_path($import_db_path);
        } else {
            Webtoffe_logger::write_log('Import', "No 'migrator_database' folder found at $db_path — proceeding without a database import. This is expected for files-only backups. If you expected the database to be imported, confirm the backup zip actually contains a database export and that its folder is named 'migrator_database'.");
        }
        $dir_arrr = array_filter($dir_arrr);
        if (empty($dir_arrr)) {
            Webtoffe_logger::write_log('Import', "db files not exist");
            /* $out['status'] = false;
             return $out;*/
        } else {
            $out['label'] = __('DB import started..', 'wp-migration-duplicator');
            $out['sub_label'] = '<br />' . __('DB import started...', 'wp-migration-duplicator');
        }
        if (file_exists(Wp_Migration_Duplicator::$backup_dir . '/import_db_path_details.json')) {
            @unlink(Wp_Migration_Duplicator::$backup_dir . '/import_db_path_details.json');
        }
        $ffp = fopen(Wp_Migration_Duplicator::$backup_dir . '/import_db_path_details.json', "w");// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (is_resource($ffp)) {
            fwrite($ffp, json_encode($dir_arrr)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        }
        fclose($ffp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        $out['step_finished'] = 1;
        $out['status'] = true;
        Webtoffe_logger::write_log('Import', 'Db file initialized successfull');
        return $out;
    }

    /**
     * Whether a path is an existing .sql file inside the migrator_database folder.
     *
     * @param mixed $path Path read from import_db_path_details.json.
     * @return bool
     */
    private function is_database_part_file($path)
    {
        if (!is_string($path) || '.sql' !== strtolower(substr($path, -4))) {
            return false;
        }
        $real_path = realpath($path);
        $real_dir = realpath(Wp_Migration_Duplicator::$database_dir);
        if (false === $real_path || false === $real_dir) {
            return false;
        }
        $real_dir = trailingslashit(wp_normalize_path($real_dir));
        return 0 === strpos(wp_normalize_path($real_path), $real_dir);
    }

    public static function wt_split_file_path($fileData)
    {

        $indexed_db_files = array();
        $b_array = array();
        $i = 0;
        $time_smp = round(microtime(true) * 1000);
        foreach ($fileData as $fd_key => $fd_value) {
            $exp_arr = explode('_webtoffee_', basename($fd_value));
            $index = $exp_arr[0] ? $exp_arr[0] : $fd_key;
            $indexed_db_files[$index] = $fd_value;
        }
        ksort($indexed_db_files);

        $b_array = array_diff($fileData, $indexed_db_files);
        if (!empty($b_array)) {
            $time_smp = round(microtime(true) * 1000);
            foreach ($b_array as $b_key => $b_value) {
                $i = $i + 1;
                $ind = $time_smp + $i;
                $indexed_db_files[$ind] = $b_value;
            }
        }
        unset($fileData);

        $fileData = $indexed_db_files;
        $arr_count = count($fileData);
        $size_over_array = array();
        $size_less_array = array();
        $new_path = array();
        $sum_size = 0;
        $iteration = 0;
        $advanced_import_settings = get_option('wt_mgdp_advanced_import_settings', null);
        $split_directory_size = isset($advanced_import_settings['im_data_size_per_req']) ? $advanced_import_settings['im_data_size_per_req'] * 1024 * 1024 : 1000000;
        $split_directory_item_count = isset($advanced_import_settings['im_db_file_per_req']) ? $advanced_import_settings['im_db_file_per_req'] : 5;
        // $split_directory_size = apply_filters('wt_mgdp_import_directory_split_size',1000000);
        // $split_directory_item_count = apply_filters('wt_mgdp_import_directory_split_count',5);
        foreach ($fileData as $key => $value) {

            if (filesize($value) > $split_directory_size) {
                if (!empty($new_path)) {
                    $size_less_array[] = $new_path;
                    $new_path = array();
                    $sum_size = 0;
                }
                $size_less_array[][] = $value;
            } else {

                $sum_size = $sum_size + filesize($value);
                if ($sum_size < $split_directory_size && count($new_path) < $split_directory_item_count) {
                    $new_path[] = $value;
                    unset($fileData[$key]);
                } else {
                    $size_less_array[] = $new_path;
                    unset($new_path, $sum_size);
                    $new_path[] = $value;
                    $sum_size = filesize($value);
                }
            }
            if ($iteration + 1 >= $arr_count) {
                $size_less_array[] = $new_path;
            }
            $iteration = $iteration + 1;
        }
        //             $size_less_array = array_merge($size_less_array, ($size_over_array));
        return $size_less_array;
    }

    /**
     * fetch the file
     * @since 1.1.8
     */

    /**
     * Whether a table name is a plain identifier that is safe to quote with backticks.
     *
     * @param mixed $name Table name.
     * @return bool
     */
    private function is_plain_table_name($name)
    {
        return is_string($name) && 1 === preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $name);
    }

    public function finalize_migration($out)
    {
        global $wpdb;
        $old_version_flag = TRUE;
        $tbl_Array = array();
        $path_Array = array();
        $connection = @mysqli_connect(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_connect
        @mysqli_query($connection, "SET FOREIGN_KEY_CHECKS = 0;"); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
        @mysqli_query($connection, "SET SESSION sql_mode = ''"); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
        @mysqli_query($connection, "set session wait_timeout=40000"); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
        //      @mysqli_query($this->dbh, "SET wait_timeout = ".mysqli_real_escape_string($this->dbh, $GLOBALS['DB_MAX_TIME']));
        //      @mysqli_query($this->dbh, "SET max_allowed_packet = ".mysqli_real_escape_string($this->dbh, $GLOBALS['DB_MAX_PACKETS']));

        $mysql_version = substr(mysqli_get_server_info($connection), 0, 3); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_get_server_info
        if (mysqli_connect_errno()) { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_connect_errno
            Webtoffe_logger::write_log('Import', 'Unable to connect to database.');
            $out['msg'] = __('Unable to connect to database.', 'wp-migration-duplicator');
            $out['sub_label'] = '<br /><span style="color:red;">' . $out['msg'] . '</span>';
            return $out;
        }
        $tbl_file_name = Wp_Migration_Duplicator::$database_dir . "/webtofee_tables.json";
        if (file_exists($tbl_file_name)) {
            $import_db_help = json_decode(file_get_contents($tbl_file_name), true);
            $tbl_Array = (isset($import_db_help['wt_tables']) && is_array($import_db_help['wt_tables'])) ? $import_db_help['wt_tables'] : array();
        } else {
            if (file_exists(Wp_Migration_Duplicator::$backup_dir . '/import_db_path_details.json')) {
                $path_Array = json_decode(file_get_contents(Wp_Migration_Duplicator::$backup_dir . '/import_db_path_details.json'), true);
                $path_Array = is_array($path_Array) ? $path_Array : array();
            }
            if (count($path_Array) == 1) {
                $old_version_flag = FALSE;
            } else {
                if (is_dir(Wp_Migration_Duplicator::$database_dir)) {
                    Webtoffe_logger::write_log('Export', 'Table json file missing.');
                    return $out; //error
                }
            }
        }
        if ($old_version_flag == TRUE && !empty($tbl_Array)) {
            $sql = '';
            Webtoffe_logger::write_log('Import', 'Table renaming started.');
            foreach ($tbl_Array as $table) {
                // Table names come from webtofee_tables.json inside the backup zip: accept plain identifiers only
                // and always quote them, so a name like "foo, wp_users" can't drop extra tables (WPPS-586).
                if (!$this->is_plain_table_name($table)) {
                    Webtoffe_logger::write_log('Import', 'Skipped an invalid table name in the table list.');
                    continue;
                }
                $new_table = str_replace('webtoffee_', $wpdb->prefix, $table);
                // Tables without the site prefix were restored under their real name by import_db(). Renaming
                // them onto themselves used to DROP the freshly restored table.
                if ($new_table === $table || !$this->is_plain_table_name($new_table)) {
                    continue;
                }
                $like_table = mysqli_real_escape_string($connection, $wpdb->esc_like($table)); // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_real_escape_string
                if (mysqli_num_rows(mysqli_query($connection, "SHOW TABLES LIKE '$like_table'"))) { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query,WordPress.DB.RestrictedFunctions.mysql_mysqli_num_rows
                    $drop_sql = 'DROP TABLE IF EXISTS `' . $new_table . '`;';
                    if (!mysqli_query($connection, $drop_sql)) { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
                        Webtoffe_logger::write_log('Import', 'DB rename faild.connection errer---' . serialize($connection->error) . '---');
                    }
                    unset($drop_sql);
                    $sql_rename = 'RENAME TABLE `' . $table . '` TO `' . $new_table . '`;';
                    if (!mysqli_query($connection, $sql_rename)) { // phpcs:ignore WordPress.DB.RestrictedFunctions.mysql_mysqli_query
                        Webtoffe_logger::write_log('Import', 'DB rename faild.connection errer---' . serialize($connection->error) . '---');
                    }
                    unset($sql_rename);
                }
            }
            Webtoffe_logger::write_log('Import', 'Tables renamed successfully');
        }

        Webtoffe_logger::write_log('Import', 'Import process completed.');
        unlink(Wp_Migration_Duplicator::$backup_dir . '/import_db_path_details.json');
        $database_directory = Wp_Migration_Duplicator::$database_dir;
        if (file_exists($database_directory)) {
            Wp_Migration_Duplicator::wt_mgt_delete_files($database_directory);
        }
        Webtoffe_logger::write_log('Import', '---[ Import Ended at ' . date('Y-m-d H:i:s') . ' ] --- '); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date
        delete_option('wp_mgdp_log_id');
        $out['msg'] = "Sucess";
        $out['status'] = true;
        $out['step_finished'] = 1;
        return $out;
    }

    /**
     * @since 1.1.2
     * Delete export/backup log and file
     */
    public function delete($out)
    {
        if ($this->export_id > 0) {
            $export_log = Wp_Migration_Duplicator::get_log_by_id($this->export_id);
            if ($export_log && $export_log['log_type'] == 'export') {
                $log_data = json_decode($export_log['log_data'], true);
                $where_arr = array('id_wtmgdp_log' => $this->export_id, 'log_type' => 'export');
                if (Wp_Migration_Duplicator::delete_log($where_arr)) {
                    $file_name = (isset($log_data['backup_file']) ? $log_data['backup_file'] : '');
                    $file_path = Wp_Migration_Duplicator::$backup_dir . '/' . $file_name;
                    if (file_exists($file_path) && $file_name != "") //must check file name is not empty
                    {
                        @unlink($file_path);
                    }
                    $out['status'] = true;
                }
            }
        }
        return $out;
    }

    /**
     * Apply serialization-aware find/replace on each column value inside an
     * INSERT statement.  Non-INSERT statements fall through to plain
     * str_replace (table DDL, SET, etc. never contain serialized data).
     *
     * @since 1.6.3
     * @param array  $find    Strings to search for.
     * @param array  $replace Replacement strings.
     * @param string $sql     Complete SQL statement (one INSERT row).
     * @return string
     */
    private function replace_in_sql_statement( $find, $replace, $sql ) {
        $trimmed = ltrim( $sql );
        if ( stripos( $trimmed, 'INSERT' ) !== 0 ) {
            return str_replace( $find, $replace, $sql );
        }

        // Locate the opening '(' of the VALUES tuple (after the VALUES keyword,
        // so a column-list or backtick-quoted table name containing '(' won't
        // cause a mis-split).
        $kw_pos = stripos( $sql, 'VALUES' );
        if ( false === $kw_pos ) {
            return str_replace( $find, $replace, $sql );
        }
        $values_pos = strpos( $sql, '(', $kw_pos + 6 );
        if ( false === $values_pos ) {
            return str_replace( $find, $replace, $sql );
        }

        // Structural prefix: "INSERT INTO `table` VALUES\n" — safe for plain str_replace.
        $prefix = substr( $sql, 0, $values_pos );
        $rest   = substr( $sql, $values_pos );

        $prefix = str_replace( $find, $replace, $prefix );
        $rest   = $this->replace_in_values_clause( $find, $replace, $rest );

        return $prefix . $rest;
    }

    /**
     * Walk a VALUES clause like ("v1","v2","v3");/*END* / and apply
     * serialization-aware replacement to each double-quoted column value.
     *
     * The export always double-quotes every value and MySQL-escapes the
     * content with real_escape_string, so the parser only needs to handle
     * backslash-escaped characters inside double quotes.
     *
     * @since 1.6.3
     */
    private function replace_in_values_clause( $find, $replace, $clause ) {
        $len    = strlen( $clause );
        $result = '';
        $i      = 0;

        while ( $i < $len ) {
            $ch = $clause[ $i ];

            if ( '"' === $ch ) {
                // --- extract one quoted value ---
                $raw = '';
                $i++; // skip opening quote
                while ( $i < $len ) {
                    $c = $clause[ $i ];
                    if ( '\\' === $c && $i + 1 < $len ) {
                        $raw .= $c . $clause[ $i + 1 ];
                        $i  += 2;
                    } elseif ( '"' === $c ) {
                        $i++; // skip closing quote
                        break;
                    } else {
                        $raw .= $c;
                        $i++;
                    }
                }

                // Skip values that do not contain any search string.
                $needs_replace = false;
                foreach ( $find as $needle ) {
                    if ( strpos( $raw, $needle ) !== false ) {
                        $needs_replace = true;
                        break;
                    }
                }

                if ( $needs_replace ) {
                    $unescaped  = $this->mysql_unescape_value( $raw );
                    $replaced   = $this->serialized_replace_strings( $find, $replace, $unescaped );
                    $re_escaped = $this->mysql_escape_value( $replaced );
                    $result .= '"' . $re_escaped . '"';
                } else {
                    $result .= '"' . $raw . '"';
                }
            } else {
                // Structural characters: ( ) , ; whitespace, /*END*/ etc.
                $result .= $ch;
                $i++;
            }
        }

        return $result;
    }

    /**
     * Replace $find with $replace inside a (possibly serialized) string,
     * updating s:N: length prefixes in place.  Objects, floats, references
     * and every other token type are preserved byte-for-byte — no
     * unserialize / re-serialize round-trip.
     *
     * Falls back to plain str_replace for non-serialized data or when the
     * serialized structure cannot be walked (malformed / unknown token).
     *
     * @since 1.6.3
     */
    private function serialized_replace_strings( $find, $replace, $data ) {
        if ( ! is_string( $data ) || ! is_serialized( $data ) ) {
            return str_replace( $find, $replace, $data );
        }

        $offset = 0;
        $result = $this->walk_serialized_token( $find, $replace, $data, $offset );

        if ( false === $result ) {
            // Walker could not parse the structure — plain str_replace is the
            // best-effort fallback (same as the pre-IS-1085 behaviour).
            return str_replace( $find, $replace, $data );
        }

        return $result;
    }

    /**
     * Recursively walk one serialized token and rewrite only the content of
     * s:N:"…"; values (updating the length prefix).  Every other token type
     * is emitted verbatim so objects, exponent floats, INF/NAN, references,
     * and custom-serialized blobs survive unchanged.
     *
     * @since 1.6.3
     * @param array  $find    Strings to search for.
     * @param array  $replace Replacement strings.
     * @param string $data    Full serialized byte stream.
     * @param int    &$offset Current read position (advanced in place).
     * @return string|false   Rewritten token, or false on parse failure.
     */
    private function walk_serialized_token( $find, $replace, $data, &$offset ) {
        if ( ! isset( $data[ $offset ] ) ) {
            return false;
        }

        $type = $data[ $offset ];

        switch ( $type ) {

            // ---- String s:N:"…"; ------------------------------------------------
            case 's':
                if ( ! preg_match( '/\Gs:(\d+):"/', $data, $m, 0, $offset ) ) {
                    return false;
                }
                $str_len   = (int) $m[1];
                $str_start = $offset + strlen( $m[0] );
                $str_end   = $str_start + $str_len;

                if ( $str_end + 1 >= strlen( $data )
                     || '"' !== $data[ $str_end ]
                     || ';' !== $data[ $str_end + 1 ] ) {
                    return false;
                }

                $value  = substr( $data, $str_start, $str_len );
                $offset = $str_end + 2; // past ";

                // Double-serialized value: recurse into the inner blob.
                if ( is_serialized( $value ) ) {
                    $value = $this->serialized_replace_strings( $find, $replace, $value );
                } else {
                    $value = str_replace( $find, $replace, $value );
                }

                return 's:' . strlen( $value ) . ':"' . $value . '";';

            // ---- Integer i:N; ---------------------------------------------------
            case 'i':
                if ( ! preg_match( '/\Gi:-?\d+;/', $data, $m, 0, $offset ) ) {
                    return false;
                }
                $offset += strlen( $m[0] );
                return $m[0];

            // ---- Double d:…; (exponent, INF, NAN all matched) -------------------
            case 'd':
                if ( ! preg_match( '/\Gd:[^;]+;/', $data, $m, 0, $offset ) ) {
                    return false;
                }
                $offset += strlen( $m[0] );
                return $m[0];

            // ---- Boolean b:0; / b:1; --------------------------------------------
            case 'b':
                if ( ! preg_match( '/\Gb:[01];/', $data, $m, 0, $offset ) ) {
                    return false;
                }
                $offset += strlen( $m[0] );
                return $m[0];

            // ---- NULL N; --------------------------------------------------------
            case 'N':
                if ( ! isset( $data[ $offset + 1 ] ) || ';' !== $data[ $offset + 1 ] ) {
                    return false;
                }
                $offset += 2;
                return 'N;';

            // ---- Array a:N:{…} --------------------------------------------------
            case 'a':
                if ( ! preg_match( '/\Ga:(\d+):\{/', $data, $m, 0, $offset ) ) {
                    return false;
                }
                $count   = (int) $m[1];
                $header  = $m[0];
                $offset += strlen( $header );
                $items   = '';

                for ( $i = 0; $i < $count; $i++ ) {
                    $key = $this->walk_serialized_token( $find, $replace, $data, $offset );
                    if ( false === $key ) {
                        return false;
                    }
                    $val = $this->walk_serialized_token( $find, $replace, $data, $offset );
                    if ( false === $val ) {
                        return false;
                    }
                    $items .= $key . $val;
                }

                if ( ! isset( $data[ $offset ] ) || '}' !== $data[ $offset ] ) {
                    return false;
                }
                $offset++;
                return $header . $items . '}';

            // ---- Object O:N:"class":M:{…} — header preserved verbatim -----------
            case 'O':
                if ( ! preg_match( '/\GO:(\d+):"/', $data, $m, 0, $offset ) ) {
                    return false;
                }
                $cn_len   = (int) $m[1];
                $cn_start = $offset + strlen( $m[0] );
                $cn_end   = $cn_start + $cn_len;

                if ( ! preg_match( '/\G":(\d+):\{/', $data, $m2, 0, $cn_end ) ) {
                    return false;
                }
                $prop_count = (int) $m2[1];
                $header_end = $cn_end + strlen( $m2[0] );
                $header     = substr( $data, $offset, $header_end - $offset );
                $offset     = $header_end;

                $items = '';
                for ( $i = 0; $i < $prop_count; $i++ ) {
                    $key = $this->walk_serialized_token( $find, $replace, $data, $offset );
                    if ( false === $key ) {
                        return false;
                    }
                    $val = $this->walk_serialized_token( $find, $replace, $data, $offset );
                    if ( false === $val ) {
                        return false;
                    }
                    $items .= $key . $val;
                }

                if ( ! isset( $data[ $offset ] ) || '}' !== $data[ $offset ] ) {
                    return false;
                }
                $offset++;
                return $header . $items . '}';

            // ---- References R:N; / r:N; — preserved verbatim --------------------
            case 'R':
            case 'r':
                if ( ! preg_match( '/\G[Rr]:\d+;/', $data, $m, 0, $offset ) ) {
                    return false;
                }
                $offset += strlen( $m[0] );
                return $m[0];

            // ---- Custom-serialized C:N:"class":N:{payload} — opaque, verbatim ---
            case 'C':
                if ( ! preg_match( '/\GC:(\d+):"/', $data, $m, 0, $offset ) ) {
                    return false;
                }
                $cn_len   = (int) $m[1];
                $cn_start = $offset + strlen( $m[0] );
                $cn_end   = $cn_start + $cn_len;

                if ( ! preg_match( '/\G":(\d+):\{/', $data, $m2, 0, $cn_end ) ) {
                    return false;
                }
                $payload_len   = (int) $m2[1];
                $payload_start = $cn_end + strlen( $m2[0] );
                $payload_end   = $payload_start + $payload_len;

                if ( ! isset( $data[ $payload_end ] ) || '}' !== $data[ $payload_end ] ) {
                    return false;
                }

                $full   = substr( $data, $offset, $payload_end + 1 - $offset );
                $offset = $payload_end + 1;
                return $full;

            default:
                return false;
        }
    }

    /**
     * Reverse MySQL backslash-escaping produced by real_escape_string.
     *
     * @since 1.6.3
     */
    private function mysql_unescape_value( $str ) {
        $out = '';
        $len = strlen( $str );
        $i   = 0;
        while ( $i < $len ) {
            if ( '\\' === $str[ $i ] && $i + 1 < $len ) {
                $next = $str[ $i + 1 ];
                switch ( $next ) {
                    case '0':  $out .= "\0";   break;
                    case 'n':  $out .= "\n";   break;
                    case 'r':  $out .= "\r";   break;
                    case '\\': $out .= "\\";   break;
                    case '"':  $out .= '"';    break;
                    case "'":  $out .= "'";    break;
                    case 'Z':  $out .= "\x1a"; break;
                    default:   $out .= $next;  break;
                }
                $i += 2;
            } else {
                $out .= $str[ $i ];
                $i++;
            }
        }
        return $out;
    }

    /**
     * Re-apply MySQL backslash-escaping (mirrors real_escape_string for
     * the UTF-8 / ASCII-compatible character set the plugin uses).
     *
     * Backslash is replaced first so the subsequent replacements do not
     * double-escape.
     *
     * @since 1.6.3
     */
    private function mysql_escape_value( $str ) {
        return str_replace(
            array( "\\",   "\0",  "\n",  "\r",  '"',   "'",   "\x1a" ),
            array( '\\\\', '\\0', '\\n', '\\r', '\\"', "\\'", '\\Z' ),
            $str
        );
    }

    /**
     * @since 1.0.0
     * Serailize and unserailze db data for find and replace
     *
     */
    //TODO Helper Fucntions to be moved using namespacing
    public function webtoffee_serialize($search = '', $replace = '', $data = '', $serialised = FALSE)
    {
        // Object-injection guard (WPPS-581): decode serialized values WITHOUT ever
        // instantiating a class. wt_unserialize_safe() is a pure string parser —
        // it returns a serialized object (O:) as a plain array and refuses custom-
        // serialized objects (C:), so no __wakeup/__destruct gadget chain can run
        // (Monolog/Guzzle are bundled). Gate on is_serialized() so a plain string
        // still falls through to the str_replace path below unchanged. Note: a
        // serialized object in the backup is rewritten back as a serialized ARRAY
        // (its class is intentionally not reconstructed).
        if (is_string($data) && is_serialized($data)) {
            $unserialized = Wp_Migration_Duplicator_Security_Helper::wt_unserialize_safe($data);
            if (false === $unserialized) {
                // Custom-serialized / unparseable blob: leave the original bytes
                // untouched instead of str_replace-ing them (that would corrupt the
                // serialized length prefixes).
                return $data;
            }
            $data = $this->webtoffee_serialize($search, $replace, $unserialized, TRUE);
        } elseif (is_array($data)) {
            $_tmp = array();
            foreach ($data as $key => $value) {
                $_tmp[$key] = $this->webtoffee_serialize($search, $replace, $value, FALSE);
            }

            $data = $_tmp;
            unset($_tmp);
        } elseif (is_object($data)) {

            if (!($data instanceof __PHP_Incomplete_Class)) {
                $_tmp = $data; // new instance
                $props = get_object_vars($data);
                foreach ($props as $key => $value) {
                    if (!empty($_tmp->$key)) {
                        $_tmp->$key = $this->webtoffee_serialize($search, $replace, $value, FALSE);
                    }
                }

                $data = $_tmp;
                unset($_tmp);
            }

        } else {
            if (is_string($data)) {
                $data = str_replace($search, $replace, $data);
            }
        }
        if ($serialised) {
            return maybe_serialize($data);
        }
        return $data;
    }

    /**
     *	Upload import file (Drag and drop  upload)
     *
     */
    public function upload_import_file($out)
    {
        if (isset($_FILES['wt_mgdp_import_file'])) // phpcs:ignore WordPress.Security.NonceVerification.Missing
        {

            // Only .zip uploads. The MIME type is sent by the client and can't be trusted (WPPS-586).
            $upload_name = isset($_FILES['wt_mgdp_import_file']['name']) && is_string($_FILES['wt_mgdp_import_file']['name']) ? $_FILES['wt_mgdp_import_file']['name'] : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $is_file_type_allowed = ('zip' === strtolower(pathinfo($upload_name, PATHINFO_EXTENSION)));

            if ($is_file_type_allowed) /* Allowed file type */ {

                // 1 hour 
                @set_time_limit(360000); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged

                $max_bytes = wp_max_upload_size(); //convert to bytes
                $current_file_size = isset($_FILES['wt_mgdp_import_file']['size']) ? $_FILES['wt_mgdp_import_file']['size'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.InputNotValidated
                if ($max_bytes >= $current_file_size) {
                    /*$file_name='local_file_'.time().'_'.sanitize_file_name($_FILES['wt_mgdp_import_file']['name']); //sanitize the file name, add a timestamp prefix to avoid conflict
                    $file_path=self::get_file_path($file_name);
                    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                    if(@move_uploaded_file($_FILES['wt_mgdp_import_file']['tmp_name'], $file_path))
                    {
                        $out['msg']='';
                        $out['status']=1;
                        $out['url']=self::get_file_url($file_name);*/

                    /**
                     *	Check old file exists, and delete it
                     */
                    /*$file_url=(isset($_POST['file_url']) ? esc_url_raw($_POST['file_url']) : '');
                                            $map_profile_id=(isset($_POST['map_profile_id']) ? ($_POST['map_profile_id']) : '');
                    if($file_url!="" && !$map_profile_id)
                    {
                        $this->delete_import_file($file_url);
                    }*/

                    if (!is_writable(Wp_Migration_Duplicator::$backup_dir)) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable

                        $out['msg'] = __('Unable to upload file. Please check write permission of your `wp-content` folder.', 'wp-migration-duplicator');

                    } else {

                        if (!empty($_FILES)) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
                            // Only the field whose type was checked above; other $_FILES entries are ignored.
                            foreach (array($_FILES['wt_mgdp_import_file']) as $file) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
                                if ($file['error'] != 0) {
                                    $errors[] = array('text' => 'File error', 'error' => $file['error'], 'name' => $file['name']);
                                    continue;
                                }
                                if (!$file['tmp_name']) {
                                    $errors[] = array('text' => 'Tmp file not found', 'name' => $file['name']);
                                    continue;
                                }

                                $tmp_file_path = $file['tmp_name'];
                                $filename = (isset($file['filename'])) ? $file['filename'] : $file['name'];
                                $post_data = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
                                if (isset($_POST['dzUuid'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
                                    $chunks_res = $this->resumableUpload($tmp_file_path, $filename, $post_data);
                                    if (!$chunks_res['final']) {
                                        header('Content-type: application/json');
                                        print json_encode($chunks_res);
                                        exit;
                                    } else {
                                        $tmp_file_path = $chunks_res['path'];
                                        if (!$this->has_zip_signature($tmp_file_path)) {
                                            @unlink($tmp_file_path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink
                                            $out['msg'] = __('Invalid file type. Only ZIP files are allowed.', 'wp-migration-duplicator');
                                            continue;
                                        }
                                        $out['msg'] = '';
                                        $out['status'] = 1;
                                        $out['url'] = $tmp_file_path;
                                    }
                                }

                            }
                        }
                    }

                } else {
                    $out['msg'] = __('File size exceeds the limit.', 'wp-migration-duplicator');
                }
            } else {
                $out['msg'] = __('Invalid file type. Only ZIP files are allowed.', 'wp-migration-duplicator');
            }

        }

        return $out;
    }




    /**
     *
     * Delete a directory RECURSIVELY
     * @param string $dir - directory path
     * @link http://php.net/manual/en/function.rmdir.php
     */
    function rrmdir($dir)
    {
        if (is_dir($dir)) {
            $objects = scandir($dir);
            foreach ($objects as $object) {
                if ($object != "." && $object != "..") {
                    if (filetype("$dir/$object") == "dir") {
                        $this->rrmdir("$dir/$object");
                    } else {
                        unlink("$dir/$object");
                    }
                }
            }
            reset($objects);
            rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
        }
    }
    function returnJson($arr)
    {
        header('Content-type: application/json');
        print json_encode($arr);
        exit;
    }

    function cleanUp($file_chunks_folder)
    {
        // rename the temporary directory (to avoid access from other concurrent chunks uploads) and than delete it
        if (rename($file_chunks_folder, $file_chunks_folder . '_UNUSED')) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
            $this->rrmdir($file_chunks_folder . '_UNUSED');
        } else {
            $this->rrmdir($file_chunks_folder);
        }
        @rmdir(Wp_Migration_Duplicator::$backup_dir . "/tmp/"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
    }

    function resumableUpload($tmp_file_path, $filename, $post_data)
    {
        $successes = array();
        $errors = array();
        $warnings = array();
        $dir = Wp_Migration_Duplicator::$backup_dir . "/tmp/";

        $identifier = (isset($post_data['dzUuid']) && is_string($post_data['dzUuid'])) ? trim($post_data['dzUuid']) : '';
        // The id becomes a folder name that is later deleted recursively, so allow only Dropzone's UUID
        // characters. "../../plugins" would otherwise point at, and delete, wp-content/plugins (WPPS-586).
        if (!preg_match('/^[A-Za-z0-9-]{1,64}$/', $identifier)) {
            $errors[] = array('text' => 'Invalid upload id');
            return array('final' => false, 'successes' => $successes, 'errors' => $errors, 'warnings' => $warnings);
        }

        $file_chunks_folder = "$dir$identifier";
        if (!is_dir($file_chunks_folder)) {
            mkdir($file_chunks_folder, 0777, true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
        }

        $filename = str_replace(array(' ', '(', ')'), '_', $filename); # remove problematic symbols
        $filename = sanitize_file_name(basename(str_replace('\\', '/', $filename)));
        $info = pathinfo($filename);
        $extension = '.zip'; // upload_import_file() accepts .zip only.
        $filename = $info['filename'];
        if ('' === $filename) {
            $filename = 'backup';
        }

        $totalSize = (isset($post_data['dzTotalFileSize'])) ? (int) $post_data['dzTotalFileSize'] : 0;
        $totalChunks = (isset($post_data['dzTotalChunkCount'])) ? (int) $post_data['dzTotalChunkCount'] : 0;
        $chunkInd = (isset($post_data['dzChunkIndex'])) ? (int) $post_data['dzChunkIndex'] : 0;
        $chunkSize = (isset($post_data['dzChunkSize'])) ? (int) $post_data['dzChunkSize'] : 0;
        $startByte = (isset($post_data['dzChunkByteOffset'])) ? (int) $post_data['dzChunkByteOffset'] : 0;

        $chunk_file = "$file_chunks_folder/{$filename}.part{$chunkInd}";

        if (!move_uploaded_file($tmp_file_path, $chunk_file)) { // phpcs:ignore Generic.PHP.ForbiddenFunctions.Found
            $errors[] = array('text' => 'Move error', 'name' => $filename, 'index' => $chunkInd);
        }

        if (
            count($errors) == 0 and $new_path = $this->checkAllParts(
                $file_chunks_folder,
                $filename,
                $extension,
                $totalSize,
                $totalChunks,
                $successes,
                $errors,
                $warnings
            ) and count($errors) == 0
        ) {
            return array('final' => true, 'path' => $new_path, 'successes' => $successes, 'errors' => $errors, 'warnings' => $warnings);
        }
        return array('final' => false, 'successes' => $successes, 'errors' => $errors, 'warnings' => $warnings);
    }


    function checkAllParts(
        $file_chunks_folder,
        $filename,
        $extension,
        $totalSize,
        $totalChunks,
        &$successes,
        &$errors,
        &$warnings
    ) {
        // reality: count all the parts of this file
        $parts = glob("$file_chunks_folder/*");
        $successes[] = count($parts) . " of $totalChunks parts done so far in $file_chunks_folder";

        // check if all the parts present, and create the final destination file
        if (count($parts) == $totalChunks) {
            $loaded_size = 0;
            foreach ($parts as $file) {
                $loaded_size += filesize($file);
            }
            if (
                $loaded_size >= $totalSize and $new_path = $this->createFileFromChunks(
                    $file_chunks_folder,
                    $filename,
                    $extension,
                    $totalSize,
                    $totalChunks,
                    $successes,
                    $errors,
                    $warnings
                ) and count($errors) == 0
            ) {
                $this->cleanUp($file_chunks_folder);
                return $new_path;
            }
        }
        return false;
    }


    /**
     * Check if all the parts exist, and
     * gather all the parts of the file together
     * @param string $file_chunks_folder - the temporary directory holding all the parts of the file
     * @param string $fileName - the original file name
     * @param string $totalSize - original file size (in bytes)
     */
    function createFileFromChunks(
        $file_chunks_folder,
        $fileName,
        $extension,
        $total_size,
        $total_chunks,
        &$successes,
        &$errors,
        &$warnings
    ) {

        $rel_path = Wp_Migration_Duplicator::$backup_dir . "/";
        $saveName = $this->getNextAvailableFilename($rel_path, $fileName, $extension, $errors);
        $saveName = 'local_file_' . time() . '_' . $saveName;

        if (!$saveName) {
            return false;
        }

        $fp = fopen("$rel_path$saveName$extension", 'w'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if ($fp === false) {
            $errors[] = 'cannot create the destination file';
            return false;
        }
        for ($i = 0; $i < $total_chunks; $i++) {
            fwrite($fp, file_get_contents($file_chunks_folder . '/' . $fileName . '.part' . $i)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
        }
        fclose($fp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

        return "$rel_path$saveName$extension";
    }


    /**
     * Whether a file starts with a zip signature (local file header, empty archive or spanned marker).
     *
     * @param string $path File path.
     * @return bool
     */
    private function has_zip_signature($path)
    {
        $fp = @fopen($path, 'rb'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
        if (!$fp) {
            return false;
        }
        $magic = fread($fp, 4); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
        fclose($fp); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        return in_array($magic, array("PK\x03\x04", "PK\x05\x06", "PK\x07\x08"), true);
    }

    /**
     * Get the file name of an uploaded import zip from a path or URL, or '' if it isn't one.
     *
     * Only files this module saved (local_file_<time>_<name>.zip) qualify, so other files in the working
     * folder, such as .htaccess, can't be targeted. Backslashes count as separators for Windows hosts.
     *
     * @param mixed $file_url Path or URL sent by the browser.
     * @return string
     */
    private function get_uploaded_import_file_name($file_url)
    {
        if (!is_string($file_url) || '' === $file_url) {
            return '';
        }
        $file_name = basename(str_replace('\\', '/', wp_unslash($file_url)));
        return preg_match('/^local_file_[0-9]+_[^\/]+\.zip$/', $file_name) ? $file_name : '';
    }

    function getNextAvailableFilename($rel_path, $orig_file_name, $extension, &$errors)
    {
        if (file_exists("$rel_path$orig_file_name$extension")) {
            $i = 0;
            while (file_exists("$rel_path{$orig_file_name}_" . (++$i) . $extension) and $i < 10000) {
            }
            if ($i >= 10000) {
                $errors[] = "Can not create unique name for saving file $orig_file_name$extension";
                return false;
            }
            return $orig_file_name . "_" . $i;
        }
        return $orig_file_name;
    }
    /**
     * 	Get given temp file path.
     *	If file name is empty then file path will return
     */
    public static function get_file_path($file_name = "")
    {
        if (!is_dir(Wp_Migration_Duplicator::$backup_dir)) {
            if (!mkdir(Wp_Migration_Duplicator::$backup_dir, 0700)) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
            {
                return false;
            } else {
                $files_to_create = array('.htaccess' => 'deny from all', 'index.php' => '<?php // Silence is golden');
                foreach ($files_to_create as $file => $file_content) {
                    if (!file_exists(Wp_Migration_Duplicator::$backup_dir . '/' . $file)) {
                        $fh = @fopen(Wp_Migration_Duplicator::$backup_dir . '/' . $file, "w"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
                        if (is_resource($fh)) {
                            fwrite($fh, $file_content); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
                            fclose($fh); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                        }
                    }
                }
            }
        }
        return Wp_Migration_Duplicator::$backup_dir . '/' . $file_name;
    }

    /**
     * 	Get given file url.
     *	If file name is empty then URL will return
     */
    public static function get_file_url($file_name = "")
    {
        return WP_CONTENT_URL . Wp_Migration_Duplicator::$backup_dir_name . '/' . $file_name;
    }

    /**
     *	Delete import file
     *	@param string File path/ URL
     *	@return boolean
     */
    public function delete_import_file($file_url)
    {
        // Called by ajax_main() with $out, which must be returned as an array.
        $out = is_array($file_url) ? $file_url : null;
        if (null !== $out) {
            $file_url = isset($_POST['file_url']) ? $_POST['file_url'] : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        }
        $deleted = false;
        $file_name = $this->get_uploaded_import_file_name($file_url);
        if ('' !== $file_name) {
            $file_path = $this->get_file_path($file_name);
            if (file_exists($file_path)) {
                @unlink($file_path); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_unlink
                $deleted = true;
            }
        }
        if (null === $out) {
            return $deleted;
        }
        $out['status'] = $deleted;
        return $out;
    }
}
new Wp_Migration_Duplicator_Import();