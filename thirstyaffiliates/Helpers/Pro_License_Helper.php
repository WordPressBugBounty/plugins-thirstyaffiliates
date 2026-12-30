<?php
namespace ThirstyAffiliates\Helpers;

if ( !defined( 'ABSPATH' ) ) exit; // Exit if accessed directly

/**
 * Reads and changes the ThirstyAffiliates Pro license.
 *
 * Pro talks to the Mothership API with the GroundLevel Mothership package.
 * This class gets the package services from the Pro container, so the license
 * is only handled by Pro. The one exception is Pro_Install_Helper, which
 * downloads Pro for a site that does not have it yet.
 *
 * Every method is safe to call when Pro is not active or is too old to have
 * a container.
 */
class Pro_License_Helper {

  const PLUGIN_CONNECTION  = 'ThirstyAffiliates_Pro\GroundLevel\Mothership\AbstractPluginConnection';
  const CREDENTIALS        = 'ThirstyAffiliates_Pro\GroundLevel\Mothership\Credentials';
  const LICENSE_MANAGER    = 'ThirstyAffiliates_Pro\GroundLevel\Mothership\Manager\LicenseManager';
  const ADDONS_MANAGER     = 'ThirstyAffiliates_Pro\GroundLevel\Mothership\Manager\AddonsManager';
  const ACTIVATION         = 'ThirstyAffiliates_Pro\GroundLevel\Mothership\Transients\ActivationTransient';
  const PRODUCTS           = 'ThirstyAffiliates_Pro\GroundLevel\Mothership\Api\Request\Products';

  /**
   * Get a service from the Pro container.
   *
   * @param string $class The class name of the service.
   * @return object|null The service, null if Pro can't provide it.
   */
  private static function service( $class ) {
    if ( ! Onboarding_Helper::is_pro_active() || ! method_exists( ThirstyAffiliates_Pro(), 'container' ) ) {
      return null;
    }

    try {
      $service = ThirstyAffiliates_Pro()->container()->get( $class );
    } catch ( \Throwable $e ) {
      return null;
    }

    return is_object( $service ) ? $service : null;
  }

  /**
   * Can the license be managed through Pro?
   *
   * @return bool
   */
  public static function is_available() {
    return self::service( self::LICENSE_MANAGER ) !== null && self::service( self::CREDENTIALS ) !== null;
  }

  /**
   * Can the current user change the license?
   *
   * On multisite the license belongs to the network, so a network admin is needed.
   * Pro has the same rule for its license forms.
   *
   * @return bool
   */
  public static function current_user_can_manage() {
    return current_user_can( is_multisite() ? 'manage_network_options' : 'manage_options' );
  }

  /**
   * Get the error for a user who is not allowed to change the license.
   *
   * @return \WP_Error
   */
  private static function permission_error() {
    return new \WP_Error( 'ta_license_forbidden', __( 'Sorry, you don\'t have permission to do this.', 'thirstyaffiliates' ) );
  }

  /**
   * Is the Pro license activated on this site?
   *
   * @return bool
   */
  public static function is_activated() {
    $connection = self::service( self::PLUGIN_CONNECTION );

    return $connection !== null && $connection->getLicenseActivationStatus();
  }

  /**
   * Get the details of the activated license.
   *
   * There are two caches in Pro. The license details are kept for a day and are fetched
   * again when that cache is empty. Reads from the API are kept for 60 seconds, so
   * refresh_activation() can still return details that are up to a minute old. The
   * onboarding waits 75 seconds for a checkout upgrade because of that.
   *
   * @return array|false {
   *     False if there is no activated license or the details can't be loaded.
   *
   *     @type array  $license_key      The 'license' key and its 'expires_at' date. The date is null if the license never expires.
   *     @type string $product_slug     The slug of the licensed edition.
   *     @type string $product_name     The name of the licensed edition.
   *     @type array  $user             The 'email' of the license owner.
   *     @type int    $activation_count The number of sites the license is activated on.
   *     @type int    $max_activations  The number of sites the license allows.
   *     @type string $url              The download URL of the licensed edition.
   * }
   */
  public static function get_license_info() {
    if ( ! Onboarding_Helper::is_pro_active() ) {
      return self::get_inactive_pro_license_info();
    }

    if ( self::is_old_pro() ) {
      return self::get_old_pro_license_info();
    }

    if ( ! self::is_activated() ) {
      return false;
    }

    $activation = self::service( self::ACTIVATION );

    if ( $activation !== null && $activation->licenseKey === '' ) {
      // Wait 15 minutes after a failed refresh, so a failing API is not asked on every page.
      if ( get_site_transient( 'ta_pro_license_sync_failed' ) ) {
        return false;
      }

      $activation = self::refresh_activation();

      if ( $activation === null || $activation->licenseKey === '' ) {
        set_site_transient( 'ta_pro_license_sync_failed', 1, 15 * MINUTE_IN_SECONDS );
      }
    }

    if ( $activation === null || $activation->licenseKey === '' ) {
      return false;
    }

    return array(
      'license_key'      => array(
        'license'    => $activation->licenseKey,
        'expires_at' => $activation->licenseExpiresAt !== '' ? $activation->licenseExpiresAt : null,
      ),
      'product_slug'     => $activation->productSlug,
      'product_name'     => $activation->productName,
      'user'             => array( 'email' => $activation->userEmail ),
      'activation_count' => $activation->prodActivationsUsed,
      'max_activations'  => $activation->prodActivationsAllowed,
      'url'              => $activation->downloadUrl,
    );
  }

  /**
   * Get the details of the license that Pro activated before the Pro plugin was deactivated.
   *
   * The license still belongs to the site then. ThirstyPay needs it, or it adds the fee
   * for a site with a valid license. Pro can't be asked, so the details come from the API
   * and are cached for a day.
   *
   * @return array|false False if Pro left no activated license or the details can't be loaded.
   */
  private static function get_inactive_pro_license_info() {
    // Pro saves these options. On multisite they are network options.
    $get_option  = is_multisite() ? 'get_site_option' : 'get_option';
    $license_key = Pro_Install_Helper::get_pro_constant( 'TAP_LICENSE_KEY' );
    $activated   = $get_option( 'tap_license_activated', '' );

    // Pro does not save the key when it comes from the constant.
    if ( $license_key === '' ) {
      $license_key = (string) $get_option( 'tap_slmw_license_key', '' );
    }

    // A legacy key starts with TAP- and is never active on the Mothership API, Pro has the same rule.
    if ( $license_key === '' || strpos( $license_key, 'TAP-' ) === 0 || empty( $activated ) || $activated === 'no' ) {
      return false;
    }

    $license_info = get_site_transient( 'ta_pro_license_info' );

    if ( is_array( $license_info ) && isset( $license_info['license_key']['license'] ) && $license_info['license_key']['license'] === $license_key ) {
      return $license_info;
    }

    // Wait 15 minutes after a failed request, so a failing API is not asked on every page.
    if ( get_site_transient( 'ta_pro_license_info_failed' ) ) {
      return false;
    }

    $license_info = Pro_Install_Helper::get_license_details( $license_key, Pro_Install_Helper::get_domain() );

    if ( is_wp_error( $license_info ) ) {
      set_site_transient( 'ta_pro_license_info_failed', 1, 15 * MINUTE_IN_SECONDS );

      return false;
    }

    self::cache_inactive_pro_license_info( $license_info );

    return $license_info;
  }

  /**
   * Save the license details for the time that the Pro plugin is deactivated.
   *
   * @param array $license_info The license details, see get_license_info().
   */
  private static function cache_inactive_pro_license_info( $license_info ) {
    // An expired license is checked again sooner, so a renewal is seen without a day of delay.
    $expires_at = isset( $license_info['license_key']['expires_at'] ) ? $license_info['license_key']['expires_at'] : null;
    $expired    = $expires_at !== null && strtotime( $expires_at ) && strtotime( $expires_at ) < time();

    set_site_transient( 'ta_pro_license_info', $license_info, $expired ? 15 * MINUTE_IN_SECONDS : DAY_IN_SECONDS );
    delete_site_transient( 'ta_pro_license_info_failed' );
  }

  /**
   * Keep the license details when the Pro plugin is deactivated.
   *
   * This runs while Pro is still loaded. Without it the details would have to come from
   * the API after the deactivation, and a failing API would make ThirstyPay add the fee.
   */
  public static function save_license_info_on_pro_deactivation() {
    $license_info = self::get_license_info();

    if ( is_array( $license_info ) && isset( $license_info['license_key']['license'] ) ) {
      self::cache_inactive_pro_license_info( $license_info );
    }
  }

  /**
   * Is Pro active but too old to have a container?
   *
   * The free plugin can be updated before Pro, so this pairing is possible.
   *
   * @return bool
   */
  public static function is_old_pro() {
    return Onboarding_Helper::is_pro_active() && ! method_exists( ThirstyAffiliates_Pro(), 'container' );
  }

  /**
   * Get the license details that an old Pro saved.
   *
   * Old Pro saves them in the tap_license_info transient when it checks for updates.
   * The transient has the same format as the array from get_license_info().
   * ThirstyPay needs it, or it adds the fee for sites with a valid license.
   *
   * @return array|false False if there is no activated license or the details can't be loaded.
   */
  private static function get_old_pro_license_info() {
    static $refreshed = false;

    $license_info = get_site_transient( 'tap_license_info' );

    if ( is_array( $license_info ) ) {
      return $license_info;
    }

    if ( $refreshed || get_site_transient( 'ta_old_pro_license_refresh' ) || ! method_exists( ThirstyAffiliates_Pro(), 'get_model' ) ) {
      return false;
    }

    // The transient has expired. Ask old Pro to check for updates, that saves it again.
    // Try this only once every 15 minutes, because it makes slow API requests when it fails.
    $refreshed = true;
    set_site_transient( 'ta_old_pro_license_refresh', 1, 15 * MINUTE_IN_SECONDS );

    try {
      $update = ThirstyAffiliates_Pro()->get_model( 'Update' );

      if ( is_object( $update ) && method_exists( $update, 'is_activated' ) && method_exists( $update, 'manually_queue_update' ) && $update->is_activated() ) {
        $update->manually_queue_update();
      }
    } catch ( \Throwable $e ) {
      // Old Pro saves the transient before the part that can fail, so still read it below.
    }

    $license_info = get_site_transient( 'tap_license_info' );

    return is_array( $license_info ) ? $license_info : false;
  }

  /**
   * Fetch the license details from the API again.
   *
   * @return object|null The fresh activation data, null if Pro can't provide it.
   */
  public static function refresh_activation() {
    $manager = self::service( self::LICENSE_MANAGER );

    if ( $manager === null ) {
      return null;
    }

    try {
      $manager->syncActivationTransient();
    } catch ( \Throwable $e ) {
      return null;
    }

    // The container makes a new object on each call, so this one has the saved data.
    return self::service( self::ACTIVATION );
  }

  /**
   * Activate a license key on this site.
   *
   * @param string $license_key     The license key.
   * @param bool   $install_edition Whether Pro also installs the edition of the license when a lower edition is installed.
   * @return true|\WP_Error
   */
  public static function activate( $license_key, $install_edition = true ) {
    if ( ! self::current_user_can_manage() ) {
      return self::permission_error();
    }

    $manager     = self::service( self::LICENSE_MANAGER );
    $credentials = self::service( self::CREDENTIALS );

    if ( $manager === null || $credentials === null ) {
      $message = self::is_old_pro()
        ? __( 'Please update ThirstyAffiliates Pro to the latest version, then activate your license key.', 'thirstyaffiliates' )
        : __( 'Please install and activate the latest version of ThirstyAffiliates Pro, then activate your license key in its License settings.', 'thirstyaffiliates' );

      return new \WP_Error( 'ta_pro_required', $message );
    }

    try {
      $result = $manager->activateLicense( (string) $license_key, $credentials->getDomain(), (bool) $install_edition );
    } catch ( \Throwable $e ) {
      return new \WP_Error( 'ta_license_activation_failed', wp_strip_all_tags( $e->getMessage() ) );
    }

    if ( ! $result->isSuccess() ) {
      return new \WP_Error( 'ta_license_activation_failed', wp_strip_all_tags( $result->getMessage() ) );
    }

    return true;
  }

  /**
   * Deactivate the license of this site.
   *
   * @return true|\WP_Error
   */
  public static function deactivate() {
    if ( ! self::current_user_can_manage() ) {
      return self::permission_error();
    }

    $manager     = self::service( self::LICENSE_MANAGER );
    $credentials = self::service( self::CREDENTIALS );

    if ( $manager === null || $credentials === null ) {
      $message = self::is_old_pro()
        ? __( 'Please update ThirstyAffiliates Pro to the latest version.', 'thirstyaffiliates' )
        : __( 'ThirstyAffiliates Pro is not active.', 'thirstyaffiliates' );

      return new \WP_Error( 'ta_pro_required', $message );
    }

    try {
      $license_key = (string) $credentials->getLicenseKey();
      $domain      = (string) $credentials->getDomain();

      if ( $license_key === '' || $domain === '' ) {
        return new \WP_Error( 'ta_license_not_found', __( 'There is no license to deactivate.', 'thirstyaffiliates' ) );
      }

      $result = $manager->deactivateLicense( $license_key, $domain );
    } catch ( \Throwable $e ) {
      return new \WP_Error( 'ta_license_deactivation_failed', wp_strip_all_tags( $e->getMessage() ) );
    }

    if ( ! $result->isSuccess() ) {
      return new \WP_Error( 'ta_license_deactivation_failed', wp_strip_all_tags( $result->getMessage() ) );
    }

    return true;
  }

  /**
   * Does the license give a higher edition than the installed one?
   *
   * @return bool
   */
  public static function is_incorrect_edition_installed() {
    $manager = self::service( self::LICENSE_MANAGER );

    try {
      return $manager !== null && $manager->isIncorrectEditionInstalled() !== false;
    } catch ( \Throwable $e ) {
      return false;
    }
  }

  /**
   * Install the edition of the license over the installed one.
   *
   * @return bool|\WP_Error True if the edition was installed, false if the installed edition is already correct.
   */
  public static function install_correct_edition() {
    if ( ! self::current_user_can_manage() || ! current_user_can( 'update_plugins' ) ) {
      return self::permission_error();
    }

    $manager = self::service( self::LICENSE_MANAGER );
    $info    = self::get_license_info();

    if ( $manager === null || ! $info || empty( $info['url'] ) ) {
      return new \WP_Error( 'ta_license_not_found', __( 'License data not found', 'thirstyaffiliates' ) );
    }

    if ( ! self::is_incorrect_edition_installed() ) {
      return false;
    }

    try {
      $result = $manager->installPluginSilently( $info['url'] );
    } catch ( \Throwable $e ) {
      return new \WP_Error( 'ta_edition_install_failed', wp_strip_all_tags( $e->getMessage() ) );
    }

    if ( ! $result->isSuccess() ) {
      return new \WP_Error( 'ta_edition_install_failed', wp_strip_all_tags( $result->getMessage() ) );
    }

    return true;
  }

  /**
   * Get the add-ons of the licensed product.
   *
   * An error is returned when the add-ons can't be loaded. That is not the same as a license
   * without add-ons, so the caller must not treat it as "upgrade required".
   *
   * @return object[]|\WP_Error The add-on products of the Mothership API, keyed by slug.
   *                            An add-on that the license can't download has no version.
   */
  public static function get_addons() {
    $manager = self::service( self::ADDONS_MANAGER );
    $addons  = array();

    // An old Pro has no add-ons list for the free plugin. With a license this is an error,
    // because it is not the same as a license without add-ons.
    if ( self::is_old_pro() ) {
      return self::get_license_info()
        ? new \WP_Error( 'ta_old_pro', __( 'Please update ThirstyAffiliates Pro to the latest version to install add-ons.', 'thirstyaffiliates' ) )
        : $addons;
    }

    // Without an activated license there are no add-ons to install.
    if ( $manager === null || ! self::is_activated() ) {
      return $addons;
    }

    try {
      $list = $manager->getAddons();
    } catch ( \Throwable $e ) {
      return self::addons_error();
    }

    if ( ! is_array( $list ) ) {
      return self::addons_error();
    }

    // Pro gives an empty list for a failed request too, so check which one it is.
    if ( empty( $list ) && self::is_addons_request_failing() ) {
      return self::addons_error();
    }

    foreach ( $list as $addon ) {
      if ( is_object( $addon ) && ! empty( $addon->slug ) ) {
        $addons[ $addon->slug ] = $addon;
      }
    }

    return $addons;
  }

  /**
   * Is the API down or unreachable for the add-ons of the installed product?
   *
   * @return bool
   */
  private static function is_addons_request_failing() {
    $products   = self::service( self::PRODUCTS );
    $connection = self::service( self::PLUGIN_CONNECTION );

    if ( $products === null || $connection === null ) {
      return false;
    }

    try {
      $response = $products->getRelations( (string) $connection->productId, array( 'per_page' => 1 ) );

      // Pro reports a failed connection as status 500. A 4xx answer is not a failure of the API,
      // for example the license expired. The user then gets the upgrade offer as before.
      return $response->isError() && (int) $response->statusCode >= 500;
    } catch ( \Throwable $e ) {
      return true;
    }
  }

  /**
   * Get the error for add-ons that can't be loaded.
   *
   * @return \WP_Error
   */
  private static function addons_error() {
    return new \WP_Error( 'ta_addons_not_loaded', __( 'The add-ons could not be loaded. Please try again.', 'thirstyaffiliates' ) );
  }
}
