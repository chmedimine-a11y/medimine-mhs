<?php
if(PHP_SAPI!=='cli')exit(1);
define('FS_METHOD','direct');$_SERVER['HTTP_HOST']='mhs.dr-kayes.com';$_SERVER['HTTPS']='on';require '/var/www/html/wp-load.php';
add_filter('pre_wp_mail','__return_true');
require_once ABSPATH.'wp-admin/includes/update.php';require_once ABSPATH.'wp-admin/includes/file.php';require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
wp_version_check([],true);$target=null;foreach(get_core_updates() as $update)if($update->current==='7.1.4' && $update->response==='upgrade')$target=$update;
if(get_bloginfo('version')==='7.1.4'){echo "WordPress 7.1.4 already installed.\n";exit;}
if(!$target)throw new RuntimeException('Verified WordPress 7.1.4 update is not offered by the official update API.');
$upgrader=new Core_Upgrader(new Automatic_Upgrader_Skin());$result=$upgrader->upgrade($target,['skip_existing_bundle'=>true]);if(is_wp_error($result))throw new RuntimeException($result->get_error_message());
require_once ABSPATH.'wp-admin/includes/upgrade.php';wp_upgrade();echo "Official WordPress core update completed.\n";
