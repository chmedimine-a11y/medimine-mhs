<?php defined('ABSPATH') || exit; ?><!doctype html><html <?php language_attributes(); ?>><head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width,initial-scale=1"><?php wp_head(); ?></head><body <?php body_class(); ?>><?php wp_body_open(); ?><a class="skip-link" href="#main">Skip to content</a>
<header class="welcome-header">
    <a class="welcome-brand" href="<?php echo esc_url(home_url('/')); ?>" aria-label="Medimine Health System home"><?php echo \MHS\logo_html('welcome-official-logo'); ?></a>
    <p class="welcome-motto">Ethical practice, Health for all.</p>
    <?php echo mhs_nav_html(); ?>
    <a class="welcome-account" href="<?php echo esc_url(is_user_logged_in()?home_url('/portal/'):home_url('/')); ?>"><?php echo is_user_logged_in()?'My workspace':'Sign in'; ?> <span aria-hidden="true">→</span></a>
</header>
