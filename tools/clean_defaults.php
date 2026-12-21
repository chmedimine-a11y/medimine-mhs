<?php
if(PHP_SAPI!=='cli')exit(1);
$_SERVER['HTTP_HOST']='mhs.dr-kayes.com';$_SERVER['HTTPS']='on';require '/var/www/html/wp-load.php';
if(get_option('mhs_initial_defaults_cleaned')){echo "Default-content cleanup already recorded.\n";exit;}
$post=get_post(1);if($post && $post->post_name==='hello-world' && $post->post_title==='Hello world!' && str_contains($post->post_content,'Welcome to WordPress'))wp_trash_post($post->ID);
$sample=get_page_by_path('sample-page');if($sample && $sample->post_title==='Sample Page' && str_contains($sample->post_content,'This is an example page'))wp_trash_post($sample->ID);
$comment=get_comment(1);if($comment && $comment->comment_author==='A WordPress Commenter' && str_contains($comment->comment_content,'Hi, this is a comment'))wp_trash_comment($comment->comment_ID);
update_option('mhs_initial_defaults_cleaned',true,false);echo "Fresh WordPress sample content moved to Trash.\n";
