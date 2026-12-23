<?php
namespace MHS;
defined('ABSPATH') || exit;

// A central owner opens one service in one branch at a time, and only when nothing on the launch checklist is missing.
// Every request checks the list again, so a service also stops by itself when an approval expires.
const LAUNCH_SERVICES=['outpatient','collection','laboratory','pharmacy','retail'];
const TRIAL_SERVICES=['outpatient','collection','laboratory','pharmacy'];
const LAUNCH_POLICIES=['privacy_retention'=>'How long records are kept, and who may see them','identity_recovery'=>'How a person is identified before a lost account is restored','consent_policy'=>'How patients give consent',
    'downtime_plan'=>'How staff work when MHS is not available','clinical_owner'=>'The person responsible for clinical care','finance_owner'=>'The person responsible for money','technical_owner'=>'The person responsible for the system',
    'backup_destination'=>'Where backups are kept outside the server','restore_evidence'=>'Proof that a backup was restored and checked','capacity_evidence'=>'Proof that the system can carry a busy day'];

/** A practice copy with made-up people. The live address can never be one, whatever its settings say. */
function trial(): bool {
    return defined('MHS_TRIAL') && MHS_TRIAL && wp_parse_url(home_url(),PHP_URL_HOST)!=='mhs.medimine.com.bd';
}
/**
 * A trial branch lives on the real site beside the branch it copies, for made-up patients only. It has its own numbers,
 * bills and accounts, stays out of every real total, and never opens or changes a real branch.
 */
function trial_branch(array $branch): bool { return !empty($branch['data']['trial_of']); }
function trial_branch_id(string $id): bool { return $id!=='' && trial_branch(get($id,'branch')); }
/** Trials that have ended. Their records are kept but no longer appear in lists. */
function ended_trials(): array {
    $ids=[];foreach(records('branch',['state'=>'closed'],5000) as $b)if(trial_branch($b))$ids[$b['id']]=true;return $ids;
}
/** Missing items that hold back every branch. */
function network_gaps(): array {
    $policy=get_option('mhs_policy',[]);$gaps=[];
    if(!defined('MHS_ALLOW_CLINICAL') || !MHS_ALLOW_CLINICAL)$gaps[]='The main safety setting on the server is still off';
    foreach(LAUNCH_POLICIES as $field=>$label)if(empty($policy[$field]))$gaps[]=$label;
    if(!trial() && (empty($policy['backup_verified_at']) || strtotime($policy['backup_verified_at'])<time()-900))$gaps[]='A checked backup outside the server, made in the last 15 minutes';
    return $gaps;
}
/** Missing items for one service in one branch. */
function service_gaps(array $branch,string $service,bool $internet=false): array {
    $d=$branch['data'];$cap=$d['capabilities'][$service]??[];$gaps=[];
    if($branch['state']!=='active')$gaps[]='The branch is not set to active';
    if(empty($d['legal_owner_verified']))$gaps[]='The legal owner is not verified';
    foreach(['owner'=>'Responsible staff member','authorization'=>'Licence or authorization','coverage'=>'Professional cover during opening hours'] as $field=>$label)if(empty($cap[$field]))$gaps[]=$label;
    if(empty($cap['active']) || empty($cap['reviewed_by']))$gaps[]='The service setup is not approved';
    if(!empty($cap['valid_until']) && $cap['valid_until']<today())$gaps[]='The licence or authorization has expired';
    if($internet && empty($cap['internet_authorization']))$gaps[]='Internet-sale authorization';
    return $gaps;
}
/** A trial has made-up patients, so it needs no licence or backup, but it can never sell to the public. */
function trial_gaps(array $branch,bool $internet=false): array {
    $gaps=[];if($branch['state']!=='active')$gaps[]='The trial has ended';if($internet)$gaps[]='A trial branch does not sell online';return $gaps;
}
function service_open(array $branch,string $service): bool { return !empty($branch['data']['opened'][$service]); }
function launch_action(string $action,array $d): array {
    if($action==='trial.start')return trial_start($d);
    if($action==='trial.end')return trial_end($d);
    if($action==='trial.remove')return trial_remove($d);
    $b=get(required($d,'branch_id'),'branch');$service=required($d,'service');need(in_array($service,LAUNCH_SERVICES,true),'Invalid service.');$data=$b['data'];
    if($action==='launch.close') {
        // Closing is the safe direction, so the people running the branch can do it at once.
        require_role(['owner','manager'],$b['id']);revision($b,$d);need(service_open($b,$service),'This service is not open.');
        $data['closed'][$service]=['by'=>get_current_user_id(),'at'=>gmdate('c'),'reason'=>required($d,'reason')];unset($data['opened'][$service]);
        return write('branch',$data,[],$b);
    }
    require_network_owner();revision($b,$d);need(!service_open($b,$service),'This service is already open.');need(!empty($d['confirmed']),'Confirm that this service may open.');
    $gaps=trial_branch($b)?trial_gaps($b):array_merge(network_gaps(),service_gaps($b,$service));need(!$gaps,'This service cannot open yet. Still missing: '.implode('; ',$gaps).'.',409);
    $data['opened'][$service]=['by'=>get_current_user_id(),'at'=>gmdate('c')];unset($data['closed'][$service]);
    return write('branch',$data,[],$b);
}
function trial_start(array $d): array {
    require_network_owner();$real=get(required($d,'branch_id'),'branch');need(!trial_branch($real),'Choose a real branch.');need($real['state']!=='closed','This branch is closed.');
    need(!empty($d['confirmed']),'Confirm that only made-up patients will be used.');$round=1;
    foreach(records('branch',[],5000) as $b)if(($b['data']['trial_of']??'')===$real['id']){need($b['state']==='closed','A trial is already running for this branch.',409);$round++;}
    $code='TRIAL'.($round>1?$round:'').'-'.$real['data']['code'];$open=['by'=>get_current_user_id(),'at'=>gmdate('c')];
    $trial=write('branch',['code'=>$code,'name'=>'TRIAL '.$real['data']['name'],'centre_type'=>$real['data']['centre_type'],'city'=>$real['data']['city'],'address'=>$real['data']['address']??'','hours'=>$real['data']['hours']??'',
        'legal_owner'=>'','legal_owner_verified'=>false,'capabilities'=>[],'opened'=>array_fill_keys(TRIAL_SERVICES,$open),'closed'=>[],'trial_of'=>$real['id']],['state'=>'active','unique_ref'=>'branch:'.$code]);
    // Staff keep their own logins and exactly the responsibilities they already hold in the real branch.
    foreach(records('assignment',['branch_id'=>$real['id'],'state'=>'active'],5000) as $r)
        write('assignment',['role'=>$r['data']['role'],'reason'=>'Trial with made-up patients','expires_at'=>$r['data']['expires_at']??''],['branch_id'=>$trial['id'],'owner'=>$r['owner'],'state'=>'active','unique_ref'=>'role:'.$r['owner'].':'.$trial['id'].':'.$r['data']['role']]);
    return $trial;
}
/** While a trial runs, a responsibility given or taken away in the real branch changes in the trial too. */
function follow_in_trial(array $assignment): array {
    foreach(records('branch',['state'=>'active'],5000) as $b)if(($b['data']['trial_of']??'')===$assignment['branch_id'] && $assignment['branch_id']!=='') {
        $old=null;foreach(records('assignment',['branch_id'=>$b['id'],'owner'=>$assignment['owner']],1000) as $r)if($r['data']['role']===$assignment['data']['role'])$old=$r;
        if(!$old && $assignment['state']!=='active')continue;
        write('assignment',['reason'=>'Trial with made-up patients']+$assignment['data'],['branch_id'=>$b['id'],'owner'=>$assignment['owner'],'state'=>$assignment['state'],'unique_ref'=>'role:'.$assignment['owner'].':'.$b['id'].':'.$assignment['data']['role']],$old);
    }
    return $assignment;
}
function trial_end(array $d): array {
    require_network_owner();$b=get(required($d,'branch_id'),'branch');need(trial_branch($b),'This is not a trial branch.');need($b['state']==='active','This trial has already ended.');revision($b,$d);
    need(!empty($d['confirmed']),'Confirm that the trial may end.');$data=$b['data'];$data['opened']=[];$data['ended_at']=gmdate('c');
    foreach(records('assignment',['branch_id'=>$b['id'],'state'=>'active'],5000) as $r)write('assignment',$r['data'],['state'=>'revoked'],$r);
    return write('branch',$data,['state'=>'closed'],$b);
}
/** Permanently deletes everything saved in an ended trial. The audit history keeps its encrypted entries, because removing any would break its chain. */
function trial_remove(array $d): array {
    global $wpdb;require_network_owner();$b=get(required($d,'branch_id'),'branch');need(trial_branch($b),'Only trial records can be removed.',403);need($b['state']==='closed','End the trial first.');revision($b,$d);
    need(strtoupper(trim((string)($d['confirm_word']??'')))==='REMOVE','Type REMOVE to delete the trial records.');
    $files=[];foreach(all_records('document',$b['id']) as $r)$files[]=$r['data']['storage_key']??'';
    $count=(int)$wpdb->query($wpdb->prepare('DELETE FROM '.table('records').' WHERE branch_id=%s AND branch_id<>%s',$b['id'],''));
    need($wpdb->query($wpdb->prepare('DELETE FROM '.table('records').' WHERE id=%s AND kind=%s',$b['id'],'branch'))===1,'The trial could not be removed.',503);
    // Files go last, so a failed deletion above leaves both the records and their files in place.
    event('trial.removed',$b,['records'=>$count]);array_map(__NAMESPACE__.'\\delete_blob',$files);return ['removed'=>$count];
}
/** One row per branch and service for the launch checklist. */
function launch_rows(array $branches): array {
    $rows=[];
    foreach($branches as $b)if(!trial_branch($b) && role(['owner','manager'],$b['id']))foreach(LAUNCH_SERVICES as $service) {
        $closed=$b['data']['closed'][$service]??null;
        $rows[]=['branch_id'=>$b['id'],'branch'=>$b['data']['name'],'service'=>$service,'open'=>service_open($b,$service),'opened_at'=>$b['data']['opened'][$service]['at']??'','closed_reason'=>$closed['reason']??'','gaps'=>service_gaps($b,$service)];
    }
    return $rows;
}

// A practice copy must never look like the live system or write to a real person.
if(defined('MHS_TRIAL') && MHS_TRIAL) {
    add_filter('pre_wp_mail',fn($value)=>trial()?true:$value);
    add_filter('login_message',fn($message)=>trial()?'<p class="message"><strong>Practice copy.</strong> Use made-up patients only.</p>'.$message:$message);
}
