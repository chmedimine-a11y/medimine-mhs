<?php
namespace MHS;
defined('ABSPATH') || exit;

/** Public registration creates an unlinked patient account, never a staff assignment. */
function register_patient_account(array $input): int {
    $name=sanitize_text_field((string)($input['name']??''));
    $username=trim((string)($input['username']??''));
    $email=trim((string)($input['email']??''));
    $password=(string)($input['password']??'');
    need(mb_strlen($name)>=2 && mb_strlen($name)<=160,'Enter your full name.');
    need((bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{2,59}$/D',$username) && validate_username($username),'Choose a username of 3–60 letters, numbers, dots, hyphens or underscores.');
    need((bool)is_email($email) && strlen($email)<=100,'Enter a valid email address.');
    need(strlen($password)>=12 && strlen($password)<=200 && !ctype_digit($password),'Choose a password of 12–200 characters that is not entirely numeric.');
    need($password===(string)($input['confirm_password']??''),'Passwords do not match.');
    need(($input['acknowledge']??'')==='1','Confirm that patient records require identity verification.');
    need(empty($input['website']),'Account could not be created.');
    return atomic(function()use($name,$username,$email,$password){
        // Serialize enrollment to prevent racing requests from claiming the same email.
        need(!username_exists($username) && !email_exists($email),'An account could not be created with these details. Try signing in or contact MHS support.',409);
        $id=wp_insert_user(['user_login'=>$username,'user_email'=>$email,'display_name'=>$name,'user_pass'=>$password,'role'=>'mhs_patient']);
        need(!is_wp_error($id),'Account could not be created. Please retry or contact MHS support.');
        update_user_meta($id,'mhs_self_registered',1);
        update_user_meta($id,'mhs_email_verified',0);
        update_user_meta($id,'mhs_registered_at',now());
        event('account.patient_registered',null,['account_id'=>(int)$id,'source'=>'public_signup','clinical_records_linked'=>false]);
        return (int)$id;
    });
}
function validate_signup_request(array $input,string $cookie): void {
    need($cookie!=='' && strlen($cookie)===64 && hash_equals($cookie,(string)($input['signup_token']??'')),'This form expired. Reload the sign-up page and try again.',403);
    need(wp_verify_nonce((string)($input['_wpnonce']??''),'mhs_patient_signup')!==false,'This form expired. Reload and retry.',403);
}
add_action('template_redirect',function(){
    if(trim((string)parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH),'/')!=='sign-up')return;
    if(is_user_logged_in()){wp_safe_redirect(home_url('/portal/'));exit;}
    nocache_headers();if(!defined('DONOTCACHEPAGE'))define('DONOTCACHEPAGE',true);
    header('Referrer-Policy: no-referrer');header('X-Frame-Options: DENY');header('X-Content-Type-Options: nosniff');header('X-Robots-Tag: noindex, nofollow');
    $error='';$values=[];$cookie=(string)($_COOKIE['__Host-mhs-signup']??'');
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
        try {
            $values=wp_unslash($_POST);
            throttle('public_signup',5);
            validate_signup_request($values,$cookie);
            register_patient_account($values);
            setcookie('__Host-mhs-signup','',['expires'=>time()-3600,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
            wp_safe_redirect(home_url('/?registered=1'),303);exit;
        } catch(Failure $failure){$error=$failure->getMessage();}
    }
    if(!preg_match('/^[a-f0-9]{64}$/D',$cookie))$cookie=bin2hex(random_bytes(32));
    setcookie('__Host-mhs-signup',$cookie,['expires'=>time()+1800,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
    global $wp_query;$wp_query->is_404=false;
    add_filter('pre_get_document_title',fn()=>'Create your patient account · MHS');status_header(200);get_header();
    echo '<main id="main" class="site-main"><div class="mhs-auth mhs-signup"><nav class="welcome-tabs" aria-label="Account access"><a href="'.esc_url(home_url('/')).'">Login</a><span aria-current="page">Sign up</span></nav><p class="welcome-kicker">PATIENT PORTAL</p><h1>Create your account</h1><p>Join Medimine Health System. Your branch will verify your identity before linking your health records.</p>';
    if($error)echo '<p class="mhs-error" role="alert">'.esc_html($error).'</p>';
    echo '<form method="post" action="'.esc_url(home_url('/sign-up/')).'">';wp_nonce_field('mhs_patient_signup');
    echo '<input type="hidden" name="signup_token" value="'.esc_attr($cookie).'">';
    foreach([['name','Full name','text','name'],['email','Email address','email','email'],['username','Choose a username','text','username']] as [$key,$label,$type,$autocomplete]){
        echo '<label for="signup-'.esc_attr($key).'">'.esc_html($label).'<input id="signup-'.esc_attr($key).'" name="'.esc_attr($key).'" type="'.esc_attr($type).'" autocomplete="'.esc_attr($autocomplete).'" maxlength="'.($key==='name'?160:($key==='email'?100:60)).'" value="'.esc_attr((string)($values[$key]??'')).'" required></label>';
    }
    echo '<label for="signup-password">Password<input id="signup-password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="200" required aria-describedby="signup-password-help"></label><small id="signup-password-help">Use at least 12 characters. Avoid reusing a password from another site.</small><label for="signup-confirm">Confirm password<input id="signup-confirm" name="confirm_password" type="password" autocomplete="new-password" minlength="12" maxlength="200" required></label>';
    echo '<div hidden aria-hidden="true"><label>Website<input name="website" tabindex="-1" autocomplete="off"></label></div><label class="mhs-signup-ack"><input type="checkbox" name="acknowledge" value="1" required> I understand that my branch must verify my identity before giving me access to clinical records.</label><button type="submit">Create patient account</button></form><p>Already have an account? <a href="'.esc_url(home_url('/')).'">Sign in</a></p><p class="mhs-signup-note">Staff, doctors and investors receive access through an MHS administrator.</p></div></main>';
    get_footer();exit;
},5);
