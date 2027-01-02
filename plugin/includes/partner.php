<?php
namespace MHS;
defined('ABSPATH') || exit;

/**
 * Partners keep their HAO account on medimine.com.bd and open it from MHS without a second password.
 *
 * 1. /partner-connect/ sends the signed-in person to the HAO portal, which remembers a random state in its own session.
 * 2. The HAO portal sends them back with that state. MHS answers with a code that works once, for one minute.
 * 3. The HAO server exchanges the code over HTTPS for the MHS account number. The browser never carries an identity.
 * 4. The first time, the person proves the HAO account is theirs on the HAO side. The HAO server then confirms the link.
 *
 * The link itself is kept by the HAO portal. MHS email addresses are not verified, so they never decide which HAO account opens.
 */
function hao_url(): string {
    if(defined('MHS_HAO_URL'))return rtrim((string)MHS_HAO_URL,'/');
    // Practice copies must never sign anyone in to a real HAO account.
    return wp_parse_url(home_url(),PHP_URL_HOST)==='mhs.medimine.com.bd'?'https://medimine.com.bd':'';
}
function partner(?int $user=null): bool { return (bool)get_user_meta($user??get_current_user_id(),'mhs_partner_linked_at',true); }
function partner_token(string $purpose,array $value,int $seconds): string {
    $token=secrets_token();set_transient('mhs_'.$purpose.'_'.hash('sha256',$token),$value,$seconds);return $token;
}
/** Each token works once: only the request that deletes it may use it. */
function spend_partner_token(string $purpose,string $token): array {
    need((bool)preg_match('/^[A-Za-z0-9_-]{43}$/D',$token),'This link has expired.',403);
    $key='mhs_'.$purpose.'_'.hash('sha256',$token);$value=get_transient($key);
    need(is_array($value) && delete_transient($key),'This link has expired.',403);
    $account=get_userdata((int)$value['user']);need($account && !get_user_meta($account->ID,'mhs_disabled',true),'This account is inactive.',403);
    return $value;
}
function partner_ticket(string $code,string $state): array {
    $ticket=spend_partner_token('partner_code',$code);need(hash_equals($ticket['state'],$state),'This link has expired.',403);
    $account=get_userdata($ticket['user']);
    return ['account'=>$account->ID,'username'=>$account->user_login,'name'=>$account->display_name,'link_token'=>partner_token('partner_link',['user'=>$account->ID],900)];
}
function partner_linked(string $token): array {
    $user=(int)spend_partner_token('partner_link',$token)['user'];
    if(!partner($user)){
        update_user_meta($user,'mhs_partner_linked_at',now());
        atomic(fn()=>event('account.partner_linked',null,['account_id'=>$user]));
    }
    return ['linked'=>true];
}
add_action('rest_api_init',function(){
    // Called by the HAO server, not by a browser. The one-time token is the permission.
    foreach(['partner-ticket'=>fn($r)=>partner_ticket((string)$r->get_param('code'),(string)$r->get_param('state')),'partner-linked'=>fn($r)=>partner_linked((string)$r->get_param('link_token'))] as $path=>$operation)
        register_rest_route('mhs/v1','/'.$path,['methods'=>'POST','permission_callback'=>'__return_true','callback'=>fn($request)=>rest(fn()=>$operation($request))]);
});
add_action('template_redirect',function(){
    if(trim((string)parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH),'/')!=='partner-connect')return;
    nocache_headers();header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');
    if(hao_url()===''){wp_safe_redirect(home_url('/portal/'));exit;}
    if(!is_user_logged_in()){wp_safe_redirect(home_url('/?next=partner'));exit;}
    if(!verified()){wp_safe_redirect(home_url('/mhs-authenticator/'));exit;}
    $state=(string)wp_unslash($_GET['state']??'');$target=hao_url().'/hao-portal/mhs';
    if(preg_match('/^[a-f0-9]{64}$/D',$state))$target.='?'.http_build_query(['state'=>$state,'code'=>partner_token('partner_code',['user'=>get_current_user_id(),'state'=>$state],60)]);
    wp_redirect($target,303);exit;
},5);
