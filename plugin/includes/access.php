<?php
namespace MHS;
defined('ABSPATH') || exit;

const ROLES=['owner','reception','doctor','nurse','collector','technologist','lab_signatory','pharmacist','cashier','inventory','finance','crm','manager','hr','investor','auditor','blood_coordinator'];
// Held outside any branch. Covers every branch and is the only role that can change network-wide settings.
const NETWORK_OWNER='network_owner';
const MAX_NETWORK_OWNERS=3;
// A manager runs every operational desk of their own branch. Roles that need a professional credential
// (doctor, nurse, technologist, lab_signatory, pharmacist) are never implied and must be assigned separately.
const MANAGER_COVERS=['reception','collector','cashier','inventory','finance','crm','hr','auditor'];
// Responsibilities a manager may not hand out; these stay with the branch owner or central owner.
const MANAGER_CANNOT_ASSIGN=['owner','manager','investor','auditor'];
function covered_roles(string $role): array {
    if($role==='manager') return ['manager',...MANAGER_COVERS];
    if($role===NETWORK_OWNER) return [NETWORK_OWNER,'owner','manager',...MANAGER_COVERS];
    return [$role];
}
function assignments(?int $user=null): array {
    $user??=get_current_user_id(); if (!$user || !get_userdata($user)) return [];
    return array_values(array_filter(records('assignment',['owner'=>$user],1000),fn($r)=>$r['state']==='active' && (empty($r['data']['expires_at']) || strtotime($r['data']['expires_at'])>time())));
}
function role(array $roles,?string $branch=null,?int $user=null): bool {
    foreach(assignments($user) as $r) if(array_intersect(covered_roles($r['data']['role']),$roles) && (!$branch || $r['branch_id']===$branch || $r['data']['role']===NETWORK_OWNER)) return true;
    return false;
}
function network_owner(?int $user=null): bool { return role([NETWORK_OWNER],null,$user); }
/** Accounts that hold central owner access now. */
function network_owner_ids(): array {
    $ids=[];foreach(records('assignment',['branch_id'=>'','state'=>'active'],1000) as $r)if($r['data']['role']===NETWORK_OWNER && network_owner($r['owner']))$ids[]=$r['owner'];
    return array_values(array_unique($ids));
}
function require_network_owner(): void { need(network_owner(),'Only a central owner can do this.',403); }
/** Roles the current user may grant or revoke in a branch. */
function assignable_roles(string $branch): array {
    if(network_owner()) return ROLES;
    if(role(['owner'],$branch)) return array_values(array_diff(ROLES,['owner']));
    if(role(['manager'],$branch)) return array_values(array_diff(ROLES,MANAGER_CANNOT_ASSIGN));
    return [];
}
/** Accounts that belong to a branch: created for it, or ever assigned to it. */
function branch_accounts(string $branch): array {
    $ids=array_map('intval',get_users(['meta_key'=>'mhs_created_branch','meta_value'=>$branch,'fields'=>'ID','number'=>5000]));
    foreach(records('assignment',['branch_id'=>$branch],5000) as $r)$ids[]=$r['owner'];
    return array_values(array_unique($ids));
}
function require_role(array $roles,?string $branch=null,?int $user=null): void {
    need(role($roles,$branch,$user),'This action is outside your assigned responsibilities.',403);
}
function staff(?int $user=null): bool { $user??=get_current_user_id();return count(assignments($user))>0 || ($user>0 && user_can($user,'manage_options')); }
function credential(int $user,string $kind): array {
    foreach(records('credential',['owner'=>$user]) as $r) {
        if($r['state']==='verified' && $r['data']['kind']===$kind && (empty($r['data']['expires_on']) || $r['data']['expires_on']>=today())) return $r;
    }
    throw new Failure('A current verified professional credential is required.',403);
}
function own_patient(array $patient, string $scope='clinical',?int $user=null): bool {
    $user??=get_current_user_id();
    if($patient['owner']===$user && $user>0) return true;
    foreach(records('proxy',['patient_id'=>$patient['id'],'owner'=>$user]) as $grant) {
        if($grant['state']==='active' && in_array($scope,$grant['data']['scope']??[],true) && (empty($grant['data']['expires_at']) || strtotime($grant['data']['expires_at'])>time())) return true;
    }
    return false;
}
function care(array $patient,?string $branch=null,?int $user=null): bool {
    $user??=get_current_user_id();
    foreach(records('care',['patient_id'=>$patient['id'],'owner'=>$user]) as $r) {
        if($r['state']==='active' && (!$branch || $r['branch_id']===$branch) && role(['doctor','nurse'],$r['branch_id'],$user)
            && (empty($r['data']['expires_at']) || strtotime($r['data']['expires_at'])>time())) return true;
    }
    return false;
}
/** Who may read a patient's records. A central owner may read everything; each view is logged like any other. */
function patient_access(array $patient,string $purpose='clinical',?string $branch=null): bool {
    return network_owner() || patient_relation($patient,$purpose,$branch);
}
/** Who may add to a patient's records. Owner access alone is never enough to write clinical entries. */
function patient_relation(array $patient,string $purpose='clinical',?string $branch=null): bool {
    if(own_patient($patient,$purpose)) return true;
    if(care($patient,$branch)) return true;
    if($purpose==='registration') return role(['reception','collector'],$patient['branch_id']);
    if($purpose==='billing') return role(['finance','cashier'],$patient['branch_id']);
    return false;
}
function require_patient(array $patient,string $purpose='clinical',?string $branch=null): void {
    need(patient_relation($patient,$purpose,$branch),'You do not have the required patient relationship.',403);
}
/** A pharmacist with a current credential may read prescriptions written in the same branch, but not the consultation behind them. */
function dispenser(array $rx): bool {
    if($rx['state']==='draft' || !role(['pharmacist'],$rx['branch_id']))return false;
    try{credential(get_current_user_id(),'pharmacist');return true;}catch(Failure $e){return false;}
}
function read_allowed(array $r): bool {
    $user=get_current_user_id(); if(!$user) return false;
    if(network_owner($user)) return true;
    $d=$r['data']; $b=$r['branch_id'];
    switch($r['kind']) {
      case 'branch':
        if(role(ROLES,$r['id']))return true;
        foreach(records('patient',['owner'=>$user]) as $p)if($p['branch_id']===$r['id'])return true;
        return false;
      case 'assignment': case 'credential': return $r['owner']===$user || ($b===''?network_owner():role(['owner','manager','hr'],$b));
      case 'patient': return patient_access($r,'registration') || patient_access($r,'billing') || role(['pharmacist'],$b);
      case 'care': case 'proxy': return $r['owner']===$user || role(['owner'],$b) || care(get($r['patient_id'],'patient'));
      case 'prescription': return patient_access(get($r['patient_id'],'patient')) || dispenser($r);
      case 'encounter': case 'observation': case 'care_plan': case 'result': case 'followup':
        return !empty($r['patient_id']) && patient_access(get($r['patient_id'],'patient'));
      case 'document': return document_allowed($r);
      case 'appointment': return $r['owner']===$user || role(['reception'],$b) || patient_access(get($r['patient_id'],'patient'));
      case 'lab_order': return role(['collector'],$b) || (!empty($d['processing_branch']) && role(['technologist','lab_signatory'],$d['processing_branch'])) || patient_access(get($r['patient_id'],'patient'));
      case 'product': return ($r['state']==='approved' && !live_gaps($b,'pharmacy',true)) || role(['pharmacist','inventory'],$b);
      case 'batch': case 'reservation': case 'stock_movement': return role(['pharmacist','inventory'],$b);
      case 'order': return $r['owner']===$user || role(['pharmacist','manager'],$b);
      case 'invoice': case 'payment': case 'refund': case 'credit_note': return role(['cashier','finance'],$b) || ($r['patient_id'] && own_patient(get($r['patient_id'],'patient'),'billing')) || $r['owner']===$user;
      case 'service': return network_owner() || (bool)led_branches(ROLES,null);
      case 'employee': case 'leave': return ($r['owner']>0 && $r['owner']===$user) || role(['hr','owner'],$b);
      case 'payroll': return role(['hr','finance','owner'],$b);
      case 'voucher': return $r['owner']===$user || role(['finance','owner'],$b);
      case 'shift': return $r['owner']===$user || role(['finance'],$b);
      case 'case': return ($d['category']??'')==='clinical_safety' ? ($r['patient_id'] && care(get($r['patient_id'],'patient'))) : ($r['author']===$user || role(['crm','manager'],$b));
      case 'consent': return patient_access(get($r['patient_id'],'patient'));
      case 'equipment': return role(['owner','manager','inventory'],$b);
      case 'education': return $r['state']==='approved' || role(['owner','doctor'],$b?:null);
      case 'evaluation': return $r['owner']===$user || role(['hr','manager'],$b);
      case 'investment': case 'investor_statement': return role(['finance'],$b) || ($r['owner']===$user && $r['state']==='approved');
      case 'donor': case 'blood_request': return $r['owner']===$user || role(['blood_coordinator'],$b);
      default: return false;
    }
}
function public_record(array $r): array {
    need(read_allowed($r),'Record not found.',404);
    if($r['kind']==='patient' && !patient_access($r)) {
        // Cashiers, accounts and pharmacists only need to pick the right person for a bill or a sale.
        $fields=patient_access($r,'registration')?['number','name','date_of_birth','sex','phone','address','identity_verified']:['number','name','phone'];
        $r['data']=array_intersect_key($r['data'],array_flip($fields));
    }
    if(in_array($r['kind'],['assignment','credential'],true)){$account=get_userdata($r['owner']);if($account)$r['data']['person']=$account->display_name;}
    if($r['kind']==='branch') {unset($r['data']['internal_notes']);if(!role(ROLES,$r['id']))unset($r['data']['opened'],$r['data']['closed']);}
    if($r['kind']==='prescription') {
        $patient=get($r['patient_id'],'patient');$snapshot=$r['data']['snapshot']??[];
        // Allergies come first because they matter most when medicine is handed over.
        if(!patient_access($patient))$r['data']=['patient_number'=>$patient['data']['number'],'allergies'=>$snapshot['encounter']['allergies']??$patient['data']['allergies']??'Unknown']+array_intersect_key($r['data'],array_flip(['version','issued_at','medicines','advice']))+['doctor_registration'=>$snapshot['doctor']['registration']??''];
        $r['data']=['patient_name'=>$patient['data']['name']]+$r['data'];
    }
    if($r['kind']==='document') unset($r['data']['storage_key']);
    if(in_array($r['kind'],['encounter','prescription'],true)){$professional=get_userdata($r['owner']);if($professional)$r['data']['doctor_name']=$professional->display_name;}
    if($r['kind']==='appointment'){$professional=get_userdata($r['owner']);if($professional)$r['data']['doctor']=$professional->display_name;}
    foreach(['verified_by','reviewed_by','released_by','prepared_by','approved_by','rejected_by','cancelled_by'] as $field)if(!empty($r['data'][$field])){$professional=get_userdata((int)$r['data'][$field]);if($professional)$r['data'][$field.'_name']=$professional->display_name;}
    return $r;
}
function live_gaps(string $branch,string $service,bool $internet=false): array {
    if(defined('MHS_TEST_MODE') && MHS_TEST_MODE && PHP_SAPI==='cli') return [];
    $b=get($branch,'branch');$gaps=trial_branch($b)?trial_gaps($b,$internet):array_merge(network_gaps(),service_gaps($b,$service,$internet));
    if(!service_open($b,$service))array_unshift($gaps,'A central owner has not opened this service');
    return $gaps;
}
function require_live(string $branch,string $service,bool $internet=false): void {
    $gaps=live_gaps($branch,$service,$internet); need(!$gaps,'This service is not open in this branch. '.implode('; ',$gaps).'.',409);
}
