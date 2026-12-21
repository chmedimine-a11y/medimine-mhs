<?php
defined('ABSPATH') || exit;
add_action('after_setup_theme',function(){add_theme_support('title-tag');add_theme_support('post-thumbnails');add_theme_support('responsive-embeds');add_theme_support('html5',['search-form','gallery','caption','style','script']);register_nav_menus(['public'=>'Public website navigation']);});
add_action('wp_enqueue_scripts',function(){wp_enqueue_style('mhs-public',get_stylesheet_uri(),[], '1.3.0');});
// The homepage uses the existing WordPress login endpoint and MHS MFA checks.
add_action('template_redirect',function(){if(is_front_page()){nocache_headers();if(!defined('DONOTCACHEPAGE'))define('DONOTCACHEPAGE',true);}});
add_action('wp_enqueue_scripts',function(){
    if(!is_front_page())return;
    wp_enqueue_style('mhs-home',get_theme_file_uri('/assets/home.css'),['mhs-public'],'1.3.0');
    wp_enqueue_script('mhs-home',get_theme_file_uri('/assets/home.js'),[],'1.3.0',true);
});
