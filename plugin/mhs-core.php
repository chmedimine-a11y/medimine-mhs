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
require_once __DIR__.'/includes/workflows.php';
require_once __DIR__.'/includes/documents.php';
require_once __DIR__.'/includes/api.php';
require_once __DIR__.'/includes/portal.php';
require_once __DIR__.'/includes/mail.php';
require_once __DIR__.'/includes/content.php';
require_once __DIR__.'/includes/hardening.php';
register_activation_hook(__FILE__, __NAMESPACE__.'\\install');
add_action('init', function () {
    if (get_option('mhs_schema_version') !== '1.0.0') install();
});

function install(): void {
    install_tables();
    add_role('mhs_member', 'MHS member', ['read'=>true]);
    foreach (['staff','patient','doctor','pharmacist','investor'] as $role) {
        add_role('mhs_'.$role, 'MHS '.ucfirst($role), ['read'=>true]);
    }
    if (!get_option('mhs_policy')) add_option('mhs_policy', ['live_enabled'=>false], '', false);
    update_option('mhs_schema_version', '1.0.0', false);
}
