<?php defined('ABSPATH') || exit;get_header(); ?><main id="main" class="site-main"><?php
if(have_posts()):while(have_posts()):the_post();
    if(has_shortcode(get_the_content(),'mhs_portal')){the_content();continue;}
    echo '<article class="mhs-page-card"><p class="welcome-kicker">MEDIMINE HEALTH SYSTEM</p><h1>'.esc_html(get_the_title()).'</h1><div class="mhs-page-body">';the_content();echo '</div></article>';
endwhile;else: ?><article class="mhs-page-card"><p class="welcome-kicker">MEDIMINE HEALTH SYSTEM</p><h1>Page not found</h1><p>This page does not exist or has moved.</p><p><a class="welcome-submit mhs-inline-button" href="<?php echo esc_url(home_url('/')); ?>">Go to MHS home</a></p></article><?php endif; ?></main><?php get_footer(); ?>
