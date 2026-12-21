<?php
namespace MHS;
defined('ABSPATH') || exit;

/**
 * One-time content update for the public pages (About, Contact, Privacy Policy,
 * Terms of Use). Runs once per CONTENT_VERSION; after that the pages are edited
 * in WordPress (Pages) like any other page. Earlier text stays in page revisions.
 */
const CONTENT_VERSION='2';

add_action('init',function(){
    if(get_option('mhs_content_version')===CONTENT_VERSION || wp_installing())return;
    // add_option fails when the lock already exists, so only one request does the update.
    if(!add_option('mhs_content_lock',time(),'',false)){
        if(time()-(int)get_option('mhs_content_lock')>300)delete_option('mhs_content_lock');
        return;
    }
    try{
        kses_remove_filters();
        foreach(public_pages() as $slug=>[$title,$body]){
            $content=blocks($body);
            $page=get_page_by_path($slug);
            if($page){
                // About and Contact get the new text; a legal page is filled in only if it is not yet published.
                if($slug==='about' || $slug==='contact')wp_update_post(['ID'=>$page->ID,'post_title'=>$title,'post_content'=>$content]);
                elseif(get_post_status($page)!=='publish')wp_update_post(['ID'=>$page->ID,'post_title'=>$title,'post_content'=>$content,'post_status'=>'publish']);
                if($slug==='privacy-policy')update_option('wp_page_for_privacy_policy',(int)$page->ID);
                continue;
            }
            $id=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_name'=>$slug,'post_title'=>$title,'post_content'=>$content,'comment_status'=>'closed','ping_status'=>'closed'],true);
            if(!is_wp_error($id) && $slug==='privacy-policy')update_option('wp_page_for_privacy_policy',(int)$id);
        }
        update_option('mhs_content_version',CONTENT_VERSION);
    } finally {
        kses_init_filters();
        delete_option('mhs_content_lock');
    }
},20);

/** Wrap each top-level HTML element (one per line) in block-editor comments. */
function blocks(string $html): string {
    $out=[];
    foreach(preg_split('/\R/',trim($html)) as $chunk){
        $chunk=trim($chunk);if($chunk==='')continue;
        $tag=preg_match('/^<(p|h2|h3|ul)[ >]/',$chunk,$m)?$m[1]:'html';
        if($tag==='p')$out[]="<!-- wp:paragraph -->\n$chunk\n<!-- /wp:paragraph -->";
        elseif($tag==='h2')$out[]="<!-- wp:heading -->\n".preg_replace('/^<h2>/','<h2 class="wp-block-heading">',$chunk)."\n<!-- /wp:heading -->";
        elseif($tag==='h3')$out[]="<!-- wp:heading {\"level\":3} -->\n".preg_replace('/^<h3>/','<h3 class="wp-block-heading">',$chunk)."\n<!-- /wp:heading -->";
        elseif($tag==='ul')$out[]="<!-- wp:list -->\n".preg_replace('/<li>(.*?)<\/li>/s',"<!-- wp:list-item -->\n<li>$1</li>\n<!-- /wp:list-item -->",preg_replace('/^<ul>/','<ul class="wp-block-list">',$chunk))."\n<!-- /wp:list -->";
        else $out[]="<!-- wp:html -->\n$chunk\n<!-- /wp:html -->";
    }
    return implode("\n\n",$out);
}

function public_pages(): array {
    $phone='<a href="tel:+8801984600800">+880 1984-600800</a>';
    $email='<a href="mailto:info@medimine.com">info@medimine.com</a>';
    return [
'about'=>['About Medimine Health System',<<<HTML
<p>Medimine Health System (MHS) is the private online workspace of Medimine Healthcare Ltd. It brings your care at Medimine branches together in one place: your patient record, consultations, investigations, pharmacy requests and follow-up support.</p>
<h2>One patient, one record</h2>
<p>Every patient has one record. Doctors, nurses, pharmacists and branch staff who care for you see the same up-to-date information, so you do not have to repeat your history at every visit.</p>
<h2>Who uses MHS</h2>
<ul><li><strong>Patients</strong> create an account, and after their branch verifies their identity they can see their own records and pharmacy requests.</li><li><strong>Doctors and branch staff</strong> record care and follow up with patients from their branch workspace.</li><li><strong>Pharmacists</strong> review every medicine request before supply.</li><li><strong>Partners and investors</strong> follow their branch's activity in their own workspace.</li></ul>
<h2>Private by design</h2>
<p>Health records are kept separately from the public website and are encrypted. Staff sign in with two-step verification, and every view or change of a record is logged. Read our <a href="/privacy-policy/">Privacy Policy</a> to learn more.</p>
<p>Ethical practice, Health for all.</p>
HTML],
'contact'=>['Contact & support',<<<HTML
<p>Call or email us for appointments, account sign-up, password help and any question about MHS.</p>
<div class="mhs-contact-grid"><div><h3>Phone</h3><p>$phone</p></div><div><h3>Email</h3><p>$email</p></div><div><h3>Office</h3><p>Medimine Healthcare Ltd, Arshinagar, Bangladesh</p></div></div>
<h2>Your branch</h2>
<p>For appointments, identity verification and medicine collection, please visit or call your Medimine branch reception.</p>
<h2>Keep your health information private</h2>
<p>Please do not send symptoms, reports or prescriptions by email or through public forms. Sign in to your private MHS workspace to share health information with your care team.</p>
<div class="notice"><strong>In an emergency, call 999</strong> or go to the nearest hospital. This website is not an emergency service.</div>
<p>More about Medimine: <a href="https://medimine.com.bd/">medimine.com.bd</a></p>
HTML],
'privacy-policy'=>['Privacy Policy',<<<HTML
<p><em>Last updated: 21 December 2026</em></p>
<p>This policy explains how Medimine Healthcare Ltd ("Medimine", "we") collects, uses and protects your information when you use Medimine Health System (MHS) at mhs.medimine.com.bd.</p>
<h2>Information we collect</h2>
<ul><li><strong>Account details:</strong> your name, email address, username and password. Passwords are stored only in scrambled (hashed) form.</li><li><strong>Identity details:</strong> information your branch checks before linking your health records to your account.</li><li><strong>Health information:</strong> details your care team records, such as consultations, investigations, test reports, prescriptions, documents and pharmacy requests.</li><li><strong>Security records:</strong> sign-in times, the device's internet (IP) address and a log of who viewed or changed a record.</li></ul>
<h2>How we use your information</h2>
<ul><li>To provide and coordinate your care at Medimine branches.</li><li>To verify your identity before you can see clinical records.</li><li>To let a pharmacist review your medicine requests.</li><li>To keep accounts and records secure and to prevent misuse.</li><li>To meet our legal and professional record-keeping duties.</li></ul>
<p>We do not sell your information and we do not use it for advertising.</p>
<h2>Who can see your information</h2>
<p>Only authorised Medimine staff whose role needs it can see your records, and every access is logged. We share information outside Medimine only with your consent, when the law requires it, or when needed to protect someone's life in an emergency.</p>
<h2>How we protect it</h2>
<p>Health records are stored separately from the public website and are encrypted. Staff use two-step verification, sessions sign out automatically after a period of inactivity, and records are backed up.</p>
<h2>How long we keep it</h2>
<p>We keep your account while it is active. Medical records are kept for as long as medical record-keeping rules require, even if you close your account.</p>
<h2>Your choices</h2>
<p>You can ask to see your information, correct mistakes, close your account or withdraw consent for sharing. Contact us using the details below. Some medical records cannot be deleted because the law requires us to keep them.</p>
<h2>Children</h2>
<p>A parent or legal guardian should create and manage the account of a patient under 18.</p>
<h2>Cookies</h2>
<p>MHS uses only the cookies needed to sign you in and keep your session secure. We do not use advertising or tracking cookies.</p>
<h2>Changes to this policy</h2>
<p>If we change this policy we will update the date at the top of this page.</p>
<h2>Contact us</h2>
<p>Medimine Healthcare Ltd, Arshinagar, Bangladesh. Phone $phone. Email $email.</p>
HTML],
'terms-of-use'=>['Terms of Use',<<<HTML
<p><em>Last updated: 21 December 2026</em></p>
<p>These terms apply when you use Medimine Health System (MHS) at mhs.medimine.com.bd, run by Medimine Healthcare Ltd ("Medimine", "we"). By creating an account or signing in, you agree to them.</p>
<h2>Not an emergency service</h2>
<p>MHS is not for emergencies. <strong>In an emergency, call 999</strong> or go to the nearest hospital. MHS supports, but does not replace, an in-person consultation with a qualified doctor.</p>
<h2>Your account</h2>
<ul><li>Give true and complete information when you sign up.</li><li>Keep your password private and do not share your account. Tell us at once if you think someone else has used it.</li><li>Your branch must verify your identity before you can see clinical records.</li><li>We may suspend an account that is misused or that puts other people's information at risk.</li></ul>
<h2>Pharmacy requests</h2>
<p>A qualified pharmacist reviews every medicine request. Medicines that need a prescription are supplied only with a valid prescription. A request is not an order until the pharmacist approves it; collection and payment happen at your branch.</p>
<h2>Acceptable use</h2>
<p>Do not try to reach records or parts of MHS that are not yours, upload harmful files, or disrupt the service.</p>
<h2>Your information</h2>
<p>Our <a href="/privacy-policy/">Privacy Policy</a> explains how we collect, use and protect your information.</p>
<h2>Service availability</h2>
<p>We work to keep MHS available and accurate, but it may sometimes be unavailable for maintenance or for reasons outside our control.</p>
<h2>Responsibility</h2>
<p>As far as the law allows, Medimine is not responsible for losses caused by events outside our reasonable control, or by misuse of an account.</p>
<h2>Changes and governing law</h2>
<p>We may update these terms and will change the date at the top when we do. These terms are governed by the laws of Bangladesh.</p>
<h2>Contact us</h2>
<p>Phone $phone. Email $email.</p>
HTML],
    ];
}
