<?php if(!defined('ABSPATH')) {die('You are not allowed to call this page directly.');} ?>

<?php 
use ThirstyAffiliates\Helpers\Onboarding_Helper;
use ThirstyAffiliates\Helpers\Authenticator_Helper;
use ThirstyAffiliates\Helpers\Pro_License_Helper;

// The license can only be managed here when Pro is active.
$li = Onboarding_Helper::is_pro_active() ? Pro_License_Helper::get_license_info() : false;

if(!empty($li)): 
?>
<div id="ta-wizard-license-wrapper" class="ta-hidden">
  <h2 class="ta-wizard-step-title"><?php esc_html_e('Your License', 'thirstyaffiliates'); ?></h2>
  <?php require_once $this->_constants->VIEWS_ROOT_PATH() . 'admin/onboarding/active_license.php'; ?>
</div>
<?php else: ?>
  <h2 class="ta-wizard-step-title"><?php esc_html_e('Activate License', 'thirstyaffiliates'); ?></h2>
  <p class="ta-wizard-step-description"><?php esc_html_e("Let's kick things off by activating your license.", 'thirstyaffiliates'); ?></p>

  <div class="ta-wizard-button-group">
    <a href="<?php echo esc_url(Authenticator_Helper::get_auth_connect_url(admin_url('options.php?page=thirstyaffiliates_onboarding&step=1'), array('onboarding' => 'true'))); ?>" class="ta-wizard-button-blue"><?php esc_html_e('Activate', 'thirstyaffiliates'); ?></a>

    <?php if( ! Onboarding_Helper::is_pro_active() ) : ?>
    <button type="button" class="ta-wizard-button-link ta-wizard-go-to-step" data-step="2" data-context="skip"><span><?php esc_html_e('Skip', 'thirstyaffiliates'); ?></span></button>
    <?php endif; ?>
  </div>

 

  <?php if(isset($_GET['license_error'])) : ?>
    <div class="notice notice-error inline">
      <p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['license_error']))); ?></p>
    </div>
  <?php endif; ?>
<?php endif; ?>
