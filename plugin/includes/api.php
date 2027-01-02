<?php
namespace MHS;
defined('ABSPATH') || exit;

const RECORD_KINDS=['branch','assignment','credential','patient','care','proxy','appointment','encounter','prescription','observation','care_plan','document','result','lab_order','followup','product','batch','reservation','stock_movement','order','invoice','payment','refund','credit_note','voucher','employee','leave','payroll','shift','case','consent','equipment','education','evaluation','investment','investor_statement','donor','blood_request'];
function rest_permission(): bool|\WP_Error {
    try {auth_required();return true;}catch(Failure $e){return new \WP_Error('mhs_access',$e->getMessage(),['status'=>$e->status]);}
}
function rest(callable $operation): \WP_REST_Response|\WP_Error {
    try {$result=$operation();$response=new \WP_REST_Response($result);$response->header('Cache-Control','private, no-store');$response->header('X-Content-Type-Options','nosniff');return $response;}
    catch(Failure $e){return new \WP_Error('mhs_workflow',$e->getMessage(),['status'=>$e->status]);}
    catch(\Throwable $e){error_log('MHS request failed: '.get_class($e));return new \WP_Error('mhs_error','The request could not be completed. No clinical or financial action was confirmed.',['status'=>500]);}
}
add_action('rest_api_init',function(){
    register_rest_route('mhs/v1','/health',['methods'=>'GET','permission_callback'=>'__return_true','callback'=>fn()=>['status'=>'ok','application'=>'MHS','platform'=>'WordPress','version'=>'1.0.0']]);
    register_rest_route('mhs/v1','/session',['methods'=>'GET','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn()=>rest(function(){
        $user=wp_get_current_user();$roles=assignments();$branches=[];$ended=ended_trials();foreach(records('branch') as $b)if(!isset($ended[$b['id']]) && read_allowed($b))$branches[]=$b;
        return ['user'=>['id'=>$user->ID,'username'=>$user->user_login,'name'=>$user->display_name],'assignments'=>$roles,'branches'=>$branches,'readiness'=>launch_rows($branches),'launch_gaps'=>role(['owner','manager'])?network_gaps():[],'trial'=>trial(),'ended_trials'=>network_owner()?array_map(fn($id)=>['id'=>$id,'name'=>get($id)['data']['name']],array_keys(ended_trials())):[],
            'owner'=>role(['owner']),'network_owner'=>network_owner(),'max_network_owners'=>MAX_NETWORK_OWNERS,'website_admin'=>current_user_can('manage_options'),'partner'=>partner(),'partner_url'=>hao_url()===''?'':home_url('/partner-connect/'),'hao_admin_url'=>network_owner() && hao_url()!==''?hao_url().'/hao-portal/admin':'','has_staff_record'=>count(records('employee',['owner'=>$user->ID],1))>0,'roles'=>array_values(array_unique(array_merge([],...array_map(fn($r)=>covered_roles($r['data']['role']),$roles)))),
            'assignable_roles'=>array_values(array_unique(array_merge([],...array_map(fn($b)=>assignable_roles($b['id']),$branches)))),'policy'=>network_owner()?get_option('mhs_policy',[]):null,'clinical_enabled'=>defined('MHS_ALLOW_CLINICAL') && MHS_ALLOW_CLINICAL,
            'workflow_approver'=>network_owner()?(($approver=get_userdata((int)get_option('mhs_workflow_approver')))?$approver->user_login:'Not nominated'):null,
            'mfa_required'=>mfa_required(),'download_nonce'=>wp_create_nonce('mhs_download'),'logout_url'=>wp_logout_url(home_url('/'))];
    })]);
    register_rest_route('mhs/v1','/overview',['methods'=>'GET','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn($request)=>rest(function()use($request){
        $result=overview((string)($request->get_param('period')?:'month'),(bool)$request->get_param('trial'));atomic(fn()=>event('overview.viewed',null,['period'=>$result['period']]));return $result;
    })]);
    register_rest_route('mhs/v1','/accounts',['methods'=>'GET','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn($request)=>rest(function()use($request){
        $result=accounts((string)($request->get_param('period')?:'month'),(bool)$request->get_param('trial'));atomic(fn()=>event('accounts.viewed',null,['period'=>$result['period']]));return $result;
    })]);
    register_rest_route('mhs/v1','/attendance',['methods'=>'GET','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn($request)=>rest(fn()=>attendance_sheet(sanitize_text_field((string)$request->get_param('branch_id')),(string)$request->get_param('date')))]);
    register_rest_route('mhs/v1','/my-work',['methods'=>'GET','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn()=>rest(fn()=>my_work())]);
    register_rest_route('mhs/v1','/prices',['methods'=>'GET','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn()=>rest(fn()=>price_list())]);
    register_rest_route('mhs/v1','/directory',['methods'=>'GET','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn($request)=>rest(function()use($request){
        $branch=get(sanitize_text_field((string)$request->get_param('branch_id')),'branch');need(read_allowed($branch),'Branch not found.',404);$rows=[];
        foreach(records('assignment',['branch_id'=>$branch['id']]) as $assignment)if($assignment['state']==='active' && role([$assignment['data']['role']],$branch['id'],$assignment['owner'])){
            $user=get_userdata($assignment['owner']);if($user)$rows[]=['id'=>$user->ID,'name'=>$user->display_name,'role'=>$assignment['data']['role']];
        }return $rows;
    })]);
    register_rest_route('mhs/v1','/records/(?P<kind>[a-z_]+)',['methods'=>'GET','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn($request)=>rest(function()use($request){
        $kind=(string)$request['kind'];need(in_array($kind,RECORD_KINDS,true),'Unknown record type.',404);$where=[];
        foreach(['patient_id','branch_id'] as $field)if($request->get_param($field))$where[$field]=sanitize_text_field($request->get_param($field));
        $result=[];$search=mb_strtolower(mb_substr((string)$request->get_param('search'),0,100));
        $ended=ended_trials();
        foreach(records($kind,$where,5000) as $r) {
            if(isset($ended[$kind==='branch'?$r['id']:$r['branch_id']]) || !read_allowed($r))continue;
            if($kind==='prescription' && $r['state']==='draft' && $r['owner']!==get_current_user_id())continue;
            if($kind==='encounter' && $r['state']==='draft' && $r['owner']!==get_current_user_id())continue;
            // Search only what this person may see, so a search can never reveal a hidden field.
            $r=public_record($r);if($search && !str_contains(mb_strtolower(wp_json_encode($r['data'])),$search))continue;
            $result[]=$r;if(count($result)>=500)break;
        }
        $patient=!empty($where['patient_id'])?['id'=>$where['patient_id'],'kind'=>$kind,'branch_id'=>$where['branch_id']??'','patient_id'=>$where['patient_id'],'revision'=>0]:null;
        atomic(fn()=>event('records.listed',$patient,['kind'=>$kind,'count'=>count($result)]));return ['records'=>$result,'limit'=>500];
    })]);
    register_rest_route('mhs/v1','/record/(?P<id>[a-f0-9-]{36})',['methods'=>'GET','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn($request)=>rest(function()use($request){
        $record=get((string)$request['id']);
        if(in_array($record['kind'],['prescription','encounter'],true) && $record['state']==='draft')need($record['owner']===get_current_user_id(),'Record not found.',404);
        $result=public_record($record);atomic(fn()=>event('record.viewed',$record));return $result;
    })]);
    register_rest_route('mhs/v1','/references',['methods'=>'GET','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn($request)=>rest(function()use($request){
        global $wpdb;require_role(['owner','doctor','pharmacist','lab_signatory','technologist']);$kind=$request->get_param('kind')==='investigation'?'investigation':'drug';
        $query=mb_substr((string)$request->get_param('search'),0,100);$like='%'.$wpdb->esc_like($query).'%';$review=$request->get_param('review');$parameters=[$kind,$like,$like];
        $sql='SELECT id,kind,name,generic,review,source_hash,evidence,reviewed_by,payload FROM '.table('references').' WHERE kind=%s AND (name LIKE %s OR generic LIKE %s)';
        if(in_array($review,['Pending','Approved','Rejected'],true)){$sql.=' AND review=%s';$parameters[]=$review;}
        $sql.=' ORDER BY name LIMIT 50';$rows=$wpdb->get_results($wpdb->prepare($sql,...$parameters),ARRAY_A);
        foreach($rows as &$r){$r['data']=json_decode($r['payload'],true);unset($r['payload']);}unset($r);return ['references'=>$rows];
    })]);
    register_rest_route('mhs/v1','/users',['methods'=>'GET','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn()=>rest(function(){
        require_role(['owner','manager']);$query=['number'=>500,'orderby'=>'display_name'];
        if(!network_owner()){$ids=[];foreach(assignments() as $r)if(role(['owner','manager'],$r['branch_id']))$ids=array_merge($ids,branch_accounts($r['branch_id']));$query['include']=array_values(array_unique($ids))?:[0];}
        return array_map(fn($u)=>['id'=>$u->ID,'username'=>$u->user_login,'name'=>$u->display_name,'email'=>$u->user_email],get_users($query));
    })]);
    register_rest_route('mhs/v1','/audit',['methods'=>'GET','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn($request)=>rest(function()use($request){
        global $wpdb;$patient=sanitize_text_field((string)$request->get_param('patient_id'));
        if($patient){$p=get($patient,'patient');need(network_owner() || own_patient($p) || care($p),'Access history is private.',403);$rows=$wpdb->get_results($wpdb->prepare('SELECT id,record_id,kind,action,actor,created_at FROM '.table('events').' WHERE patient_id=%s ORDER BY id DESC LIMIT 100',$patient),ARRAY_A);}
        else {
            require_role(['owner','auditor']);$columns='SELECT id,record_id,kind,action,actor,branch_id,created_at FROM '.table('events');
            if(network_owner())$rows=$wpdb->get_results($columns.' ORDER BY id DESC LIMIT 500',ARRAY_A);
            else {
                // Events with no branch (sign-ins, network policy) belong to the central owner only.
                $ids=[];foreach(assignments() as $r)if($r['branch_id']!=='' && role(['owner','auditor'],$r['branch_id']))$ids[]=$r['branch_id'];$ids=array_values(array_unique($ids));
                $rows=$wpdb->get_results($wpdb->prepare($columns.' WHERE branch_id IN ('.implode(',',array_fill(0,count($ids),'%s')).') ORDER BY id DESC LIMIT 500',...$ids),ARRAY_A);
            }
        }
        return ['events'=>$rows];
    })]);
    register_rest_route('mhs/v1','/command',['methods'=>'POST','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn($request)=>rest(function()use($request){
        $body=$request->get_json_params();need(is_array($body) && is_array($body['data']??null),'Invalid command.');$action=required($body,'action',80);
        return command($action,$body['data'],required($body,'key',36),function()use($action,$body){
            $d=$body['data'];
            if($action==='report.assign') {
                $doc=get(required($d,'id'),'document');need(document_allowed($doc),'Document not found.',404);require_role(['doctor','lab_signatory'],$doc['branch_id']);$uid=(int)$d['user_id'];need(role(['technologist','lab_signatory'],$doc['branch_id'],$uid),'Assign an active branch laboratory reviewer.');$data=$doc['data'];$data['assigned_to']=$uid;return write('document',$data,[],$doc);
            }
            if($action==='report.retry') {
                $doc=get(required($d,'id'),'document');need(document_allowed($doc) && in_array($doc['state'],['scan_error','extraction_error','quarantined'],true),'Document cannot be retried.');$doc=write('document',$doc['data'],['state'=>'quarantined'],$doc);wp_schedule_single_event(time()+1,'mhs_process_document',[$doc['id']]);return public_record($doc);
            }
            if($action==='followup.complete') {
                $r=get(required($d,'id'),'followup');require_role(['doctor'],$r['branch_id']);require_patient(get($r['patient_id'],'patient'),'clinical',$r['branch_id']);need($r['owner']===get_current_user_id(),'Only the assigned clinician can close this action.');$data=$r['data'];$data['completion_note']=required($d,'note');$data['completed_at']=gmdate('c');return write('followup',$data,['state'=>'completed'],$r);
            }
            return dispatch($action,$d);
        });
    })]);
    register_rest_route('mhs/v1','/upload',['methods'=>'POST','permission_callback'=>__NAMESPACE__.'\\rest_permission','callback'=>fn($request)=>rest(function()use($request){
        $files=$request->get_file_params();need(isset($files['report']),'Choose a source report.');return atomic(fn()=>upload_report($request->get_params(),$files['report']));
    })]);
});
