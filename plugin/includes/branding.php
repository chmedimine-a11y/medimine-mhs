<?php
namespace MHS;
defined('ABSPATH') || exit;

function logo_url(): string { return plugins_url('assets/medimine-logo-480.webp',MHS_PLUGIN_DIR.'/mhs-core.php'); }
function icon_url(): string { return plugins_url('assets/medimine-icon-192.png',MHS_PLUGIN_DIR.'/mhs-core.php'); }
function logo_html(string $class='mhs-official-logo'): string {
    return '<img class="'.esc_attr($class).'" src="'.esc_url(logo_url()).'" alt="Medimine" width="2127" height="1589" style="object-fit:contain">';
}
function document_brand(): string {
    return '<img src="'.esc_attr(MHS_PLUGIN_DIR.'/assets/medimine-logo.png').'" alt="Medimine" width="120"><h1>Medimine Health System</h1>';
}
add_filter('login_headerurl',fn()=>home_url('/'));
add_filter('login_headertext',fn()=>'Medimine Health System');
add_action('login_enqueue_scripts',function(){
    echo '<style>#login h1 a{background-image:url('.esc_url(logo_url()).');background-size:contain;background-position:center;width:180px;height:135px}body.login{background:#eef8fb}</style>';
});
add_filter('get_site_icon_url',fn($url)=>icon_url());
add_action('login_footer',function(){if(!is_user_logged_in())echo '<p style="text-align:center"><a href="'.esc_url(home_url('/sign-up/')).'">Create a patient account</a></p>';});
add_action('admin_bar_menu',function($bar){
    $bar->remove_node('wp-logo');
    $bar->add_node(['id'=>'mhs-brand','title'=>'<img src="'.esc_url(logo_url()).'" alt="Medimine" style="width:40px;height:28px;object-fit:contain;vertical-align:middle;background:white;border-radius:3px"> <span>MHS</span>','href'=>home_url('/portal/')]);
},11);
