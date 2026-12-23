<?php
namespace MHS;
defined('ABSPATH') || exit;

// Vouchers record money that does not come from patient bills: branch expenses and other income.
// They are not clinical, so they work before a branch's patient services are opened.
const EXPENSE_HEADS=['staff_salary','rent','electricity_water_gas','internet_phone','medicine_purchase','laboratory_supplies','equipment','repair_maintenance','transport','cleaning_security','printing_stationery','marketing','doctor_fee','tax_licence_fee','owner_withdrawal','other_expense'];
const INCOME_HEADS=['owner_investment','loan_received','rent_received','supplier_refund','other_income'];
const VOUCHER_METHODS=['cash','bank_transfer','cheque','mobile_banking'];

/** Next number in a gap-free yearly series per branch, e.g. MR-RAJ-2026-000001. Call inside a transaction. */
function next_number(string $series,array $branch): string {
    global $wpdb;need(!empty($GLOBALS['mhs_transaction']),'A transaction is required.',500);
    $prefix=$series.'-'.strtoupper(preg_replace('/[^A-Za-z0-9]+/','',$branch['data']['code'])?:'BR').'-'.substr(today(),0,4).'-';
    $last=(string)$wpdb->get_var($wpdb->prepare('SELECT unique_ref FROM '.table('records').' WHERE unique_ref LIKE %s ORDER BY unique_ref DESC LIMIT 1','number:'.$wpdb->esc_like($prefix).'%'));
    return $prefix.str_pad((string)((int)substr($last,-6)+1),6,'0',STR_PAD_LEFT);
}
/** Vouchers paid from, or received into, one cash drawer. */
function drawer_vouchers(array $shift): array {
    $found=[];foreach(all_records('voucher',$shift['branch_id']) as $r)if(($r['data']['shift_id']??'')===$shift['id'])$found[]=$r;return $found;
}
function drawer_balance(array $shift): int {
    $total=0;
    foreach(drawer_vouchers($shift) as $r) {
        need($r['state']!=='pending','Voucher '.$r['data']['number'].' from this cash drawer must be approved or rejected before the shift can close.');
        if($r['state']==='approved')$total+=$r['data']['type']==='income'?$r['data']['amount']:-$r['data']['amount'];
    }
    return $total;
}
function voucher_action(string $action,array $d): array {
    if($action==='voucher.payment' || $action==='voucher.income') {
        $b=required($d,'branch_id');require_role(['cashier','finance','owner'],$b);$branch=get($b,'branch');$income=$action==='voucher.income';
        $head=required($d,'head');need(in_array($head,$income?INCOME_HEADS:EXPENSE_HEADS,true),'Select an account head.');
        $value=amount($d['amount']??'');need($value>0,'The amount must be more than zero.');
        $method=required($d,'method');need(in_array($method,VOUCHER_METHODS,true),'Select how the money was paid.');if($method!=='cash')required($d,'reference');
        $date=required($d,'voucher_date',10);$parsed=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        need($parsed && $parsed->format('Y-m-d')===$date && $date<=today(),'Enter a voucher date that is not in the future.');
        $shift='';if(!empty($d['shift_id'])) {
            need($method==='cash','Only cash can go through a cash drawer.');$s=get((string)$d['shift_id'],'shift');
            need($s['branch_id']===$b && $s['owner']===get_current_user_id() && $s['state']==='open','Use your own open cash shift.');$shift=$s['id'];
        }
        $number=next_number($income?'IV':'PV',$branch);
        return write('voucher',['number'=>$number,'type'=>$income?'income':'payment','head'=>$head,'party'=>required($d,'party',200),'amount'=>$value,'method'=>$method,'reference'=>sanitize_text_field($d['reference']??''),
            'voucher_date'=>$date,'description'=>required($d,'description',1000),'shift_id'=>$shift,'prepared_by'=>get_current_user_id()],['branch_id'=>$b,'owner'=>get_current_user_id(),'state'=>'pending','unique_ref'=>'number:'.$number]);
    }
    $r=get(required($d,'id'),'voucher');require_role(['finance','owner'],$r['branch_id']);revision($r,$d);$data=$r['data'];$by=get_current_user_id();
    if($action==='voucher.void') {
        need($r['state']==='approved','Only an approved voucher can be cancelled.');need(empty($data['payroll_id']),'This voucher pays a salary sheet. Reopen the salary sheet instead.');need($data['prepared_by']!==$by,'A different person must cancel this voucher.',403);
        if($data['shift_id'])need(get($data['shift_id'],'shift')['state']==='open','This voucher belongs to a closed cash shift. Record a new voucher for the correction.');
        $data['cancel_reason']=required($d,'reason');$data['cancelled_by']=$by;$data['cancelled_at']=gmdate('c');return write('voucher',$data,['state'=>'cancelled'],$r);
    }
    need($r['state']==='pending','This voucher has already been decided.');need($data['prepared_by']!==$by,'A different person must approve this voucher.',403);
    if($action==='voucher.approve'){$data['approved_by']=$by;$data['approved_at']=gmdate('c');return write('voucher',$data,['state'=>'approved'],$r);}
    $data['reject_reason']=required($d,'reason');$data['rejected_by']=$by;$data['rejected_at']=gmdate('c');return write('voucher',$data,['state'=>'rejected'],$r);
}
/** Money in and out for one branch. No patient names: patient money is shown by receipt number. */
function branch_accounts_statement(array $branch,string $from,string $to): array {
    $b=$branch['id'];$in=fn(string $day)=>$day>=$from && $day<=$to;$pharmacy=[];
    foreach(all_records('invoice',$b) as $r)if(!empty($r['data']['order_id']))$pharmacy[$r['id']]=true;
    $income=['services'=>0,'pharmacy'=>0];$refunds=0;$expenses=[];$entries=[];$methods=[];
    $add=function(string $day,string $id,string $number,string $text,string $method,int $amount)use(&$entries,&$methods){$entries[]=['date'=>$day,'id'=>$id,'number'=>$number,'text'=>$text,'method'=>$method,'amount'=>$amount];$methods[$method]=($methods[$method]??0)+$amount;};
    foreach(all_records('payment',$b) as $r) {
        $d=$r['data'];$day=local_day($d['received_at']);if(!$in($day))continue;$kind=isset($pharmacy[$d['invoice_id']])?'pharmacy':'services';$income[$kind]+=$d['amount'];
        $add($day,$r['id'],$d['receipt_no']??'',$kind==='pharmacy'?'Pharmacy sale':'Patient services',$d['method']==='branch_bank_transfer'?'bank_transfer':$d['method'],$d['amount']);
    }
    foreach(all_records('refund',$b) as $r) {
        $d=$r['data'];if($r['state']!=='approved')continue;$day=local_day($d['approved_at']);if(!$in($day))continue;$refunds+=$d['amount'];
        $add($day,$r['id'],'','Patient refund',($d['payout_method']??'')==='cash'?'cash':'bank_transfer',-$d['amount']);
    }
    foreach(all_records('voucher',$b) as $r) {
        $d=$r['data'];if($r['state']!=='approved' || !$in($d['voucher_date']))continue;
        if($d['type']==='income')$income[$d['head']]=($income[$d['head']]??0)+$d['amount'];else $expenses[$d['head']]=($expenses[$d['head']]??0)+$d['amount'];
        $add($d['voucher_date'],$r['id'],$d['number'],ucfirst(str_replace('_',' ',$d['head'])).' · '.$d['party'],$d['method'],$d['type']==='income'?$d['amount']:-$d['amount']);
    }
    usort($entries,fn($x,$y)=>strcmp($y['date'].$y['number'],$x['date'].$x['number']));
    $in_total=array_sum($income);$out_total=$refunds+array_sum($expenses);
    return ['id'=>$b,'name'=>$branch['data']['name'],'income'=>$income,'refunds'=>$refunds,'expenses'=>$expenses,'money_in'=>$in_total,'money_out'=>$out_total,'balance'=>$in_total-$out_total,'methods'=>$methods,'entry_count'=>count($entries),'entries'=>array_slice($entries,0,300)];
}
function accounts(string $period,bool $trial=false): array {
    [$from,$to]=overview_period($period);$rows=[];
    foreach(led_branches(['finance','owner'],$trial) as $branch)$rows[]=branch_accounts_statement($branch,$from,$to);
    need(count($rows)>0,'Branch accounts are for accounts staff, managers and owners.',403);
    return ['trial'=>$trial,'period'=>$period,'from'=>$from,'to'=>$to,'branches'=>$rows];
}
/** 1250075 paisa -> "Twelve thousand five hundred taka and seventy-five paisa only" (lakh and crore). */
function amount_words(int $paisa): string {
    $ones=['','one','two','three','four','five','six','seven','eight','nine','ten','eleven','twelve','thirteen','fourteen','fifteen','sixteen','seventeen','eighteen','nineteen'];$tens=['','','twenty','thirty','forty','fifty','sixty','seventy','eighty','ninety'];
    $say=function(int $n)use(&$say,$ones,$tens): string {
        foreach([[10000000,'crore'],[100000,'lakh'],[1000,'thousand'],[100,'hundred']] as [$size,$name])if($n>=$size)return trim($say(intdiv($n,$size)).' '.$name.' '.$say($n%$size));
        return $n<20?$ones[$n]:$tens[intdiv($n,10)].($n%10?'-'.$ones[$n%10]:'');
    };
    $taka=intdiv($paisa,100);$rest=$paisa%100;
    return ucfirst(($taka?$say($taka):'zero').' taka'.($rest?' and '.$say($rest).' paisa':'').' only');
}
function bdt(int $paisa): string { return 'BDT '.number_format($paisa/100,2); }
function person(int $id): string { $u=$id?get_userdata($id):null;return $u?$u->display_name:''; }
function paper(array $branch,string $title,string $number,string $date,array $rows,string $body,array $signatures): string {
    $html='<table width="100%"><tr><td width="50%">'.'<img src="'.esc_attr(MHS_PLUGIN_DIR.'/assets/medimine-logo.png').'" alt="Medimine" width="110"></td><td width="50%" align="right"><b>'.esc_html($branch['data']['name']).'</b><br>'.nl2br(esc_html($branch['data']['address']?:$branch['data']['city'])).'</td></tr></table>';
    $html.='<h2 style="text-align:center;margin:14pt 0 8pt">'.esc_html($title).'</h2><table width="100%"><tr><td>No. <b>'.esc_html($number).'</b></td><td align="right">Date: '.esc_html($date).'</td></tr></table><br><table width="100%" border="1" cellpadding="7">';
    foreach($rows as [$label,$value])if($value!=='')$html.='<tr><td width="32%">'.esc_html($label).'</td><td>'.nl2br(esc_html($value)).'</td></tr>';
    $html.='</table>'.$body.'<br><br><br><br><table width="100%"><tr>';
    foreach($signatures as [$label,$name])$html.='<td align="center">'.($name!==''?esc_html($name):'&nbsp;').'<br>______________________<br>'.esc_html($label).'</td>';
    return $html.'</tr></table>';
}
function paper_date(string $day): string { return (new \DateTimeImmutable($day))->format('d M Y'); }
function receipt_html(array $payment): string {
    $d=$payment['data'];$invoice=get($d['invoice_id'],'invoice');$from='';$paid=0;
    if($payment['patient_id']){$p=get($payment['patient_id'],'patient')['data'];$from=$p['name'].' · '.$p['number'];}elseif(!empty($invoice['data']['order_id']))$from=get($invoice['data']['order_id'],'order')['data']['recipient'];
    foreach(all_records('payment',$payment['branch_id']) as $r)if($r['data']['invoice_id']===$invoice['id'] && [$r['data']['received_at'],$r['data']['receipt_no']??'']<=[$d['received_at'],$d['receipt_no']??''])$paid+=$r['data']['amount'];
    $body='<br><table width="100%" border="1" cellpadding="6"><tr><th>Service / medicine</th><th align="right">Quantity</th><th align="right">Amount (BDT)</th></tr>';
    foreach($invoice['data']['lines'] as $line)$body.='<tr><td>'.esc_html($line['name']).'</td><td align="right">'.esc_html(rtrim(rtrim(number_format(($line['approved_quantity']??$line['quantity'])/1000,3),'0'),'.')).'</td><td align="right">'.esc_html(number_format($line['line_total']/100,2)).'</td></tr>';
    $total=$invoice['data']['total'];foreach([['Total bill',$total],['Paid now',$d['amount']],['Paid in total',$paid],['Balance due',max(0,$total-$paid)]] as [$label,$value])$body.='<tr><td colspan="2" align="right">'.esc_html($label).'</td><td align="right"><b>'.esc_html(number_format($value/100,2)).'</b></td></tr>';
    return paper(get($payment['branch_id'],'branch'),'Money receipt',$d['receipt_no']??substr($payment['id'],0,8),paper_date(local_day($d['received_at'])),
        [['Received from',$from],['Amount',bdt($d['amount'])],['In words',amount_words($d['amount'])],['Paid by',$d['method']==='cash'?'Cash':'Bank transfer'],['Reference',$d['reference']??'']],$body.'</table>',[['Received by',person($payment['author'])],['Patient / payer','']]);
}
function voucher_html(array $r): string {
    $d=$r['data'];$income=$d['type']==='income';$note=match($r['state']){'pending'=>'NOT APPROVED YET','rejected'=>'REJECTED: '.$d['reject_reason'],'cancelled'=>'CANCELLED: '.$d['cancel_reason'],default=>''};
    return paper(get($r['branch_id'],'branch'),$income?'Income voucher':'Payment voucher',$d['number'],paper_date($d['voucher_date']),
        [['Status',$note],[$income?'Received from':'Paid to',$d['party']],['Account head',ucfirst(str_replace('_',' ',$d['head']))],['Amount',bdt($d['amount'])],['In words',amount_words($d['amount'])],['Paid by',ucfirst(str_replace('_',' ',$d['method']))],['Reference',$d['reference']],['Details',$d['description']]],'',
        [['Prepared by',person($d['prepared_by'])],['Approved by',person($d['approved_by']??0)],[$income?'Paid by':'Received by','']]);
}
