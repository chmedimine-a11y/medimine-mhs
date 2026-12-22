<?php
namespace MHS;
defined('ABSPATH') || exit;
function portal_assets(): void {
    static $loaded=false;if($loaded)return;$loaded=true;
    wp_enqueue_style('mhs-portal',plugins_url('../assets/portal.css',__FILE__),[],'1.8.0');
    wp_enqueue_script('mhs-charts',plugins_url('../assets/chart.umd.js',__FILE__),[],'4.5.1',true);
    wp_enqueue_script('mhs-portal',plugins_url('../assets/portal.js',__FILE__),['mhs-charts'],'1.10.1',true);
    wp_add_inline_script('mhs-portal','window.MHS='.wp_json_encode(['api'=>rest_url('mhs/v1/'),'nonce'=>wp_create_nonce('wp_rest'),'admin'=>admin_url(),'home'=>home_url('/'),'mfa_required'=>mfa_required()]).';','before');
}
function portal_html(): string {
    if(!is_user_logged_in())return '<p><a href="'.esc_url(wp_login_url(home_url('/portal/'))).'">Sign in to MHS</a></p>';
    if(!verified())return '<p><a href="'.esc_url(home_url('/mhs-authenticator/')).'">Verify your authenticator</a></p>';
    portal_assets();
    return (trial()?'<p class="mhs-trial"><strong>Practice copy.</strong> Use made-up patients only. Nothing here is real.</p>':'').'<div id="mhs-app" class="mhs-app"><aside class="mhs-sidebar">'.logo_html('mhs-workspace-logo').'<strong>MHS workspace</strong><nav id="mhs-nav" aria-label="MHS workspace"></nav></aside><section class="mhs-workspace"><div id="mhs-status" role="status"></div><div id="mhs-view"><p>Opening your workspace…</p></div></section></div><dialog id="mhs-dialog"><div class="mhs-dialog-head"><h2 id="mhs-dialog-title"></h2><button type="button" id="mhs-dialog-close" aria-label="Close form">×</button></div><div id="mhs-dialog-error" role="alert"></div><form id="mhs-form"><div id="mhs-fields"></div><div class="mhs-form-actions"><button type="submit">Save</button></div></form></dialog>';
}
add_shortcode('mhs_portal',__NAMESPACE__.'\\portal_html');
add_shortcode('mhs_pharmacy',function(){
    $html='<p>Medicine requests are reviewed by a qualified pharmacist. Medicine collection and payment are handled at your branch.</p>';$products=[];
    foreach(records('branch') as $branch){if(live_gaps($branch['id'],'pharmacy',true))continue;foreach(records('product',['branch_id'=>$branch['id'],'state'=>'approved']) as $product)if(in_array($product['data']['sale_eligibility'],['otc','prescription_required'],true))$products[]=$product;}
    if(!$products)return $html.'<div class="notice">Sign in to your MHS workspace to send a medicine request or follow one you have sent. For help with medicines, call <a href="tel:+8801984600800">+880 1984-600800</a>.</div><p><a class="mhs-button" href="'.esc_url(home_url('/portal/?section=order')).'">My pharmacy requests</a></p>';
    foreach($products as $product){$d=$product['data'];$html.='<section class="care-card"><h2>'.esc_html($d['name'].' '.$d['strength'].' '.$d['form']).'</h2><p>BDT '.esc_html(number_format($d['unit_price']/100,2)).' / '.esc_html($d['sale_unit']).'</p><p>'.($d['sale_eligibility']==='prescription_required'?'An appropriate prescription and pharmacist review are required.':'Pharmacist review applies before supply.').'</p><a class="mhs-button" href="'.esc_url(home_url('/portal/?section=order')).'">Request pharmacist review</a></section>';}
    return $html;
});
add_action('wp_enqueue_scripts',function(){if(is_page('portal') && is_user_logged_in())portal_assets();});
add_action('admin_menu',function(){add_menu_page('Medimine Health System','MHS workspace','read','mhs-control',function(){echo '<div class="wrap">'.portal_html().'</div>';},'dashicons-heart',3);});
add_action('admin_enqueue_scripts',function($hook){if($hook==='toplevel_page_mhs-control')portal_assets();});
add_filter('show_admin_bar',fn($show)=>current_user_can('manage_options')?$show:false);
