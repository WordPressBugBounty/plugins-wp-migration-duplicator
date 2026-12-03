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
		 *	@param string $plugin_id unique plugin id. Note: This id is used as an identifier in filter name so please use characters allowed in filters 
		 *	@return boolean if user allowed or not
		 */
		public static function check_role_access($plugin_id)
		{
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
