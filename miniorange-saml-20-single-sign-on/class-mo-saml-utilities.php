<?php
/**
 * This file is part of miniOrange SAML plugin.
 *
 * The miniOrange SAML plugin is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * miniOrange SAML plugin is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with miniOrange SAML plugin.  If not, see <http://www.gnu.org/licenses/>.
 *
 * @package    miniorange-saml-20-single-sign-on
 * @author     miniOrange
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once MO_SAML_PLUGIN_DIR . 'mo-saml-xmlseclibs.php';
use RobRichards\XMLSecLibs\Mo_SAML_XML_Security_Key;
use RobRichards\XMLSecLibs\Mo_SAML_XML_Security_DSig;
use RobRichards\XMLSecLibs\Mo_SAML_XML_Sec_Enc;

/**
 * This class contains collections of various static functions used across the plugin.
 */
class Mo_SAML_Utilities {
	/**
	 * Option name prefix used to record consumed SAML Assertion IDs for replay protection.
	 */
	const USED_ASSERTION_PREFIX = 'mo_saml_used_assertion_';

	/**
	 * Time (in seconds) after its IssueInstant for which an Assertion ID is remembered.
	 * Assertions issued earlier than this are rejected, so a purged ID can never be replayed.
	 */
	const USED_ASSERTION_RETENTION = DAY_IN_SECONDS;

	/**
	 * Cron hook that purges expired replay protection records.
	 */
	const PURGE_USED_ASSERTIONS_HOOK = 'mo_saml_purge_used_assertions';

	/**
	 * Default maximum byte length of decoded SAML Response XML.
	 */
	const DEFAULT_MAX_SAML_RESPONSE_LENGTH = 524288;

	/**
	 * RelayState prefix sent to the IdP for an administrator's Test Configuration: "testValidate_<token>".
	 */
	const TEST_CONFIG_RELAY_STATE_PREFIX = 'testValidate_';

	/**
	 * Transient name prefix recording pending Test Configuration tokens.
	 */
	const TEST_CONFIG_TOKEN_PREFIX = 'mo_saml_test_token_';

	/**
	 * Lifetime (in seconds) of a pending Test Configuration token.
	 */
	const TEST_CONFIG_TOKEN_TTL = 1800;

	/**
	 * Whether the SAML Response being processed belongs to a Test Configuration started by an administrator.
	 *
	 * @var bool
	 */
	private static $is_test_config_flow = false;

	/**
	 * Creates a one-time Test Configuration RelayState ("testValidate_<token>") and records the token server-side.
	 * Must only be called for Test Configuration, after current_user_can( 'manage_options' ) has been verified.
	 * Regular SSO never calls this, so a regular login can never carry a valid test token.
	 *
	 * @return string RelayState to send to the IdP.
	 */
	public static function mo_saml_create_test_config_relay_state() {
		$token = bin2hex( random_bytes( 16 ) );
		set_transient( self::TEST_CONFIG_TOKEN_PREFIX . hash( 'sha256', $token ), 1, self::TEST_CONFIG_TOKEN_TTL );
		return self::TEST_CONFIG_RELAY_STATE_PREFIX . $token;
	}

	/**
	 * Whether a RelayState asks for the Test Configuration flow ("testValidate" or "testValidate_<token>").
	 * Such a value is never a regular SSO redirect target.
	 *
	 * @param string $relay_state RelayState received with the SAML Response.
	 * @return bool
	 */
	public static function mo_saml_is_test_config_relay_state( $relay_state ) {
		return is_string( $relay_state ) && 0 === strpos( $relay_state, 'testValidate' );
	}

	/**
	 * Validates and consumes a Test Configuration RelayState. The test flow is enabled only when the token matches
	 * one issued to an administrator from Test Configuration within the last 30 minutes; each token works once.
	 * RelayState is not signed, so a visitor sending "testValidate" (or a guessed token) never gets the test flow.
	 *
	 * @param string $relay_state RelayState received with the SAML Response.
	 * @return bool True when the response belongs to a pending Test Configuration.
	 */
	public static function mo_saml_consume_test_config_relay_state( $relay_state ) {
		self::$is_test_config_flow = false;
		if ( ! is_string( $relay_state ) || ! preg_match( '/^' . self::TEST_CONFIG_RELAY_STATE_PREFIX . '([a-f0-9]{32})$/', $relay_state, $matches ) ) {
			return false;
		}
		$transient_name = self::TEST_CONFIG_TOKEN_PREFIX . hash( 'sha256', $matches[1] );
		if ( false === get_transient( $transient_name ) ) {
			return false;
		}
		delete_transient( $transient_name );
		self::$is_test_config_flow = true;
		return true;
	}

	/**
	 * Whether the SAML Response being processed belongs to an administrator's Test Configuration.
	 *
	 * @return bool
	 */
	public static function mo_saml_is_test_config_flow() {
		return self::$is_test_config_flow;
	}

	/**
	 * Unserializes a value stored by the plugin without ever instantiating objects.
	 * get_option() already unserializes once; this is only for values the plugin itself stored pre-serialized.
	 *
	 * @param mixed $value Value returned by get_option().
	 * @return mixed
	 */
	public static function mo_saml_safe_unserialize( $value ) {
		if ( ! is_string( $value ) || ! is_serialized( $value ) ) {
			return $value;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- allowed_classes=false prevents PHP object injection.
		$unserialized = @unserialize( trim( $value ), array( 'allowed_classes' => false ) ); // @codingStandardsIgnoreLine.
		return false === $unserialized && 'b:0;' !== trim( $value ) ? $value : $unserialized;
	}

	/**
	 * Generates Random ID of 21 characters.
	 *
	 * @return string
	 */
	public static function mo_saml_generate_id() {
		return '_' . self::mo_saml_string_to_hex( self::mo_saml_generate_random_bytes( 21 ) );
	}

	/**
	 * Coverts String to Hex.
	 *
	 * @param  string $bytes Contains bytes.
	 * @return string
	 */
	public static function mo_saml_string_to_hex( $bytes ) {
		$ret    = '';
		$length = strlen( $bytes );
		for ( $i = 0; $i < $length; $i++ ) {
			$ret .= sprintf( '%02x', ord( $bytes[ $i ] ) );
		}
		return $ret;
	}

	/**
	 * Generates Random Bytes.
	 *
	 * @param   int $length Length of characters generating Random Bytes.
	 * @return string
	 */
	public static function mo_saml_generate_random_bytes( $length ) {
		self::mo_saml_check_required_extensions_installed();
		return openssl_random_pseudo_bytes( $length );
	}

	/**
	 * Create SAML Request.
	 *
	 * @param  string $acs_url Endpoint on the SP where the IDP will redirect to with its authentication response.
	 * @param  string $issuer An Entity ID which uniquely identities the SP.
	 * @param  bool   $force_authn It will prompt users to enter their credentials on every login request.
	 * @return string
	 */
	public static function mo_saml_create_authn_request( $acs_url, $issuer, $force_authn = 'false' ) {
		$saml_nameid_format = 'urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified';
		$request_xml_str    = '<?xml version="1.0" encoding="UTF-8"?>' .
						'<samlp:AuthnRequest xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" ID="' . self::mo_saml_generate_id() .
						'" Version="2.0" IssueInstant="' . self::mo_saml_generate_time_stamp() . '"';
		if ( 'true' === $force_authn ) {
			$request_xml_str .= ' ForceAuthn="true"';
		}
		$request_xml_str .= ' ProtocolBinding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST" AssertionConsumerServiceURL="' . $acs_url .
						'" ><saml:Issuer xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion">' . $issuer .
			'</saml:Issuer><samlp:NameIDPolicy AllowCreate="true" Format="' . $saml_nameid_format . '"/></samlp:AuthnRequest>';

		$deflated_str = gzdeflate( $request_xml_str );
		//phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Require to encode the SAML Request.
		$base64_encoded_str = base64_encode( $deflated_str );
		//phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- Require when encoding string to be used in query part of URL.
		$url_encoded = urlencode( $base64_encoded_str );
		update_option( Mo_Saml_Options_Test_Configuration::SAML_REQUEST, $base64_encoded_str );

		return $url_encoded;
	}
	/**
	 * Generates time stamp.
	 *
	 * @param  mixed $instant Store current time.
	 * @return Date.
	 */
	public static function mo_saml_generate_time_stamp( $instant = null ) {
		if ( null === $instant ) {
			$instant = time();
		}
		return gmdate( 'Y-m-d\TH:i:s\Z', $instant );
	}

	/**
	 * Querying the SAML Response.
	 *
	 * @param  DOMNode $node Instance of DOMNode.
	 * @param  string  $query Contains value to be checked in the SAML Response e.g. Issuer.
	 * @return array
	 */
	public static function mo_saml_xp_query( DOMNode $node, $query ) {
		static $xp_cache = null;

		if ( $node instanceof DOMDocument ) {
			$doc = $node;
		} else {
			//phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Can not convert into Snakecase, since it is a part of DOMNode class.
			$doc = $node->ownerDocument;
		}

		if ( null === $xp_cache || ! $xp_cache->document->isSameNode( $doc ) ) {
			$xp_cache = new DOMXPath( $doc );
			$xp_cache->registerNamespace( 'soap-env', 'http://schemas.xmlsoap.org/soap/envelope/' );
			$xp_cache->registerNamespace( 'saml_protocol', 'urn:oasis:names:tc:SAML:2.0:protocol' );
			$xp_cache->registerNamespace( 'saml_assertion', 'urn:oasis:names:tc:SAML:2.0:assertion' );
			$xp_cache->registerNamespace( 'saml_metadata', 'urn:oasis:names:tc:SAML:2.0:metadata' );
			$xp_cache->registerNamespace( 'ds', 'http://www.w3.org/2000/09/xmldsig#' );
			$xp_cache->registerNamespace( 'xenc', 'http://www.w3.org/2001/04/xmlenc#' );
		}

		$results = $xp_cache->query( $query, $node );
		$ret     = array();
		for ( $i = 0; $i < $results->length; $i++ ) {
			$ret[ $i ] = $results->item( $i );
		}

		return $ret;
	}
	/**
	 * Parse the NameID.
	 *
	 * @param  DOMElement $xml Contains an Xml value.
	 * @return string
	 */
	public static function mo_saml_parse_name_id( DOMElement $xml ) {
		//phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Can not convert into Snakecase, since it is a part of DOMElement class.
		$ret = array( 'Value' => trim( $xml->textContent ) );

		foreach ( array( 'NameQualifier', 'SPNameQualifier', 'Format' ) as $attr ) {
			if ( $xml->hasAttribute( $attr ) ) {
				$ret[ $attr ] = $xml->getAttribute( $attr );
			}
		}

		return $ret;
	}

	/**
	 * Get the list of required PHP extensions that are currently disabled.
	 *
	 * This function checks a predefined list of required PHP extensions and returns
	 * an array of extensions that are not currently installed or enabled on the server.
	 *
	 * @return array List of disabled PHP extensions.
	 */
	public static function mo_saml_get_disabled_extensions() {
		$required_php_extensions = Mo_Saml_Required_PHP_Extensions::PHP_EXTENSIONS;
		$disable_extensions      = array();

		foreach ( $required_php_extensions as $key => $value ) {
			if ( ! self::mo_saml_required_extensions_installed( $key ) ) {
				array_push( $disable_extensions, $value );
			}
		}

		return $disable_extensions;
	}

	/**
	 * Function to check extenstion installed or not.
	 *
	 * @param string $extension_name The name of the PHP extension to check for.
	 *
	 * @return boolean
	 */
	public static function mo_saml_required_extensions_installed( $extension_name ) {
		return in_array( $extension_name, get_loaded_extensions(), true ) ? true : false;
	}

	/**
	 * Check if the required extensions are installed and handle errors appropriately.
	 *
	 * @param string $option To check whether the request is from test configuration or sso flow.
	 */
	public static function mo_saml_check_required_extensions_installed( $option = '' ) {
		self::mo_saml_display_extension_error( 'dom', 'WPSAMLERR015', $option );
		self::mo_saml_display_extension_error( 'openssl', 'WPSAMLERR020', $option );
		self::mo_saml_display_extension_error( 'curl', 'WPSAMLERR032', $option );
	}

	/**
	 * Check if a specific extension is installed and displays errors as per their invocation context(test configuration or sso flow).
	 *
	 * @param string $extension The extension to check.
	 * @param string $error_code_key The error code key to retrieve the error code.
	 * @param string $option To check whether the request is from test configuration or sso flow.
	 */
	private static function mo_saml_display_extension_error( $extension, $error_code_key, $option ) {
		if ( ! self::mo_saml_required_extensions_installed( $extension ) ) {
			$error_code = Mo_Saml_Options_Enum_Error_Codes::$error_codes[ $error_code_key ];
			if ( 'testConfig' === $option ) {
				mo_saml_display_test_config_error_page( $error_code );
				exit;
			}
			mo_saml_display_end_user_error_message_with_code( $error_code );
		}
	}

	/**
	 * Function to display the UI of the not installed extensions in plugin.
	 *
	 * @return void
	 */
	public static function mo_saml_extension_disabled_modal() {

		$valid_pages = Mo_Saml_Plugin_Pages::PLUGIN_PAGES;

        //phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Ignore the nonce verification.
		if ( ! empty( $_GET['page'] ) && ( in_array( $_GET['page'], $valid_pages, true ) ) ) {

			$disable_extensions = self::mo_saml_get_disabled_extensions();

			if ( ! empty( $disable_extensions ) ) {
				echo '
                <div class="mo_saml_activate_modal">
                    <div class="mo_saml_model_container">
                        <div class="mo_saml_modal_content">
                            <div class="mo_saml_modal_content_header">
                                <img src="' . esc_attr( plugin_dir_url( __FILE__ ) ) . 'images/miniorange_logo.webp" width="57px" height="56px">
                                <span class="mo_saml_modal_content_header-title">miniOrange SSO using SAML 2.0</span></br>
                            </div>
                            <div class="mo_saml_modal_content_extenstions"></br><span class="mo_saml_modal_content_extenstions-warning"><span class="mo_saml_modal_content_extenstions-warning2">' . esc_html__( 'Warning: Plugin disabled because required PHP extensions are missing.', 'miniorange-saml-20-single-sign-on' ) . '<br><br></span><span> ' . esc_html__( 'Please enable the following PHP extensions:', 'miniorange-saml-20-single-sign-on' ) . '</span><br>';
									echo '<ol>';
				foreach ( $disable_extensions as $item ) {
					echo '<li>' . esc_attr( $item ) . '</li>';
				}
									echo '</ol></span><br>
                                    <span>' . esc_html__( 'Please refresh the page after enabling the above extensions.', 'miniorange-saml-20-single-sign-on' ) . '</span>
                            </div>';
							echo '<hr><p class="mo_saml_support_info">' . esc_html__( 'For any further issues, please send an email to', 'miniorange-saml-20-single-sign-on' ) . ' <a href="mailto: samlsupport@xecurify.com"><i>samlsupport@xecurify.com</i></a></p>
                        </div>
                    </div>
                </div>';
				exit();
			}
		}
	}

	/**
	 * Converts Date to Timestamp.
	 *
	 * @param  mixed $time Contains time value.
	 * @throws Mo_SAML_Invalid_Assertion_Exception For invalid SAML2 timestamp.
	 * @return string
	 */
	public static function mo_saml_xs_date_time_to_timestamp( $time ) {
		$matches = array();

		// We use a very strict regex to parse the timestamp.
		$regex = '/^(\\d\\d\\d\\d)-(\\d\\d)-(\\d\\d)T(\\d\\d):(\\d\\d):(\\d\\d)(?:\\.\\d+)?Z$/D';
		if ( preg_match( $regex, $time, $matches ) === 0 ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Invalid SAML2 timestamp passed to xsDateTimeToTimestamp', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'Invalid SAML2 timestamp passed to xsDateTimeToTimestamp: ' . esc_html( $time ) );
		}

		// Extract the different components of the time from the  matches in the regex.
		// intval will ignore leading zeroes in the string.
		$year   = intval( $matches[1] );
		$month  = intval( $matches[2] );
		$day    = intval( $matches[3] );
		$hour   = intval( $matches[4] );
		$minute = intval( $matches[5] );
		$second = intval( $matches[6] );

		// We use gmmktime because the timestamp will always be given
		// in UTC.
		$ts = gmmktime( $hour, $minute, $second, $month, $day, $year );

		return $ts;
	}
	/**
	 * Extract strings from Assertion.
	 *
	 * @param  DOMElement $dom_parent Instance of DOMElement.
	 * @param  string     $namespace_url Contains namespace value.
	 * @param  string     $local_name Contains AuthenticatingAuthority or Audience Value.
	 * @return array
	 */
	public static function mo_saml_extract_strings( DOMElement $dom_parent, $namespace_url, $local_name ) {
		$ret = array();
		//phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Can not convert into Snakecase, since it is a part of DOMElement class.	
		for ( $node = $dom_parent->firstChild; null !== $node; $node = $node->nextSibling ) {
			//phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Can not convert into Snakecase, since it is a part of DOMElement class.
			if ( $node->namespaceURI !== $namespace_url || $node->localName !== $local_name ) {
				continue;
			}
			//phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Can not convert into Snakecase, since it is a part of DOMElement class.
			$ret[] = trim( $node->textContent );
		}

		return $ret;
	}
	/**
	 * Locate a signature on a SAML element and record its certificates.
	 * Does not canonicalize. Cryptographic checks run in mo_saml_validate_signature().
	 *
	 * @param  DOMElement $root Instance of DOMElement.
	 * @throws Mo_SAML_Invalid_Assertion_Exception For more than one signature element in root.
	 * @return array|bool
	 */
	public static function mo_saml_validate_element( DOMElement $root ) {
		/* Create an XML security object. */
		$obj_xml_sec_dsig = new Mo_SAML_XML_Security_DSig();

		/* Both SAML messages and SAML assertions use the 'ID' attribute. */
		$obj_xml_sec_dsig->id_keys[] = 'ID';

		/* Locate the XMLDSig Signature element to be used. */
		$signature_element = self::mo_saml_xp_query( $root, './ds:Signature' );

		$signature_length = count( $signature_element );

		if ( 0 === $signature_length ) {
			/* We don't have a signature element to validate. */
			return false;
		} elseif ( $signature_length > 1 ) {
			Mo_SAML_Logger::mo_saml_add_log( 'XMLSec: more than one signature element in root', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'XMLSec: more than one signature element in root.' );
		}

		$signature_element          = $signature_element[0];
		$obj_xml_sec_dsig->sig_node = $signature_element;
		$obj_xml_sec_dsig->signed_root = $root;

		$certificates = array();
		foreach ( self::mo_saml_xp_query( $signature_element, './ds:KeyInfo/ds:X509Data/ds:X509Certificate' ) as $cert_node ) {
			//phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Can not convert into Snakecase, since it is a part of DOMElement class.
			$cert_data      = trim( $cert_node->textContent );
			$cert_data      = str_replace( array( "\r", "\n", "\t", ' ' ), '', $cert_data );
			$certificates[] = $cert_data;
		}

		return array(
			'Signature'    => $obj_xml_sec_dsig,
			'Certificates' => $certificates,
		);
	}

	/**
	 * Structure-checks a signature recorded at parse time (no canonicalization).
	 *
	 * @param array $signature_data Parse-time signature bundle from mo_saml_validate_element().
	 * @throws Mo_SAML_Invalid_Assertion_Exception When the signature structure is not allowed.
	 * @return void
	 */
	public static function mo_saml_validate_parsed_signature_structure( array $signature_data ) {
		$dsig     = $signature_data['Signature'];
		$sig_node = $dsig->sig_node;
		if ( ! $sig_node instanceof DOMElement ) {
			self::mo_saml_reject_signature_structure( 'Signature node' );
		}
		//phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- parentNode is a DOM property.
		$root = $sig_node->parentNode;
		if ( ! $root instanceof DOMElement ) {
			self::mo_saml_reject_signature_structure( 'signed root' );
		}
		self::mo_saml_validate_signature_structure( $root, $sig_node );
	}

	/**
	 * Rejects a SignedInfo with a disallowed canonicalization method or transform.
	 * Runs before any canonicalization.
	 *
	 * @param DOMElement $root              Element the signature must cover.
	 * @param DOMElement $signature_element ds:Signature element.
	 * @throws Mo_SAML_Invalid_Assertion_Exception When the signature structure is not allowed.
	 * @return void
	 */
	public static function mo_saml_validate_signature_structure( DOMElement $root, DOMElement $signature_element ) {
		$c14n = self::mo_saml_xp_query( $signature_element, './ds:SignedInfo/ds:CanonicalizationMethod' );
		if ( 1 !== count( $c14n ) || ! in_array( $c14n[0]->getAttribute( 'Algorithm' ), Mo_Saml_Signature_Constants::ALLOWED_SIGNATURE_CANONICALIZATION_METHODS, true ) ) {
			self::mo_saml_reject_signature_structure( 'canonicalization method' );
		}

		$reference = self::mo_saml_xp_query( $signature_element, './ds:SignedInfo/ds:Reference' );
		if ( 1 !== count( $reference ) ) {
			self::mo_saml_reject_signature_structure( 'Reference count' );
		}
		$signed_id = $root->getAttribute( 'ID' );
		$uri       = $reference[0]->getAttribute( 'URI' );
		if ( '' !== $uri && '#' . $signed_id !== $uri ) {
			self::mo_saml_reject_signature_structure( 'Reference URI' );
		}

		foreach ( self::mo_saml_xp_query( $signature_element, './ds:SignedInfo/ds:Reference/ds:Transforms/ds:Transform' ) as $transform ) {
			if ( ! in_array( $transform->getAttribute( 'Algorithm' ), Mo_Saml_Signature_Constants::ALLOWED_SIGNATURE_TRANSFORMS, true ) ) {
				self::mo_saml_reject_signature_structure( 'transform' );
			}
		}
	}

	/**
	 * Rejects an oversized posted SAMLResponse before base64 decode.
	 *
	 * @param string $posted_saml_response   Raw POST field value (base64 text).
	 * @param int    $max_encoded_bytes      Maximum allowed base64 POST size in bytes.
	 * @param string $relay_state            RelayState from the SAML POST.
	 * @throws Mo_SAML_Saml_Response_Limit_Exceeded_Exception When the payload is too large.
	 * @return void
	 */
	public static function mo_saml_reject_oversize_saml_response_post( $posted_saml_response, $max_encoded_bytes, $relay_state = '' ) {
		if ( strlen( $posted_saml_response ) > $max_encoded_bytes ) {
			Mo_SAML_Logger::mo_saml_add_log( 'SAML Response rejected: POST payload exceeds ' . $max_encoded_bytes . ' bytes.', Mo_SAML_Logger::ERROR );
			self::mo_saml_throw_saml_response_limit_exceeded( $relay_state );
		}
	}

	/**
	 * Rejects decoded SAML XML that exceeds the maximum allowed size.
	 *
	 * @param string $decoded_saml_response Decoded XML bytes.
	 * @param int    $max_decoded_bytes     Maximum allowed decoded XML size in bytes.
	 * @param string $relay_state           RelayState from the SAML POST.
	 * @throws Mo_SAML_Saml_Response_Limit_Exceeded_Exception When the payload is too large.
	 * @return void
	 */
	public static function mo_saml_reject_oversize_decoded_saml_response( $decoded_saml_response, $max_decoded_bytes, $relay_state = '' ) {
		if ( strlen( $decoded_saml_response ) > $max_decoded_bytes ) {
			Mo_SAML_Logger::mo_saml_add_log( 'SAML Response rejected: decoded XML exceeds ' . $max_decoded_bytes . ' bytes.', Mo_SAML_Logger::ERROR );
			self::mo_saml_throw_saml_response_limit_exceeded( $relay_state );
		}
	}

	/**
	 * Shows WPSAMLERR040 for test configuration or throws for the SSO login flow.
	 *
	 * @param string $relay_state RelayState from the SAML POST.
	 * @throws Mo_SAML_Saml_Response_Limit_Exceeded_Exception When not in test configuration.
	 * @return void
	 */
	private static function mo_saml_throw_saml_response_limit_exceeded( $relay_state ) {
		if ( 'testValidate' === $relay_state && self::mo_saml_is_test_config_flow() ) {
			mo_saml_display_test_config_error_page( Mo_Saml_Options_Enum_Error_Codes::$error_codes['WPSAMLERR040'] );
			exit;
		}
		throw new Mo_SAML_Saml_Response_Limit_Exceeded_Exception( 'SAML Response exceeds maximum allowed size.' );
	}

	/**
	 * Logs a signature-structure rejection and throws the invalid-assertion error.
	 *
	 * @param string $reason Short rejection reason.
	 * @throws Mo_SAML_Invalid_Assertion_Exception Always.
	 * @return void
	 */
	private static function mo_saml_reject_signature_structure( $reason ) {
		Mo_SAML_Logger::mo_saml_add_log( '[SAML Signature] Rejected ' . $reason, Mo_SAML_Logger::DEBUG );
		throw new Mo_SAML_Invalid_Assertion_Exception( 'Invalid SAML Assertion' );
	}

	/**
	 * Validates the signature in saml response.
	 *
	 * @param  array                    $info Contains the signature Data.
	 * @param  Mo_SAML_XML_Security_Key $key Used to verify the signature.
	 * @throws Mo_SAML_Invalid_Assertion_Exception For missing SignatureMethod element.
	 * @return void
	 */
	public static function mo_saml_validate_signature( array $info, Mo_SAML_XML_Security_Key $key ) {
		$obj_xml_sec_dsig = $info['Signature'];
		$sig_node         = $obj_xml_sec_dsig->sig_node;
		$root             = $obj_xml_sec_dsig->signed_root;
		if ( ! $root instanceof DOMElement ) {
			//phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- parentNode is a DOM property.
			$root = $sig_node->parentNode;
			if ( $root instanceof DOMElement ) {
				$obj_xml_sec_dsig->signed_root = $root;
			}
		}
		if ( ! $root instanceof DOMElement ) {
			self::mo_saml_reject_signature_structure( 'signed root' );
		}

		self::mo_saml_validate_signature_structure( $root, $sig_node );
		$obj_xml_sec_dsig->canonicalize_signed_info();

		$sig_method = self::mo_saml_xp_query( $obj_xml_sec_dsig->sig_node, './ds:SignedInfo/ds:SignatureMethod' );
		if ( empty( $sig_method ) ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Missing SignatureMethod element', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'Missing SignatureMethod element' );
		}
		$sig_method = $sig_method[0];
		if ( ! $sig_method->hasAttribute( 'Algorithm' ) ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Missing Algorithm-attribute on SignatureMethod element', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'Missing Algorithm-attribute on SignatureMethod element.' );
		}
		$algo = $sig_method->getAttribute( 'Algorithm' );

		if ( ! in_array( $algo, self::mo_saml_get_allowed_signature_algorithms(), true ) ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Unsupported SignatureMethod algorithm: ' . $algo, Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'Unsupported SignatureMethod algorithm.' );
		}

		if ( Mo_SAML_XML_Security_Key::RSA_SHA1 === $key->type && $algo !== $key->type ) {
			$key = self::mo_saml_cast_key( $key, $algo );
		}

		/*
		 * Defence in depth: reject any mismatch between the SignatureMethod
		 * algorithm family and the actual certificate key type BEFORE invoking
		 * OpenSSL. An RSA-labelled method (e.g. RSA-SHA256) used against an EC or
		 * DSA certificate would otherwise reach openssl_verify() and depend on it
		 * returning a processing error (-1) to be rejected.
		 */
		self::mo_saml_assert_key_matches_algorithm( $key, $algo );

		/*
		 * Check the signature.
		 *
		 * verify() returns the raw openssl_verify() result: 1 on success, 0 on a
		 * failed signature, and -1 on a processing error. Because -1 casts to true
		 * in a boolean context, the check MUST be strictly against 1 so that both
		 * failures (0) and processing errors (-1) are rejected.
		 */
		if ( 1 !== $obj_xml_sec_dsig->verify( $key ) ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Unable to validate Signature', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'Unable to validate Signature' );
		}

		if ( ! $obj_xml_sec_dsig->validate_reference() ) {
			Mo_SAML_Logger::mo_saml_add_log( 'XMLSec: digest validation failed', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'XMLSec: digest validation failed.' );
		}

		$root_signed = false;
		foreach ( $obj_xml_sec_dsig->get_validated_nodes() as $signed_node ) {
			if ( $signed_node->isSameNode( $root ) ) {
				$root_signed = true;
				break;
			//phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- parentNode and ownerDocument are DOM properties.
			} elseif ( $root->parentNode instanceof DOMDocument && $signed_node->isSameNode( $root->ownerDocument ) ) {
				$root_signed = true;
				break;
			}
		}
		if ( ! $root_signed ) {
			self::mo_saml_reject_signature_structure( 'root element is not signed' );
		}
	}

	/**
	 * Asserts that the verification key's actual type matches the SignatureMethod algorithm family.
	 *
	 * RSA-family algorithms require an RSA key; DSA-SHA1 requires a DSA key. Any other
	 * combination (for example an RSA-labelled method against an EC or DSA certificate)
	 * is rejected here, before OpenSSL is invoked, so signature validation never has to
	 * rely on openssl_verify() returning a processing error (-1).
	 *
	 * @param  Mo_SAML_XML_Security_Key $key  The verification key.
	 * @param  string                   $algo The SignatureMethod algorithm URI.
	 * @throws Mo_SAML_Invalid_Assertion_Exception When the algorithm is unsupported, the key type
	 *                                             cannot be determined, or the types do not match.
	 * @return void
	 */
	private static function mo_saml_assert_key_matches_algorithm( Mo_SAML_XML_Security_Key $key, $algo ) {
		$expected_key_types = array(
			Mo_SAML_XML_Security_Key::RSA_SHA1   => OPENSSL_KEYTYPE_RSA,
			Mo_SAML_XML_Security_Key::RSA_SHA256 => OPENSSL_KEYTYPE_RSA,
			Mo_SAML_XML_Security_Key::RSA_SHA384 => OPENSSL_KEYTYPE_RSA,
			Mo_SAML_XML_Security_Key::RSA_SHA512 => OPENSSL_KEYTYPE_RSA,
			Mo_SAML_XML_Security_Key::DSA_SHA1   => OPENSSL_KEYTYPE_DSA,
		);

		if ( ! isset( $expected_key_types[ $algo ] ) ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Unsupported SignatureMethod algorithm: ' . $algo, Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'Unsupported SignatureMethod algorithm.' );
		}

		$key_details = openssl_pkey_get_details( $key->key );
		if ( false === $key_details || ! isset( $key_details['type'] ) ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Unable to determine verification key type', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'Unable to determine verification key type.' );
		}

		if ( $expected_key_types[ $algo ] !== $key_details['type'] ) {
			Mo_SAML_Logger::mo_saml_add_log( 'SignatureMethod algorithm does not match the certificate key type.', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'SignatureMethod algorithm does not match the certificate key type.' );
		}
	}

	/**
	 * Returns the signature algorithms an SP may accept on inbound SAML messages.
	 *
	 * Only asymmetric (RSA) algorithms are allowed. Symmetric algorithms such as
	 * HMAC-SHA1 must never be accepted: the verification key is the IdP's public
	 * certificate, and treating it as an HMAC secret would let anyone forge signatures.
	 *
	 * @return string[]
	 */
	public static function mo_saml_get_allowed_signature_algorithms() {
		return array(
			Mo_SAML_XML_Security_Key::DSA_SHA1,
			Mo_SAML_XML_Security_Key::RSA_SHA1,
			Mo_SAML_XML_Security_Key::RSA_SHA256,
			Mo_SAML_XML_Security_Key::RSA_SHA384,
			Mo_SAML_XML_Security_Key::RSA_SHA512,
		);
	}

	/**
	 * Return new Key with required algorithm and type, if needed.
	 *
	 * @param  Mo_SAML_XML_Security_Key $key Instance of MoXMLSecurityKey.
	 * @param  string                   $algorithm Contains Algorithm.
	 * @param  string                   $type Algorithm type.
	 * @throws Mo_SAML_Invalid_Assertion_Exception For disallowed algorithm or missing key in public key details.
	 * @return Object
	 */
	public static function mo_saml_cast_key( Mo_SAML_XML_Security_Key $key, $algorithm, $type = 'public' ) {
		// do nothing if algorithm is already the type of the key.
		if ( $key->type === $algorithm ) {
			return $key;
		}

		if ( ! in_array( $algorithm, self::mo_saml_get_allowed_signature_algorithms(), true ) ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Refusing to cast verification key to disallowed algorithm: ' . $algorithm, Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'Unsupported SignatureMethod algorithm.' );
		}

		$key_info = openssl_pkey_get_details( $key->key );
		if ( false === $key_info ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Unable to get key details from XMLSecurityKey', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'Unable to get key details from XMLSecurityKey.' );
		}
		if ( ! isset( $key_info['key'] ) ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Missing key in public key details', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'Missing key in public key details.' );
		}

		$new_key = new Mo_SAML_XML_Security_Key( $algorithm, array( 'type' => $type ) );
		$new_key->mo_saml_load_key( $key_info['key'] );

		return $new_key;
	}

	/**
	 * Checks if the SAML Assertion is valid or not.
	 *
	 * @param  Mo_SAML_Assertion $assertion Contains SAML Assertion.
	 * @param  string            $not_before It specifies the earliest time instant at which the assertion is valid.
	 * @throws Mo_SAML_SP_Clock_Behind_Of_IDP_Clock_Exception For SP clock is behind the IDP clock.
	 * @throws Mo_SAML_SP_Clock_Ahead_Of_IDP_Clock_Exception For SP clock is ahead of the IDP clock.
	 * @return void
	 */
	public static function mo_saml_verify_time_window( $assertion, $not_before ) {
		if ( null !== $not_before && $not_before > time() + 60 ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Received an assertion that is valid in the future. Check clock synchronization on IdP and SP.', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_SP_Clock_Behind_Of_IDP_Clock_Exception( 'SP clock is behind the IDP clock.' );
		}

		$not_on_or_after = $assertion->mo_saml_get_not_on_or_after();
		if ( null !== $not_on_or_after && $not_on_or_after <= time() - 60 ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Received an assertion that has expired. Check clock synchronization on IdP and SP.', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_SP_Clock_Ahead_Of_IDP_Clock_Exception( 'SP clock is ahead of the IDP clock.' );
		}

		$session_not_on_or_after = $assertion->mo_saml_get_session_not_on_or_after();
		if ( null !== $session_not_on_or_after && $session_not_on_or_after <= time() - 60 ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Received an assertion with a session that has expired. Check clock synchronization on IdP and SP.', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_SP_Clock_Ahead_Of_IDP_Clock_Exception( 'SP clock is ahead of the IDP clock.' );
		}
	}
	/**
	 * Process the SAML Response.
	 *
	 * @param  string           $current_url              URL or Endpoint on the SP where the IDP will redirect to with its authentication response.
	 * @param  string           $cert_fingerprint         Conatains Certificate from the plugin.
	 * @param  array            $signature_data           Signature data from mo_saml_validate_element().
	 * @param  Mo_SAML_Response $response                 Contains SAML Response.
	 * @param  string           $cert_number              Holds Cert. Number.
	 * @param  string           $relay_state              an url where users will be redirected after successful authentication.
	 * @throws Mo_SAML_Invalid_Assertion_Exception For destination in response doesn't match the current URL.
	 * @return string
	 */
	public static function mo_saml_process_response( $current_url, $cert_fingerprint, $signature_data, Mo_SAML_Response $response, $cert_number, $relay_state ) {
		$assertion = current( $response->mo_saml_get_assertions() );

		$not_before              = $assertion->mo_saml_get_not_before();
		$assertion_time_validity = get_option( 'mo_saml_assertion_time_validity' );

		if ( isset( $assertion_time_validity ) && 'checked' === $assertion_time_validity ) {
			self::mo_saml_verify_time_window( $assertion, $not_before );
		}

		/* Validate Response-element destination. */
		$msg_destination = $response->mo_saml_get_destination();
		if ( null !== $msg_destination ) {
			if ( strpos( $msg_destination, '?' ) ) {
				$msg_destination = substr( $msg_destination, 0, strpos( $msg_destination, '?' ) );
			}
			if ( substr( $msg_destination, -1 ) === '/' ) {
				$msg_destination = substr( $msg_destination, 0, -1 );
			}
		}
		if ( substr( $current_url, -1 ) === '/' ) {
			$current_url = substr( $current_url, 0, -1 );
		}

		if ( null !== $msg_destination && $msg_destination !== $current_url ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Destination in response doesn\'t match the current URL. Destination is "' . esc_url( $msg_destination ) . '", current URL is "' . esc_url( $current_url ) . '".', Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_Assertion_Exception( 'Destination in response doesn\'t match the current URL. Destination is "' . esc_url( $msg_destination ) . '", current URL is "' . esc_url( $current_url ) . '".' );
		}

		$response_signed = self::mo_saml_check_sign( $cert_fingerprint, $signature_data, $cert_number, $relay_state );

		/* Returning boolean $response_signed */
		return $response_signed;
	}
	/**
	 * Checks if SAML Response is signed.
	 *
	 * @param  array $cert_fingerprint certificates in the SAML Response.
	 * @param  array $signature_data Signature Node in SAML Response.
	 * @param  int   $cert_number Holds Cert. Number.
	 * @param  mixed $relay_state an url where users will be redirected after successful authentication.
	 * @throws Mo_SAML_Invalid_Assertion_Exception Throws unable to validate signature error.
	 * @return bool
	 */
	public static function mo_saml_check_sign( $cert_fingerprint, $signature_data, $cert_number, $relay_state ) {
		$certificates = $signature_data['Certificates'];

		if ( count( $certificates ) === 0 ) {

			$stored_certs = self::mo_saml_get_configured_idp_certificates();
			$pem_cert     = $stored_certs[ $cert_number ];
		} else {
			$fp_array   = array();
			$fp_array[] = $cert_fingerprint;
			$pem_cert   = self::mo_saml_find_certificate( $fp_array, $certificates, $relay_state );
			if ( false === $pem_cert ) {
				return false;
			}
		}

		$last_exception = null;

		$key = new Mo_SAML_XML_Security_Key( Mo_SAML_XML_Security_Key::RSA_SHA1, array( 'type' => 'public' ) );
		try {
			$key->mo_saml_load_key( $pem_cert );

			/*
			 * Make sure that we have a valid signature
			 */
			self::mo_saml_validate_signature( $signature_data, $key );
			return true;
		} catch ( Exception $e ) {
			$last_exception = $e;
		}

		/* We were unable to validate the signature with any of our keys. */
		if ( null !== $last_exception ) {
			throw $last_exception;
		} else {
			return false;
		}
	}


	/**
	 * Validates Issuer and audience URI.
	 *
	 * @param  Mo_SAML_Response $saml_response Contains SAML Response.
	 * @param  string           $sp_entity_id Uniquely identitify the SP.
	 * @param  string           $issuer_to_validate_against SP Issuer Value.
	 * @param  string           $relay_state an url where users will be redirected after successful authentication.
	 * @throws Mo_SAML_Invalid_Audience_URI_Exception For invalid audience URI.
	 * @throws Mo_SAML_Invalid_Entity_ID_Exception For invalid issuer.
	 * @return bool True when the issuer and audience are valid. False only for an issuer mismatch during Test
	 *              Configuration (testValidate); the caller must verify the signature before acting on it. This
	 *              method runs before signature verification and therefore never writes to the database.
	 */
	public static function mo_saml_validate_issuer_and_audience( $saml_response, $sp_entity_id, $issuer_to_validate_against, $relay_state ) {
		$issuer    = current( $saml_response->mo_saml_get_assertions() )->mo_saml_get_issuer();
		$assertion = current( $saml_response->mo_saml_get_assertions() );
		$audiences = $assertion->mo_saml_get_valid_audiences();
		if ( strcmp( (string) $issuer_to_validate_against, (string) $issuer ) === 0 ) {
			if ( empty( $audiences ) || in_array( $sp_entity_id, $audiences, true ) ) {
				return true;
			} else {
				// The audiences are unauthenticated at this point, so they are sanitized before being written to the log.
				Mo_SAML_Logger::mo_saml_add_log(
					Mo_Saml_Error_Log::mo_saml_write_message(
						'UTILITIES_INVALID_AUDIENCE_URI',
						array(
							'spEntityId' => sanitize_text_field( (string) $sp_entity_id ),
							'audiences'  => array_map( 'sanitize_text_field', array_map( 'strval', (array) $audiences ) ),
						)
					),
					Mo_SAML_Logger::ERROR
				);
				$error_code = Mo_Saml_Options_Enum_Error_Codes::$error_codes['WPSAMLERR009'];
				if ( 'testValidate' === $relay_state ) {
					mo_saml_display_test_config_error_page( $error_code );
					exit;
				}
				throw new Mo_SAML_Invalid_Audience_URI_Exception( 'Invalid Audience URI.' );
			}
		} else {
			// The received issuer is unauthenticated at this point, so it is sanitized before being written to the log.
			Mo_SAML_Logger::mo_saml_add_log(
				Mo_Saml_Error_Log::mo_saml_write_message(
					'UTILITIES_INVALID_ISSUER',
					array(
						'issuerToValidateAgainst' => sanitize_text_field( $issuer_to_validate_against ),
						'issuer'                  => sanitize_text_field( $issuer ),
					)
				),
				Mo_SAML_Logger::ERROR
			);
			if ( 'testValidate' === $relay_state ) {
				// Do not persist or redirect here: the caller stores the received issuer only after signature verification.
				return false;
			}
			throw new Mo_SAML_Invalid_Entity_ID_Exception( 'Invalid Issuer.' );
		}
	}

	/**
	 * Ensures a SAML Assertion is consumed only once (replay protection).
	 *
	 * The Issuer + Assertion ID pair is recorded with an atomic INSERT IGNORE on the unique option_name
	 * column, so two concurrent submissions of the same Assertion cannot both succeed. Each record expires
	 * USED_ASSERTION_RETENTION seconds after the later of the IssueInstant and the time it was consumed.
	 * Assertions issued more than USED_ASSERTION_RETENTION seconds ago are rejected outright, which keeps
	 * the protection effective even when assertion time validation is disabled. Expired records are
	 * purged by a daily cron event.
	 *
	 * Must be called only after the signature, issuer and audience of the response have been verified.
	 *
	 * @param  Mo_SAML_Response $saml_response Contains SAML Response.
	 * @param  string           $relay_state an url where users will be redirected after successful authentication.
	 * @throws Mo_SAML_Replayed_Response_Exception For an Assertion that was already used or is too old.
	 * @return void
	 */
	public static function mo_saml_prevent_assertion_replay( $saml_response, $relay_state ) {
		global $wpdb;

		$assertion     = current( $saml_response->mo_saml_get_assertions() );
		$assertion_id  = $assertion->mo_saml_get_id();
		$issue_instant = $assertion->mo_saml_get_issue_instant();
		$now           = time();

		$is_replay = false;
		// Defensive only: the Mo_SAML_Assertion constructor already rejects a missing ID or invalid IssueInstant.
		if ( empty( $assertion_id ) || empty( $issue_instant ) ) {
			Mo_SAML_Logger::mo_saml_add_log( 'SAML Assertion rejected: the Assertion has no ID or IssueInstant.', Mo_SAML_Logger::ERROR );
			$is_replay = true;
		} elseif ( $issue_instant + self::USED_ASSERTION_RETENTION <= $now ) {
			Mo_SAML_Logger::mo_saml_add_log( 'SAML Assertion rejected: IssueInstant ' . gmdate( 'Y-m-d\TH:i:s\Z', $issue_instant ) . ' is older than 24 hours. Check the IdP clock.', Mo_SAML_Logger::ERROR );
			$is_replay = true;
		} else {
			$option_name = self::USED_ASSERTION_PREFIX . hash( 'sha256', $assertion->mo_saml_get_issuer() . '|' . $assertion_id );
			$expires_at  = max( $issue_instant, $now ) + self::USED_ASSERTION_RETENTION;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert is required; add_option() upserts and cannot detect duplicates reliably.
			$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $option_name, (string) $expires_at ) );

			if ( false === $inserted ) {
				Mo_SAML_Logger::mo_saml_add_log( 'Unable to record the SAML Assertion for replay protection. Database error: ' . $wpdb->last_error, Mo_SAML_Logger::ERROR );
				wp_die( esc_html__( 'We could not sign you in. Please contact your administrator.', 'miniorange-saml-20-single-sign-on' ) );
			}

			if ( 1 !== $inserted ) {
				Mo_SAML_Logger::mo_saml_add_log( 'SAML Assertion with ID "' . esc_html( $assertion_id ) . '" has already been used. Possible replay attack.', Mo_SAML_Logger::ERROR );
				$is_replay = true;
			} elseif ( ! wp_next_scheduled( self::PURGE_USED_ASSERTIONS_HOOK ) ) {
				wp_schedule_event( $now + DAY_IN_SECONDS, 'daily', self::PURGE_USED_ASSERTIONS_HOOK );
			}
		}

		if ( $is_replay ) {
			if ( 'testValidate' === $relay_state ) {
				mo_saml_display_test_config_error_page( Mo_Saml_Options_Enum_Error_Codes::$error_codes['WPSAMLERR016'] );
				exit;
			}
			// A logged-in user re-posting the Assertion (e.g. browser Back button) is sent on without creating a new session.
			if ( is_user_logged_in() ) {
				wp_safe_redirect( ! empty( $relay_state ) ? $relay_state : home_url() );
				exit;
			}
			throw new Mo_SAML_Replayed_Response_Exception( 'SAML Assertion has already been used.' );
		}
	}

	/**
	 * Deletes expired replay protection records. Runs on the daily PURGE_USED_ASSERTIONS_HOOK cron event.
	 *
	 * @return void
	 */
	public static function mo_saml_purge_expired_used_assertions() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bulk cleanup of plugin-owned rows; flush cache only when rows were removed.
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d", $wpdb->esc_like( self::USED_ASSERTION_PREFIX ) . '%', time() ) );
		if ( $deleted > 0 ) {
			wp_cache_flush();
		}
	}

	/**
	 * Checks if certificate is present or not.
	 *
	 * @param  array $cert_fingerprints certificates in the SAML Response.
	 * @param  array $certificates certificates configured in the plugin.
	 * @throws Mo_SAML_Invalid_Assertion_Exception For invalid certificate.
	 * @return string
	 */
	private static function mo_saml_find_certificate( array $cert_fingerprints, array $certificates ) {
		$candidates = array();
		//phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Required to decode the encoded certificates.
			$fp = strtolower( sha1( base64_decode( $certificates[0] ) ) );
		if ( ! in_array( $fp, $cert_fingerprints, true ) ) {
			$candidates[] = $fp;
			return false;
		}

			/* We have found a matching fingerprint. */
			$pem = "-----BEGIN CERTIFICATE-----\n" .
				chunk_split( $certificates[0], 64 ) .
				"-----END CERTIFICATE-----\n";

			return $pem;
	}
	/**
	 * Santize the Certificate.
	 *
	 * @param  string $certificate Contains value of certificate.
	 * @return string
	 */
	public static function mo_saml_sanitize_certificate( $certificate ) {
		$certificate = preg_replace( "/[\r\n]+/", '', $certificate );
		$certificate = str_replace( '-', '', $certificate );
		$certificate = str_replace( 'BEGIN CERTIFICATE', '', $certificate );
		$certificate = str_replace( 'END CERTIFICATE', '', $certificate );
		$certificate = str_replace( ' ', '', $certificate );
		$certificate = chunk_split( $certificate, 64, "\r\n" );
		$certificate = "-----BEGIN CERTIFICATE-----\r\n" . $certificate . '-----END CERTIFICATE-----';
		return $certificate;
	}
	/**
	 * Desanitize the certificate.
	 *
	 * @param  string $certificate Contains value of certificate.
	 * @return string
	 */
	public static function mo_saml_desanitize_certificate( $certificate ) {
		$certificate = preg_replace( "/[\r\n]+/", '', $certificate );
		$certificate = str_replace( '-----BEGIN CERTIFICATE-----', '', $certificate );
		$certificate = str_replace( '-----END CERTIFICATE-----', '', $certificate );
		$certificate = str_replace( ' ', '', $certificate );
		return $certificate;
	}

	/**
	 * Makes an HTTP request to given url using post method and returns its response.
	 *
	 * @param  string $url endpoint where the HTTP request is made.
	 * @param  array  $args Request arguments.
	 * @return string
	 */
	public static function mo_saml_wp_remote_post( $url, $args = array() ) {
		$response = wp_remote_post( $url, $args );
		if ( ! is_wp_error( $response ) ) {
			return $response['body'];
		} else {
				update_option( Mo_Saml_Options_Enum::SAML_MESSAGE, __( 'Unable to connect to the Internet. Please try again.', 'miniorange-saml-20-single-sign-on' ) );
				( new self() )->mo_saml_show_error_message();
			return null;
		}
	}

	/**
	 * Makes an HTTP Request using GET method and return its response.
	 *
	 * @param  string $url Endpoint where the HTTP request is made.
	 * @param  array  $args Request arguments.
	 */
	public static function mo_saml_wp_remote_get( $url, $args = array() ) {
		$response = wp_remote_get( $url, $args );
		if ( ! is_wp_error( $response ) ) {
			return $response;
		} else {
			update_option( Mo_Saml_Options_Enum::SAML_MESSAGE, __( 'Unable to connect to the Internet. Please try again.', 'miniorange-saml-20-single-sign-on' ) );
			( new self() )->mo_saml_show_error_message();
		}
	}
	/**
	 * Responsible for showing success message.
	 *
	 * @return void
	 */
	public static function mo_saml_show_error_message() {
		remove_action( 'admin_notices', array( self::class, 'mo_saml_error_message' ) );
		add_action( 'admin_notices', array( self::class, 'mo_saml_success_message' ) );
	}
	/**
	 * Responsible for showing error message.
	 *
	 * @return void
	 */
	public static function mo_saml_show_success_message() {
		remove_action( 'admin_notices', array( self::class, 'mo_saml_success_message' ) );
		add_action( 'admin_notices', array( self::class, 'mo_saml_error_message' ) );
	}
	/**
	 * Responsible for showing success message.
	 *
	 * @return void
	 */
	public static function mo_saml_success_message() {
		$class        = 'error';
		$message      = get_option( Mo_Saml_Options_Enum::SAML_MESSAGE );
		$allowed_html = array(
			'a'    => array(
				'href'   => array(),
				'target' => array(),
			),
			'code' => array(),
			'br'   => array(),
			'b'    => array(),
		);
		echo '<div class="' . esc_html( $class ) . ' error_msg" style="display:none;"> <p>' . wp_kses( $message, $allowed_html ) . '</p></div>';
	}
	/**
	 * Responsible for showing error message.
	 *
	 * @return void
	 */
	public static function mo_saml_error_message() {
		$class        = 'updated';
		$message      = get_option( Mo_Saml_Options_Enum::SAML_MESSAGE );
		$allowed_html = array(
			'a'    => array(
				'href'   => array(),
				'target' => array(),
			),
			'code' => array(),
		);
		echo '<div class="' . esc_html( $class ) . ' success_msg" style="display:none;"> <p>' . wp_kses( $message, $allowed_html ) . '</p></div>';
	}
	/**
	 * Validate the given array.
	 *
	 * @param  array $validate_fields_array contains fields to be validated.
	 * @return boolean
	 */
	public static function mo_saml_check_empty_or_null( $validate_fields_array ) {
		foreach ( $validate_fields_array as $fields ) {
			if ( ! isset( $fields ) || empty( $fields ) ) {
				return true;
			}
		}
		return false;
	}
	/**
	 * Get the file contents.
	 *
	 * @param  string $file contains metadata file.
	 * @return string
	 */
	public static function mo_safe_file_get_contents( $file ) {
		//phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Required for handling runtime error during the file read operation.
		set_error_handler( 'Mo_SAML_Utilities::mo_handle_file_content_error' );
		if ( is_uploaded_file( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Required for reading the file.
			$file = file_get_contents( $file );
		} else {
			$file = '';
		}
		restore_error_handler();
		return $file;
	}
	/**
	 * Checks if Curl Extension is installed or not.
	 *
	 * @return int
	 */
	public static function mo_saml_is_curl_installed() {
		if ( in_array( 'curl', get_loaded_extensions(), true ) ) {
			return 1;
		}
		return 0;
	}
	/**
	 * Checks if iconv Extension is installed or not.
	 *
	 * @return int
	 */
	public static function mo_saml_is_iconv_installed() {

		if ( in_array( 'iconv', get_loaded_extensions(), true ) ) {
			return 1;
		} else {
			return 0;
		}
	}
	/**
	 * Checks if openssl Extension is installed or not.
	 *
	 * @return int
	 */
	public static function mo_saml_is_openssl_installed() {

		if ( in_array( 'openssl', get_loaded_extensions(), true ) ) {
			return 1;
		} else {
			return 0;
		}
	}
	/**
	 * Checks if the DOM Extension is installed or not.
	 *
	 * @return int
	 */
	public static function mo_saml_is_dom_installed() {

		if ( in_array( 'dom', get_loaded_extensions(), true ) ) {
			return 1;
		} else {
			return 0;
		}
	}
	/**
	 * Returns SP Base URL.
	 *
	 * @return string
	 */
	public static function mo_saml_get_sp_base_url() {
		$sp_base_url = get_option( Mo_Saml_Options_Enum_Identity_Provider::SP_BASE_URL );

		if ( empty( $sp_base_url ) ) {
			$sp_base_url = site_url();
		}

		if ( substr( $sp_base_url, -1 ) === '/' ) {
			$sp_base_url = substr( $sp_base_url, 0, - 1 );
		}

		return $sp_base_url;
	}
	/**
	 * Returns SP Entity ID.
	 *
	 * @param  string $sp_base_url Base URL of the Plugin.
	 * @return string
	 */
	public static function mo_saml_get_sp_entity_id( $sp_base_url ) {
		$sp_entity_id = get_option( Mo_Saml_Options_Enum_Identity_Provider::SP_ENTITY_ID );

		if ( empty( $sp_entity_id ) ) {
			$sp_entity_id = $sp_base_url . '/wp-content/plugins/miniorange-saml-20-single-sign-on/';
		}

		return $sp_entity_id;
	}
	/**
	 * Resolves the "Identify User By" setting to either 'username' or 'email', defaulting to
	 * 'email' when nothing (or anything other than 'username') has been saved yet.
	 *
	 * @return string Mo_Saml_Options_Enum_Attribute_Mapping::ACCOUNT_MATCHER_USERNAME or ACCOUNT_MATCHER_EMAIL.
	 */
	public static function mo_saml_get_identify_user_by() {
		if ( Mo_Saml_Options_Enum_Attribute_Mapping::ACCOUNT_MATCHER_USERNAME === get_option( Mo_Saml_Options_Enum_Attribute_Mapping::ATTRIBUTE_ACCOUNT_MATCHER ) ) {
			return Mo_Saml_Options_Enum_Attribute_Mapping::ACCOUNT_MATCHER_USERNAME;
		}
		return Mo_Saml_Options_Enum_Attribute_Mapping::ACCOUNT_MATCHER_EMAIL;
	}

	/**
	 * Configured IdP X.509 certificates, as PEM strings.
	 *
	 * @return string[]
	 */
	public static function mo_saml_get_configured_idp_certificates() {
		$stored_certs = self::mo_saml_safe_unserialize( get_option( Mo_Saml_Options_Enum_Service_Provider::X509_CERTIFICATE ) );
		if ( is_string( $stored_certs ) ) {
			$stored_certs = array( $stored_certs );
		}
		if ( ! is_array( $stored_certs ) ) {
			return array();
		}

		$certificates = array();
		foreach ( $stored_certs as $certificate ) {
			if ( is_string( $certificate ) && '' !== trim( $certificate ) ) {
				$certificates[] = $certificate;
			}
		}
		return $certificates;
	}

	/**
	 * Checks if the SP is configured or not.
	 *
	 * @return bool
	 */
	public static function mo_saml_is_sp_configured() {
		$saml_login_url = get_option( Mo_Saml_Options_Enum_Service_Provider::LOGIN_URL );

		if ( empty( $saml_login_url ) ) {
			return 0;
		} else {
			return 1;
		}
	}
	/**
	 * Display run time error, which occured during the file reading.
	 *
	 * @param  string $errno contains error message.
	 * @return bool
	 */
	public static function mo_handle_file_content_error( $errno ) {
		if ( E_WARNING === $errno ) {
			update_option( 'mo_saml_message', 'Error: An error occurred while reading file content' );
			self::mo_saml_show_error_message();
			return true;
		} else {
			return false;
		}
	}
	/**
	 * Get the URL directory path for the plugin __FILE__ passed in.
	 *
	 * @return string
	 */
	public static function mo_saml_get_plugin_dir_url() {
		return plugin_dir_url( __FILE__ );
	}
	/**
	 * Checks whether its plugin page or any other page such as feedback page.
	 *
	 * @return bool
	 */
	public static function mo_saml_is_plugin_page() {
		if ( isset( $_SERVER['REQUEST_URI'] ) ) {
			$server_url = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		} else {
			$server_url = '';
		}
		//phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Required to parse the Server URL.
		$query_str = parse_url( $server_url, PHP_URL_QUERY );
		$query_str = is_null( $query_str ) ? '' : $query_str;
		parse_str( $query_str, $query_params );
		//phpcs:ignore WordPress.Security.NonceVerification.Missing -- NonceVerification is not required here.
		if ( ( isset( $_POST['option'] ) && ( 'mo_skip_feedback' === $_POST['option'] || 'mo_feedback' === $_POST['option'] ) ) || ( ! empty( $query_params['page'] ) && strpos( $query_params['page'], 'mo_saml' ) !== false ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Function to sanitize the $_POST array.
	 *
	 * @param array $array_option Array to sanitize.
	 * @return array Sanitized array values.
	 */
	public static function mo_saml_sanitize_post_array( $array_option ) {
		foreach ( $array_option as $key => $value ) {
			if ( 'saml_x509_certificate' === $key ) {
				$array_option[ $key ] = ( null === $value || '' === $value ) ? '' : $value;
			} elseif ( is_array( $value ) ) {
				$array_option[ $key ] = empty( $value )
					? array()
					: array_map( 'sanitize_text_field', wp_unslash( $value ) );
			} else {
				$array_option[ $key ] = sanitize_text_field( wp_unslash( null === $value ? '' : $value ) );
			}
		}
		return $array_option;
	}

	/**
	 * Get URL of current page.
	 *
	 * @return bool|string
	 */
	public static function mo_saml_get_current_page_url() {
		//phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Don't need to unslash a possible URL.
		$http_host = isset( $_SERVER['HTTP_HOST'] ) ? esc_url_raw( $_SERVER['HTTP_HOST'] ) : '';
		//phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Don't need to unslash a possible URL.
		$is_https = ( isset( $_SERVER['HTTPS'] ) && strcasecmp( esc_url_raw( $_SERVER['HTTPS'] ), 'on' ) === 0 );

		if ( filter_var( $http_host, FILTER_VALIDATE_URL ) ) {
			$http_host = wp_parse_url( $http_host, PHP_URL_HOST );
		}
		//phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Don't need to unslash a URI.
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( $_SERVER['REQUEST_URI'] ) : '';
		if ( substr( $request_uri, 0, 1 ) === '/' ) {
			$request_uri = substr( $request_uri, 1 );
		}
		if ( strpos( $request_uri, '?option=saml_user_login' ) !== false ) {
			//phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Don't need to unslash a URI.
			return strtok( esc_url_raw( $_SERVER['REQUEST_URI'] ), '?' );
		}
		$relay_state = 'http' . ( $is_https ? 's' : '' ) . '://' . $http_host . '/' . $request_uri;
		return $relay_state;
	}

	/**
	 * By default load xml doesn't throw error, instead it reports error. This function is used to throw error in case any error occurs while loading XML.
	 *
	 * @param int    $errno error number.
	 * @param string $errstr error string.
	 * @throws Mo_SAML_Invalid_XML_Exception For invalid XML.
	 * @return false|string
	 */
	public static function mo_saml_handle_xml_error( $errno, $errstr ) {
		if ( E_WARNING === $errno && ( substr_count( $errstr, 'DOMDocument::loadXML()' ) > 0 ) ) {
			// Log the warning when debug framework is implemented.
			throw new Mo_SAML_Invalid_XML_Exception( 'Invalid XML Detected.' );
		} else {
			return false;
		}
	}
	/**
	 * This function is used to harden loadxml function to parse XML safely. Disabling loading/expansion of external and internal entities.
	 *
	 * @param string $xml raw xml string.
	 * @throws Mo_SAML_DOM_Extension_Disabled_Exception For DOMDocument not installed.
	 * @throws Mo_SAML_Invalid_XML_Exception For invalid XML.
	 * @return DOMDocument | string
	 */
	public static function mo_saml_safe_load_xml( $xml ) {
		if ( ! class_exists( 'DOMDocument' ) ) {
			Mo_SAML_Logger::mo_saml_add_log( 'DOMDocument Not Installed.', \Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_DOM_Extension_Disabled_Exception( 'DOMDocument Not Installed.' );
		}
		if ( ! is_string( $xml ) || '' === trim( $xml ) ) {
			Mo_SAML_Logger::mo_saml_add_log( 'Invalid XML Detected.', \Mo_SAML_Logger::ERROR );
			throw new Mo_SAML_Invalid_XML_Exception( 'Invalid XML Detected.' );
		}
		$document = new DOMDocument();
		libxml_set_external_entity_loader( null );
		// Loading XML will not expand internal entities. These option don't provide any safety against internal entities expansion or recursive internal expansion. LIBXML_DTDLOAD | LIBXML_DTDVALID | LIBXML_NOENT | LIBXML_DTDATTR
		// Disabling network while connection before we load xml. This is not fool proof.
		//phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- We need this function to handle errors.
		$old_error_handler = set_error_handler( array( 'Mo_SAML_Utilities', 'mo_saml_handle_xml_error' ) );
		$is_xml_loaded     = $document->loadXML( $xml, LIBXML_NONET );
		restore_error_handler();
		// Iterate over the child nodes and invalidated XML if DOCTYPE node is found.
		if ( $is_xml_loaded ) {
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- childNodes is predefined variable from DOMDocument class.
			foreach ( $document->childNodes as $child ) {
				// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- nodeType is predefined variable from DOMDocument class.
				if ( XML_DOCUMENT_TYPE_NODE === $child->nodeType ) {
					Mo_SAML_Logger::mo_saml_add_log( 'Invalid XML Detected.', \Mo_SAML_Logger::ERROR );
					throw new Mo_SAML_Invalid_XML_Exception( 'Invalid XML Detected.' );
				}
			}
			//phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- documentElement property is Method of DOMDocument.
			if ( empty( $document->documentElement ) ) {
				Mo_SAML_Logger::mo_saml_add_log( 'XML loaded but no documentElement found.', \Mo_SAML_Logger::ERROR );
				throw new Mo_SAML_Invalid_XML_Exception( 'Invalid XML: Missing root element.' );
			}

			return $document;
		}
		Mo_SAML_Logger::mo_saml_add_log( 'Invalid XML Detected.', \Mo_SAML_Logger::ERROR );
		throw new Mo_SAML_Invalid_XML_Exception( 'Invalid XML Detected.' );
	}

	/**
	 * Register an ability category.
	 *
	 * @param string $category_name Category slug.
	 * @param array  $args          Category arguments.
	 * @return void
	 */
	public static function mo_saml_register_ability_category( $category_name, $args ) {
		if ( version_compare( get_bloginfo( 'version' ), '6.9', '<' ) || ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category( $category_name, $args );
	}

	/**
	 * Register an ability.
	 *
	 * @param string $ability_name Ability slug.
	 * @param array  $args         Ability arguments.
	 * @return void
	 */
	public static function mo_saml_register_ability( $ability_name, $args ) {
		if ( version_compare( get_bloginfo( 'version' ), '6.9', '<' ) || ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability( $ability_name, $args );
	}

	/**
	 * Unregister an ability.
	 *
	 * @param string $ability_name Ability slug.
	 * @return void
	 */
	public static function mo_saml_unregister_ability( $ability_name ) {
		if ( version_compare( get_bloginfo( 'version' ), '6.9', '<' ) || ! function_exists( 'wp_unregister_ability' ) ) {
			return;
		}

		wp_unregister_ability( $ability_name );
	}

	/**
	 * Delete the abilities API array.
	 *
	 * @return void
	 */
	public static function mo_saml_unregister_abilities_api_array() {
		self::mo_saml_unregister_ability( 'mo-saml/get-idp-name' );
		self::mo_saml_unregister_ability( 'mo-saml/fix-entity-id' );
		self::mo_saml_unregister_ability( 'mo-saml/fix-iconv-cert' );
		self::mo_saml_unregister_ability( 'mo-saml/update-default-role' );
		self::mo_saml_unregister_ability( 'mo-saml/show-sso-configurations' );
		self::mo_saml_unregister_ability( 'mo-saml/get-idp-guide-links' );
		self::mo_saml_unregister_ability( 'mo-saml/enable-sso-button' );
		self::mo_saml_unregister_ability( 'mo-saml/disable-sso-button' );
	}

	/**
	 * Whether stored plan details are already correct: version matches Mo_Saml_Options_Plugin_Constants::VERSION
	 * and other fields match the free-plugin defaults. If this is true, update_option() is skipped.
	 *
	 * @param mixed $stored Value from get_option.
	 * @param bool  $is_multisite Current site multisite flag (pass from caller to avoid repeated is_multisite()).
	 * @return bool
	 */
	private static function mo_saml_plan_details_stored_matches_expected( $stored, $is_multisite ) {
		if ( ! is_array( $stored ) ) {
			return false;
		}
		if ( ! isset( $stored['version'] ) || Mo_Saml_Options_Plugin_Constants::VERSION !== $stored['version'] ) {
			return false;
		}
		if ( ! isset( $stored['plan_name'] ) || Mo_Saml_Options_Plugin_Constants::LICENSE_PLAN_NAME !== $stored['plan_name'] ) {
			return false;
		}
		if ( ! isset( $stored['version_hierarchy'] ) || (string) Mo_Saml_Options_Plugin_Constants::PLUGIN_VERSION_HIERARCHY !== (string) $stored['version_hierarchy'] ) {
			return false;
		}
		if ( ! isset( $stored['is_multisite'] ) || $is_multisite !== $stored['is_multisite'] ) {
			return false;
		}
		return true;
	}

	/**
	 * Persists free-plugin plan metadata (version, plan, hierarchy, multisite flag) in the options table.
	 * Writes only when missing, incomplete, or out of date. To disable, remove the init action in login.php.
	 *
	 * @return void
	 */
	public static function mo_saml_sync_plugin_plan_details() {
		$option_key   = Mo_Saml_Options_Enum::PLUGIN_PLAN_DETAILS_OPTION;
		$stored       = get_option( $option_key );
		$is_multisite = is_multisite();

		if ( self::mo_saml_plan_details_stored_matches_expected( $stored, $is_multisite ) ) {
			return;
		}

		update_option(
			$option_key,
			array(
				'version'           => Mo_Saml_Options_Plugin_Constants::VERSION,
				'plan_name'         => Mo_Saml_Options_Plugin_Constants::LICENSE_PLAN_NAME,
				'version_hierarchy' => Mo_Saml_Options_Plugin_Constants::PLUGIN_VERSION_HIERARCHY,
				'is_multisite'      => $is_multisite,
			)
		);
	}
}
