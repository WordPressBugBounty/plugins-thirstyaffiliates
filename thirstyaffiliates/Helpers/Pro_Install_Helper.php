<?php
namespace ThirstyAffiliates\Helpers;

if ( !defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

/**
 * Talks to the Mothership API when ThirstyAffiliates Pro is not loaded.
 *
 * A user can connect a license key in the onboarding before Pro is installed.
 * Pro can't handle the key then, so this class asks the API for the download
 * of the licensed edition and installs it. After that Pro takes over, see
 * Pro_License_Helper.
 *
 * It also reads the license details for a site where Pro is deactivated.
 */
class Pro_Install_Helper {

  const PRO_MAIN_FILE = 'thirstyaffiliates-pro/thirstyaffiliates-pro.php';
  const API_BASE_URL  = 'https://licenses.caseproof.com/api/v1/';

  /**
   * The product the license is activated for before Pro is installed.
   * The API needs a product of the ThirstyAffiliates family, and this site has no Pro edition yet.
   */
  const LITE_PRODUCT = 'thirstyaffiliates-lite';

  /**
   * Install and activate the Pro plugin.
   *
   * Pro is only activated if it is already installed. If not, the edition of the license is downloaded.
   * The license itself is activated in Pro by Pro_License_Helper::activate() in the next request,
   * because the license code of Pro is not ready in this one.
   *
   * @param string $license_key The license key.
   * @return true|\WP_Error
   */
  public static function install( $license_key ) {
    if ( Onboarding_Helper::is_pro_active() ) {
      return true;
    }

    if ( ! Pro_License_Helper::current_user_can_manage() || ! current_user_can( 'activate_plugins' ) ) {
      return self::permission_error();
    }

    if ( file_exists( WP_PLUGIN_DIR . '/' . self::PRO_MAIN_FILE ) ) {
      $result = activate_plugin( self::PRO_MAIN_FILE );

      return is_wp_error( $result ) ? $result : true;
    }

    if ( ! current_user_can( 'install_plugins' ) ) {
      return self::permission_error();
    }

    $download_url = self::get_download_url( (string) $license_key );

    if ( is_wp_error( $download_url ) ) {
      return $download_url;
    }

    if ( ! Onboarding_Helper::download_and_activate_plugin( $download_url ) ) {
      // The download worked, only the activation failed.
      if ( file_exists( WP_PLUGIN_DIR . '/' . self::PRO_MAIN_FILE ) ) {
        return new \WP_Error(
          'ta_pro_activation_failed',
          __( 'ThirstyAffiliates Pro was installed but could not be activated. Please activate it on the Plugins page.', 'thirstyaffiliates' )
        );
      }

      return new \WP_Error(
        'ta_pro_install_failed',
        __( 'ThirstyAffiliates Pro could not be installed. Please download it from your account and install it manually.', 'thirstyaffiliates' )
      );
    }

    return true;
  }

  /**
   * Get the download URL of the edition that the license gives.
   *
   * The API only answers for a site with an activated license, so the license is activated first.
   * Pro uses the same activation when it activates the license for its own edition.
   *
   * @param string $license_key The license key.
   * @return string|\WP_Error
   */
  private static function get_download_url( $license_key ) {
    $domain  = self::get_domain();
    $license = 'licenses/' . rawurlencode( $license_key );

    $activation = self::request( 'POST', $license . '/activate', array(), array(
      'domain'  => $domain,
      'product' => self::LITE_PRODUCT,
    ) );

    if ( is_wp_error( $activation ) ) {
      return $activation;
    }

    $details = self::get_license_details( $license_key, $domain );

    if ( is_wp_error( $details ) ) {
      return $details;
    }

    // Only install an edition of ThirstyAffiliates, the key could belong to another product.
    if ( strpos( $details['product_slug'], 'thirstyaffiliates-' ) !== 0 ) {
      return self::download_error();
    }

    // Ask for the newest release, the same way Pro does. Pre-releases are left out.
    $versions = self::request(
      'GET',
      'products/' . rawurlencode( $details['product_slug'] ) . '/versions?order=desc&order_by=created_at&per_page=1&type=release',
      self::get_auth_headers( $license_key, $domain )
    );

    if ( is_wp_error( $versions ) ) {
      return $versions;
    }

    $url = isset( $versions['versions'][0]['url'] ) ? (string) $versions['versions'][0]['url'] : '';

    return self::is_allowed_download_url( $url ) ? $url : self::download_error();
  }

  /**
   * Get the details of a license that is activated for a domain.
   *
   * @param string $license_key The license key.
   * @param string $domain      The domain the license is activated for.
   * @return array|\WP_Error The details in the format of Pro_License_Helper::get_license_info(), without the download URL.
   */
  public static function get_license_details( $license_key, $domain ) {
    $meta = self::request(
      'GET',
      'licenses/' . rawurlencode( $license_key ) . '/activations/meta?_embed=license,license.product,license.user',
      self::get_auth_headers( $license_key, $domain )
    );

    if ( is_wp_error( $meta ) ) {
      return $meta;
    }

    $license = isset( $meta['_embedded']['license'] ) && is_array( $meta['_embedded']['license'] ) ? $meta['_embedded']['license'] : array();
    $product = isset( $license['_embedded']['product'] ) && is_array( $license['_embedded']['product'] ) ? $license['_embedded']['product'] : array();
    $user    = isset( $license['_embedded']['user'] ) && is_array( $license['_embedded']['user'] ) ? $license['_embedded']['user'] : array();

    // A response without the license or its product is not a valid license.
    if ( empty( $license ) || empty( $product['slug'] ) ) {
      return new \WP_Error( 'ta_license_details_missing', __( 'The license server returned incomplete license details. Please try again.', 'thirstyaffiliates' ) );
    }

    return array(
      'license_key'      => array(
        'license'    => $license_key,
        'expires_at' => ! empty( $license['expires_at'] ) ? (string) $license['expires_at'] : null,
      ),
      'product_slug'     => isset( $product['slug'] ) ? (string) $product['slug'] : '',
      'product_name'     => isset( $product['name'] ) ? (string) $product['name'] : '',
      'user'             => array( 'email' => isset( $user['email'] ) ? (string) $user['email'] : '' ),
      'activation_count' => isset( $meta['prod']['used'] ) ? (int) $meta['prod']['used'] : 0,
      'max_activations'  => isset( $meta['prod']['allowed'] ) ? (int) $meta['prod']['allowed'] : 0,
      'url'              => '',
    );
  }

  /**
   * Get the domain that Pro activates the license for.
   *
   * This follows the rules of Pro, see Plugin_Connection::resolveDomain() and the package Credentials class.
   * A different value would use two activations of the license.
   *
   * @return string
   */
  public static function get_domain() {
    $domain = self::get_pro_constant( 'TAP_DOMAIN' );

    if ( $domain !== '' ) {
      return $domain;
    }

    // Pro saves the domain of its last activation. On multisite it is a network option.
    $domain = (string) ( is_multisite() ? get_site_option( 'thirstyaffiliates-pro_activated_domain', '' ) : get_option( 'thirstyaffiliates-pro_activated_domain', '' ) );

    if ( $domain !== '' ) {
      return $domain;
    }

    // On multisite the license belongs to the network, so the domain of the main site is used.
    $home   = is_multisite() && ! is_main_site() ? get_blog_option( get_main_site_id(), 'home' ) : get_option( 'home' );
    $domain = (string) preg_replace( '#^https?://(www\.)?([^\?\/]*)#', '$2', (string) $home );

    if ( $domain === '' && isset( $_SERVER['HTTP_HOST'] ) ) {
      $domain = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) );
    }

    return $domain;
  }

  /**
   * Get a value that Pro reads from an environment variable or a constant.
   *
   * @param string $name The name of the variable, for example TAP_LICENSE_KEY.
   * @return string An empty string if it is not set.
   */
  public static function get_pro_constant( $name ) {
    $value = getenv( $name );

    if ( $value !== false ) {
      return (string) $value;
    }

    return defined( $name ) ? (string) constant( $name ) : '';
  }

  /**
   * Get the headers that sign a request for an activated license.
   *
   * @param string $license_key The license key.
   * @param string $domain      The domain the license is activated for.
   * @return array
   */
  private static function get_auth_headers( $license_key, $domain ) {
    return array( 'Authorization' => 'Basic ' . base64_encode( rawurlencode( $domain ) . ':' . $license_key ) );
  }

  /**
   * Send a request to the Mothership API.
   *
   * @param string $method   The HTTP method.
   * @param string $endpoint The endpoint, relative to the API base URL.
   * @param array  $headers  Extra request headers.
   * @param array  $body     The request body.
   * @return array|\WP_Error The decoded response.
   */
  private static function request( $method, $endpoint, $headers = array(), $body = array() ) {
    $args = array(
      'method'  => $method,
      'timeout' => 15,
      'headers' => array_merge( array( 'Accept' => 'application/json' ), $headers ),
    );

    // Pro sends the body as JSON, so the same format is used here.
    if ( ! empty( $body ) ) {
      $args['body']                    = wp_json_encode( $body );
      $args['headers']['Content-Type'] = 'application/json; charset=utf-8';
    }

    $response = wp_remote_request( self::get_api_base_url() . $endpoint, $args );

    if ( is_wp_error( $response ) ) {
      return new \WP_Error( 'ta_pro_install_failed', __( 'Could not connect to the license server. Please try again.', 'thirstyaffiliates' ) );
    }

    $code = (int) wp_remote_retrieve_response_code( $response );
    $data = json_decode( wp_remote_retrieve_body( $response ), true );

    if ( $code < 200 || $code >= 300 || ! is_array( $data ) ) {
      $message = self::get_error_message( $data );

      if ( $message === '' ) {
        $message = __( 'The license server returned an error. Please try again.', 'thirstyaffiliates' );
      }

      return new \WP_Error( 'ta_pro_install_failed', $message );
    }

    return $data;
  }

  /**
   * Get the message of an API error response.
   *
   * The API sends a message and, for a validation error, a list of messages for each field.
   * They are joined the same way Pro does it.
   *
   * @param mixed $data The decoded response.
   * @return string An empty string if the response has no message.
   */
  private static function get_error_message( $data ) {
    if ( ! is_array( $data ) ) {
      return '';
    }

    $parts = array();

    if ( ! empty( $data['message'] ) && is_string( $data['message'] ) ) {
      $parts[] = $data['message'];
    }

    if ( ! empty( $data['errors'] ) && is_array( $data['errors'] ) ) {
      foreach ( $data['errors'] as $field_errors ) {
        foreach ( (array) $field_errors as $field_error ) {
          if ( is_string( $field_error ) && $field_error !== '' ) {
            $parts[] = $field_error;
          }
        }
      }
    }

    return wp_strip_all_tags( implode( ' ', $parts ) );
  }

  /**
   * Keep a license key until Pro is loaded and can activate it.
   *
   * The license code of Pro is not ready in the request that installs Pro. The caller must send the user to
   * the current admin page with the returned query arguments, see
   * Authenticator::process_pending_license().
   *
   * @param string $license_key The license key.
   * @return array The query arguments.
   */
  public static function set_pending_license( $license_key ) {
    set_transient( 'ta_pending_license_' . get_current_user_id(), (string) $license_key, 10 * MINUTE_IN_SECONDS );

    return array(
      'ta-activate-license' => 'true',
      'nonce'               => wp_create_nonce( 'ta-activate-license' ),
    );
  }

  /**
   * Get the license key that waits for Pro, and forget it.
   *
   * @return string An empty string if there is none.
   */
  public static function take_pending_license() {
    $transient   = 'ta_pending_license_' . get_current_user_id();
    $license_key = get_transient( $transient );

    delete_transient( $transient );

    return is_string( $license_key ) ? $license_key : '';
  }

  /**
   * Get the base URL of the Mothership API.
   *
   * Pro reads the same constant, so both plugins talk to the same server.
   *
   * @return string
   */
  private static function get_api_base_url() {
    $url = defined( 'TAP_MOTHERSHIP_API_BASE_URL' ) ? (string) TAP_MOTHERSHIP_API_BASE_URL : self::API_BASE_URL;

    return trailingslashit( $url );
  }

  /**
   * Is this a download URL of the Mothership API?
   *
   * @param string $url The download URL.
   * @return bool
   */
  public static function is_allowed_download_url( $url ) {
    if ( $url === '' || filter_var( $url, FILTER_VALIDATE_URL ) === false || strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) !== 'https' ) {
      return false;
    }

    $host     = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
    $api_host = strtolower( (string) wp_parse_url( self::get_api_base_url(), PHP_URL_HOST ) );

    return $host !== '' && $host === $api_host;
  }

  /**
   * Get the error for a license that has no download.
   *
   * @return \WP_Error
   */
  private static function download_error() {
    return new \WP_Error(
      'ta_pro_install_failed',
      __( 'No ThirstyAffiliates Pro download was found for this license. Please download it from your account and install it manually.', 'thirstyaffiliates' )
    );
  }

  /**
   * Get the error for a user who is not allowed to install plugins.
   *
   * @return \WP_Error
   */
  private static function permission_error() {
    return new \WP_Error( 'ta_pro_install_forbidden', __( 'Sorry, you don\'t have permission to install plugins.', 'thirstyaffiliates' ) );
  }
}
