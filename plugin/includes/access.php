<?php
namespace MHS;
defined('ABSPATH') || exit;

const ROLES=['owner','reception','doctor','nurse','collector','technologist','lab_signatory','pharmacist','cashier','inventory','finance','crm','manager','hr','investor','auditor','blood_coordinator'];
function assignments(?int $user=null): array {
    $user??=get_current_user_id(); if (!$user || !get_userdata($user)) return [];
    return array_values(array_filter(records('assignment',['owner'=>$user],1000),fn($r)=>$r['state']==='active' && (empty($r['data']['expires_at']) || strtotime($r['data']['expires_at'])>time())));
}
function role(array $roles,?string $branch=null,?int $user=null): bool {
    foreach(assignments($user) as $r) if(in_array($r['data']['role'],$roles,true) && (!$branch || $r['branch_id']===$branch)) return true;
    return false;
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
function patient_access(array $patient,string $purpose='clinical',?string $branch=null): bool {
    if(own_patient($patient,$purpose)) return true;
    if(care($patient,$branch)) return true;
    if($purpose==='registration') return role(['reception','collector'],$patient['branch_id']);
    if($purpose==='billing') return role(['finance','cashier'],$patient['branch_id']);
    return false;
}
function require_patient(array $patient,string $purpose='clinical',?string $branch=null): void {
    need(patient_access($patient,$purpose,$branch),'You do not have the required patient relationship.',403);
}
function read_allowed(array $r): bool {
    $user=get_current_user_id(); if(!$user) return false;
    $d=$r['data']; $b=$r['branch_id'];
    switch($r['kind']) {
      case 'branch':
        if(role(ROLES,$r['id']))return true;
        foreach(records('patient',['owner'=>$user]) as $p)if($p['branch_id']===$r['id'])return true;
        return false;
      case 'assignment': case 'credential': return $r['owner']===$user || role(['owner'],$b);
      case 'patient': return patient_access($r,'registration');
      case 'care': case 'proxy': return $r['owner']===$user || role(['owner'],$b) || care(get($r['patient_id'],'patient'));
      case 'encounter': case 'prescription': case 'observation': case 'care_plan': case 'result': case 'followup':
        return !empty($r['patient_id']) && patient_access(get($r['patient_id'],'patient'));
      case 'document': return document_allowed($r);
      case 'appointment': return $r['owner']===$user || role(['reception'],$b) || patient_access(get($r['patient_id'],'patient'));
      case 'lab_order': return role(['collector'],$b) || (!empty($d['processing_branch']) && role(['technologist','lab_signatory'],$d['processing_branch'])) || patient_access(get($r['patient_id'],'patient'));
      case 'product': return ($r['state']==='approved' && !live_gaps($b,'pharmacy',true)) || role(['pharmacist','inventory'],$b);
      case 'batch': case 'reservation': case 'stock_movement': return role(['pharmacist','inventory'],$b);
      case 'order': return $r['owner']===$user || role(['pharmacist'],$b);
      case 'invoice': case 'payment': case 'refund': case 'credit_note': return role(['cashier','finance'],$b) || ($r['patient_id'] && own_patient(get($r['patient_id'],'patient'),'billing')) || $r['owner']===$user;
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
        $r['data']=array_intersect_key($r['data'],array_flip(['number','name','date_of_birth','sex','phone','address','identity_verified']));
    }
    if($r['kind']==='branch') unset($r['data']['internal_notes']);
    if($r['kind']==='document') unset($r['data']['storage_key']);
    if(in_array($r['kind'],['encounter','prescription'],true)){$professional=get_userdata($r['owner']);if($professional)$r['data']['doctor_name']=$professional->display_name;}
    foreach(['verified_by','reviewed_by','released_by'] as $field)if(!empty($r['data'][$field])){$professional=get_userdata((int)$r['data'][$field]);if($professional)$r['data'][$field.'_name']=$professional->display_name;}
    return $r;
}
function live_gaps(string $branch,string $service,bool $internet=false): array {
    if(defined('MHS_TEST_MODE') && MHS_TEST_MODE && PHP_SAPI==='cli') return [];
    $gaps=[]; $policy=get_option('mhs_policy',[]); $b=get($branch,'branch');
    if(!defined('MHS_ALLOW_CLINICAL') || !MHS_ALLOW_CLINICAL) $gaps[]='WordPress clinical validation is pending';
    if(empty($policy['live_enabled'])) $gaps[]='Network live activation is not approved';
    if($b['state']!=='active' || empty($b['data']['legal_owner_verified'])) $gaps[]='Branch and legal owner require verification';
    $cap=$b['data']['capabilities'][$service]??[];
    if(empty($cap['active']) || empty($cap['owner']) || empty($cap['authorization']) || empty($cap['coverage']) || empty($cap['reviewed_by'])) $gaps[]='Service authorization and coverage are incomplete';
    if(!empty($cap['valid_until']) && $cap['valid_until']<today()) $gaps[]='Service authorization expired';
    if($internet && empty($cap['internet_authorization'])) $gaps[]='Internet-sale authorization is required';
    foreach(['privacy_retention','identity_recovery','consent_policy','downtime_plan','clinical_owner','finance_owner','technical_owner','backup_destination','restore_evidence','capacity_evidence'] as $field) if(empty($policy[$field])) $gaps[]=str_replace('_',' ',$field).' is required';
    if(empty($policy['backup_verified_at']) || strtotime($policy['backup_verified_at'])<time()-900) $gaps[]='A verified off-server backup within 15 minutes is required';
    return $gaps;
}
function require_live(string $branch,string $service,bool $internet=false): void {
    $gaps=live_gaps($branch,$service,$internet); need(!$gaps,'Service is in preparation. '.implode('; ',$gaps),409);
}
