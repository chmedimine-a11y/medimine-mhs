<?php
defined('ABSPATH') || exit;
$art = get_theme_file_uri('/assets/medimine-login-male-doctor.png');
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
    <a class="welcome-back" href="https://medimine.com.bd/"><span aria-hidden="true">←</span> Back to home</a>
</header>
<main id="main" class="welcome-layout">
    <section class="welcome-art" aria-label="Care that connects us">
        <svg viewBox="57 170 906 707" role="img" aria-labelledby="welcome-art-title"><title id="welcome-art-title">Care that connects us. A Medimine male doctor welcomes a mother and daughter.</title><image href="<?php echo esc_url($art); ?>" width="1672" height="941"/></svg>
    </section>
    <section class="welcome-card" aria-labelledby="welcome-title">
        <nav class="welcome-tabs" aria-label="Account access"><span aria-current="page"><?php echo is_user_logged_in()?'Your account':'Login'; ?></span><a href="<?php echo esc_url(home_url('/sign-up/')); ?>">Sign up</a></nav>
        <div class="welcome-card-body">
            <p class="welcome-kicker">MEDIMINE HEALTH SYSTEM</p>
            <h1 id="welcome-title">Welcome to Medimine</h1>
            <?php if(is_user_logged_in()): ?>
                <p class="welcome-intro">You are signed in. Continue to your MHS workspace.</p>
                <a class="welcome-submit" href="<?php echo esc_url(home_url('/portal/')); ?>">Open my workspace <span aria-hidden="true">→</span></a>
                <?php if(current_user_can('manage_options')): ?><p class="welcome-secondary"><a href="<?php echo esc_url(admin_url()); ?>">WordPress administration</a></p><?php endif; ?>
                <p class="welcome-secondary"><a href="<?php echo esc_url(wp_logout_url(home_url('/'))); ?>">Log out</a></p>
            <?php else: ?>
                <p class="welcome-intro">Sign in to your account</p>
                <?php if(($_GET['registered']??'')==='1'): ?><p class="notice" role="status">Your patient account has been created. Sign in with your new username and password.</p><?php endif; ?>
                <form class="welcome-form" action="<?php echo esc_url(site_url('wp-login.php','login_post')); ?>" method="post">
                    <label for="mhs-username">Username or email</label>
                    <div class="welcome-input"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="7" r="4"/><path d="M3 22v-3a9 9 0 0118 0v3z"/></svg><input id="mhs-username" name="log" type="text" autocomplete="username" placeholder="Enter your username" required autocapitalize="none" spellcheck="false"></div>
                    <label for="mhs-password">Password</label>
                    <div class="welcome-input"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="12" rx="2"/><path d="M7 10V7a5 5 0 0110 0v3"/></svg><input id="mhs-password" name="pwd" type="password" autocomplete="current-password" placeholder="Enter your password" required><button id="mhs-show-password" class="welcome-eye" type="button" aria-label="Show password" aria-pressed="false" hidden><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg></button></div>
                    <div class="welcome-recovery"><span>Secure account access</span><a href="#account-help">Forgot password?</a></div>
                    <input type="hidden" name="redirect_to" value="<?php echo esc_url(home_url('/portal/')); ?>">
                    <button class="welcome-submit" type="submit" name="wp-submit" value="Log In">Login</button>
                </form>
                <div class="welcome-or"><span>or</span></div>
                <button class="welcome-google" type="button" disabled aria-describedby="google-setup-note"><span aria-hidden="true">G</span> Sign in with Google</button>
                <p id="google-setup-note" class="welcome-google-note">Google sign-in is awaiting setup.</p>
                <p class="welcome-enroll">New to Medimine? <a href="<?php echo esc_url(home_url('/sign-up/')); ?>">Sign up</a></p>
                <details id="account-help" class="welcome-help"><summary>Need help signing in?</summary><p>Forgot your password? Contact your MHS administrator for account recovery. Do not share your password.</p><p>Use your existing MHS username and password.<?php if(\MHS\mfa_required()): ?> Staff complete authenticator verification after login.<?php endif; ?> Have a staff invitation? <a href="<?php echo esc_url(home_url('/activate/')); ?>">Activate your account</a>.</p></details>
            <?php endif; ?>
            <p class="welcome-security"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2l8 3v6c0 5-4 9-8 11-4-2-8-6-8-11V5z"/><path d="M8 12l3 3 5-6"/></svg>Private access. Connected care.</p>
        </div>
    </section>
</main>
<footer class="welcome-footer"><?php echo \MHS\logo_html("mhs-footer-logo"); ?><span>© <?php echo esc_html(wp_date('Y')); ?> Medimine Health System</span><?php foreach(['privacy-policy'=>'Privacy Policy','terms-of-use'=>'Terms of Use'] as $slug=>$label): $page=get_page_by_path($slug);if($page && get_post_status($page)==='publish'): ?><a href="<?php echo esc_url(get_permalink($page)); ?>"><?php echo esc_html($label); ?></a><?php endif;endforeach; ?></footer>
<?php wp_footer(); ?></body></html>
