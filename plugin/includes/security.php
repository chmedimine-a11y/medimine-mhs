<?php
namespace MHS;
defined('ABSPATH') || exit;

function session_key(): string { return 'mhs_mfa_'.hash_hmac('sha256',get_current_user_id().':'.wp_get_session_token(),wp_salt('auth')); }
function secrets_token(): string { return rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'='); }
function mfa_required(): bool { return (bool)get_option('mhs_require_mfa',true); }
function verified(): bool {
    if(!mfa_required())return is_user_logged_in();
    return !staff() || (get_current_user_id()>0 && (bool)get_transient(session_key()));
}
function auth_required(): void {
    need(is_user_logged_in(),'Sign in to MHS.',401);
    need(verified(),'Staff authenticator verification is required.',403);
}
function base32(string $bytes): string {
    $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits=''; $out='';
    foreach(str_split($bytes) as $byte) $bits.=str_pad(decbin(ord($byte)),8,'0',STR_PAD_LEFT);
    foreach(str_split($bits,5) as $part) $out.=$alphabet[bindec(str_pad($part,5,'0'))];
    return $out;
}
function totp(string $secret,int $step): string {
    $digest=hash_hmac('sha1',pack('N2',0,$step),$secret,true); $offset=ord($digest[19])&15;
    $number=unpack('N',substr($digest,$offset,4))[1]&0x7fffffff;
    return str_pad((string)($number%1000000),6,'0',STR_PAD_LEFT);
}
function throttle_key(string $purpose): string { return 'mhs_limit_'.hash_hmac('sha256',$purpose.':'.($_SERVER['REMOTE_ADDR']??''),wp_salt('auth')); }
function throttle(string $purpose,int $max=8): void {
    $key=throttle_key($purpose); $count=(int)get_transient($key);
    need($count<$max,'Too many attempts. Wait 15 minutes.',429);
    set_transient($key,$count+1,900);
}
add_filter('xmlrpc_enabled','__return_false');
add_filter('wp_is_application_passwords_available','__return_false');
add_filter('auth_cookie_expiration',fn()=>1800);
add_filter('rest_endpoints',function($routes){ unset($routes['/wp/v2/users'],$routes['/wp/v2/users/(?P<id>[\\d]+)']); return $routes; });
add_filter('check_password',function($valid,$password,$hash,$user_id){
    if(str_starts_with($hash,'argon2$')) {
        $valid=password_verify($password,substr($hash,6));
        if($valid && $user_id) wp_set_password($password,$user_id);
    } elseif(str_starts_with($hash,'pbkdf2_sha256$')) {
        $parts=explode('$',$hash);
        $valid=count($parts)===4 && hash_equals($parts[3],base64_encode(hash_pbkdf2('sha256',$password,$parts[2],(int)$parts[1],32,true)));
        if($valid && $user_id) wp_set_password($password,$user_id);
    }
    return $valid;
},10,4);
add_filter('authenticate',function($user,$username){
    if(!$username) return $user;
    if((int)get_transient(throttle_key('login:'.strtolower($username)))>=8) return new \WP_Error('mhs_throttle','Too many attempts. Wait 15 minutes.');
    return $user;
},5,2);
add_filter('wp_authenticate_user',function($user){return get_user_meta($user->ID,'mhs_disabled',true)?new \WP_Error('mhs_disabled','This account is inactive.'):$user;});
add_action('wp_login_failed',function($username){ $key=throttle_key('login:'.strtolower($username));set_transient($key,(int)get_transient($key)+1,900); });
add_action('wp_login',function($username){ delete_transient(throttle_key('login:'.strtolower($username))); },10,1);
add_filter('login_redirect',function($redirect,$requested,$user){
    if(!($user instanceof \WP_User))return $redirect;
    $target=wp_validate_redirect((string)$requested,home_url('/portal/'));
    if(user_can($user,'manage_options') && str_starts_with($target,admin_url()))return $target;
    // The portal opens the right page for the account. A partner who came from the HAO portal continues there.
    return $target===home_url('/partner-connect/')?$target:home_url('/portal/');
},10,3);
// A failed sign-in returns to the first page instead of the plain WordPress screen.
add_action('wp_login_failed',function($username,$error=null){
    if(empty($_POST['mhs_front']) || headers_sent())return;
    $reason=['mhs_throttle'=>'wait','mhs_disabled'=>'inactive'][$error instanceof \WP_Error?$error->get_error_code():'']??'failed';
    wp_safe_redirect(add_query_arg(array_filter(['login'=>$reason,'next'=>($_POST['redirect_to']??'')===home_url('/partner-connect/')?'partner':'']),home_url('/')),303);exit;
},99,2);
add_action('admin_init',function(){
    if(is_user_logged_in() && staff() && !verified() && !defined('WP_CLI')) { if(wp_doing_ajax())wp_send_json_error(['message'=>'Staff authenticator verification is required.'],403);wp_safe_redirect(home_url('/mhs-authenticator/'.(current_user_can('manage_options')?'?next=admin':'')));exit; }
});
add_filter('rest_authentication_errors',function($error){
    if($error) return $error;
    if(is_user_logged_in() && staff() && !verified()) return new \WP_Error('mhs_mfa','Staff authenticator verification is required.',['status'=>403]);
    return $error;
});
add_action('template_redirect',function(){
    $path=trim((string)parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH),'/');
    if(in_array($path,['portal','workspace','mhs-authenticator','activate'],true)) {
        nocache_headers(); if(!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE',true);
        header('Referrer-Policy: no-referrer'); header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff'); header('X-Robots-Tag: noindex, nofollow');
    }
    if($path==='login') { wp_safe_redirect(home_url('/'));exit; }
    if($path==='health') {wp_send_json(['status'=>'ok','application'=>'MHS','platform'=>'WordPress','version'=>'1.0.0'],200);}
    if($path==='workspace') { wp_safe_redirect(home_url('/portal/'));exit; }
    if($path==='portal' && !is_user_logged_in()) { wp_safe_redirect(home_url('/'));exit; }
    if($path==='portal' && !verified()) { wp_safe_redirect(home_url('/mhs-authenticator/'));exit; }
    if($path==='mhs-authenticator') { security_page('mfa');exit; }
    if($path==='activate') { security_page('activate');exit; }
});
function security_page(string $mode): void {
    if($mode==='mfa' && !is_user_logged_in()) { wp_safe_redirect(home_url('/'));exit; }
    if($mode==='mfa' && !mfa_required()) {
        wp_safe_redirect(($_GET['next']??'')==='admin' && current_user_can('manage_options')?admin_url():home_url('/portal/'));exit;
    }
    $error='';$secret='';
    if($mode==='mfa') {
        $stored=get_user_meta(get_current_user_id(),'mhs_totp',true);
        $device=$stored?unseal($stored):['hex'=>bin2hex(random_bytes(20)),'confirmed'=>false,'last_step'=>-1];
        if(!$stored) update_user_meta(get_current_user_id(),'mhs_totp',seal($device));
        if(empty($device['confirmed'])) $secret=base32(hex2bin($device['hex']));
    }
    if($_SERVER['REQUEST_METHOD']==='POST') {
        try {
            need(wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce']??'')),'mhs_'.$mode)!==false,'Page expired. Reload and retry.',403);
            throttle($mode.':'.get_current_user_id());
            if($mode==='mfa') {
                $token=(string)($_POST['token']??'');$matched=null;
                for($step=intdiv(time(),30)-1;$step<=intdiv(time(),30)+1;$step++) if($step>(int)($device['last_step']??-1) && preg_match('/^\d{6}$/D',$token) && hash_equals(totp(hex2bin($device['hex']),$step),$token)) $matched=$step;
                need($matched!==null,'The authenticator code was not accepted.');
                $device['confirmed']=true;$device['last_step']=$matched;
                update_user_meta(get_current_user_id(),'mhs_totp',seal($device));
                set_transient(session_key(),true,1800);
                atomic(fn()=>event('account.mfa_verified'));
                wp_safe_redirect(($_GET['next']??'')==='admin' && current_user_can('manage_options')?admin_url():home_url('/portal/'));exit;
            }
            $code=trim((string)wp_unslash($_POST['code']??''));
            $hash=hash('sha256',$code);$account=null;
            foreach(get_users(['meta_key'=>'mhs_activation_hash','meta_value'=>$hash,'number'=>2]) as $candidate) {
                if((int)get_user_meta($candidate->ID,'mhs_activation_expires',true)>time()) $account=$candidate;
            }
            need($account instanceof \WP_User,'This enrollment code is invalid, expired or used.');
            $password=(string)wp_unslash($_POST['password']??'');
            need(strlen($password)>=12 && strlen($password)<=200 && !ctype_digit($password),'Choose a password of 12–200 characters that is not entirely numeric.');
            need($password===(string)wp_unslash($_POST['confirm_password']??''),'Passwords do not match.');
            global $wpdb;
            $lock='mhs-enroll-'.$account->ID;
            need((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,5)',$lock))===1,'Enrollment is busy.',409);
            try {
                need(hash_equals((string)get_user_meta($account->ID,'mhs_activation_hash',true),$hash),'Enrollment code already used.');
                wp_set_password($password,$account->ID);delete_user_meta($account->ID,'mhs_activation_hash');delete_user_meta($account->ID,'mhs_activation_expires');
            } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
            wp_set_current_user($account->ID);wp_set_auth_cookie($account->ID,false,is_ssl());
            atomic(fn()=>event('account.enrolled'));
            wp_safe_redirect(home_url(mfa_required()?'/mhs-authenticator/':'/portal/'));exit;
        } catch(Failure $failure) { $error=$failure->getMessage(); }
    }
    global $wp_query;$wp_query->is_404=false;
    add_filter('pre_get_document_title',fn()=>($mode==='mfa'?'Secure your account':'Activate your account').' · MHS');
    status_header(200); get_header();
    echo '<main id="main" class="site-main"><div class="mhs-auth"><p class="welcome-kicker">MEDIMINE HEALTH SYSTEM</p><h1>'.($mode==='mfa'?'Secure your account':'Activate your MHS account').'</h1>';
    if($error) echo '<p role="alert" class="mhs-error">'.esc_html($error).'</p>';
    echo '<form method="post">';wp_nonce_field('mhs_'.$mode);
    if($mode==='mfa') {
        if($secret) echo '<p>In your authenticator choose “Enter a setup key”. Account: MHS · '.esc_html(wp_get_current_user()->user_login).'</p><code class="mhs-secret">'.esc_html($secret).'</code><p>Keep this key private.</p>';
        echo '<label>Authenticator code<input name="token" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required></label>';
    } else {
        echo '<label>Private enrollment code<input type="password" name="code" autocomplete="off" required></label><label>New password<input type="password" name="password" minlength="12" autocomplete="new-password" required></label><label>Repeat password<input type="password" name="confirm_password" autocomplete="new-password" required></label>';
    }
    echo '<button type="submit">'.($mode==='mfa'?'Verify and continue':'Set password').'</button></form></div></main>';get_footer();
}
