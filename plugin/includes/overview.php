<?php
namespace MHS;
defined('ABSPATH') || exit;

/** Every record of a kind in a branch, without the 5,000-row ceiling of records(): totals must not silently stop short. */
function all_records(string $kind,string $branch): \Generator {
    global $wpdb;$last='';
    do {
        $rows=$wpdb->get_results($wpdb->prepare('SELECT * FROM '.table('records').' WHERE kind=%s AND branch_id=%s AND id>%s ORDER BY id LIMIT 1000',$kind,$branch,$last),ARRAY_A);
        foreach($rows as $raw){$last=$raw['id'];yield row($raw);}
    } while(count($rows)===1000);
}
/** Calendar day in Bangladesh for a stored UTC time. */
function local_day(string $time): string {
    return (new \DateTimeImmutable($time,new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Dhaka'))->format('Y-m-d');
}
/** @return array{0:string,1:string} First and last day, inclusive, in Bangladesh time. */
function overview_period(string $period): array {
    $today=today();
    return match($period) {
        'today'=>[$today,$today],
        'week'=>[(new \DateTimeImmutable($today))->modify('-6 days')->format('Y-m-d'),$today],
        'month'=>[substr($today,0,8).'01',$today],
        'last_month'=>[(new \DateTimeImmutable($today))->modify('first day of last month')->format('Y-m-d'),(new \DateTimeImmutable($today))->modify('last day of last month')->format('Y-m-d')],
        default=>throw new Failure('Choose a valid period.'),
    };
}
/** Counts and totals only: no patient names, results or notes. Money is in paisa. */
function branch_figures(array $branch,string $from,string $to): array {
    $b=$branch['id'];$in=fn(string $day)=>$day>=$from && $day<=$to;
    $f=array_fill_keys(['patients_new','patients_total','appointments','appointments_completed','samples','reports_pending','reports_released','billed','billed_pharmacy','collected','refunded','other_income','expenses','balance','vouchers_waiting','due','out_of_stock','expiring_batches','expired_batches','refunds_waiting','open_cases','open_shifts','staff','employees','absent_today','leave_waiting','salary_waiting','equipment_overdue'],0);
    $daily=[];$net=function(string $day,int $amount)use(&$daily){$daily[$day]=($daily[$day]??0)+$amount;};
    foreach(all_records('patient',$b) as $r){$f['patients_total']++;if($in(local_day($r['created_at'])))$f['patients_new']++;}
    foreach(all_records('appointment',$b) as $r)if($in(local_day($r['data']['starts_at'])) && !in_array($r['state'],['cancelled','no_show'],true)){$f['appointments']++;if($r['state']==='completed')$f['appointments_completed']++;}
    foreach(all_records('lab_order',$b) as $r) {
        if($in(local_day($r['created_at'])) && $r['state']!=='cancelled' && empty($r['data']['previous']))$f['samples']++;
        if(in_array($r['state'],['ordered','collected','dispatched','received','processing','review'],true))$f['reports_pending']++;
        if(!empty($r['data']['released_at']) && $in(local_day($r['data']['released_at'])))$f['reports_released']++;
    }
    $paid=[];
    foreach(all_records('payment',$b) as $r){$d=$r['data'];$paid[$d['invoice_id']]=($paid[$d['invoice_id']]??0)+$d['amount'];$day=local_day($d['received_at']);if($in($day)){$f['collected']+=$d['amount'];$net($day,$d['amount']);}}
    foreach(all_records('refund',$b) as $r) {
        if($r['state']==='requested')$f['refunds_waiting']++;
        if($r['state']==='approved'){$day=local_day($r['data']['approved_at']);if($in($day)){$f['refunded']+=$r['data']['amount'];$net($day,-$r['data']['amount']);}}
    }
    foreach(all_records('voucher',$b) as $r) {
        if($r['state']==='pending')$f['vouchers_waiting']++;
        if($r['state']==='approved' && $in($r['data']['voucher_date']))$f[$r['data']['type']==='income'?'other_income':'expenses']+=$r['data']['amount'];
    }
    $f['balance']=$f['collected']-$f['refunded']+$f['other_income']-$f['expenses'];
    // Cancelling an order leaves its invoice posted, so unpaid bills of cancelled orders are not counted.
    $void=[];foreach(all_records('order',$b) as $r)if(in_array($r['state'],['cancelled','review_required'],true))$void[$r['id']]=true;
    foreach(all_records('invoice',$b) as $r) {
        $d=$r['data'];$received=$paid[$r['id']]??0;$order=$d['order_id']??'';
        if($r['state']!=='posted' || (isset($void[$order]) && !$received))continue;
        if($in(local_day($d['posted_at']))){$f['billed']+=$d['total'];if($order)$f['billed_pharmacy']+=$d['total'];}
        // Refunded money was already credited to the patient, so it does not become due again.
        if(!isset($void[$order]))$f['due']+=max(0,$d['total']-$received);
    }
    $stock=[];$soon=(new \DateTimeImmutable(today()))->modify('+90 days')->format('Y-m-d');
    foreach(all_records('batch',$b) as $r) {
        $d=$r['data'];if($d['on_hand']<=0)continue;
        if($d['expires_on']<=today()){$f['expired_batches']++;continue;}
        if($d['expires_on']<=$soon)$f['expiring_batches']++;
        if($r['state']==='available')$stock[$d['product_id']]=($stock[$d['product_id']]??0)+$d['on_hand']-$d['reserved'];
    }
    foreach(all_records('product',$b) as $r)if($r['state']==='approved' && ($stock[$r['id']]??0)<=0)$f['out_of_stock']++;
    foreach(all_records('case',$b) as $r)if(!in_array($r['state'],['resolved','closed'],true))$f['open_cases']++;
    foreach(all_records('shift',$b) as $r)if($r['state']==='open')$f['open_shifts']++;
    $staff=[];foreach(all_records('assignment',$b) as $r)if($r['state']==='active' && (empty($r['data']['expires_at']) || strtotime($r['data']['expires_at'])>time()))$staff[$r['owner']]=true;$f['staff']=count($staff);
    foreach(all_records('employee',$b) as $r)if(employed_on($r,today()))$f['employees']++;
    foreach(all_records('attendance',$b) as $r)if($r['data']['date']===today())$f['absent_today']=count(array_keys($r['data']['marks'],'absent',true));
    foreach(all_records('leave',$b) as $r)if($r['state']==='pending')$f['leave_waiting']++;
    foreach(all_records('payroll',$b) as $r)if($r['state']==='draft')$f['salary_waiting']++;
    foreach(all_records('equipment',$b) as $r)foreach(['service_due','calibration_due'] as $due)if(!empty($r['data'][$due]) && $r['data'][$due]<today()){$f['equipment_overdue']++;break;}
    return ['id'=>$b,'name'=>$branch['data']['name'],'city'=>$branch['data']['city'],'state'=>$branch['state'],'figures'=>$f,'daily'=>$daily];
}
/**
 * Open branches where the current user holds one of these roles, oldest first so each keeps its place and colour.
 * Real and trial branches are never returned together unless $trial is null, so made-up money cannot reach a real total.
 */
function led_branches(array $roles,?bool $trial=false): array {
    $branches=[];foreach(records('branch') as $branch)if($branch['state']!=='closed' && ($trial===null || trial_branch($branch)===$trial) && role($roles,$branch['id']))$branches[]=$branch;
    usort($branches,fn($a,$b)=>strcmp($a['created_at'].$a['id'],$b['created_at'].$b['id']));return $branches;
}
function overview(string $period,bool $trial=false): array {
    [$from,$to]=overview_period($period);$branches=led_branches(['owner','manager'],$trial);
    need(count($branches)>0,'Branch figures are for branch managers and owners.',403);
    $days=[];for($day=new \DateTimeImmutable($from);$day->format('Y-m-d')<=$to;$day=$day->modify('+1 day'))$days[]=$day->format('Y-m-d');
    $rows=[];$total=[];
    foreach($branches as $branch) {
        $row=branch_figures($branch,$from,$to);$row['daily']=array_map(fn($day)=>$row['daily'][$day]??0,$days);$rows[]=$row;
        foreach($row['figures'] as $key=>$value)$total[$key]=($total[$key]??0)+$value;
    }
    return ['trial'=>$trial,'period'=>$period,'from'=>$from,'to'=>$to,'days'=>$days,'branches'=>$rows,'total'=>$total,'generated_at'=>gmdate('c')];
}
