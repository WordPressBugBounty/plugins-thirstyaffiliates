<?php if(!defined('ABSPATH')) {die('You are not allowed to call this page directly.');} ?>

<?php
// The same rule as the license step: the license is only shown when Pro is active.
$li = \ThirstyAffiliates\Helpers\Onboarding_Helper::is_pro_active() ? \ThirstyAffiliates\Helpers\Pro_License_Helper::get_license_info() : false;
?>

<?php if(!$li): ?>
  <div id="ta-wizard-license-nav-skip">
    <button type="button" class="ta-wizard-button-link ta-wizard-go-to-step" data-step="2" data-context="skip"><span><?php esc_html_e('Skip', 'thirstyaffiliates'); ?></span></button>
  </div>
<?php else: ?>
  <div id="ta-wizard-license-nav-continue">
    <button type="button" class="ta-wizard-button-blue ta-wizard-go-to-step" data-step="2" data-context="continue"><?php esc_html_e('Continue', 'thirstyaffiliates'); ?></button>
  </div>
<?php endif; ?>