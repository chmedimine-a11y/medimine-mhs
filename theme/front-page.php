<?php
defined('ABSPATH') || exit;
$art = get_theme_file_uri('/assets/medimine-login-male-doctor.webp');
$email_ready = function_exists('MHS\\mail_ready') && \MHS\mail_ready();
$reset_url = $email_ready ? wp_lostpassword_url(home_url('/')) : '#account-help';
$partner_next = ($_GET['next'] ?? '') === 'partner' && \MHS\hao_url() !== '';
$login_errors = [
    'failed' => 'The user ID or password is not right. Please check both and try again.',
    'wait' => 'Too many attempts. Please wait 15 minutes, then try again.',
    'inactive' => 'This account is not active. Please contact your branch.',
];
$login_error = $login_errors[(string) ($_GET['login'] ?? '')] ?? '';
// Who the one login is for. These are labels, not buttons: the account decides which page opens.
$people = [
    'Patient' => '<circle cx="12" cy="7" r="4"/><path d="M4 21v-1a8 8 0 0116 0v1"/>',
    'Doctor' => '<path d="M6 3H4v6a5 5 0 0010 0V3h-2"/><path d="M9 14v2a5 5 0 0010 0v-3"/><circle cx="19" cy="11" r="2"/>',
    'Staff' => '<rect x="4" y="5" width="16" height="16" rx="2"/><path d="M10 5V3h4v2M8 18a4 4 0 018 0"/><circle cx="12" cy="11" r="2"/>',
    'Partner' => '<path d="M3 21h18M5 21V9l7-5 7 5v12M10 21v-6h4v6"/>',
    'Owner' => '<circle cx="8" cy="8" r="5"/><path d="M11.5 11.5L20 20M16 16l2.5-2.5M19 19l2-2"/>',
];
?><!doctype html>
<html <?php language_attributes(); ?>>
<head><meta charset="<?php bloginfo('charset'); ?>"><meta name="viewport" content="width=device-width,initial-scale=1"><?php wp_head(); ?></head>
<body <?php body_class('mhs-home'); ?>><?php wp_body_open(); ?>
<a class="skip-link" href="#main">Skip to login</a>
<header class="welcome-header">
    <a class="welcome-brand" href="<?php echo esc_url(home_url('/')); ?>" aria-label="Medimine Health System home">
        <?php echo \MHS\logo_html('welcome-official-logo'); ?>
    </a>
    <p class="welcome-motto">Ethical practice, Health for all.</p>
    <?php echo mhs_nav_html(); ?>
    <a class="welcome-back" href="https://medimine.com.bd/"><span aria-hidden="true">←</span> Back to home</a>
</header>
<main id="main" class="welcome-layout">
    <section class="welcome-art" aria-label="Care that connects us">
        <svg viewBox="57 170 906 707" preserveAspectRatio="xMidYMin slice" role="img" aria-labelledby="welcome-art-title"><title id="welcome-art-title">Care that connects us. A Medimine male doctor welcomes a mother and daughter.</title><image href="<?php echo esc_url($art); ?>" width="1672" height="941"/></svg>
    </section>
    <section class="welcome-card" aria-labelledby="welcome-title">
        <nav class="welcome-tabs" aria-label="Account access"><span aria-current="page"><?php echo is_user_logged_in()?'Your account':'Login'; ?></span><a href="<?php echo esc_url(home_url('/sign-up/')); ?>">Sign up</a></nav>
        <div class="welcome-card-body">
            <h1 id="welcome-title">Welcome to Medimine</h1>
            <?php if(is_user_logged_in()): ?>
                <p class="welcome-intro">You are signed in. Continue to your own page.</p>
                <a class="welcome-submit" href="<?php echo esc_url(home_url('/portal/')); ?>">Open my page <span aria-hidden="true">→</span></a>
                <?php if(current_user_can('manage_options')): ?><p class="welcome-secondary"><a href="<?php echo esc_url(admin_url()); ?>">WordPress administration</a></p><?php endif; ?>
                <p class="welcome-secondary"><a href="<?php echo esc_url(wp_logout_url(home_url('/'))); ?>">Log out</a></p>
            <?php else: ?>
                <p class="welcome-intro">One login. Your own page opens.</p>
                <ul class="welcome-people" aria-label="Who can sign in here"><?php foreach($people as $label => $icon): ?><li><svg viewBox="0 0 24 24" aria-hidden="true"><?php echo $icon; // Fixed markup from the list above. ?></svg><?php echo esc_html($label); ?></li><?php endforeach; ?></ul>
                <?php if($login_error): ?><p class="welcome-alert" role="alert"><?php echo esc_html($login_error); ?></p><?php elseif($partner_next): ?><p class="notice" role="status">Sign in to continue to your HAO account.</p><?php endif; ?>
                <?php if(($_GET['registered']??'')==='1'): ?><p class="notice" role="status">Your patient account has been created. Sign in with your new username and password.</p><?php endif; ?>
                <form class="welcome-form" action="<?php echo esc_url(site_url('wp-login.php','login_post')); ?>" method="post">
                    <label for="mhs-username">User ID or email</label>
                    <div class="welcome-input"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="7" r="4"/><path d="M3 22v-3a9 9 0 0118 0v3z"/></svg><input id="mhs-username" name="log" type="text" autocomplete="username" placeholder="Enter your user ID" required autocapitalize="none" spellcheck="false"></div>
                    <label for="mhs-password">Password</label>
                    <div class="welcome-input"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="12" rx="2"/><path d="M7 10V7a5 5 0 0110 0v3"/></svg><input id="mhs-password" name="pwd" type="password" autocomplete="current-password" placeholder="Enter your password" required><button id="mhs-show-password" class="welcome-eye" type="button" aria-label="Show password" aria-pressed="false" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg></button></div>
                    <input type="hidden" name="redirect_to" value="<?php echo esc_url(home_url($partner_next ? '/partner-connect/' : '/portal/')); ?>">
                    <input type="hidden" name="mhs_front" value="1">
                    <button class="welcome-submit" type="submit" name="wp-submit" value="Log In">Login <span aria-hidden="true">→</span></button>
                    <div class="welcome-recovery"><a href="<?php echo esc_url($reset_url); ?>">Forgot password?</a></div>
                </form>
                <p class="welcome-enroll">New patient? <a href="<?php echo esc_url(home_url('/sign-up/')); ?>">Create your account</a></p>
                <details id="account-help" class="welcome-help"><summary>Need help signing in?</summary><?php if($email_ready): ?><p>Forgot your password? Choose <a href="<?php echo esc_url($reset_url); ?>">Forgot password</a> and we will email you a link to set a new one.</p><?php else: ?><p>Forgot your password? Call <a href="tel:+8801984600800">+880 1984-600800</a> or ask your branch reception to reset it. Do not share your password.</p><?php endif; ?><p>Use your MHS user ID or email and password. Partners use the same login: open your patient portal first, then connect your HAO account once.<?php if(\MHS\mfa_required()): ?> Staff complete authenticator verification after login.<?php endif; ?> Have a staff invitation? <a href="<?php echo esc_url(home_url('/activate/')); ?>">Activate your account</a>.</p></details>
            <?php endif; ?>
            <p class="welcome-security"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2l8 3v6c0 5-4 9-8 11-4-2-8-6-8-11V5z"/><path d="M8 12l3 3 5-6"/></svg>Private access. Connected care.</p>
        </div>
    </section>
</main>
<?php echo mhs_footer_html(); ?>
<?php wp_footer(); ?></body></html>
