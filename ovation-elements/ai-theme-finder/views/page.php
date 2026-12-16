<?php if (!defined('ABSPATH')) { exit; } ?>
<div class="wrap">
<?php /* Notices are moved here by WP, above the finder, instead of inside the hero. */ ?>
<h1 class="screen-reader-text"><?php esc_html_e('AI Theme Finder', 'ovation-elements'); ?></h1>
<hr class="wp-header-end">
<div class="ovsb-app" id="ovsb-app">

  <section class="ovsb-hero">
    <?php
    // Drop the Ovation Themes logo at ai-theme-finder/assets/ovation-themes-logo.svg (or .png) to replace the fallback.
    $ova_logo_url = OVA_ELEMS_URL . 'assets/images/logo.png';
    foreach (['svg', 'png'] as $ova_ext) {
        if (file_exists(dirname(__DIR__) . '/assets/ovation-themes-logo.' . $ova_ext)) {
            $ova_logo_url = plugin_dir_url(dirname(__DIR__) . '/index.php') . 'assets/ovation-themes-logo.' . $ova_ext;
            break;
        }
    }
    ?>
    <div class="ovsb-logo">
      <img src="<?php echo esc_url($ova_logo_url); ?>" alt="<?php esc_attr_e('Ovation Themes', 'ovation-elements'); ?>">
      <em><?php esc_html_e('AI Theme Finder', 'ovation-elements'); ?></em>
    </div>
    <h2 class="ovsb-title"><?php esc_html_e('Describe your website. We\'ll find the perfect theme.', 'ovation-elements'); ?></h2>
    <p class="sub"><?php esc_html_e('Tell us what your site is about and what it needs. We search the Ovation Themes catalog for free and premium themes built for it.', 'ovation-elements'); ?></p>

    <form class="ovsb-prompt" id="ovsb-form">
      <label for="ovsb-query" class="screen-reader-text"><?php esc_html_e('Describe your website', 'ovation-elements'); ?></label>
      <textarea id="ovsb-query" rows="2" placeholder="<?php esc_attr_e('e.g. Best theme for my sports website', 'ovation-elements'); ?>"></textarea>
      <button class="ovsb-btn ovsb-btn-primary" id="ovsb-submit" type="submit">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l1.9 5.8L20 11l-6.1 2.2L12 19l-1.9-5.8L4 11l6.1-2.2z"/></svg>
        <span><?php esc_html_e('Find my themes', 'ovation-elements'); ?></span>
      </button>
    </form>

    <div class="ovsb-chips" id="ovsb-chips">
      <?php foreach (['Sports website', 'Fitness gym', 'Restaurant with online menu', 'Law firm', 'Online clothing store', 'Medical clinic'] as $chip) : ?>
        <button type="button" class="ovsb-chip"><?php echo esc_html($chip); ?></button>
      <?php endforeach; ?>
    </div>
    <div class="ovsb-privacy"><?php esc_html_e('Your description is sent to ovationthemes.com to find matching themes.', 'ovation-elements'); ?></div>
  </section>

  <div id="ovsb-results" hidden>
    <div class="ovsb-toolbar">
      <div class="ovsb-understood" id="ovsb-understood"></div>
      <div class="ovsb-tabs" role="tablist" id="ovsb-tabs">
        <button class="active" data-filter="all" role="tab" aria-selected="true"><?php esc_html_e('All', 'ovation-elements'); ?></button>
        <button data-filter="free" role="tab" aria-selected="false"><?php esc_html_e('Free', 'ovation-elements'); ?></button>
        <button data-filter="premium" role="tab" aria-selected="false"><?php esc_html_e('Premium', 'ovation-elements'); ?></button>
      </div>
    </div>
    <div id="ovsb-grid" class="ovsb-grid"></div>
    <div id="ovsb-sentinel"></div>
    <div id="ovsb-status"></div>
  </div>
</div>
<div class="ovsb-toast" id="ovsb-toast" role="status" aria-live="polite"></div>
</div>
