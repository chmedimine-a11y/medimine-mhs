<?php
if(PHP_SAPI!=='cli')exit(1);
$_SERVER['HTTP_HOST']='mhs.dr-kayes.com';$_SERVER['HTTPS']='on';require '/var/www/html/wp-load.php';
$fixture=get_option('mhs_browser_fixture');if(!$fixture)throw new RuntimeException('No browser fixture is registered.');
$user=get_userdata($fixture['user']);if(!$user || $user->user_login!=='mhs.qa.preview' || !get_user_meta($user->ID,'mhs_temporary_qa',true))throw new RuntimeException('QA identity mismatch.');
MHS\atomic(function()use($fixture){global $wpdb;foreach($fixture['records'] as $id)$wpdb->delete(MHS\table('records'),['id'=>$id]);MHS\event('qa.browser_fixture_removed',null,['synthetic_records'=>count($fixture['records'])]);});
require_once ABSPATH.'wp-admin/includes/user.php';wp_delete_user($user->ID,(int)get_option('mhs_owner_wp_id'));delete_option('mhs_browser_fixture');wp_cache_flush();
echo "Temporary synthetic browser account and records removed; audit trace retained.\n";
