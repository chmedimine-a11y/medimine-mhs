<?php
if(PHP_SAPI!=='cli')exit(1);
$_SERVER['HTTP_HOST']='mhs.dr-kayes.com';$_SERVER['HTTPS']='on';require '/var/www/html/wp-load.php';
if(get_option('mhs_browser_fixture') || count(MHS\records('patient')) || get_user_by('login','mhs.qa.preview'))throw new RuntimeException('Synthetic or patient records require review before this initial cutover.');
if(get_bloginfo('version')!=='7.1.4' || MHS_ALLOW_CLINICAL)throw new RuntimeException('Unexpected platform version or service activation state.');
update_option('mhs_wordpress_cutover',gmdate('c'),false);
MHS\atomic(fn()=>MHS\event('platform.wordpress_cutover',null,['version'=>get_bloginfo('version'),'clinical_enabled'=>false]));
$user=get_user_by('login','kayesazad');$device=get_user_meta($user->ID,'mhs_totp',true);$confirmed=$device?(bool)MHS\unseal($device)['confirmed']:false;
echo json_encode(['platform'=>'WordPress','version'=>get_bloginfo('version'),'username'=>$user->user_login,'password_enrolled'=>!str_starts_with($user->user_pass,'!'),'authenticator_enrolled'=>$confirmed,'clinical_enabled'=>false],JSON_PRETTY_PRINT)."\n";
