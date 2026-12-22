<?php

/**
 * Webtoffee Security Library
 *
 * Includes Data sanitization, Access checking
 * @author     WebToffee <info@webtoffee.com>
 */

if (!class_exists('Wp_Migration_Duplicator_Security_Helper')) {

	class Wp_Migration_Duplicator_Security_Helper
	{

		/**	
		 * 	Data sanitization function.
		 *	
		 *	@param mixed $val value to sanitize
		 *	@param string $key array key in the validation rule
		 *	@param array $validation_rule array of validation rules. Eg: array('field_key' => array('type' => 'textarea'))
		 *	@return mixed sanitized value
		 */
		public static function sanitize_data($val, $key, $validation_rule = array())
		{
			if (isset($validation_rule[$key]) && is_array($validation_rule[$key])) /* rule declared/exists */ {
				if (isset($validation_rule[$key]['type'])) {
					$val = self::sanitize_item($val, $validation_rule[$key]['type']);
				}
			} else //if no rule is specified then it will be treated as text
			{
				$val = self::sanitize_item($val, 'text');
			}
			return $val;
		}


		/**
		 * 	Sanitize individual data item
		 *
		 *	@param mixed $val value to sanitize
		 *	@param string $type value type
		 *	@return mixed sanitized value
		 */
		public static function sanitize_item($val, $type = '')
		{
			switch ($type) {
				case 'text':
					$val = sanitize_text_field($val);
					break;
				case 'text_arr':
					$val = self::sanitize_arr($val);
					break;
				case 'url':
					$val = esc_url_raw($val);
					break;
				case 'url_arr':
					$val = self::sanitize_arr($val, 'url');
					break;
				case 'textarea':
					$val = sanitize_textarea_field($val);
					break;
				case 'int':
					$val = intval($val);
					break;
				case 'int_arr':
					$val = self::sanitize_arr($val, 'int');
					break;
				case 'float':
					$val = floatval($val);
					break;
				case 'post_content':
					$val = wp_kses_post($val);
					break;
				case 'hex':
					$val = sanitize_hex_color($val);
					break;
				default:
					$val = sanitize_text_field($val);
			}

			return $val;
		}

		/**
		 * 	Recursive array sanitization function
		 *
		 *	@param mixed $arr value to sanitize
		 *	@param string $type value type
		 *	@return mixed sanitized value
		 */
		public static function sanitize_arr($arr, $type = 'text')
		{
			if (is_array($arr)) {
				$out = array();
				foreach ($arr as $k => $arrv) {
					if (is_array($arrv)) {
						$out[$k] = self::sanitize_arr($arrv, $type);
					} else {
						$out[$k] = self::sanitize_item($arrv, $type);
					}
				}
				return $out;
			} else {
				return self::sanitize_item($arr, $type);
			}
		}

		/**
		 * 	User accessibility. Function checks user logged in status, nonce and role access.
		 *
		 *	@param string $plugin_id unique plugin id. Note: This id is used as an identifier in filter name so please use characters allowed in filters 
		 *	@param string $nonce_id Nonce id. If not specified then uses plugin id
		 *	@return boolean if user allowed or not
		 */
		public static function check_write_access($plugin_id, $nonce_id = '')
		{
			$er = true;

			if (!is_user_logged_in()) //checks user is logged in
			{
				$er = false;
			}

			if ($er === true) //no error then proceed
			{
				if (!(self::verify_nonce($plugin_id, $nonce_id))) //verifying nonce
				{
					$er = false;
				} else {
					if (!self::check_role_access($plugin_id)) //Check user role
					{
						$er = false;
					}
				}
			}
			return $er;
		}

		/**
		 * 	Verifying nonce
		 *
		 *	@param string $plugin_id unique plugin id. Note: This id is used as an identifier in filter name so please use characters allowed in filters 
		 *	@param string $nonce_id Nonce id. If not specified then uses plugin id
		 *	@return boolean if user allowed or not
		 */
		public static function verify_nonce($plugin_id, $nonce_id = '')
		{
			$nonce = (isset($_REQUEST['_wpnonce']) ? sanitize_text_field(wp_unslash($_REQUEST['_wpnonce'])) : ''); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$nonce = (is_array($nonce) ? $nonce[0] : $nonce); //in some cases multiple nonces are declared
			$nonce_id = ($nonce_id == "" ? $plugin_id : $nonce_id); //if nonce id not provided then uses plugin id as nonce id

			if (!(wp_verify_nonce($nonce, $nonce_id))) //verifying nonce
			{
				return false;
			} else {
				return true;
			}
		}


		/**
		 * 	Checks if user role has access
		 *
		 *	On Multisite the role-access filter is not applied: only a Super Admin on the main
		 *	site has access (see is_network_migration_allowed(), WPPS-586).
		 *
		 *	@param string $plugin_id unique plugin id. Note: This id is used as an identifier in filter name so please use characters allowed in filters
		 *	@return boolean if user allowed or not
		 */
		public static function check_role_access($plugin_id)
		{
			if ( is_multisite() ) {
				return self::is_network_migration_allowed();
			}
			$roles = array('manage_options');
			$roles = apply_filters('wt_' . $plugin_id . '_alter_role_access', $roles); //dynamic filter based on plugin id to alter roles 
			$roles = (!is_array($roles) ? array() : $roles);
			$is_allowed = false;

			foreach ($roles as $role) //loop through roles
			{
				if (current_user_can($role)) {
					$is_allowed = true;
					break;
				}
			}
			return $is_allowed;
		}

		/**
		 * Whether the current user may use backup, restore and migration.
		 *
		 * Use this instead of current_user_can( 'manage_options' ) so the Multisite rule applies
		 * everywhere. Single site behaviour is unchanged: manage_options.
		 *
		 * @since 1.6.4
		 * @return bool
		 */
		public static function current_user_can_migrate() {
			if ( is_multisite() ) {
				return self::is_network_migration_allowed();
			}
			return current_user_can( 'manage_options' );
		}

		/**
		 * Multisite access rule: Super Admin, on the main site only (WPPS-586).
		 *
		 * A backup holds every table in the database and the whole shared wp-content folder, and a
		 * restore writes both back, so a sub-site administrator must never reach it. Restore also maps
		 * table prefixes correctly only on the main site, which is why Super Admins are limited to it.
		 *
		 * @since 1.6.4
		 * @return bool
		 */
		public static function is_network_migration_allowed() {
			return is_super_admin() && is_main_site();
		}

		/**
		 * Whether the plugin's admin pages, schedules and upgrade routines belong on the current site.
		 *
		 * @since 1.6.4
		 * @return bool False on Multisite sub-sites.
		 */
		public static function is_plugin_available_on_site() {
			return ! is_multisite() || is_main_site();
		}

		/**
		 * Capability for the plugin's admin menus. Sub-site administrators lack manage_network_options;
		 * Super Admins pass every capability.
		 *
		 * @since 1.6.4
		 * @return string
		 */
		public static function required_menu_capability() {
			return is_multisite() ? 'manage_network_options' : 'manage_options';
		}

		/**
		 * Whether a path from a request stays inside the folder it is appended to.
		 *
		 * Refuses absolute paths, drive letters, stream wrappers, NUL bytes and any ".." segment, so an
		 * entry such as exclude[]=../../wp-includes cannot point outside wp-content. Only whole ".."
		 * segments are refused, so names like "..hidden" still pass.
		 *
		 * @since 1.6.5
		 * @param mixed $path Path relative to a base folder.
		 * @return bool
		 */
		public static function is_safe_relative_path( $path ) {
			if ( ! is_string( $path ) || '' === $path || false !== strpos( $path, "\0" ) ) {
				return false;
			}
			$path = str_replace( '\\', '/', $path );
			if ( '/' === $path[0] || preg_match( '#^[A-Za-z]:|^[A-Za-z][A-Za-z0-9+.-]*://#', $path ) ) {
				return false;
			}
			return ! preg_match( '#(?:^|/)\.\.(?:/|$)#', $path );
		}

		/**
		 * Whether a value is a plain host name or IP address, with no scheme, user, port or path.
		 *
		 * @since 1.6.5
		 * @param mixed $host Host from a request or a saved FTP profile.
		 * @return bool
		 */
		public static function is_valid_remote_host_name( $host ) {
			if ( ! is_string( $host ) || '' === $host || strlen( $host ) > 253 ) {
				return false;
			}
			if ( false !== filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP ) ) {
				return true;
			}
			$label = '[A-Za-z0-9_][A-Za-z0-9_-]{0,62}';
			return (bool) preg_match( '/^' . $label . '(?:\.' . $label . ')*\.?$/', $host );
		}

		/**
		 * Whether an FTP or SFTP connection may be opened to a host and port given in a request.
		 *
		 * The connection test and the FTP profile form connect wherever they are told to, which lets
		 * them probe the server's own network (SSRF, port scanning). Loopback, link-local (including
		 * cloud metadata at 169.254.169.254), unspecified, multicast and reserved addresses are refused
		 * after resolving the name. Private LAN ranges stay allowed, since backing up to a NAS is a
		 * normal setup. Use the wt_mgdp_allow_remote_host filter to allow a refused host, for example
		 * an FTP server on localhost.
		 *
		 * @since 1.6.5
		 * @param mixed $host Host name or IP address.
		 * @param mixed $port Port number.
		 * @return bool
		 */
		public static function is_allowed_remote_host( $host, $port ) {
			$host = is_string( $host ) ? trim( $host ) : '';
			$is_number = is_int( $port ) || ( is_string( $port ) && preg_match( '/^\d{1,5}$/', $port ) );
			$port      = $is_number ? (int) $port : 0;
			if ( ! self::is_valid_remote_host_name( $host ) || $port < 1 || $port > 65535 ) {
				return false;
			}
			$ips     = self::resolve_remote_host( $host );
			$allowed = ! empty( $ips );
			foreach ( $ips as $ip ) {
				if ( ! self::is_routable_ip( $ip ) ) {
					$allowed = false;
					break;
				}
			}
			return (bool) apply_filters( 'wt_mgdp_allow_remote_host', $allowed, $host, $port, $ips );
		}

		/**
		 * IP addresses a host name points to (IPv4 and IPv6), or the address itself.
		 *
		 * @since 1.6.5
		 * @param string $host Host name or IP address.
		 * @return array
		 */
		private static function resolve_remote_host( $host ) {
			$literal = trim( $host, '[]' );
			if ( false !== filter_var( $literal, FILTER_VALIDATE_IP ) ) {
				return array( $literal );
			}
			$ips = gethostbynamel( $host );
			$ips = is_array( $ips ) ? $ips : array();
			if ( function_exists( 'dns_get_record' ) ) {
				$records = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				foreach ( is_array( $records ) ? $records : array() as $record ) {
					if ( isset( $record['ipv6'] ) ) {
						$ips[] = $record['ipv6'];
					}
				}
			}
			return $ips;
		}

		/**
		 * Whether an address is one the plugin may connect to: public or private LAN, but not loopback,
		 * link-local, unspecified, multicast or reserved.
		 *
		 * @since 1.6.5
		 * @param string $ip IPv4 or IPv6 address.
		 * @return bool
		 */
		private static function is_routable_ip( $ip ) {
			if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				$bin = inet_pton( $ip );
				if ( false === $bin ) {
					return false;
				}
				// IPv4-mapped (::ffff:a.b.c.d): judge the IPv4 address.
				if ( 0 === strpos( $bin, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
					return self::is_routable_ip( inet_ntop( substr( $bin, 12 ) ) );
				}
				$first = ord( $bin[0] );
				return ! ( inet_pton( '::' ) === $bin || inet_pton( '::1' ) === $bin
					|| 0xff === $first || ( 0xfe === $first && 0x80 === ( ord( $bin[1] ) & 0xc0 ) ) );
			}
			if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
				return false;
			}
			$octets = array_map( 'intval', explode( '.', $ip ) );
			return ! ( 0 === $octets[0] || 127 === $octets[0] || $octets[0] >= 224
				|| ( 169 === $octets[0] && 254 === $octets[1] ) );
		}

		/**
		 * Keep only the entries of a request list that are safe relative paths.
		 *
		 * @since 1.6.5
		 * @param mixed $paths List of paths relative to a base folder.
		 * @return array Safe entries, re-indexed.
		 */
		public static function filter_safe_relative_paths( $paths ) {
			if ( ! is_array( $paths ) ) {
				return array();
			}
			return array_values( array_filter( $paths, array( __CLASS__, 'is_safe_relative_path' ) ) );
		}

		public static function wt_mgdp_allowed_screens()
		{
			$screens = array('wp-migration-duplicator', 'wp-migration-duplicator-settings', 'wp-migration-duplicator-log');
			return apply_filters('wt_mgdp_allowed_screens_basic', $screens);
		}

		public static function wt_mgdp_is_screen_allowed()
		{
			if (in_array(self::wt_mgdp_get_current_page(), self::wt_mgdp_allowed_screens())) {
				return true;
			} else {
				return false;
			}
		}
		public static function wt_mgdp_get_current_page()
		{
			if (isset($_GET['page'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				return $_GET['page']; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.MissingUnslash,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			}
			return '';
		}

		/**
		 * 	Class-safe replacement for unserialize().
		 *
		 *	Parses the serialized string manually instead of calling PHP's
		 *	unserialize(), so NO class is ever instantiated — eliminating PHP
		 *	object-injection / gadget-chain risk when reading untrusted backup
		 *	data. Serialized objects (O:) are returned as plain associative
		 *	arrays and custom-serialized objects (C:) are refused. Works on
		 *	PHP 5.6+ (no allowed_classes dependency). Shared across WebToffee
		 *	plugins — keep the implementation in sync.
		 *
		 *	@param mixed $data Serialized string (or raw value).
		 *	@return mixed Decoded value (objects as arrays), or false on refusal/failure.
		 */
		public static function wt_unserialize_safe( $data ) {
			// Explicit empty-value check: `empty()` would coerce the string "0" to true
			// and discard valid zero values (e.g. stock quantity 0 exporting as blank).
			if ( null === $data || false === $data || '' === $data ) {
				return false;
			}

			if ( ! is_serialized( $data ) ) {
				if ( is_string( $data ) ) {
					$formated_data = json_decode( $data, true );
					if ( ! json_last_error() && is_array( $formated_data ) ) {
						return $formated_data;
					}
				}
				// If not a string or JSON decode failed, return data as-is.
				return $data;
			}

			$offset     = 0;
			$references = array();

			$unserialize_value = function ( &$offset ) use ( $data, &$unserialize_value, &$references ) {
				if ( ! isset( $data[ $offset ] ) ) {
					return false;
				}

				$type = $data[ $offset ];
				++$offset;

				switch ( $type ) {
					case 's': // String.
						if ( ! preg_match( '/:(\d+):"/', $data, $matches, 0, $offset ) ) {
							return false;
						}
						$length       = (int) $matches[1];
						$offset      += strlen( $matches[0] );
						$value        = substr( $data, $offset, $length );
						$offset      += $length + 2;
						$references[] = $value;
						return $value;

					case 'U': // Unicode string (like string).
						if ( ! preg_match( '/:(\d+):"/', $data, $matches, 0, $offset ) ) {
							return false;
						}
						$length       = (int) $matches[1];
						$offset      += strlen( $matches[0] );
						$value        = mb_substr( $data, $offset, $length, 'UTF-8' );
						$offset      += $length + 2;
						$references[] = $value;
						return $value;

					case 'i': // Integer.
						if ( ! preg_match( '/:(-?\d+);/', $data, $matches, 0, $offset ) ) {
							return false;
						}
						$offset      += strlen( $matches[0] );
						$value        = (int) $matches[1];
						$references[] = $value;
						return $value;

					case 'd': // Double.
						if ( ! preg_match( '/:(-?\d+(\.\d+)?);/', $data, $matches, 0, $offset ) ) {
							return false;
						}
						$offset      += strlen( $matches[0] );
						$value        = (float) $matches[1];
						$references[] = $value;
						return $value;

					case 'b': // Boolean.
						if ( ! preg_match( '/:(\d);/', $data, $matches, 0, $offset ) ) {
							return false;
						}
						$offset      += strlen( $matches[0] );
						$value        = (bool) $matches[1];
						$references[] = $value;
						return $value;

					case 'N': // NULL.
						++$offset;
						$references[] = null;
						return null;

					case 'a': // Array.
						if ( ! preg_match( '/:(\d+):{/', $data, $matches, 0, $offset ) ) {
							return false;
						}
						$num_elements = (int) $matches[1];
						$offset      += strlen( $matches[0] );
						$result       = array();
						$references[] = &$result;

						for ( $i = 0; $i < $num_elements; $i++ ) {
							$key            = $unserialize_value( $offset );
							$value          = $unserialize_value( $offset );

							// Only add items with valid array key types (string or integer).
							// Skip malformed items where key is array, null, bool, etc.
							if ( is_string( $key ) || is_int( $key ) ) {
								$result[ $key ] = $value;
							}
						}

						++$offset; // Skip '}'.
						return $result;

					case 'O': // Object (as array).
						if ( ! preg_match( '/:(\d+):"([^"]+)":(\d+):{/', $data, $matches, 0, $offset ) ) {
							return false;
						}
						$num_properties = (int) $matches[3];
						$offset        += strlen( $matches[0] );
						$result         = array();
						$references[]   = &$result;

						for ( $i = 0; $i < $num_properties; $i++ ) {
							$key            = $unserialize_value( $offset );
							$value          = $unserialize_value( $offset );

							// Only add items with valid array key types (string or integer).
							// Skip malformed items where key is array, null, bool, etc.
							if ( is_string( $key ) || is_int( $key ) ) {
								$result[ $key ] = $value;
							}
						}

						++$offset; // Skip '}'.
						return $result;

					case 'r': // Reference.
						if ( ! preg_match( '/:(\d+);/', $data, $matches, 0, $offset ) ) {
							return false;
						}
						$offset += strlen( $matches[0] );
						$ref_id  = (int) $matches[1] - 1;
						return isset( $references[ $ref_id ] ) ? $references[ $ref_id ] : null;

					case 'R': // Object reference (rare).
						if ( ! preg_match( '/:(\d+);/', $data, $matches, 0, $offset ) ) {
							return false;
						}
						$offset += strlen( $matches[0] );
						$ref_id  = (int) $matches[1] - 1;
						return isset( $references[ $ref_id ] ) ? $references[ $ref_id ] : null;

					case 'C': // Custom-serialized object => UNSAFE.
						// Skip entirely — executing unserialize() on custom class is unsafe.
						return false;

					default:
						return false;
				}
			};

			return $unserialize_value( $offset );
		}

		public static function generateRandomString()
		{
			// Generate a 6-digit prefix
			$prefix = strval(mt_rand(100000, 999999)); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand

			// Generate a 2-digit random number
			$digits = strval(mt_rand(0, 9)) . strval(mt_rand(0, 9)); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand

			// Generate a random lowercase character
			$char = chr(mt_rand(97, 122)); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand

			// Concatenate the prefix, 2-digit number, and character
			return $prefix . $digits . $char;
		}
	}
}
