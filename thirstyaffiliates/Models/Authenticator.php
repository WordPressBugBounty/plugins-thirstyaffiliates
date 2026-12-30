<?php

namespace ThirstyAffiliates\Models;

use ThirstyAffiliates\Abstracts\Abstract_Main_Plugin_Class;

use ThirstyAffiliates\Interfaces\Model_Interface;
use ThirstyAffiliates\Interfaces\Activatable_Interface;
use ThirstyAffiliates\Interfaces\Initiable_Interface;

use ThirstyAffiliates\Helpers\Plugin_Constants;
use ThirstyAffiliates\Helpers\Helper_Functions;
use ThirstyAffiliates\Helpers\Onboarding_Helper;
use ThirstyAffiliates\Helpers\Pro_Install_Helper;
use ThirstyAffiliates\Helpers\Pro_License_Helper;
use ThirstyAffiliates\Helpers\Authenticator_Helper;
use ThirstyAffiliates\Helpers\Stripe_Connect_Helper;

/**
 * Model that houses the logic of Onboarding
 *
 * @since 3.10.19
 */
class Authenticator implements Model_Interface , Activatable_Interface , Initiable_Interface {
  /*
  |--------------------------------------------------------------------------
  | Class Properties
  |--------------------------------------------------------------------------
  */

  /**
   * Property that holds the single main instance of Authenticator.
   *
   * @since 3.0.0
   * @access private
   * @var Authenticator
   */
  private static $_instance;

  /**
   * Model that houses all the plugin constants.
   *
   * @since 3.0.0
   * @access private
   * @var Plugin_Constants
   */
  private $_constants;

  /**
   * Property that houses all the helper functions of the plugin.
   *
   * @since 3.0.0
   * @access private
   * @var Helper_Functions
   */
  private $_helper_functions;

  /*
  |--------------------------------------------------------------------------
  | Class Methods
  |--------------------------------------------------------------------------
  */

  /**
   * Class constructor.
   *
   * @since 3.0.0
   * @access public
   *
   * @param Abstract_Main_Plugin_Class $main_plugin      Main plugin object.
   * @param Plugin_Constants           $constants        Plugin constants object.
   * @param Helper_Functions           $helper_functions Helper functions object.
   */
  public function __construct( Abstract_Main_Plugin_Class $main_plugin , Plugin_Constants $constants , Helper_Functions $helper_functions ) {

      $this->_constants           = $constants;
      $this->_helper_functions    = $helper_functions;

      $main_plugin->add_to_all_plugin_models( $this );
  }

  /**
   * Ensure that only one instance of this class is loaded or can be loaded ( Singleton Pattern ).
   *
   * @since 3.0.0
   * @access public
   *
   * @param Abstract_Main_Plugin_Class $main_plugin      Main plugin object.
   * @param Plugin_Constants           $constants        Plugin constants object.
   * @param Helper_Functions           $helper_functions Helper functions object.
   * @return Authenticator
   */
  public static function get_instance( Abstract_Main_Plugin_Class $main_plugin , Plugin_Constants $constants , Helper_Functions $helper_functions ) {

      if ( !self::$_instance instanceof self )
          self::$_instance = new self( $main_plugin , $constants , $helper_functions );

      return self::$_instance;

  }


  /**
   * Execute codes that needs to run plugin activation.
   *
   * @since 3.0.0
   * @access public
   * @implements \ThirstyAffiliates\Interfaces\Activatable_Interface
   */
  public function activate() {
  }

  /**
   * Execute codes that needs to run on plugin initialization.
   *
   * @since 3.0.0
   * @access public
   * @implements \ThirstyAffiliates\Interfaces\Initiable_Interface
   */
  public function initialize() {
    add_action( 'admin_init', array($this, 'process_connect' ) );
    add_action( 'admin_init', array($this, 'process_pending_license' ) );
    add_action( 'deactivate_thirstyaffiliates-pro/thirstyaffiliates-pro.php', array( '\ThirstyAffiliates\Helpers\Pro_License_Helper', 'save_license_info_on_pro_deactivation' ) );
    add_action( 'admin_init', array($this, 'process_disconnect' ) );
    add_action( 'admin_init', array( $this, 'delete_connection_data' ) );
  }

  /**
   * Execute the class.
   *
   * @access public
   * @implements \ThirstyAffiliates\Interfaces\Model_Interface
   */
  public function run() {
      if(!defined('TA_AUTH_SERVICE_DOMAIN')) {
        define('TA_AUTH_SERVICE_DOMAIN', 'auth.caseproof.com');
      }
      define('TA_AUTH_SERVICE_URL', 'https://' . TA_AUTH_SERVICE_DOMAIN);
  }

  /**
   * Validates the GET parameter and clears the saved connection data from the Authenticator.
   *
   * @access public
   * @return void
   */
  public static function delete_connection_data() {
    if ( ! isset( $_GET['ta-clear-connection-data'] ) ) {
      return;
    }

    // Admins only
    if ( ! current_user_can( 'manage_options' ) ) {
      return;
    }

    // If nonce is present and valid, perform the action.
    if ( isset( $_GET['_wpnonce'] ) && wp_verify_nonce( $_GET['_wpnonce'], 'ta-clear-connection-data' ) ) {
      self::clear_connection_data();
      wp_safe_redirect( admin_url() );
      exit;
    }

    // Show confirmation page.
    $nonce_url = wp_nonce_url( admin_url( '?ta-clear-connection-data=1' ), 'ta-clear-connection-data' );
    wp_die(
      '<h1>' . esc_html__( 'Clear Connection Data', 'thirstyaffiliates' ) . '</h1>' .
      '<p>' . esc_html__( 'Are you sure you want to clear your ThirstyAffiliates connection data? This will remove your site UUID, account email, and secret token.', 'thirstyaffiliates' ) . '</p>' .
      '<p><a class="button button-primary" href="' . esc_url( $nonce_url ) . '">' . esc_html__( 'Yes, Clear Connection Data', 'thirstyaffiliates' ) . '</a> ' .
      '<a class="button" href="' . esc_url( admin_url() ) . '">' . esc_html__( 'Cancel', 'thirstyaffiliates' ) . '</a></p>',
      esc_html__( 'Confirm Action', 'thirstyaffiliates' ),
      array( 'back_link' => false )
    );
  }

  /**
   * Clears the saved connection data from the Authenticator.
   *
   * @access public
   * @return void
   */
  public static function clear_connection_data() {
    delete_option('ta_authenticator_site_uuid');
    delete_option('ta_authenticator_account_email');
    delete_option('ta_authenticator_secret_token');
  }

  /**
   * Processes a connection to the Authenticator service.
   *
   * @access public
   * @return void
   */
  public function process_connect() {

    // Make sure we've entered our Authenticator process.
    if(!isset($_GET['ta-connect']) || $_GET['ta-connect'] !== 'true') {
      return;
    }

    // Validate the nonce on the WP side of things.
    if(!isset($_GET['nonce']) || !wp_verify_nonce($_GET['nonce'], 'ta-connect')) {
      return;
    }


    // Make sure the user is authorized.
    if(! $this->_helper_functions->is_admin() ) {
      return;
    }

    $site_uuid = sanitize_text_field($_GET['site_uuid']);
    $auth_code = sanitize_text_field($_GET['auth_code']);

    // GET request to obtain token.
    $response = wp_remote_get(TA_AUTH_SERVICE_URL . "/api/tokens/{$site_uuid}", array(
      'sslverify' => false,
      'headers'   => array(
        'accept' => 'application/json'
      ),
      'body'      => array(
        'auth_code' => $auth_code
      )
    ));

    $body = json_decode(wp_remote_retrieve_body($response), true);

    if(isset($body['account_email']) && !empty($body['account_email'])) {
      $email_saved = update_option('ta_authenticator_account_email', sanitize_text_field($body['account_email']), false);
    }

    if(isset($body['secret_token']) && !empty($body['secret_token'])) {
      $token_saved = update_option('ta_authenticator_secret_token', sanitize_text_field($body['secret_token']), false);
    }

    if(isset($body['user_uuid']) && !empty($body['user_uuid'])) {
      $user_uuid_saved = update_option('ta_authenticator_user_uuid', sanitize_text_field($body['user_uuid']), false);
    }

    if($site_uuid) {
      update_option('ta_authenticator_site_uuid', $site_uuid, false);
    }

    if ( isset( $_GET['stripe_connect'] ) && 'true' === $_GET['stripe_connect'] && isset( $_GET['method_id'] ) && ! empty( $_GET['method_id'] ) ) {
       wp_redirect( Stripe_Connect_Helper::get_stripe_connect_url( $_GET['method_id'] ) );
      exit;
    }

    $redirect_url = remove_query_arg(array(
      'ta-connect',
      'nonce',
      'site_uuid',
      'user_uuid',
      'auth_code',
      'license_key'
    ));

    $license_key = isset($_GET['license_key']) ? sanitize_text_field(wp_unslash($_GET['license_key'])) : '';

    if(!empty($license_key)) {
      if(Onboarding_Helper::is_pro_active()) {
        // Pro activates the license with the Mothership API and installs the edition of the license.
        $result = Pro_License_Helper::activate($license_key);
      } else {
        // Pro is missing, so install it first. Its license code is not ready in this request,
        // so the license is activated after the redirect, see process_pending_license().
        $result = Pro_Install_Helper::install($license_key);

        if(!is_wp_error($result)) {
          $redirect_url = add_query_arg(Pro_Install_Helper::set_pending_license($license_key), $redirect_url);
        }
      }

      if(is_wp_error($result)) {
        $redirect_url = add_query_arg('license_error', urlencode($result->get_error_message()), $redirect_url);
      }
    }

    wp_redirect($redirect_url);
    exit;
  }

  /**
   * Activate the license key that was connected before Pro was installed.
   *
   * process_connect() installs Pro and redirects here, so that Pro is loaded and can activate the license.
   *
   * @access public
   * @return void
   */
  public function process_pending_license() {

    if(!isset($_GET['ta-activate-license']) || $_GET['ta-activate-license'] !== 'true') {
      return;
    }

    if(!isset($_GET['nonce']) || !wp_verify_nonce($_GET['nonce'], 'ta-activate-license')) {
      return;
    }

    if(! $this->_helper_functions->is_admin() ) {
      return;
    }

    $license_key = Pro_Install_Helper::take_pending_license();

    $redirect_url = remove_query_arg(array(
      'ta-activate-license',
      'nonce'
    ));

    if($license_key !== '') {
      $result = Pro_License_Helper::activate($license_key);
    } else {
      // The saved key is gone, for example because it expired.
      $result = new \WP_Error('ta_pending_license_missing', __('ThirstyAffiliates Pro was installed, but the license was not activated. Please activate it again.', 'thirstyaffiliates'));
    }

    if(is_wp_error($result)) {
      $redirect_url = add_query_arg('license_error', urlencode($result->get_error_message()), $redirect_url);
    }

    wp_redirect($redirect_url);
    exit;
  }

  /**
   * Processes a disconnect to the Authenticator service.
   *
   * @access public
   * @return void
   */
  public function process_disconnect() {
    // Make sure we've entered our Authenticator process.
    if(!isset($_GET['ta-disconnect']) || $_GET['ta-disconnect'] !== 'true') {
      return;
    }

    // Validate the nonce on the WP side of things.
    if(!isset($_GET['nonce']) || !wp_verify_nonce($_GET['nonce'], 'ta-disconnect')) {
      return;
    }

    // Make sure the user is authorized.
    if(!$this->_helper_functions->is_admin() ) {
      return;
    }

    $site_email = get_option('ta_authenticator_account_email');
    $site_uuid = get_option('ta_authenticator_site_uuid');

    do_action('ta_com_pre_disconnect', $site_uuid, $site_email);

    // Create token payload.
    $payload = array(
      'email'     => $site_email,
      'site_uuid' => $site_uuid
    );

    // Create JWT.
    $jwt = Authenticator_Helper::generate_jwt($payload);

    // DELETE request to obtain token.
    $response = wp_remote_request(TA_AUTH_SERVICE_URL . "/api/disconnect/thirstyaffiliates", array(
      'method'    => 'DELETE',
      'sslverify' => false,
      'headers'   => Authenticator_Helper::jwt_header($jwt, TA_AUTH_SERVICE_DOMAIN)
    ));

    $body = json_decode(wp_remote_retrieve_body($response), true);

    if(isset($body['disconnected']) && $body['disconnected'] === true) {
      delete_option( 'ta_authenticator_account_email' );
      delete_option( 'ta_authenticator_secret_token' );
      delete_option( 'ta_authenticator_user_uuid' );
      delete_option( 'ta_authenticator_site_uuid' );
    }

    wp_redirect(remove_query_arg(array('ta-disconnect', 'nonce')));
    exit;
  }

    /**
     * Get the details of the activated ThirstyAffiliates Pro license.
     *
     * @return array|false The license details, false if there is no activated license.
     *                     See Pro_License_Helper::get_license_info() for the format.
     */
    public function get_license_info() {
        return Pro_License_Helper::get_license_info();
    }
}
