<?php
namespace MHS;
defined('ABSPATH') || exit;

// A central owner opens one service in one branch at a time, and only when nothing on the launch checklist is missing.
// Every request checks the list again, so a service also stops by itself when an approval expires.
const LAUNCH_SERVICES=['outpatient','collection','laboratory','pharmacy','retail'];
const LAUNCH_POLICIES=['privacy_retention'=>'How long records are kept, and who may see them','identity_recovery'=>'How a person is identified before a lost account is restored','consent_policy'=>'How patients give consent',
    'downtime_plan'=>'How staff work when MHS is not available','clinical_owner'=>'The person responsible for clinical care','finance_owner'=>'The person responsible for money','technical_owner'=>'The person responsible for the system',
    'backup_destination'=>'Where backups are kept outside the server','restore_evidence'=>'Proof that a backup was restored and checked','capacity_evidence'=>'Proof that the system can carry a busy day'];

/** A practice copy with made-up people. The live address can never be one, whatever its settings say. */
function trial(): bool {
    return defined('MHS_TRIAL') && MHS_TRIAL && wp_parse_url(home_url(),PHP_URL_HOST)!=='mhs.medimine.com.bd';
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
function service_open(array $branch,string $service): bool { return !empty($branch['data']['opened'][$service]); }
function launch_action(string $action,array $d): array {
    $b=get(required($d,'branch_id'),'branch');$service=required($d,'service');need(in_array($service,LAUNCH_SERVICES,true),'Invalid service.');$data=$b['data'];
    if($action==='launch.close') {
        // Closing is the safe direction, so the people running the branch can do it at once.
        require_role(['owner','manager'],$b['id']);revision($b,$d);need(service_open($b,$service),'This service is not open.');
        $data['closed'][$service]=['by'=>get_current_user_id(),'at'=>gmdate('c'),'reason'=>required($d,'reason')];unset($data['opened'][$service]);
        return write('branch',$data,[],$b);
    }
    require_network_owner();revision($b,$d);need(!service_open($b,$service),'This service is already open.');need(!empty($d['confirmed']),'Confirm that this service may open.');
    $gaps=array_merge(network_gaps(),service_gaps($b,$service));need(!$gaps,'This service cannot open yet. Still missing: '.implode('; ',$gaps).'.',409);
    $data['opened'][$service]=['by'=>get_current_user_id(),'at'=>gmdate('c')];unset($data['closed'][$service]);
    return write('branch',$data,[],$b);
}
/** One row per branch and service for the launch checklist. */
function launch_rows(array $branches): array {
    $rows=[];
    foreach($branches as $b)if(role(['owner','manager'],$b['id']))foreach(LAUNCH_SERVICES as $service) {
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
