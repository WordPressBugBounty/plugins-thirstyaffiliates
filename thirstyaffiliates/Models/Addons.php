<?php

namespace ThirstyAffiliates\Models;

use ThirstyAffiliates\Abstracts\Abstract_Main_Plugin_Class;

use ThirstyAffiliates\Interfaces\Model_Interface;

use ThirstyAffiliates\Helpers\Plugin_Constants;
use ThirstyAffiliates\Helpers\Helper_Functions;
use ThirstyAffiliates\Helpers\Onboarding_Helper;
use ThirstyAffiliates\Helpers\Pro_License_Helper;

/**
 * Model that houses the logic for Addons
 *
 * @since 3.0.0
 */
class Addons implements Model_Interface {

    /*
    |--------------------------------------------------------------------------
    | Class Properties
    |--------------------------------------------------------------------------
    */

    /**
     * Property that holds the single main instance of Addons.
     *
     * @since 3.0.0
     * @access private
     * @var Addons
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

        $this->_constants        = $constants;
        $this->_helper_functions = $helper_functions;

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
     * @return Addons
     */
    public static function get_instance( Abstract_Main_Plugin_Class $main_plugin , Plugin_Constants $constants , Helper_Functions $helper_functions ) {

        if ( !self::$_instance instanceof self )
            self::$_instance = new self( $main_plugin , $constants , $helper_functions );

        return self::$_instance;

    }

    /**
     * Execute shortcodes class.
     *
     * @since 3.0.0
     * @access public
     */
    public function run() {
        $this->hooks();
    }

    /**
    * Register hooks.
    */
    private function hooks() {
        add_action('admin_enqueue_scripts', array($this, 'enqueue_scripts'));
        add_action('in_admin_header', array($this, 'hide_admin_notices'), 9999);
    }

    /**
     * Enqueue the styles of the Add-ons page.
     *
     * @param string $hook The current admin page.
     */
    public function enqueue_scripts($hook) {

        if(preg_match('/_page_thirstyaffiliates-addons$/', $hook)) {
          wp_enqueue_style('ta-addons-css', $this->_constants->CSS_ROOT_URL() . 'admin/addons.css', array(), $this->_constants->VERSION());
        }
    }

    /**
     * Remove the admin notices from the lite Add-ons page.
     *
     * The notices would be hidden behind the blurred screen there. ThirstyAffiliates Pro
     * shows its own Add-ons page, so its notices are kept.
     */
    public function hide_admin_notices() {
        if(Onboarding_Helper::is_pro_active()) {
          return;
        }

        $screen = get_current_screen();

        if(!$screen || $screen->id != 'thirstylink_page_thirstyaffiliates-addons') {
          return;
        }

        remove_all_actions('admin_notices');
        remove_all_actions('all_admin_notices');
    }

    /**
     * Render the lite Add-ons page.
     *
     * ThirstyAffiliates Pro replaces this page with its own Add-ons page.
     * An old Pro can't do that, so it gets a notice to update instead of the upgrade offer.
     */
    public function route() {
        if(Pro_License_Helper::is_old_pro()) {
          ?>
          <div class="wrap">
            <h2><?php esc_html_e('ThirstyAffiliates Add-ons', 'thirstyaffiliates'); ?></h2>
            <div class="notice notice-warning inline">
              <p><?php esc_html_e('Please update ThirstyAffiliates Pro to the latest version to manage your add-ons.', 'thirstyaffiliates'); ?></p>
            </div>
          </div>
          <?php
          return;
        }

        $section_title = esc_html__('Add-ons', 'thirstyaffiliates');
        $upgrade_link = 'https://thirstyaffiliates.com/pricing?utm_source=plugin_admin&utm_medium=link&utm_campaign=addons&utm_content=pro_features';

        require_once($this->_constants->VIEWS_ROOT_PATH() . '/admin/addons/addon-page-lite.php');
    }
}
