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
        "form-action 'self'",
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

/**
 * One-time WordPress core update to 7.2 (requested 2026-12-21), done the same way as
 * tools/update_core.php: the official Core_Upgrader, then the database upgrade.
 * Runs only inside the cron container (php wp-cron.php, CLI), once; the result is kept
 * in the mhs_core_update_result option. Safe to delete after the update.
 */
const CORE_TARGET='7.2';
add_action('init',function(){
    if(PHP_SAPI!=='cli' || !wp_doing_cron())return;
    if(version_compare(get_bloginfo('version'),CORE_TARGET,'>='))return;
    if(!add_option('mhs_core_update_started_2',time(),'',false))return;
    $result='started';
    $diag=function(){
        $out=[];
        foreach([ABSPATH,WP_CONTENT_DIR,WP_CONTENT_DIR.'/upgrade',ABSPATH.'wp-admin',ABSPATH.'wp-includes',ABSPATH.'wp-admin/includes',get_temp_dir()] as $path){
            $out[]=str_replace(ABSPATH,'/',$path).'='.(file_exists($path)?(@fileowner($path)).':'.substr(sprintf('%o',@fileperms($path)),-4).(is_writable($path)?':w':':ro'):'missing');
        }
        return 'uid='.(function_exists('posix_geteuid')?posix_geteuid():'?').' '.implode(' ',$out);
    };
    try{
        // A folder left by an earlier update run as root blocks the web user: move it aside.
        $upgrade=WP_CONTENT_DIR.'/upgrade';
        if(is_dir($upgrade) && !is_writable($upgrade))@rename($upgrade,WP_CONTENT_DIR.'/upgrade-old-'.time());
        add_filter('filesystem_method',fn()=>'direct');
        add_filter('pre_wp_mail','__return_true');
        require_once ABSPATH.'wp-admin/includes/update.php';
        require_once ABSPATH.'wp-admin/includes/file.php';
        require_once ABSPATH.'wp-admin/includes/misc.php';
        require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
        wp_version_check([],true);
        $target=null;
        foreach((array)get_core_updates() as $update)if(isset($update->current) && $update->current===CORE_TARGET && ($update->locale??'en_US')==='en_US')$target=$update;
        if(!$target)throw new \RuntimeException('WordPress '.CORE_TARGET.' is not offered by the update API.');
        $upgraded=(new \Core_Upgrader(new \Automatic_Upgrader_Skin()))->upgrade($target);
        if(is_wp_error($upgraded))throw new \RuntimeException($upgraded->get_error_message());
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        wp_upgrade();
        remove_version_files();
        $result='ok '.$upgraded;
    }catch(\Throwable $e){
        $result='failed: '.$e->getMessage().' | '.$diag();
    }
    update_option('mhs_core_update_result',$result,false);
},99);
