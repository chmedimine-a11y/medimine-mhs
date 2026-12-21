<?php
if(PHP_SAPI!=='cli')exit(1);
$_SERVER['HTTP_HOST']='mhs.dr-kayes.com';$_SERVER['HTTPS']='on';require '/var/www/html/wp-load.php';
$page=get_page_by_path('pharmacy');$owner=(int)get_option('mhs_owner_wp_id');wp_set_current_user($owner);
if(!$page){$id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_name'=>'pharmacy','post_title'=>'Pharmacy portal','post_content'=>'[mhs_pharmacy]','post_author'=>$owner,'comment_status'=>'closed']);if(is_wp_error($id))throw new RuntimeException($id->get_error_message());$menu=wp_get_nav_menu_object('MHS public navigation');if($menu)wp_update_nav_menu_item($menu->term_id,0,['menu-item-object-id'=>$id,'menu-item-object'=>'page','menu-item-type'=>'post_type','menu-item-status'=>'publish']);}
echo "WordPress pharmacy page available; public products remain gated by branch/channel approvals.\n";
