<?php
namespace MHS;
defined('ABSPATH') || exit;

/**
 * Outgoing email (password reset and other WordPress mail) through an SMTP account.
 * The WordPress container has no local mail server, so nothing is delivered until
 * an administrator fills in Settings > MHS email.
 */
function mail_settings(): array {
    $saved=get_option('mhs_smtp',[]);
    $s=array_merge(['host'=>'','port'=>587,'secure'=>'tls','user'=>'','pass'=>'','from'=>'','from_name'=>'Medimine Health System'],is_array($saved)?$saved:[]);
    // A password kept in the server environment wins over the stored one.
    $env=getenv('MHS_SMTP_PASSWORD');
    if(is_string($env) && $env!=='')$s['pass']=$env;
    return $s;
}
function mail_ready(): bool {
    $s=mail_settings();
    return $s['host']!=='' && is_email($s['from']);
}
add_action('phpmailer_init',function($mailer){
    if(!mail_ready())return;
    $s=mail_settings();
    $mailer->isSMTP();
    $mailer->Host=$s['host'];
    $mailer->Port=(int)$s['port'];
    $mailer->SMTPSecure=in_array($s['secure'],['tls','ssl'],true)?$s['secure']:'';
    $mailer->SMTPAutoTLS=$s['secure']!=='none';
    $mailer->SMTPAuth=$s['user']!=='';
    $mailer->Username=$s['user'];
    $mailer->Password=$s['pass'];
    $mailer->Timeout=15;
});
add_filter('wp_mail_from',fn($from)=>mail_ready()?mail_settings()['from']:$from);
add_filter('wp_mail_from_name',fn($name)=>mail_ready()?(mail_settings()['from_name']?:'Medimine Health System'):$name);

add_action('admin_menu',function(){
    add_options_page('MHS email','MHS email','manage_options','mhs-email',__NAMESPACE__.'\\mail_settings_page');
});
function mail_settings_page(): void {
    if(!current_user_can('manage_options'))return;
    $notice='';$error='';
    if(($_SERVER['REQUEST_METHOD']??'GET')==='POST'){
        check_admin_referer('mhs_email_settings');
        $old=get_option('mhs_smtp',[]);$old=is_array($old)?$old:[];
        if(isset($_POST['save'])){
            $secure=sanitize_key(wp_unslash($_POST['secure']??'tls'));
            $new=[
                'host'=>sanitize_text_field(wp_unslash($_POST['host']??'')),
                'port'=>max(1,min(65535,(int)($_POST['port']??587))),
                'secure'=>in_array($secure,['tls','ssl','none'],true)?$secure:'tls',
                'user'=>sanitize_text_field(wp_unslash($_POST['user']??'')),
                'pass'=>(string)($old['pass']??''),
                'from'=>sanitize_email(wp_unslash($_POST['from']??'')),
                'from_name'=>sanitize_text_field(wp_unslash($_POST['from_name']??'')),
            ];
            $pass=(string)wp_unslash($_POST['pass']??'');
            if($pass!=='')$new['pass']=$pass;
            update_option('mhs_smtp',$new,false);
            $notice='Email settings saved.';
        }
        if(isset($_POST['test'])){
            $to=wp_get_current_user()->user_email;
            if(!mail_ready())$error='Fill in the SMTP server and the From address first.';
            else{
                $failure='';
                $catch=function($e)use(&$failure){$failure=$e->get_error_message();};
                add_action('wp_mail_failed',$catch);
                $sent=wp_mail($to,'MHS test email','This is a test message from Medimine Health System. Email sending works.');
                remove_action('wp_mail_failed',$catch);
                if($sent)$notice='Test email sent to '.$to.'. Check that inbox (and spam).';
                else $error='The test email could not be sent. '.$failure;
            }
        }
    }
    $s=mail_settings();
    echo '<div class="wrap"><h1>MHS email</h1><p>Password reset links and other messages are sent through this email account. Use the SMTP details from your email provider (for example Hostinger Email: smtp.hostinger.com, port 465, SSL).</p>';
    if($notice)echo '<div class="notice notice-success"><p>'.esc_html($notice).'</p></div>';
    if($error)echo '<div class="notice notice-error"><p>'.esc_html($error).'</p></div>';
    echo '<p><strong>Status:</strong> '.(mail_ready()?'Ready. The "Forgot password?" link on the sign-in page sends reset emails.':'Not set up. "Forgot password?" tells people to call for help instead.').'</p>';
    echo '<form method="post">';wp_nonce_field('mhs_email_settings');
    echo '<table class="form-table" role="presentation">';
    $row=fn($label,$html)=>'<tr><th scope="row">'.$label.'</th><td>'.$html.'</td></tr>';
    echo $row('<label for="mhs-host">SMTP server</label>','<input id="mhs-host" name="host" class="regular-text" value="'.esc_attr($s['host']).'" placeholder="smtp.hostinger.com">');
    echo $row('<label for="mhs-port">Port</label>','<input id="mhs-port" name="port" type="number" class="small-text" value="'.esc_attr((string)$s['port']).'">');
    $opts='';foreach(['ssl'=>'SSL (usually port 465)','tls'=>'TLS / STARTTLS (usually port 587)','none'=>'None'] as $k=>$v)$opts.='<option value="'.$k.'"'.selected($s['secure'],$k,false).'>'.$v.'</option>';
    echo $row('<label for="mhs-secure">Encryption</label>','<select id="mhs-secure" name="secure">'.$opts.'</select>');
    echo $row('<label for="mhs-user">Username</label>','<input id="mhs-user" name="user" class="regular-text" autocomplete="off" value="'.esc_attr($s['user']).'" placeholder="no-reply@medimine.com.bd">');
    echo $row('<label for="mhs-pass">Password</label>','<input id="mhs-pass" name="pass" type="password" class="regular-text" autocomplete="new-password" placeholder="'.($s['pass']!==''?'Saved. Leave empty to keep it':'').'">');
    echo $row('<label for="mhs-from">From address</label>','<input id="mhs-from" name="from" type="email" class="regular-text" value="'.esc_attr($s['from']).'" placeholder="no-reply@medimine.com.bd">');
    echo $row('<label for="mhs-from-name">From name</label>','<input id="mhs-from-name" name="from_name" class="regular-text" value="'.esc_attr($s['from_name']).'">');
    echo '</table><p class="submit"><button class="button button-primary" name="save" value="1">Save settings</button> <button class="button" name="test" value="1">Send a test email to me</button></p></form></div>';
}
