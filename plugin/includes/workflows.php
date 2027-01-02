<?php
namespace MHS;
defined('ABSPATH') || exit;

function index_for(array $record,array $extra=[]): array { return array_merge(['branch_id'=>$record['branch_id'],'patient_id'=>$record['kind']==='patient'?$record['id']:$record['patient_id']],$extra); }
function timestamp(string $value): string {
    try { $date=new \DateTimeImmutable($value,new \DateTimeZone('Asia/Dhaka')); } catch(\Exception) { throw new Failure('Enter a valid date and time.'); }
    return $date->setTimezone(new \DateTimeZone('UTC'))->format('c');
}
function revision(array $r,array $d): void { need(isset($d['revision']) && (int)$d['revision']===$r['revision'],'This record changed. Reload before saving.',409); }
function reference(string $id,string $kind): array {
    global $wpdb;
    $row=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.table('references').' WHERE id=%s AND kind=%s',$id,$kind),ARRAY_A);
    need((bool)$row && $row['review']==='Approved','Select a reviewed reference or enter the medicine explicitly.');
    $row['data']=json_decode($row['payload'],true);return $row;
}
function medicines(array $rows,?array $previous=null): array {
    need(count($rows)>0 && count($rows)<=50,'Add between 1 and 50 medicine rows.');$output=[];
    foreach($rows as $position=>$raw) {
        $line=[];foreach(['name','strength','form','dose','route','frequency','duration','instructions','sale_unit'] as $field) $line[$field]=plain((string)($raw[$field]??''));
        foreach(['name','dose','route','frequency','duration','sale_unit'] as $field) required($line,$field,500);
        $line['quantity']=amount($raw['quantity']??'',3);need($line['quantity']>0,'Medicine quantity must be positive.');
        $line['drug_id']=sanitize_text_field((string)($raw['drug_id']??''));
        if($line['drug_id']) { $ref=reference($line['drug_id'],'drug');$line['name']=$ref['name'];$line['generic']=$ref['generic']; }
        $old=$previous['medicines'][$position]??null;
        $same=$old && $old['name']===$line['name'] && $old['strength']===$line['strength'] && $old['form']===$line['form'] && $old['sale_unit']===$line['sale_unit'];
        $line['course_id']=$same?$old['course_id']:wp_generate_uuid4();
        $output[]=$line;
    }return $output;
}
/** Replaces any earlier code. The current password keeps working until the new code is used. */
function issue_activation_code(int $user): string {
    $code=secrets_token();update_user_meta($user,'mhs_activation_hash',hash('sha256',$code));update_user_meta($user,'mhs_activation_expires',time()+86400);
    return $code;
}
/** A new account with an unknown random password. The person sets their own with a one-time code. */
function create_member_account(string $username,string $email,string $name): int {
    $email=sanitize_email($email);
    need(is_email($email)!==false && !username_exists($username) && !email_exists($email),'Username or email is invalid or already assigned.');
    $user=wp_insert_user(['user_login'=>$username,'user_email'=>$email,'display_name'=>$name,'user_pass'=>wp_generate_password(64,true,true),'role'=>'mhs_member']);
    need(!is_wp_error($user),'Account could not be created.');
    return (int)$user;
}
function dispatch(string $action,array $d): array {
    switch($action) {
      case 'branch.save':
        $old=!empty($d['id'])?get($d['id'],'branch'):null;
        if(!$old)require_network_owner();else{require_role(['owner'],$old['id']);need(!trial_branch($old),'A trial branch cannot be edited. End the trial instead.');revision($old,$d);}
        $types=['Health Point','GP-based Diagnostic Centre','Hospital','Specialized Hospital','Health City'];
        need(in_array($d['centre_type']??'',$types,true),'Select a centre type.');
        $state=$d['state']??'preparing';need(in_array($state,['preparing','active','suspended','closed'],true),'Invalid branch state.');
        need(!preg_match('/^TRIAL/i',trim((string)($d['code']??''))),'Codes that begin with TRIAL are kept for trials.');
        $data=['code'=>required($d,'code',30),'name'=>required($d,'name',180),'centre_type'=>$d['centre_type'],'city'=>required($d,'city',100),
            'address'=>plain($d['address']??''),'hours'=>sanitize_text_field($d['hours']??''),'legal_owner'=>sanitize_text_field($d['legal_owner']??''),
            'legal_owner_verified'=>!empty($d['legal_owner_verified']),'capabilities'=>$old['data']['capabilities']??[],'opened'=>$old['data']['opened']??[],'closed'=>$old['data']['closed']??[]];
        $b=write('branch',$data,['state'=>$state,'unique_ref'=>'branch:'.$data['code']],$old);
        return $b;
      case 'capability.save':
        $b=get(required($d,'branch_id'),'branch');require_role(['owner'],$b['id']);need(!trial_branch($b),'A trial branch needs no service setup.');revision($b,$d);
        $service=required($d,'service');need(in_array($service,LAUNCH_SERVICES,true),'Invalid service.');
        $owner=(int)($d['owner']??0);if($owner) need(role(ROLES,$b['id'],$owner),'The service owner must have a branch assignment.');
        $data=$b['data'];$data['capabilities'][$service]=['active'=>!empty($d['active']),'owner'=>$owner,'authorization'=>plain($d['authorization']??''),
            'coverage'=>plain($d['coverage']??''),'valid_until'=>sanitize_text_field($d['valid_until']??''),'internet_authorization'=>plain($d['internet_authorization']??''),'reviewed_by'=>get_current_user_id()];
        return write('branch',$data,[],$b);
      case 'staff.create':
        $b=required($d,'branch_id');require_role(['owner','manager'],$b);need(!trial_branch_id($b),'Create the account in the real branch, then give it a responsibility in the trial.');$username=required($d,'username',60);
        $user=create_member_account($username,required($d,'email',200),required($d,'display_name',160));
        // Enrollment is issued by an explicit separate action and is never emailed automatically.
        update_user_meta($user,'mhs_created_branch',$b);
        $code=issue_activation_code($user);
        return ['id'=>(int)$user,'username'=>$username,'state'=>'enrollment_pending','activation_code'=>$code];
      case 'staff.code':
        // Whoever holds the code can take over the account, so only a central owner may issue one.
        require_network_owner();$user=(int)($d['user_id']??0);$account=get_userdata($user);need((bool)$account,'Select an existing account.');
        need($user!==get_current_user_id(),'Change your own password from your account instead.',403);
        need(staff($user) || get_user_meta($user,'mhs_created_branch',true),'Select a staff account.');
        need(!user_can($user,'manage_options') || current_user_can('manage_options'),'Only a site administrator can do this for a site administrator.',403);
        need(!get_user_meta($user,'mhs_disabled',true),'This account is inactive.');
        $reason=required($d,'reason');$code=issue_activation_code($user);
        event('account.code_issued',null,['account_id'=>$user,'reason'=>$reason]);
        return ['id'=>$user,'username'=>$account->user_login,'state'=>'code_issued','activation_code'=>$code];
      case 'assignment.save':
        $b=required($d,'branch_id');require_role(['owner','manager'],$b);get($b,'branch');$user=(int)($d['user_id']??0);$allowed=assignable_roles($b);
        need((bool)get_userdata($user),'Select an existing account.');$which=required($d,'role');need(in_array($which,ROLES,true),'Invalid responsibility.');
        $old=!empty($d['id'])?get($d['id'],'assignment'):null;if($old){need($old['branch_id']===$b,'Branch mismatch.');need($old['owner']===$user,'An assignment cannot be moved to another person. Revoke it and create a new one.');revision($old,$d);}
        need(in_array($which,$allowed,true) && (!$old || in_array($old['data']['role'],$allowed,true)),'This responsibility can only be changed by a higher owner.',403);
        if(!network_owner()) {
            need($user!==get_current_user_id(),'You cannot change your own responsibilities.',403);
            need(in_array($user,branch_accounts($b),true),'Select an account that belongs to this branch. A central owner can add people from other branches.',403);
        }
        $state=!empty($d['active'])?'active':'revoked';
        return follow_in_trial(write('assignment',['role'=>$which,'reason'=>required($d,'reason'),'expires_at'=>!empty($d['expires_at'])?timestamp($d['expires_at']):''],['branch_id'=>$b,'owner'=>$user,'state'=>$state,'unique_ref'=>'role:'.$user.':'.$b.':'.$which],$old));
      case 'owner.create':
        require_network_owner();need(count(network_owner_ids())<MAX_NETWORK_OWNERS,'There are already '.MAX_NETWORK_OWNERS.' owners. Remove one before adding another.',409);
        $username=required($d,'username',60);$account=create_member_account($username,required($d,'email',200),required($d,'display_name',160));
        write('assignment',['role'=>NETWORK_OWNER,'reason'=>required($d,'reason'),'expires_at'=>''],['branch_id'=>'','owner'=>$account,'state'=>'active','unique_ref'=>'role:'.$account.'::'.NETWORK_OWNER]);
        return ['id'=>$account,'username'=>$username,'state'=>'enrollment_pending','activation_code'=>issue_activation_code($account)];
      case 'network_owner.save':
        require_network_owner();$user=(int)($d['user_id']??0);need((bool)get_userdata($user),'Select an existing account.');
        // Nobody can remove their own central access, so at least one central owner always remains.
        need($user!==get_current_user_id(),'Another central owner must change your central access.',403);
        $old=null;foreach(records('assignment',['owner'=>$user],1000) as $r)if($r['data']['role']===NETWORK_OWNER)$old=$r;
        need($old || !empty($d['active']),'This account is not a central owner.');
        if(!empty($d['active']))need(count(array_diff(network_owner_ids(),[$user]))<MAX_NETWORK_OWNERS,'There are already '.MAX_NETWORK_OWNERS.' owners. Remove one before adding another.',409);
        return write('assignment',['role'=>NETWORK_OWNER,'reason'=>required($d,'reason'),'expires_at'=>''],['branch_id'=>'','owner'=>$user,'state'=>!empty($d['active'])?'active':'revoked','unique_ref'=>'role:'.$user.'::'.NETWORK_OWNER],$old);
      case 'credential.save':
        $b=required($d,'branch_id');require_role(['owner'],$b);need(!trial_branch_id($b),'Verify the credential in the real branch. It then counts in the trial too.');$user=(int)$d['user_id'];
        need($user!==get_current_user_id(),'Professional credentials require independent verification.',403);
        need(role(ROLES,$b,$user),'The professional must have a branch assignment.');$kind=required($d,'kind');need(in_array($kind,['doctor','pharmacist','lab_signatory'],true),'Invalid credential type.');
        $old=!empty($d['id'])?get($d['id'],'credential'):null;if($old){revision($old,$d);need($old['owner']===$user && $old['branch_id']===$b,'Credential association cannot change.');}
        $state=$d['state']??'pending';need(in_array($state,['pending','verified','suspended'],true),'Invalid credential state.');
        return write('credential',['kind'=>$kind,'registration'=>required($d,'registration',120),'qualification'=>required($d,'qualification',200),'expires_on'=>sanitize_text_field($d['expires_on']??''),'evidence'=>required($d,'evidence'),'verified_by'=>get_current_user_id()],['branch_id'=>$b,'owner'=>$user,'state'=>$state],$old);
      case 'policy.save':
        require_network_owner();$old=get_option('mhs_policy',[]);$policy=$old;
        foreach(['privacy_retention','identity_recovery','consent_policy','downtime_plan','opening_date','backup_destination','restore_evidence','capacity_evidence'] as $field) $policy[$field]=plain((string)($d[$field]??''));
        foreach(['clinical_owner','finance_owner','technical_owner'] as $field) $policy[$field]=(int)($d[$field]??0);
        // The verified-backup time is deliberately not writable by this form.
        $policy['updated_by']=get_current_user_id();$policy['updated_at']=now();update_option('mhs_policy',$policy,false);event('policy.updated');return $policy;
      case 'patient.create':
        $b=required($d,'branch_id');require_role(['reception'],$b);require_live($b,'outpatient');$number=(trial_branch_id($b)?'TRIAL-':'MHS-').strtoupper(substr(str_replace('-','',wp_generate_uuid4()),0,12));
        $data=['number'=>$number,'name'=>required($d,'name',160),'date_of_birth'=>sanitize_text_field($d['date_of_birth']??''),'sex'=>sanitize_text_field($d['sex']??''),'phone'=>sanitize_text_field($d['phone']??''),
            'address'=>plain($d['address']??''),'identity_verified'=>!empty($d['identity_verified']),'allergies'=>'Unknown','contact_preferences'=>[]];
        // Patient account linking is a separate verified workflow.
        return write('patient',$data,['branch_id'=>$b,'state'=>'active','unique_ref'=>'patient:'.$number]);
      case 'patient.link':
        $p=get(required($d,'patient_id'),'patient');require_role(['reception'],$p['branch_id']);need(!trial_branch_id($p['branch_id']),'A made-up patient cannot be linked to a real account.');need(!empty($p['data']['identity_verified']),'Verify patient identity first.');
        $uid=(int)$d['user_id'];need((bool)get_userdata($uid),'Select an existing, verified account.');need($uid!==get_current_user_id(),'Another team member must link your own account.',403);
        if(get_user_meta($uid,'mhs_self_registered',true))need(!empty($d['account_identity_confirmed']),'Confirm that this patient personally controls the selected portal account.');
        foreach(records('patient',['owner'=>$uid]) as $existing) need($existing['id']===$p['id'],'This account already links another patient.');
        need(!$p['owner'],'Patient already has a linked account.');$data=$p['data'];
        $data['account_link_verification']=['by'=>get_current_user_id(),'at'=>now(),'reason'=>required($d,'reason'),'account_control_confirmed'=>!empty($d['account_identity_confirmed'])];
        return write('patient',$data,['owner'=>$uid],$p);
      case 'care.assign': case 'proxy.grant':
        $p=get(required($d,'patient_id'),'patient');require_role(['owner','reception'],$p['branch_id']);$uid=(int)$d['user_id'];need((bool)get_userdata($uid),'Select an existing user.');need($action==='care.assign' || $uid!==get_current_user_id(),'You cannot grant yourself access to a patient’s records.',403);
        need($action==='care.assign' || !trial_branch_id($p['branch_id']),'A made-up patient cannot be shared with a real account.');
        $kind=$action==='care.assign'?'care':'proxy';$data=['reason'=>required($d,'reason'),'expires_at'=>!empty($d['expires_at'])?timestamp($d['expires_at']):''];
        if($kind==='care') need(role(['doctor','nurse'],$p['branch_id'],$uid),'The care assignment requires an active branch clinician.');
        else {$data['scope']=array_values(array_intersect(['clinical','investigations','billing'],(array)($d['scope']??[])));need(count($data['scope'])>0,'Select a proxy scope.');$data['granted_by']=get_current_user_id();}
        return write($kind,$data,index_for($p,['owner'=>$uid,'state'=>'active']));
      case 'access.revoke':
        $r=get(required($d,'id'));need(in_array($r['kind'],['care','proxy'],true),'Unsupported access record.');require_role(['owner','reception'],$r['branch_id']);required($d,'reason');return write($r['kind'],$r['data'],['state'=>'revoked'],$r);
      case 'appointment.create':
        $p=get(required($d,'patient_id'),'patient');require_patient($p,'registration');$b=$p['branch_id'];require_live($b,'outpatient');$doctor=(int)$d['doctor'];
        need(role(['doctor'],$b,$doctor),'Select an active branch doctor.');credential($doctor,'doctor');$start=timestamp(required($d,'starts_at'));$minutes=(int)($d['minutes']??15);need($minutes>=5 && $minutes<=120,'Appointment duration must be 5–120 minutes.');
        foreach(records('appointment',['branch_id'=>$b,'owner'=>$doctor],5000) as $slot) if(!in_array($slot['state'],['cancelled','no_show'],true)) {
            $oldStart=strtotime($slot['data']['starts_at']);need(strtotime($start)+$minutes*60<=$oldStart || strtotime($start)>=$oldStart+(int)$slot['data']['minutes']*60,'This doctor already has an overlapping appointment.',409);
        }
        return write('appointment',['starts_at'=>$start,'minutes'=>$minutes,'reason'=>sanitize_text_field($d['reason']??''),'doctor'=>$doctor],index_for($p,['owner'=>$doctor,'state'=>role(['reception'],$b)?'confirmed':'requested']));
      case 'appointment.transition':
        $r=get(required($d,'id'),'appointment');need(read_allowed($r),'Appointment not found.',404);$state=required($d,'state');
        need(in_array($state,['confirmed','arrived','completed','cancelled','no_show'],true),'Invalid appointment state.');
        if($state!=='cancelled') require_role(['reception','doctor'],$r['branch_id']);return write('appointment',$r['data'],['state'=>$state],$r);
      case 'encounter.create':
        $p=get(required($d,'patient_id'),'patient');require_role(['doctor'],$p['branch_id']);require_patient($p,'clinical',$p['branch_id']);credential(get_current_user_id(),'doctor');require_live($p['branch_id'],'outpatient');
        $data=['doctor'=>get_current_user_id(),'occurred_at'=>gmdate('c'),'complaints'=>required($d,'complaints'),'findings'=>plain($d['findings']??''),'assessment'=>required($d,'assessment'),'advice'=>plain($d['advice']??''),'follow_up'=>sanitize_text_field($d['follow_up']??''),'allergies'=>plain($d['allergies']??'Unknown')];
        return write('encounter',$data,index_for($p,['owner'=>get_current_user_id(),'state'=>'draft']));
      case 'encounter.sign':
        $r=get(required($d,'id'),'encounter');require_patient(get($r['patient_id'],'patient'),'clinical',$r['branch_id']);need($r['owner']===get_current_user_id(),'Only the treating author can sign.',403);credential(get_current_user_id(),'doctor');require_live($r['branch_id'],'outpatient');
        need($r['state']==='draft','Encounter already signed.');$data=$r['data'];$data['signed_at']=gmdate('c');return write('encounter',$data,['state'=>'signed'],$r);
      case 'prescription.save':
        $enc=get(required($d,'encounter_id'),'encounter');$p=get($enc['patient_id'],'patient');require_role(['doctor'],$enc['branch_id']);require_patient($p,'clinical',$enc['branch_id']);credential(get_current_user_id(),'doctor');require_live($enc['branch_id'],'outpatient');need($enc['owner']===get_current_user_id(),'Only the treating doctor can prescribe.',403);
        $old=!empty($d['id'])?get($d['id'],'prescription'):null;
        if($old){need($old['state']==='draft' && $old['owner']===get_current_user_id() && $old['data']['encounter_id']===$enc['id'],'Only your matching draft may be edited.');revision($old,$d);}
        $data=['encounter_id'=>$enc['id'],'series'=>$old['data']['series']??wp_generate_uuid4(),'version'=>$old['data']['version']??1,'previous'=>$old['data']['previous']??'',
            'medicines'=>medicines((array)($d['medicines']??[]),$old['data']??null),'advice'=>plain($d['advice']??''),'investigations'=>plain($d['investigations']??''),'reason'=>$old['data']['reason']??''];
        return write('prescription',$data,index_for($enc,['owner'=>get_current_user_id(),'state'=>'draft']),$old);
      case 'prescription.issue':
        $r=get(required($d,'id'),'prescription');need($r['owner']===get_current_user_id() && $r['state']==='draft','Only your draft can be issued.');require_role(['doctor'],$r['branch_id']);require_patient(get($r['patient_id'],'patient'),'clinical',$r['branch_id']);$cred=credential(get_current_user_id(),'doctor');require_live($r['branch_id'],'outpatient');revision($r,$d);
        $data=$r['data'];$data['snapshot']=['patient'=>get($r['patient_id'],'patient')['data'],'branch'=>get($r['branch_id'],'branch')['data'],'doctor'=>['name'=>wp_get_current_user()->display_name,'registration'=>$cred['data']['registration'],'qualification'=>$cred['data']['qualification']],'encounter'=>get($data['encounter_id'],'encounter')['data']];
        $data['issued_at']=gmdate('c');$issued=write('prescription',$data,['state'=>'issued'],$r);
        if(!empty($data['previous'])) {$old=get($data['previous'],'prescription');write('prescription',$old['data'],['state'=>'superseded'],$old);release_prescription_holds($old);}
        return $issued;
      case 'prescription.amend': case 'prescription.withdraw':
        $r=get(required($d,'id'),'prescription');need($r['owner']===get_current_user_id() && $r['state']==='issued','Only the issuing doctor can amend this prescription.');require_role(['doctor'],$r['branch_id']);credential(get_current_user_id(),'doctor');require_patient(get($r['patient_id'],'patient'),'clinical',$r['branch_id']);require_live($r['branch_id'],'outpatient');$reason=required($d,'reason');
        if($action==='prescription.withdraw') {$updated=write('prescription',$r['data'],['state'=>'withdrawn'],$r);release_prescription_holds($r);return $updated;}
        foreach(records('prescription',['patient_id'=>$r['patient_id']]) as $candidate) need(($candidate['data']['previous']??'')!==$r['id'],'An amendment already exists.');
        $data=$r['data'];unset($data['snapshot'],$data['issued_at']);$data['previous']=$r['id'];$data['version']++;$data['reason']=$reason;return write('prescription',$data,index_for($r,['owner'=>get_current_user_id(),'state'=>'draft']));
      case 'observation.create':
        $p=get(required($d,'patient_id'),'patient');require_patient($p);$b=$p['branch_id'];require_live($b,'outpatient');
        $kind=required($d,'kind');$units=['bp'=>['mmHg'],'glucose'=>['mg/dL','mmol/L'],'hba1c'=>['%','mmol/mol'],'weight'=>['kg'],'height'=>['cm'],'pulse'=>['bpm'],'temperature'=>['C'],'spo2'=>['%']];
        need(isset($units[$kind]) && in_array($d['unit']??'',$units[$kind],true),'Select a supported observation and original unit.');
        $value=amount($d['value']??'',3);need($value>0,'Reading must be positive.');$second=null;
        if($kind==='bp') {$second=amount($d['second_value']??'',3);need($second>0 && $value>$second,'Enter the paired systolic and diastolic pressures.');}
        $time=timestamp(required($d,'measured_at'));need(strtotime($time)<=time()+300,'Measurement cannot be in the future.');
        return write('observation',['kind'=>$kind,'value'=>(string)$d['value'],'second_value'=>$kind==='bp'?(string)$d['second_value']:null,'unit'=>$d['unit'],'measured_at'=>$time,'context'=>sanitize_text_field($d['context']??''),'source'=>own_patient($p)?'patient_reported':'clinic_observed','note'=>plain($d['note']??'')],index_for($p,['state'=>'recorded']));
      case 'care_plan.create':
        $p=get(required($d,'patient_id'),'patient');require_role(['doctor'],$p['branch_id']);require_patient($p,'clinical',$p['branch_id']);credential(get_current_user_id(),'doctor');require_live($p['branch_id'],'outpatient');
        return write('care_plan',['goals'=>required($d,'goals'),'targets'=>plain($d['targets']??''),'review_date'=>required($d,'review_date'),'response_plan'=>required($d,'response_plan'),'owner'=>get_current_user_id()],index_for($p,['owner'=>get_current_user_id(),'state'=>'active']));
      case 'report.verify': return verify_report($d);
      case 'result.correct':
        $old=get(required($d,'id'),'result');require_patient(get($old['patient_id'],'patient'),'clinical',$old['branch_id']);require_role(['doctor'],$old['branch_id']);credential(get_current_user_id(),'doctor');
        need(empty($old['data']['lab_order']),'Released laboratory results require a laboratory amendment.');$data=$old['data'];
        foreach(['name','value','unit','interval','source_flag','source_location'] as $field) if(isset($d[$field])) $data[$field]=plain((string)$d[$field]);
        $data['previous']=$old['id'];$data['correction_reason']=required($d,'reason');$data['verified_by']=get_current_user_id();$data['verified_at']=gmdate('c');
        return write('result',$data,index_for($old,['state'=>'accepted','unique_ref'=>'correction:'.$old['id']]));
      case 'result.review':
        $r=get(required($d,'id'),'result');$p=get($r['patient_id'],'patient');require_patient($p,'clinical',$r['branch_id']);require_role(['doctor'],$r['branch_id']);credential(get_current_user_id(),'doctor');
        return write('followup',['result_id'=>$r['id'],'note'=>required($d,'note'),'reviewed_at'=>gmdate('c')],index_for($r,['owner'=>get_current_user_id(),'state'=>'completed','unique_ref'=>'result-review:'.$r['id']]));
      case 'lab.create': return create_lab($d);
      case 'lab.transition': return transition_lab($d);
      case 'lab.amend':
        $old=get(required($d,'id'),'lab_order');$processing=$old['data']['processing_branch']??'';need($old['state']==='released' && $processing,'Only an authorized MHS report can be amended.');require_role(['lab_signatory'],$processing);credential(get_current_user_id(),'lab_signatory');require_live($processing,'laboratory');
        foreach(records('lab_order',['patient_id'=>$old['patient_id']]) as $candidate)need(($candidate['data']['previous']??'')!==$old['id'],'An amendment already exists.');
        $data=$old['data'];unset($data['released_at'],$data['released_by'],$data['snapshot']);$data['previous']=$old['id'];$data['amendment_reason']=required($d,'reason');$data['results']=[];$data['qc_evidence']='';$data['tracking'][]=['state'=>'amendment_started','actor'=>get_current_user_id(),'at'=>gmdate('c')];
        return write('lab_order',$data,index_for($old,['owner'=>get_current_user_id(),'state'=>'processing']));
      case 'product.save': case 'stock.receive': case 'order.create': case 'order.review': case 'order.reserve': case 'order.dispense': case 'order.cancel': case 'invoice.create': case 'payment.record': case 'refund.request': case 'refund.approve': case 'shift.open': case 'shift.close': return business($action,$d);
      case 'employee.save': case 'attendance.save': case 'leave.request': case 'leave.approve': case 'leave.reject': case 'leave.cancel': case 'payroll.prepare': case 'payroll.refresh': case 'payroll.adjust': case 'payroll.approve': case 'payroll.reopen': return hr_action($action,$d);
      case 'service.save': case 'service.import': case 'service.branch': return service_action($action,$d);
      case 'launch.open': case 'launch.close': case 'trial.start': case 'trial.end': case 'trial.remove': return launch_action($action,$d);
      case 'voucher.payment': case 'voucher.income': case 'voucher.approve': case 'voucher.reject': case 'voucher.void': return voucher_action($action,$d);
      case 'reference.review':
        $kind=required($d,'kind');require_role($kind==='drug'?['doctor','pharmacist']:['doctor','lab_signatory']);credential(get_current_user_id(),role(['doctor'])?'doctor':($kind==='drug'?'pharmacist':'lab_signatory'));
        global $wpdb;$id=required($d,'id');$review=required($d,'review');need(in_array($review,['Pending','Approved','Rejected'],true),'Invalid review state.');$evidence=required($d,'evidence');
        need($wpdb->update(table('references'),['review'=>$review,'evidence'=>$evidence,'reviewed_by'=>get_current_user_id()],['id'=>$id,'kind'=>$kind])!==false,'Reference not found.');event('reference.reviewed',null,['id'=>$id,'kind'=>$kind,'review'=>$review]);return ['id'=>$id,'review'=>$review];
      case 'consent.create':
        $p=get(required($d,'patient_id'),'patient');require_patient($p);need(own_patient($p) || role(['doctor','nurse'],$p['branch_id']),'Consent must be entered by the patient/proxy or authorized care team.',403);
        return write('consent',['purpose'=>required($d,'purpose'),'decision'=>required($d,'decision'),'version'=>required($d,'version'),'basis'=>required($d,'basis'),'scope'=>plain($d['scope']??''),'expires_at'=>sanitize_text_field($d['expires_at']??'')],index_for($p,['owner'=>$p['owner'],'state'=>'recorded']));
      case 'case.create':
        $b=required($d,'branch_id');$category=required($d,'category');$p=!empty($d['patient_id'])?get($d['patient_id'],'patient'):null;
        need(in_array($category,['enquiry','appointment_support','feedback','complaint','billing_dispute','clinical_safety'],true),'Invalid case category.');
        if($p) {need($p['branch_id']===$b,'Patient branch mismatch.');require_patient($p,$category==='clinical_safety'?'clinical':'registration');}
        else require_role(['crm','manager'],$b);
        return write('case',['category'=>$category,'subject'=>required($d,'subject',200),'message'=>required($d,'message',4000),'next_action'=>plain($d['next_action']??''),'due_at'=>sanitize_text_field($d['due_at']??'')],['branch_id'=>$b,'patient_id'=>$p['id']??'','owner'=>get_current_user_id(),'state'=>'new']);
      case 'case.update':
        $r=get(required($d,'id'),'case');need(read_allowed($r),'Case not found.',404);if(($r['data']['category']??'')==='clinical_safety') require_role(['doctor'],$r['branch_id']);else require_role(['crm','manager'],$r['branch_id']);revision($r,$d);
        $state=required($d,'state');need(in_array($state,['assigned','in_progress','resolved','closed'],true),'Invalid case state.');$data=$r['data'];$data['next_action']=required($d,'next_action');return write('case',$data,['state'=>$state],$r);
      case 'equipment.save':
        $b=required($d,'branch_id');require_role(['owner','manager','inventory'],$b);$old=!empty($d['id'])?get($d['id'],'equipment'):null;if($old){need($old['branch_id']===$b,'Branch mismatch.');revision($old,$d);}
        return write('equipment',['name'=>required($d,'name',200),'asset_number'=>required($d,'asset_number',100),'serial'=>sanitize_text_field($d['serial']??''),'service_due'=>sanitize_text_field($d['service_due']??''),'calibration_due'=>sanitize_text_field($d['calibration_due']??''),'responsible'=>required($d,'responsible',200),'notes'=>plain($d['notes']??'')],['branch_id'=>$b,'state'=>'registered'],$old);
      case 'education.save':
        require_role(['doctor']);credential(get_current_user_id(),'doctor');$old=!empty($d['id'])?get($d['id'],'education'):null;if($old)revision($old,$d);
        $state=$d['state']??'draft';need(in_array($state,['draft','approved','retired'],true),'Invalid education state.');
        return write('education',['title'=>required($d,'title',200),'body'=>required($d,'body',20000),'language'=>in_array($d['language']??'',['en','bn'],true)?$d['language']:'en','source'=>required($d,'source',1000),'review_date'=>required($d,'review_date'),'reviewed_by'=>get_current_user_id()],['state'=>$state],$old);
      case 'evaluation.create':
        $b=required($d,'branch_id');require_role(['hr','manager'],$b);$subject=(int)$d['user_id'];need(role(ROLES,$b,$subject),'Select branch staff.');
        return write('evaluation',['period'=>required($d,'period'),'criteria'=>required($d,'criteria',4000),'evidence'=>required($d,'evidence',4000),'development_plan'=>required($d,'development_plan',4000),'staff_response'=>plain($d['staff_response']??''),'previous'=>sanitize_text_field($d['previous']??'')],['branch_id'=>$b,'owner'=>$subject,'state'=>'reviewed']);
      default: throw new Failure('This workflow is not available.',404);
    }
}

function create_lab(array $d): array {
    $p=get(required($d,'patient_id'),'patient');$b=$p['branch_id'];require_role(['doctor','collector'],$b);require_patient($p,role(['collector'],$b)?'registration':'clinical',$b);require_live($b,'collection');
    $processing=sanitize_text_field($d['processing_branch']??'');$partner=sanitize_text_field($d['partner_name']??'');need((bool)$processing!==($partner!==''),'Select one processing source: MHS branch or named partner.');
    if($processing){need(trial_branch_id($processing)===trial_branch_id($b),'A trial sample must stay inside the trial, and a real sample must stay outside it.');require_live($processing,'laboratory');}
    return write('lab_order',['test_name'=>required($d,'test_name',250),'specimen'=>required($d,'specimen',150),'processing_branch'=>$processing,'partner_name'=>$partner,'barcode'=>'MHS-'.strtoupper(bin2hex(random_bytes(6))),
        'expected_at'=>timestamp(required($d,'expected_at')),'tracking'=>[],'responsible'=>get_current_user_id()],index_for($p,['owner'=>get_current_user_id(),'state'=>'ordered']));
}
function result_rows(array $rows): array {
    need(count($rows)>0 && count($rows)<=150,'Enter 1–150 source result rows.');$output=[];
    foreach($rows as $raw) {
        $row=[];foreach(['name','value'] as $field)$row[$field]=required($raw,$field,500);
        foreach(['unit','interval','source_flag','method','specimen','source_location'] as $field)$row[$field]=plain((string)($raw[$field]??''));
        $row['measured_at']=!empty($raw['measured_at'])?timestamp($raw['measured_at']):'';$output[]=$row;
    }return $output;
}
function transition_lab(array $d): array {
    $r=get(required($d,'id'),'lab_order');$state=required($d,'state');$data=$r['data'];$processing=$data['processing_branch'];
    $transitions=['ordered'=>['collected','cancelled'],'collected'=>['dispatched','rejected'],'dispatched'=>['received','rejected'],'received'=>['processing','rejected'],'processing'=>['review'],'review'=>['released']];
    need(in_array($state,$transitions[$r['state']]??[],true),'Invalid specimen/report transition.');
    if(in_array($state,['collected','dispatched','cancelled'],true)) {require_role(['collector'],$r['branch_id']);require_live($r['branch_id'],'collection');}
    else {need((bool)$processing,'Partner reports are uploaded as source documents, not issued as MHS reports.');require_live($processing,'laboratory');require_role($state==='released'?['lab_signatory']:['technologist','lab_signatory'],$processing);}
    if($state==='review') {$data['results']=result_rows((array)($d['results']??[]));foreach($data['results'] as $entry)need(!empty($entry['measured_at']),'Laboratory results require actual measurement dates.');$data['qc_evidence']=required($d,'qc_evidence');}
    if($state==='released') {
        credential(get_current_user_id(),'lab_signatory');need(!empty($data['qc_evidence']) && !empty($data['results']),'QC and reviewed results are required.');
        $data['released_by']=get_current_user_id();$data['released_at']=gmdate('c');$signatory=credential(get_current_user_id(),'lab_signatory');
        $data['snapshot']=['patient'=>get($r['patient_id'],'patient')['data'],'branch'=>get($processing,'branch')['data'],'signatory'=>['name'=>wp_get_current_user()->display_name,'registration'=>$signatory['data']['registration'],'qualification'=>$signatory['data']['qualification']]];
        foreach($data['results'] as $i=>$result){
            $previous='';if(!empty($data['previous'])){foreach(records('result',['patient_id'=>$r['patient_id']]) as $prior)if(($prior['data']['lab_order']??'')===$data['previous'] && ($prior['data']['component_index']??-1)===$i)$previous=$prior['id'];}
            write('result',array_merge($result,['lab_order'=>$r['id'],'component_index'=>$i,'issuer'=>get($processing,'branch')['data']['name'],'verified_by'=>get_current_user_id(),'verified_at'=>gmdate('c'),'previous'=>$previous,'correction_reason'=>$data['amendment_reason']??'']),index_for($r,['state'=>'accepted','unique_ref'=>'lab-result:'.$r['id'].':'.$i]));
        }
        if(!empty($data['previous'])){$old=get($data['previous'],'lab_order');write('lab_order',$old['data'],['state'=>'superseded'],$old);}
        write('followup',['kind'=>'result_review','lab_order'=>$r['id'],'due_at'=>gmdate('c'),'note'=>'Review released results and arrange patient communication.'],index_for($r,['owner'=>$data['responsible'],'state'=>'open']));
    }
    $data['tracking'][]=['state'=>$state,'actor'=>get_current_user_id(),'at'=>gmdate('c'),'note'=>plain($d['note']??'')];
    return write('lab_order',$data,['state'=>$state],$r);
}

require_once __DIR__.'/business.php';
