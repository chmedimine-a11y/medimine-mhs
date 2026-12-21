<?php
defined('ABSPATH') || exit;
add_action('after_setup_theme',function(){add_theme_support('title-tag');add_theme_support('post-thumbnails');add_theme_support('responsive-embeds');add_theme_support('html5',['search-form','gallery','caption','style','script']);register_nav_menus(['public'=>'Public website navigation']);});
// One design for every public page: the homepage styles (home.css) load site-wide.
add_action('wp_enqueue_scripts',function(){
    wp_enqueue_style('mhs-public',get_stylesheet_uri(),[], '1.4.0');
    wp_enqueue_style('mhs-home',get_theme_file_uri('/assets/home.css'),['mhs-public'],'1.4.0');
    if(is_front_page())wp_enqueue_script('mhs-home',get_theme_file_uri('/assets/home.js'),[],'1.4.0',true);
});
add_filter('body_class',function($classes){$classes[]='mhs-home';return $classes;});
// The homepage uses the existing WordPress login endpoint and MHS MFA checks.
add_action('template_redirect',function(){if(is_front_page()){nocache_headers();if(!defined('DONOTCACHEPAGE'))define('DONOTCACHEPAGE',true);}});
// "About … – MHS" instead of repeating the full site name in every tab title.
add_filter('document_title_parts',function($parts){if(!is_front_page() && isset($parts['site']))$parts['site']='MHS';return $parts;});

/** Main navigation shared by the homepage and every inner page. */
function mhs_nav_links(): array {
    return ['about'=>'About','pharmacy'=>'Pharmacy','contact'=>'Contact'];
}
function mhs_nav_html(string $class='welcome-nav'): string {
    $out='<nav class="'.esc_attr($class).'" aria-label="Main navigation">';
    foreach(mhs_nav_links() as $slug=>$label){
        $current=is_page($slug)?' aria-current="page"':'';
        $out.='<a href="'.esc_url(home_url('/'.$slug.'/')).'"'.$current.'>'.esc_html($label).'</a>';
    }
    return $out.'</nav>';
}
/** Footer links: main pages plus the legal pages once they are published. */
function mhs_footer_html(): string {
    $links=mhs_nav_links();
    foreach(['privacy-policy'=>'Privacy Policy','terms-of-use'=>'Terms of Use'] as $slug=>$label){
        $page=get_page_by_path($slug);
        if($page && get_post_status($page)==='publish')$links[$slug]=$label;
    }
    $out='<footer class="welcome-footer">'.\MHS\logo_html('mhs-footer-logo').'<span>© '.esc_html(wp_date('Y')).' Medimine Health System</span><nav class="welcome-footer-links" aria-label="Website information">';
    foreach($links as $slug=>$label)$out.='<a href="'.esc_url(home_url('/'.$slug.'/')).'">'.esc_html($label).'</a>';
    return $out.'</nav></footer>';
}
