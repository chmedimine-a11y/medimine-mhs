<?php
// Fills a practice copy of MHS with three branches and made-up people. Run once with PHP CLI; it refuses to touch anything but a practice copy.
if(PHP_SAPI!=='cli')exit(1);
define('WP_INSTALLING',true);$_SERVER['HTTPS']='on';$_SERVER['HTTP_HOST']=getenv('MHS_TRIAL_HOST')?:'mhs-test.srv1740674.hstgr.cloud';
require (getenv('MHS_WP_ROOT')?:'/var/www/html').'/wp-load.php';
if(!defined('MHS_TRIAL') || !MHS_TRIAL || $_SERVER['HTTP_HOST']==='mhs.medimine.com.bd')throw new RuntimeException('This is not a practice copy.');
$password=(string)getenv('MHS_TRIAL_OWNER_PASSWORD');if(strlen($password)<12)throw new RuntimeException('Set MHS_TRIAL_OWNER_PASSWORD to at least 12 characters.');
add_filter('pre_wp_mail','__return_true');
require_once ABSPATH.'wp-admin/includes/upgrade.php';require_once ABSPATH.'wp-admin/includes/plugin.php';
if(!is_blog_installed())wp_install('MHS practice copy','trial-owner','trial-owner@example.invalid',false,'',$password);
if(get_option('mhs_trial_ready')){echo "The practice copy is already set up.\n";exit;}
$active=activate_plugin('medimine-mhs/mhs-core.php');if(is_wp_error($active))throw new RuntimeException($active->get_error_message());
require_once WP_PLUGIN_DIR.'/medimine-mhs/mhs-core.php';
if(!MHS\trial())throw new RuntimeException('This is not a practice copy.');
MHS\install();switch_theme('medimine-mhs');$owner=get_user_by('login','trial-owner')->ID;wp_set_current_user($owner);
foreach(['blogname'=>'MHS practice copy','timezone_string'=>'Asia/Dhaka','users_can_register'=>0,'default_role'=>'mhs_member','default_comment_status'=>'closed','blog_public'=>0,'permalink_structure'=>'/%postname%/','mhs_require_mfa'=>0] as $key=>$value)update_option($key,$value);
foreach(['home'=>['Welcome to MHS',''],'portal'=>['MHS workspace','[mhs_portal]'],'pharmacy'=>['Pharmacy portal','[mhs_pharmacy]'],'about'=>['About',''],'contact'=>['Contact','']] as $slug=>[$title,$content]) {
    $page=get_page_by_path($slug);$id=$page?$page->ID:wp_insert_post(['post_title'=>$title,'post_name'=>$slug,'post_content'=>$content,'post_status'=>'publish','post_type'=>'page','post_author'=>$owner]);
    if($slug==='home'){update_option('page_on_front',$id);update_option('show_on_front','page');}
}
flush_rewrite_rules(true);

$do=fn(string $action,array $data)=>MHS\dispatch($action,$data);
MHS\atomic(function()use($do,$owner,$password) {
    MHS\write('assignment',['role'=>MHS\NETWORK_OWNER,'reason'=>'Practice copy','expires_at'=>''],['branch_id'=>'','owner'=>$owner,'state'=>'active','unique_ref'=>'role:'.$owner.'::'.MHS\NETWORK_OWNER]);update_option('mhs_network_owner_ready',1);
    $policy=array_fill_keys(array_keys(MHS\LAUNCH_POLICIES),'Practice copy only');foreach(['clinical_owner','finance_owner','technical_owner'] as $field)$policy[$field]=$owner;$do('policy.save',$policy);
    $do('service.import',['rows'=>"Complete blood count,laboratory,400\nFasting blood sugar,laboratory,150\nLipid profile,laboratory,1200\nUrine routine,laboratory,200\nDoctor consultation,consultation,500\nFollow-up consultation,consultation,300\nChest X-ray,imaging,600\nECG,procedure,300\nHome sample collection,home service,200"]);
    $staff=['manager'=>'Manager','reception'=>'Reception','doctor'=>'Doctor','collector'=>'Sample collector','technologist'=>'Lab technologist','lab_signatory'=>'Lab signatory','pharmacist'=>'Pharmacist','cashier'=>'Cashier','finance'=>'Accounts','hr'=>'HR officer'];
    $people=['Test Amina','Test Karim','Test Rahima','Test Jamal','Test Salma'];
    foreach(['RAJ'=>'Rajshahi','KHU'=>'Khulna','DHA'=>'Dhaka'] as $code=>$city) {
        $b=$do('branch.save',['code'=>$code,'name'=>'Medimine '.$city,'centre_type'=>'Health Point','city'=>$city,'address'=>'Practice address, '.$city,'legal_owner'=>'Practice owner','legal_owner_verified'=>1,'state'=>'active'])['id'];$ids=[];
        foreach($staff as $role=>$label) {
            $user=wp_insert_user(['user_login'=>strtolower($code).'-'.str_replace('_','-',$role),'user_pass'=>$password,'user_email'=>strtolower($code).'-'.$role.'@example.invalid','display_name'=>$label.' '.$city,'role'=>'mhs_member']);
            if(is_wp_error($user))throw new RuntimeException($user->get_error_message());$ids[$role]=$user;
            $do('assignment.save',['branch_id'=>$b,'user_id'=>$user,'role'=>$role,'reason'=>'Practice copy','active'=>1]);
            if(in_array($role,['doctor','pharmacist','lab_signatory'],true))$do('credential.save',['branch_id'=>$b,'user_id'=>$user,'kind'=>$role,'registration'=>'PRACTICE','qualification'=>'Practice only','evidence'=>'Made-up entry','state'=>'verified']);
        }
        foreach(['outpatient'=>'doctor','collection'=>'collector','laboratory'=>'lab_signatory','pharmacy'=>'pharmacist'] as $service=>$role) {
            $do('capability.save',['branch_id'=>$b,'service'=>$service,'owner'=>$ids[$role],'authorization'=>'Practice only','coverage'=>'Practice only','active'=>1]+MHS\get($b));
            $do('launch.open',['branch_id'=>$b,'service'=>$service,'confirmed'=>1]+MHS\get($b));
        }
        wp_set_current_user($ids['reception']);foreach($people as $i=>$name) {
            $patient=$do('patient.create',['branch_id'=>$b,'name'=>$name.' '.$city,'date_of_birth'=>(1960+$i*9).'-03-15','phone'=>'0000000000'.$i,'identity_verified'=>1]);
            $do('care.assign',['patient_id'=>$patient['id'],'user_id'=>$ids['doctor'],'reason'=>'Practice copy']);
        }
        wp_set_current_user($ids['pharmacist']);foreach([['Paracetamol','500 mg','2'],['Oral rehydration salts','1 sachet','6'],['Antacid','400 mg','3']] as [$name,$strength,$price]) {
            $product=$do('product.save',['branch_id'=>$b,'name'=>'Practice '.$name,'strength'=>$strength,'form'=>'tablet','sale_unit'=>'unit','unit_price'=>$price,'sale_eligibility'=>'otc','evidence'=>'Made-up entry','approved'=>1]);
            $do('stock.receive',['product_id'=>$product['id'],'quantity'=>'200','expires_on'=>gmdate('Y-m-d',time()+400*DAY_IN_SECONDS),'lot'=>'PRACTICE-1','supplier'=>'Practice supplier','evidence'=>'Made-up entry']);
        }
        wp_set_current_user($owner);
    }
    update_option('mhs_trial_ready',gmdate('c'),false);
});
echo "Practice copy ready: 3 branches, 30 staff accounts and 15 made-up patients. Accounts are named like raj-reception, khu-doctor and dha-manager.\n";
