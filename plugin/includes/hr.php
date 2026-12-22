<?php
namespace MHS;
defined('ABSPATH') || exit;

// Employee records are separate from MHS logins: many branch staff never sign in. A record can be linked to a login,
// and that person can then see their own attendance, leave and payslips.
const ATTENDANCE_MARKS=['present','late','half_day','absent','leave','day_off'];
const LEAVE_TYPES=['casual','sick','annual','maternity','unpaid'];

function valid_day(mixed $value,string $label): string {
    $day=(string)$value;$parsed=\DateTimeImmutable::createFromFormat('!Y-m-d',$day);need($parsed && $parsed->format('Y-m-d')===$day,'Enter a valid '.$label.'.');return $day;
}
function month_days(string $month): array {
    need((bool)preg_match('/^20\d\d-(0[1-9]|1[0-2])$/D',$month),'Choose a valid month.');$days=[];
    for($d=new \DateTimeImmutable($month.'-01');$d->format('Y-m')===$month;$d=$d->modify('+1 day'))$days[]=$d->format('Y-m-d');return $days;
}
function employed_on(array $employee,string $day): bool { $d=$employee['data'];return $d['join_date']<=$day && (empty($d['left_on']) || $d['left_on']>=$day); }
function employees(string $branch): array { $rows=iterator_to_array(all_records('employee',$branch),false);usort($rows,fn($a,$b)=>strcmp($a['data']['number'],$b['data']['number']));return $rows; }
function month_payroll(string $branch,string $month): ?array { foreach(all_records('payroll',$branch) as $r)if($r['data']['month']===$month)return $r;return null; }
function need_month_open(string $branch,string $from,string $to): void {
    foreach(all_records('payroll',$branch) as $r)need($r['state']!=='approved' || $r['data']['month']<substr($from,0,7) || $r['data']['month']>substr($to,0,7),'Salary for '.$r['data']['month'].' is already approved. Reopen that salary sheet first.');
}
/** Marks per employee for one month: [employee id][day] => mark. */
function month_marks(string $branch,string $month): array {
    $marks=[];foreach(all_records('attendance',$branch) as $r)if(str_starts_with($r['data']['date'],$month))foreach($r['data']['marks'] as $id=>$mark)$marks[$id][$r['data']['date']]=$mark;return $marks;
}
function approved_leave(string $branch): array {
    $found=[];foreach(all_records('leave',$branch) as $r)if($r['state']==='approved')$found[$r['data']['employee_id']][]=$r['data'];return $found;
}
function leave_on(array $leave,string $day): ?string { foreach($leave as $l)if($l['from']<=$day && $l['to']>=$day)return $l['type'];return null; }
/**
 * One salary line. Part months are paid by calendar day; each day without pay costs one thirtieth of the monthly salary.
 * Only days marked absent, half days and approved unpaid leave reduce pay. A day nobody marked never does.
 */
function salary_line(array $employee,array $days,array $marks,array $leave,array $kept): array {
    $d=$employee['data'];$worked=array_values(array_filter($days,fn($day)=>employed_on($employee,$day)));$halves=0;$unmarked=0;$count=array_fill_keys(ATTENDANCE_MARKS,0);
    foreach($worked as $day) {
        $mark=$marks[$day]??null;$unpaid=leave_on($leave,$day)==='unpaid';
        if($mark)$count[$mark]++;elseif($day<=today() && !leave_on($leave,$day))$unmarked++;
        if($mark==='absent' || ($unpaid && (!$mark || $mark==='leave')))$halves+=2;elseif($mark==='half_day')$halves++;
    }
    $base=intdiv($d['monthly_salary']*count($worked)*2+count($days),count($days)*2);
    $absence=min($base,intdiv($d['monthly_salary']*$halves+30,60));$bonus=$kept['bonus']??0;$other=min($kept['other_deduction']??0,$base-$absence+$bonus);
    return ['employee_id'=>$employee['id'],'number'=>$d['number'],'name'=>$d['name'],'designation'=>$d['designation'],'pay_account'=>$d['pay_account'],'monthly_salary'=>$d['monthly_salary'],'days_employed'=>count($worked),'days_in_month'=>count($days),
        'counts'=>$count,'unmarked'=>$unmarked,'unpaid_halves'=>$halves,'base'=>$base,'absence_deduction'=>$absence,'bonus'=>$bonus,'other_deduction'=>$other,'note'=>$kept['note']??'','net'=>$base-$absence+$bonus-$other];
}
function salary_sheet(string $branch,string $month,array $old=[]): array {
    $days=month_days($month);$marks=month_marks($branch,$month);$leave=approved_leave($branch);$kept=array_column($old,null,'employee_id');$lines=[];
    foreach(employees($branch) as $e)if(array_filter($days,fn($day)=>employed_on($e,$day)))$lines[]=salary_line($e,$days,$marks[$e['id']]??[],$leave[$e['id']]??[],$kept[$e['id']]??[]);
    need(count($lines)>0,'Add staff records first. Nobody was employed in this branch in that month.');
    return ['lines'=>$lines,'total'=>array_sum(array_column($lines,'net'))];
}
function hr_action(string $action,array $d): array {
    $me=get_current_user_id();
    switch($action) {
      case 'employee.save':
        $b=required($d,'branch_id');require_role(['hr','owner'],$b);$branch=get($b,'branch');$old=!empty($d['id'])?get($d['id'],'employee'):null;
        if($old){need($old['branch_id']===$b,'Mark this person as left here, then add them in the other branch.');revision($old,$d);need($old['owner']!==$me || network_owner(),'Another person must change your own staff record.',403);}
        $user=(int)($d['user_id']??0);
        if($user){need(in_array($user,branch_accounts($b),true),'Link a login that belongs to this branch.');need($user!==$me || network_owner(),'Another person must link your own login.',403);foreach(records('employee',['owner'=>$user,'branch_id'=>$b],1000) as $r)need($old && $r['id']===$old['id'],'This login is already linked to another staff record.');}
        $join=valid_day($d['join_date']??'','joining date');$left=!empty($d['left_on'])?valid_day($d['left_on'],'leaving date'):'';need(!$left || $left>=$join,'The leaving date is before the joining date.');
        $salary=amount($d['monthly_salary']??'');$number=$old['data']['number']??next_number('EMP',$branch);
        return write('employee',['number'=>$number,'name'=>required($d,'name',160),'designation'=>required($d,'designation',120),'department'=>sanitize_text_field($d['department']??''),'phone'=>sanitize_text_field($d['phone']??''),'emergency_contact'=>sanitize_text_field($d['emergency_contact']??''),
            'join_date'=>$join,'left_on'=>$left,'monthly_salary'=>$salary,'pay_account'=>sanitize_text_field($d['pay_account']??'')],['branch_id'=>$b,'owner'=>$user,'state'=>$left && $left<today()?'left':'active','unique_ref'=>'number:'.$number],$old);
      case 'attendance.save':
        $b=required($d,'branch_id');require_role(['hr','owner'],$b);get($b,'branch');$date=valid_day($d['date']??'','date');need($date<=today(),'Attendance cannot be marked for a future day.');need_month_open($b,$date,$date);
        $staff=[];foreach(employees($b) as $e)$staff[$e['id']]=$e;$marks=[];
        foreach((array)($d['marks']??[]) as $id=>$mark) {
            if($mark==='')continue;need(isset($staff[$id]) && employed_on($staff[$id],$date),'A person on this sheet was not employed here on that day.');need(in_array($mark,ATTENDANCE_MARKS,true),'Choose a valid attendance mark.');$marks[$id]=$mark;
        }
        need(count($marks)>0,'Mark at least one person.');$old=null;foreach(all_records('attendance',$b) as $r)if($r['data']['date']===$date)$old=$r;if($old)revision($old,$d);else need(empty($d['revision']),'This sheet changed. Reload before saving.',409);
        return write('attendance',['date'=>$date,'marks'=>$marks,'marked_by'=>$me],['branch_id'=>$b,'state'=>'recorded','unique_ref'=>'attendance:'.$b.':'.$date],$old);
      case 'leave.request':
        $e=get(required($d,'employee_id'),'employee');$b=$e['branch_id'];need(($e['owner'] && $e['owner']===$me) || role(['hr','owner'],$b),'Staff record not found.',404);
        $type=required($d,'type');need(in_array($type,LEAVE_TYPES,true),'Choose a leave type.');$from=valid_day($d['from']??'','first day');$to=valid_day($d['to']??'','last day');need($to>=$from,'The last day is before the first day.');
        $days=(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days+1;need($days<=366,'One request can cover up to a year.');need(employed_on($e,$from) && employed_on($e,$to),'This person is not employed on all of those days.');need_month_open($b,$from,$to);
        foreach(all_records('leave',$b) as $r)if($r['data']['employee_id']===$e['id'] && in_array($r['state'],['pending','approved'],true))need($to<$r['data']['from'] || $from>$r['data']['to'],'There is already a leave request for some of these days.');
        return write('leave',['employee_id'=>$e['id'],'name'=>$e['data']['name'],'type'=>$type,'from'=>$from,'to'=>$to,'days'=>$days,'reason'=>required($d,'reason',1000)],['branch_id'=>$b,'owner'=>$e['owner'],'state'=>'pending']);
      case 'leave.approve': case 'leave.reject': case 'leave.cancel':
        $r=get(required($d,'id'),'leave');revision($r,$d);$data=$r['data'];$lead=role(['hr','owner'],$r['branch_id']);
        if($action==='leave.cancel') {
            need($lead || ($r['owner'] && $r['owner']===$me),'Leave request not found.',404);need(in_array($r['state'],$lead?['pending','approved']:['pending'],true),'This request can no longer be cancelled.');
            if($r['state']==='approved'){need($r['owner']!==$me || network_owner(),'Another person must cancel your approved leave.',403);need_month_open($r['branch_id'],$data['from'],$data['to']);}
            $data['cancel_reason']=required($d,'reason');$data['cancelled_by']=$me;return write('leave',$data,['state'=>'cancelled'],$r);
        }
        need($lead,'This action is outside your assigned responsibilities.',403);need($r['state']==='pending','This request has already been decided.');need(!$r['owner'] || $r['owner']!==$me,'Another person must decide your own leave.',403);
        if($action==='leave.approve'){need_month_open($r['branch_id'],$data['from'],$data['to']);$data['approved_by']=$me;return write('leave',$data,['state'=>'approved'],$r);}
        $data['reject_reason']=required($d,'reason');$data['rejected_by']=$me;return write('leave',$data,['state'=>'rejected'],$r);
      case 'payroll.prepare':
        $b=required($d,'branch_id');require_role(['hr','owner'],$b);get($b,'branch');$month=required($d,'month',7);month_days($month);need($month<=substr(today(),0,7),'Choose this month or an earlier one.');
        need(!month_payroll($b,$month),'A salary sheet for this month already exists. Open it from the list.');
        return write('payroll',['month'=>$month,'prepared_by'=>$me]+salary_sheet($b,$month),['branch_id'=>$b,'state'=>'draft','unique_ref'=>'payroll:'.$b.':'.$month]);
      case 'payroll.refresh': case 'payroll.adjust':
        $r=get(required($d,'id'),'payroll');require_role(['hr','owner'],$r['branch_id']);revision($r,$d);need($r['state']==='draft','This salary sheet is approved. Reopen it to make changes.');$data=$r['data'];$lines=$data['lines'];
        if($action==='payroll.adjust') {
            $i=array_search(required($d,'employee_id'),array_column($lines,'employee_id'),true);need($i!==false,'This person is not on the salary sheet.');need(get($lines[$i]['employee_id'],'employee')['owner']!==$me || network_owner(),'Another person must change your own salary.',403);
            $bonus=amount($d['bonus']??'0');$other=amount($d['other_deduction']??'0');need($other<=$lines[$i]['base']-$lines[$i]['absence_deduction']+$bonus,'The deduction is more than the salary.');
            $lines[$i]=['bonus'=>$bonus,'other_deduction'=>$other,'note'=>($bonus || $other)?required($d,'note',500):'']+$lines[$i];
        }
        $data=salary_sheet($r['branch_id'],$data['month'],$lines)+$data;$data['prepared_by']=$me;return write('payroll',$data,[],$r);
      case 'payroll.approve':
        $r=get(required($d,'id'),'payroll');$b=$r['branch_id'];require_role(['finance','owner'],$b);revision($r,$d);need($r['state']==='draft','This salary sheet is already approved.');$data=$r['data'];need($data['prepared_by']!==$me,'A different person must approve this salary sheet.',403);
        need(salary_sheet($b,$data['month'],$data['lines'])['lines']==$data['lines'],'Attendance, leave or staff records changed after this sheet was prepared. Ask HR to recalculate it.',409);
        need($data['total']>0,'There is nothing to pay on this sheet.');$method=required($d,'method');need(in_array($method,VOUCHER_METHODS,true),'Select how the money was paid.');if($method!=='cash')required($d,'reference');
        $date=valid_day($d['voucher_date']??'','payment date');need($date<=today(),'Enter a payment date that is not in the future.');$number=next_number('PV',get($b,'branch'));$month=(new \DateTimeImmutable($data['month'].'-01'))->format('F Y');
        $v=write('voucher',['number'=>$number,'type'=>'payment','head'=>'staff_salary','party'=>'Branch staff ('.count($data['lines']).')','amount'=>$data['total'],'method'=>$method,'reference'=>sanitize_text_field($d['reference']??''),'voucher_date'=>$date,'description'=>'Salary for '.$month,'shift_id'=>'','payroll_id'=>$r['id'],
            'prepared_by'=>$data['prepared_by'],'approved_by'=>$me,'approved_at'=>gmdate('c')],['branch_id'=>$b,'owner'=>$data['prepared_by'],'state'=>'approved','unique_ref'=>'number:'.$number]);
        $data['voucher_id']=$v['id'];$data['voucher_number']=$number;$data['paid_on']=$date;$data['approved_by']=$me;return write('payroll',$data,['state'=>'approved'],$r);
      case 'payroll.reopen':
        $r=get(required($d,'id'),'payroll');require_role(['finance','owner'],$r['branch_id']);revision($r,$d);need($r['state']==='approved','This salary sheet is still open.');$data=$r['data'];need($data['prepared_by']!==$me,'A different person must reopen this salary sheet.',403);
        $reason=required($d,'reason');$v=get($data['voucher_id'],'voucher');write('voucher',['cancel_reason'=>'Salary sheet reopened: '.$reason,'cancelled_by'=>$me,'cancelled_at'=>gmdate('c')]+$v['data'],['state'=>'cancelled'],$v);
        unset($data['voucher_id'],$data['voucher_number'],$data['paid_on'],$data['approved_by']);$data['reopen_reason']=$reason;return write('payroll',$data,['state'=>'draft'],$r);
      default: throw new Failure('Unknown staff workflow.');
    }
}
/** The sheet for one day, plus this month's count for each person. */
function attendance_sheet(string $branch,string $date): array {
    $b=get($branch,'branch');need(role(['hr','owner'],$b['id']),'Branch not found.',404);$date=valid_day($date?:today(),'date');need($date<=today(),'Attendance cannot be marked for a future day.');
    $sheet=null;foreach(all_records('attendance',$b['id']) as $r)if($r['data']['date']===$date)$sheet=$r;
    $leave=approved_leave($b['id']);$month=month_marks($b['id'],substr($date,0,7));$payroll=month_payroll($b['id'],substr($date,0,7));$rows=[];
    foreach(employees($b['id']) as $e)if(employed_on($e,$date)){$on=leave_on($leave[$e['id']]??[],$date);$rows[]=['id'=>$e['id'],'number'=>$e['data']['number'],'name'=>$e['data']['name'],'designation'=>$e['data']['designation'],'mark'=>$sheet['data']['marks'][$e['id']]??($on && !$sheet?'leave':''),'leave'=>$on,'month'=>array_count_values($month[$e['id']]??[])];}
    return ['branch_id'=>$b['id'],'date'=>$date,'today'=>today(),'saved'=>(bool)$sheet,'revision'=>$sheet['revision']??0,'locked'=>$payroll && $payroll['state']==='approved','rows'=>$rows];
}
/** What a signed-in member of staff may see about themselves. */
function my_work(): array {
    $me=get_current_user_id();$found=[];
    foreach(records('employee',['owner'=>$me],100) as $e) {
        $month=substr(today(),0,7);$slips=[];foreach(all_records('payroll',$e['branch_id']) as $r)if($r['state']==='approved')foreach($r['data']['lines'] as $line)if($line['employee_id']===$e['id'])$slips[]=['id'=>$r['id'],'month'=>$r['data']['month'],'net'=>$line['net'],'paid_on'=>$r['data']['paid_on']];
        usort($slips,fn($a,$b)=>strcmp($b['month'],$a['month']));$leave=[];foreach(all_records('leave',$e['branch_id']) as $r)if($r['data']['employee_id']===$e['id'])$leave[]=$r;usort($leave,fn($a,$b)=>strcmp($b['data']['from'],$a['data']['from']));
        $found[]=['employee'=>$e,'branch'=>get($e['branch_id'],'branch')['data']['name'],'month'=>array_count_values(month_marks($e['branch_id'],$month)[$e['id']]??[]),'leave'=>$leave,'payslips'=>$slips];
    }
    return ['records'=>$found];
}
function payslip_html(array $payroll,string $employee): string {
    $d=$payroll['data'];$i=array_search($employee,array_column($d['lines'],'employee_id'),true);need($i!==false,'Payslip not found.',404);$l=$d['lines'][$i];
    need(role(['hr','finance','owner'],$payroll['branch_id']) || get($employee,'employee')['owner']===get_current_user_id(),'Payslip not found.',404);need($payroll['state']==='approved','This salary is not approved yet.');
    $money='<br><table width="100%" border="1" cellpadding="6">';
    foreach([['Salary for '.$l['days_employed'].' of '.$l['days_in_month'].' days',$l['base']],['Days without pay: '.($l['unpaid_halves']/2),-$l['absence_deduction']],['Bonus / allowance',$l['bonus']],['Other deduction',-$l['other_deduction']],['Net salary',$l['net']]] as [$label,$value])$money.='<tr><td>'.esc_html($label).'</td><td align="right"><b>'.esc_html(number_format($value/100,2)).'</b></td></tr>';
    return paper(get($payroll['branch_id'],'branch'),'Payslip',$l['number'].' / '.$d['month'],paper_date($d['paid_on']),[['Name',$l['name']],['Designation',$l['designation']],['Month',(new \DateTimeImmutable($d['month'].'-01'))->format('F Y')],['Monthly salary',bdt($l['monthly_salary'])],['In words',amount_words($l['net'])],['Paid to',$l['pay_account']],['Note',$l['note']]],$money.'</table>',[['Approved by',person($d['approved_by'])],['Received by',$l['name']]]);
}
