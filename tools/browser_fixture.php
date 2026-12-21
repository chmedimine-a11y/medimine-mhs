<?php
if(PHP_SAPI!=='cli')exit(1);
define('MHS_TEST_MODE',true);$_SERVER['HTTP_HOST']='mhs.dr-kayes.com';$_SERVER['HTTPS']='on';require '/var/www/html/wp-load.php';
if(($argv[1]??'')==='otp'){$user=get_user_by('login','mhs.qa.preview');if(!$user || !get_user_meta($user->ID,'mhs_temporary_qa',true) || wp_get_environment_type()!=='staging')throw new RuntimeException('Synthetic QA identity required.');$device=MHS\unseal(get_user_meta($user->ID,'mhs_totp',true));echo MHS\totp(hex2bin($device['hex']),intdiv(time(),30))."\n";exit;}
if(wp_get_environment_type()!=='staging' || get_option('mhs_browser_fixture'))throw new RuntimeException('QA fixture requires a clean staging environment.');
$password=wp_generate_password(24,false);$id=wp_insert_user(['user_login'=>'mhs.qa.preview','user_email'=>'mhs.qa.preview@example.invalid','display_name'=>'SYNTHETIC WordPress Reviewer','user_pass'=>$password,'role'=>'administrator']);if(is_wp_error($id))throw new RuntimeException($id->get_error_message());
$secret=bin2hex(random_bytes(20));update_user_meta($id,'mhs_temporary_qa',true);update_user_meta($id,'mhs_totp',MHS\seal(['hex'=>$secret,'confirmed'=>true,'last_step'=>-1]));wp_set_current_user($id);
$ids=[];MHS\atomic(function()use($id,&$ids){
    $branch=MHS\write('branch',['code'=>'SYNTHETIC-WP-QA','name'=>'SYNTHETIC WordPress QA Branch','centre_type'=>'Health Point','city'=>'Synthetic','capabilities'=>[]],['state'=>'preparing']);$ids[]=$branch['id'];
    foreach(['owner','doctor','reception','pharmacist','cashier','finance','collector','technologist','lab_signatory','crm','inventory','manager','hr'] as $role){$r=MHS\write('assignment',['role'=>$role,'reason'=>'Temporary synthetic browser QA'],['branch_id'=>$branch['id'],'owner'=>$id,'state'=>'active']);$ids[]=$r['id'];}
    foreach(['doctor','pharmacist','lab_signatory'] as $kind){$r=MHS\write('credential',['kind'=>$kind,'registration'=>'SYNTHETIC-NOT-A-CREDENTIAL','qualification'=>'SYNTHETIC browser fixture','expires_on'=>'2099-01-01'],['branch_id'=>$branch['id'],'owner'=>$id,'state'=>'verified']);$ids[]=$r['id'];}
    $patient=MHS\write('patient',['number'=>'SYNTHETIC-WP-001','name'=>'SYNTHETIC Preview Patient','date_of_birth'=>'1990-01-01','sex'=>'not stated','identity_verified'=>true,'allergies'=>'Unknown — synthetic fixture'],['branch_id'=>$branch['id'],'state'=>'active']);$ids[]=$patient['id'];
    $r=MHS\write('care',['reason'=>'Synthetic preview only'],MHS\index_for($patient,['owner'=>$id,'state'=>'active']));$ids[]=$r['id'];
    for($day=0;$day<5;$day++)foreach([['bp','mmHg',120+$day,80+$day],['glucose','mg/dL',100+$day*3,null]] as [$kind,$unit,$value,$second]){$r=MHS\write('observation',['kind'=>$kind,'value'=>(string)$value,'second_value'=>$second!==null?(string)$second:null,'unit'=>$unit,'measured_at'=>gmdate('c',time()-86400*(5-$day)),'source'=>'patient_reported','context'=>'Synthetic home log'],MHS\index_for($patient,['state'=>'recorded']));$ids[]=$r['id'];}
    $r=MHS\write('result',['name'=>'SYNTHETIC investigation','value'=>'<5','unit'=>'source unit','interval'=>'Source-specific interval','measured_at'=>gmdate('c'),'issuer'=>'SYNTHETIC laboratory','verified_by'=>$id,'verified_at'=>gmdate('c'),'source_location'=>'Synthetic page 1'],MHS\index_for($patient,['state'=>'accepted']));$ids[]=$r['id'];
    $enc=MHS\dispatch('encounter.create',['patient_id'=>$patient['id'],'complaints'=>'Synthetic browser preview','assessment'=>'Synthetic example only','allergies'=>'Unknown']);$ids[]=$enc['id'];
    $rx=MHS\dispatch('prescription.save',['encounter_id'=>$enc['id'],'medicines'=>[['name'=>'SYNTHETIC medicine — not for use','strength'=>'Synthetic','form'=>'Synthetic','dose'=>'Synthetic direction','route'=>'Synthetic route','frequency'=>'Synthetic timing','duration'=>'Synthetic duration','quantity'=>'1','sale_unit'=>'Synthetic unit']]]);$ids[]=$rx['id'];
    $rx=MHS\dispatch('prescription.issue',['id'=>$rx['id'],'revision'=>$rx['revision']]);
});
update_option('mhs_browser_fixture',['user'=>$id,'records'=>$ids],false);
echo 'QA_USERNAME=mhs.qa.preview'."\nQA_PASSWORD=".$password."\nQA_TOTP=".MHS\totp(hex2bin($secret),intdiv(time(),30))."\n";
