<?php
// Server-local installer. Run with PHP CLI only; never place inside the web root.
if(PHP_SAPI!=='cli')exit(1);
define('WP_INSTALLING',true);
$_SERVER['HTTP_HOST']='mhs.dr-kayes.com';$_SERVER['HTTPS']='on';
require '/var/www/html/wp-load.php';
if(get_option('mhs_wordpress_cutover'))throw new RuntimeException('WordPress is already live. This initial migration cannot overwrite live account or branch changes.');
add_filter('pre_wp_mail','__return_true'); // Enrollment is delivered directly; this installer sends no messages.
require_once ABSPATH.'wp-admin/includes/upgrade.php';
if(!is_blog_installed())wp_install('Medimine Health System','mhs-build-only','mhs-build-only@example.invalid',false,'',wp_generate_password(64,true,true));
$installer=get_user_by('login','mhs-build-only');
if($installer){global $wpdb;$wpdb->update($wpdb->users,['user_email'=>'mhs-build-only@example.invalid'],['ID'=>$installer->ID]);clean_user_cache($installer->ID);}
require_once ABSPATH.'wp-admin/includes/plugin.php';
$activated=activate_plugin('medimine-mhs/mhs-core.php');if(is_wp_error($activated))throw new RuntimeException($activated->get_error_message());
require_once ABSPATH.'wp-content/plugins/medimine-mhs/mhs-core.php';
MHS\install();
switch_theme('medimine-mhs');
$source=json_decode(file_get_contents('/var/mhs-migration/source.json'),true,512,JSON_THROW_ON_ERROR);
if(($source['format']??'')!=='mhs-wordpress-migration-1')throw new RuntimeException('Migration format mismatch.');
$users=[];
foreach($source['users'] as $raw){
    $user=get_user_by('login',$raw['username']);
    if($user && strcasecmp($user->user_email,$raw['email']))throw new RuntimeException('Owner identity conflict.');
    if(!$user){$id=wp_insert_user(['user_login'=>$raw['username'],'user_email'=>$raw['email'],'display_name'=>$raw['display_name']?:$raw['username'],'user_pass'=>wp_generate_password(64,true,true),'role'=>'mhs_member']);if(is_wp_error($id))throw new RuntimeException($id->get_error_message());$user=get_userdata($id);}
    $users[$raw['id']]=$user->ID;
    global $wpdb;
    $wpdb->update($wpdb->users,['user_pass'=>$raw['password']],['ID'=>$user->ID]);clean_user_cache($user->ID);
    update_user_meta($user->ID,'mhs_source_user_id',$raw['id']);update_user_meta($user->ID,'mhs_disabled',!$raw['is_active']);
    delete_user_meta($user->ID,'mhs_activation_hash');delete_user_meta($user->ID,'mhs_activation_expires');
}
foreach($source['devices'] as $raw){if(isset($users[$raw['user_id']]))update_user_meta($users[$raw['user_id']],'mhs_totp',MHS\seal(['hex'=>$raw['key'],'confirmed'=>(bool)$raw['confirmed'],'last_step'=>(int)$raw['last_t']]));}
foreach($source['activations'] as $raw){if(isset($users[$raw['user_id']]) && strtotime($raw['expires_at'])>time()){$id=$users[$raw['user_id']];update_user_meta($id,'mhs_activation_hash',$raw['token_hash']);update_user_meta($id,'mhs_activation_expires',strtotime($raw['expires_at']));}}
$branchMap=[];
MHS\atomic(function()use($source,$users,&$branchMap){
    global $wpdb;
    foreach($source['branches'] as $raw){
        if($raw['is_synthetic'])throw new RuntimeException('Synthetic branch cannot migrate to production.');
        $id=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.MHS\table('records').' WHERE unique_ref=%s','branch:'.$raw['code']));$old=$id?MHS\get($id,'branch'):null;
        $entity=null;foreach($source['entities']??[] as $candidate)if($candidate['id']===$raw['entity_id'])$entity=$candidate;
        $capabilities=[];foreach($source['capabilities']??[] as $cap)if($cap['branch_id']===$raw['id'])$capabilities[$cap['service']]=['active'=>(bool)$cap['active'],'owner'=>$users[$cap['owner_id']??'']??0,'authorization'=>$cap['authorization'],'valid_until'=>$cap['valid_until']??'','internet_authorization'=>$cap['internet_authorization'],'coverage'=>$cap['coverage'],'reviewed_by'=>$users[$cap['reviewed_by_id']??'']??0];
        $branch=MHS\write('branch',['code'=>$raw['code'],'name'=>$raw['name'],'centre_type'=>$raw['centre_type'],'city'=>$raw['city'],'address'=>$raw['address'],'hours'=>$raw['hours'],'legal_owner'=>$entity['name']??'Verification pending','legal_registration'=>$entity['registration']??'','legal_owner_verified'=>(bool)($entity['verified']??false),'capabilities'=>$capabilities],['state'=>'preparing','unique_ref'=>'branch:'.$raw['code']],$old);$branchMap[$raw['id']]=$branch['id'];
    }
    foreach($source['assignments'] as $raw){
        if(!isset($users[$raw['user_id']],$branchMap[$raw['branch_id']]))continue;$uid=$users[$raw['user_id']];$branch=$branchMap[$raw['branch_id']];
        $ref='role:'.$uid.':'.$branch.':'.$raw['role'];$id=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.MHS\table('records').' WHERE unique_ref=%s',$ref));$old=$id?MHS\get($id,'assignment'):null;
        MHS\write('assignment',['role'=>$raw['role'],'reason'=>'Migrated existing MHS responsibility','expires_at'=>$raw['expires_at']??''],['branch_id'=>$branch,'owner'=>$uid,'state'=>$raw['active']?'active':'revoked','unique_ref'=>$ref],$old);
        if($raw['role']==='owner' && $raw['active']){(new WP_User($uid))->set_role('administrator');update_option('mhs_owner_wp_id',$uid,false);}
    }
    foreach(['drugs'=>'drug','investigations'=>'investigation'] as $collection=>$kind){
        foreach($source[$collection] as $raw){$values=['id'=>$raw['id'],'kind'=>$kind,'name'=>$raw['name'],'generic'=>$raw['generic']??'','review'=>$raw['review'],'source_hash'=>$raw['source_hash'],'payload'=>wp_json_encode($raw,JSON_UNESCAPED_UNICODE),'evidence'=>$raw['evidence']??'','reviewed_by'=>$users[$raw['reviewed_by_id']??'']??0];
            $old=$wpdb->get_var($wpdb->prepare('SELECT id FROM '.MHS\table('references').' WHERE id=%s',$raw['id']));
            if(!$old && $wpdb->insert(MHS\table('references'),$values)!==1)throw new RuntimeException('Reference import failed.');
            if($old && $wpdb->update(MHS\table('references'),$values,['id'=>$raw['id']])===false)throw new RuntimeException('Reference synchronization failed.');
        }
    }
    $policy=$source['policy'];$policy['live_enabled']=false;
    foreach(['clinical_owner','finance_owner','technical_owner'] as $field)$policy[$field]=$users[$policy[$field.'_id']??'']??0;
    update_option('mhs_policy',$policy,false);MHS\event('migration.imported',null,['platform'=>'WordPress','source_users'=>count($users),'source_branches'=>count($branchMap),'clinical_enabled'=>false]);
});
$owner=(int)get_option('mhs_owner_wp_id');if(!$owner)throw new RuntimeException('An existing owner assignment is required.');
wp_set_current_user($owner);
update_option('blogname','Medimine Health System');update_option('blogdescription','One patient. Connected care.');update_option('timezone_string','Asia/Dhaka');update_option('users_can_register',0);update_option('default_role','mhs_member');update_option('default_comment_status','closed');update_option('default_ping_status','closed');update_option('blog_public',0);update_option('permalink_structure','/%postname%/');
$home=<<<'HTML'
<div class="mhs-hero"><section><div class="eyebrow">MEDIMINE · CONNECTED HEALTHCARE</div><h1>One patient.<br><span>Connected care.</span></h1><p>A shared workspace for your care team, health records, investigations and pharmacy—built around continuity at every Medimine branch.</p><p><a class="mhs-button" href="/portal/">Sign in to MHS →</a> <a class="mhs-button secondary" href="/activate/">Activate your account</a></p><p><span class="status">Preparing to open</span> Health Point · Rajshahi</p><p lang="bn">মেডিমাইনের সমন্বিত স্বাস্থ্যসেবা ব্যবস্থায় আপনাকে স্বাগতম। পোর্টালে প্রবেশের জন্য আপনার অনুমোদিত অ্যাকাউন্ট ব্যবহার করুন।</p></section><aside class="care-card"><div class="eyebrow">YOUR HEALTH, IN ONE PLACE</div><h2>From consultation to continuing care.</h2><section><h3>01 · Your doctor & care plan</h3><p>Consultation records and doctor-issued prescriptions, available privately.</p></section><section><h3>02 · Your investigations & trends</h3><p>Source-linked results, blood-pressure and diabetes history.</p></section><section><h3>03 · Your pharmacy & follow-up</h3><p>Reviewed medicine requests, branch collection and accountable next steps.</p></section><div class="notice">Services open individually after branch readiness. This portal is not an emergency or continuously monitored service.</div></aside></div>
HTML;
$pages=['home'=>['Welcome to MHS',$home],'portal'=>['MHS workspace','[mhs_portal]'],'about'=>['About Medimine Health System','<p>Medimine Health System connects branch care, patient records, investigations, pharmacy and continuing support. Our Rajshahi Health Point is preparing to open. Individual services are enabled only after their operating requirements and responsible professional team are confirmed.</p>'],'contact'=>['Contact & support','<p>Contact your branch reception for appointments, account enrollment and support. Please do not submit symptoms, reports or prescriptions through public comments or forms. Use your private MHS workspace when the relevant service is available.</p><p>This website is not an emergency service.</p>']];
foreach($pages as $slug=>[$title,$content]){$existing=get_page_by_path($slug);if(!$existing){$id=wp_insert_post(['post_title'=>$title,'post_name'=>$slug,'post_content'=>$content,'post_status'=>'publish','post_type'=>'page','post_author'=>$owner,'comment_status'=>'closed']);}else $id=$existing->ID;if($slug==='home'){update_option('page_on_front',$id);update_option('show_on_front','page');}}
$menu=wp_get_nav_menu_object('MHS public navigation');if(!$menu){$menuId=wp_create_nav_menu('MHS public navigation');foreach(['about','contact'] as $slug){$page=get_page_by_path($slug);wp_update_nav_menu_item($menuId,0,['menu-item-object-id'=>$page->ID,'menu-item-object'=>'page','menu-item-type'=>'post_type','menu-item-status'=>'publish']);}set_theme_mod('nav_menu_locations',['public'=>$menuId]);}
$system=get_user_by('login','mhs-build-only');if($system){require_once ABSPATH.'wp-admin/includes/user.php';wp_delete_user($system->ID,$owner);}
flush_rewrite_rules(true);update_option('mhs_migration_verified_at',gmdate('c'),false);
echo "WordPress installed; owner credentials/enrollment state and Pending catalogues migrated; clinical services remain disabled.\n";
