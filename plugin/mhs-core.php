<?php
/**
 * Plugin Name: Medimine Health System
 * Description: Branch-scoped Medimine clinical and operational workspaces. Private records are held outside WordPress posts and media.
 * Version: 1.0.0
 * Requires PHP: 8.3
 */
namespace MHS;
defined('ABSPATH') || exit;
define('MHS_PLUGIN_DIR', __DIR__);
require_once __DIR__.'/includes/store.php';
require_once __DIR__.'/includes/access.php';
require_once __DIR__.'/includes/branding.php';
require_once __DIR__.'/includes/security.php';
require_once __DIR__.'/includes/enrollment.php';
require_once __DIR__.'/includes/partner.php';
require_once __DIR__.'/includes/workflows.php';
require_once __DIR__.'/includes/documents.php';
require_once __DIR__.'/includes/overview.php';
require_once __DIR__.'/includes/accounts.php';
require_once __DIR__.'/includes/hr.php';
require_once __DIR__.'/includes/prices.php';
require_once __DIR__.'/includes/launch.php';
require_once __DIR__.'/includes/api.php';
require_once __DIR__.'/includes/portal.php';
require_once __DIR__.'/includes/mail.php';
require_once __DIR__.'/includes/content.php';
require_once __DIR__.'/includes/hardening.php';
register_activation_hook(__FILE__, __NAMESPACE__.'\\install');
add_action('init', function () {
    if (get_option('mhs_schema_version') !== '1.0.0') install();
    if (!get_option('mhs_network_owner_ready')) migrate_network_owner();
});

/** Moves the existing site owner to the central owner role once. Other branch owners keep their branch only. */
function migrate_network_owner(): void {
    if (get_transient('mhs_network_owner_retry')) return;
    set_transient('mhs_network_owner_retry', 1, 300);
    try {
        atomic(function () {
            $users=[];
            foreach (records('assignment', ['state'=>'active'], 5000) as $r) {
                if ($r['data']['role']===NETWORK_OWNER) { update_option('mhs_network_owner_ready', 1); return; }
                if ($r['data']['role']==='owner' && user_can($r['owner'], 'manage_options')) $users[$r['owner']]=true;
            }
            foreach (array_keys($users) as $user) write('assignment',
                ['role'=>NETWORK_OWNER,'reason'=>'Existing site owner moved to the central owner role','expires_at'=>''],
                ['branch_id'=>'','owner'=>$user,'state'=>'active','unique_ref'=>'role:'.$user.'::'.NETWORK_OWNER]);
            if ($users) update_option('mhs_network_owner_ready', 1);
        });
    } catch (\Throwable $e) { error_log('MHS central owner setup will be retried: '.$e->getMessage()); }
}

function install(): void {
    install_tables();
    add_role('mhs_member', 'MHS member', ['read'=>true]);
    foreach (['staff','patient','doctor','pharmacist','investor'] as $role) {
        add_role('mhs_'.$role, 'MHS '.ucfirst($role), ['read'=>true]);
    }
    if (!get_option('mhs_policy')) add_option('mhs_policy', [], '', false);
    update_option('mhs_schema_version', '1.0.0', false);
}
