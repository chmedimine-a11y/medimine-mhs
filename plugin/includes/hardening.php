<?php
namespace MHS;
defined('ABSPATH') || exit;

/**
 * Security upkeep that needs no server access:
 * - HTTPS-only (HSTS), Content-Security-Policy and Permissions-Policy headers
 * - no WordPress version in the page head, no third-party emoji script
 * - removes WordPress's readme.html / license.txt files, which reveal the version
 * - lets WordPress install minor (security) core releases by itself. AUTOMATIC_UPDATER_DISABLED
 *   in compose.yml stays as it is; this filter takes precedence for core only. Major versions are
 *   still installed by an administrator from Dashboard > Updates.
 */
function csp(): string {
    return implode('; ',[
        "default-src 'self'",
        "script-src 'self' 'unsafe-inline'",
        "style-src 'self' 'unsafe-inline'",
        "img-src 'self' data:",
        "font-src 'self' data:",
        "connect-src 'self'",
        "object-src 'none'",
        "base-uri 'self'",
        // Chrome also applies this to the redirects after a form, and a partner's sign-in continues to the HAO portal.
        "form-action 'self'".(hao_url()===''?'':' '.hao_url()),
        "frame-ancestors 'none'",
    ]);
}
function security_headers(bool $with_csp): void {
    if(headers_sent())return;
    if(is_ssl())header('Strict-Transport-Security: max-age=31536000');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    header('X-Content-Type-Options: nosniff');
    if($with_csp)header('Content-Security-Policy: '.csp());
}
// Public pages and the sign-in screens get the full policy; wp-admin gets HSTS and the rest only.
add_action('send_headers',fn()=>security_headers(true));
add_action('login_init',fn()=>security_headers(true));
add_action('admin_init',fn()=>security_headers(false));

remove_action('wp_head','wp_generator');
add_filter('the_generator','__return_empty_string');
remove_action('wp_head','print_emoji_detection_script',7);
remove_action('wp_print_styles','print_emoji_styles');
remove_action('admin_print_scripts','print_emoji_detection_script');
remove_action('admin_print_styles','print_emoji_styles');
add_filter('emoji_svg_url','__return_false');

function remove_version_files(): void {
    foreach(['readme.html','license.txt','wp-config-sample.php'] as $file){
        $path=ABSPATH.$file;
        if(is_file($path))@unlink($path);
    }
}
// Check at most once a day, and right after a core update puts the files back.
add_action('init',function(){
    if(get_transient('mhs_version_files_checked'))return;
    set_transient('mhs_version_files_checked',1,DAY_IN_SECONDS);
    remove_version_files();
});
add_action('_core_updated_successfully',__NAMESPACE__.'\\remove_version_files');

add_filter('automatic_updater_disabled','__return_false',100);
add_filter('allow_minor_auto_core_updates','__return_true',100);
add_filter('allow_major_auto_core_updates','__return_false',100);
add_filter('auto_update_plugin','__return_false',100);
add_filter('auto_update_theme','__return_false',100);
// No Gravatar: it would send a hash of each user's email to an outside service.
add_filter('option_show_avatars','__return_false');

