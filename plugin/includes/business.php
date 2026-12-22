<?php
namespace MHS;
defined('ABSPATH') || exit;

function invoice_total(array $invoice): int { return (int)$invoice['data']['total']; }
function paid_total(array $invoice): int {
    $total=0;
    foreach(records('payment',['branch_id'=>$invoice['branch_id']],5000) as $payment) if($payment['data']['invoice_id']===$invoice['id']) $total+=(int)$payment['data']['amount'];
    foreach(records('refund',['branch_id'=>$invoice['branch_id']],5000) as $refund) if($refund['data']['invoice_id']===$invoice['id'] && $refund['state']==='approved') $total-=(int)$refund['data']['amount'];
    return $total;
}
function release_order(array $order,string $state='cancelled'): array {
    foreach(records('reservation',['branch_id'=>$order['branch_id']],5000) as $hold) {
        if($hold['data']['order_id']!==$order['id'] || $hold['state']!=='active')continue;
        $batch=get($hold['data']['batch_id'],'batch');$data=$batch['data'];$data['reserved']-=$hold['data']['quantity'];need($data['reserved']>=0,'Reservation integrity error.',503);
        write('batch',$data,[],$batch);write('reservation',$hold['data'],['state'=>'released'],$hold);
    }
    return write('order',$order['data'],['state'=>$state],$order);
}
function release_prescription_holds(array $rx): void {
    foreach(records('order',['patient_id'=>$rx['patient_id']],5000) as $order) if(($order['data']['prescription_id']??'')===$rx['id'] && $order['state']!=='dispensed') {
        release_order($order,'review_required');
        write('followup',['kind'=>'prescription_change','order_id'=>$order['id'],'note'=>'Prescription changed; review supply and notify the responsible team.'],index_for($rx,['owner'=>$order['data']['reviewed_by']??$rx['owner'],'state'=>'open']));
    }
}
/** Only the same medicine counts as prescribed: the same catalogue entry, or the same name, strength and form. */
function prescribed_product(array $product,array $medicine): bool {
    $same=$product['drug_id']?$product['drug_id']===$medicine['drug_id']:strcasecmp($product['name'],$medicine['name'])===0 && $product['strength']===$medicine['strength'] && $product['form']===$medicine['form'];
    return $same && $product['sale_unit']===$medicine['sale_unit'];
}
function order_source(array $order): ?array {
    if(!empty($order['data']['prescription_id'])) { $rx=get($order['data']['prescription_id'],'prescription');need($rx['state']==='issued','The prescription changed or was withdrawn. Review again.');return $rx; }
    if(!empty($order['data']['external_document'])) {$doc=get($order['data']['external_document'],'document');need(in_array($doc['state'],['clean','extracted','accepted'],true),'The external prescription must pass file checks.');return $doc;}
    return null;
}
function validate_course(array $order,array $line,int $quantity): void {
    if(empty($line['course_id'])) return;
    $authorized=(int)$line['authorized_quantity'];$used=0;
    foreach(records('order',['branch_id'=>$order['branch_id']],5000) as $other) if(in_array($other['state'],['reserved','dispensed'],true)) {
        foreach($other['data']['lines'] as $otherLine) if(($otherLine['course_id']??'')===$line['course_id']) $used+=(int)$otherLine['approved_quantity'];
    }
    need($used+$quantity<=$authorized,'Requested supply exceeds the remaining authorized course quantity.');
}
function product_signature(array $product): string {
    $d=$product['data'];return hash('sha256',wp_json_encode(array_intersect_key($d,array_flip(['drug_id','name','strength','form','sale_unit','step','unit_price','sale_eligibility']))));
}
function business(string $action,array $d): array {
    switch($action) {
      case 'product.save':
        $b=required($d,'branch_id');require_role(['pharmacist'],$b);credential(get_current_user_id(),'pharmacist');$old=!empty($d['id'])?get($d['id'],'product'):null;
        if($old){need($old['branch_id']===$b,'Branch mismatch.');revision($old,$d);}
        $class=required($d,'sale_eligibility');need(in_array($class,['unknown','otc','prescription_required','not_for_sale'],true),'Invalid product classification.');
        $data=['name'=>required($d,'name',250),'drug_id'=>sanitize_text_field($d['drug_id']??''),'strength'=>sanitize_text_field($d['strength']??''),'form'=>sanitize_text_field($d['form']??''),'sale_unit'=>required($d,'sale_unit',50),
            'step'=>amount($d['step']??'1',3),'unit_price'=>amount($d['unit_price']??''),'sale_eligibility'=>$class,'evidence'=>required($d,'evidence'),'reviewed_by'=>get_current_user_id()];
        need($data['step']>0,'Sale increment must be positive.');if($data['drug_id'])reference($data['drug_id'],'drug');
        return write('product',$data,['branch_id'=>$b,'state'=>!empty($d['approved'])?'approved':'pending'],$old);
      case 'stock.receive':
        $product=get(required($d,'product_id'),'product');$b=$product['branch_id'];require_role(['pharmacist','inventory'],$b);require_live($b,'pharmacy');
        $quantity=amount($d['quantity']??'',3);need($quantity>0 && $quantity%$product['data']['step']===0,'Use the verified sale increment.');$expiry=required($d,'expires_on');need($expiry>today(),'Batch expiry must be after today.');
        $batch=write('batch',['product_id'=>$product['id'],'lot'=>required($d,'lot',100),'expires_on'=>$expiry,'on_hand'=>$quantity,'reserved'=>0,'supplier'=>required($d,'supplier',200),'evidence'=>required($d,'evidence')],['branch_id'=>$b,'state'=>'available']);
        write('stock_movement',['kind'=>'received','batch_id'=>$batch['id'],'quantity'=>$quantity,'reason'=>'Verified supplier receipt'],['branch_id'=>$b,'state'=>'posted']);return $batch;
      case 'order.create':
        $b=required($d,'branch_id');$isPharmacist=role(['pharmacist'],$b);require_live($b,'pharmacy',!$isPharmacist);if($isPharmacist)credential(get_current_user_id(),'pharmacist');
        $rx=!empty($d['prescription_id'])?get($d['prescription_id'],'prescription'):null;
        $patient=!empty($d['patient_id'])?get($d['patient_id'],'patient'):($rx?get($rx['patient_id'],'patient'):null);
        if($patient) {need($patient['branch_id']===$b,'Patient branch mismatch.');need(own_patient($patient) || ($isPharmacist && !empty($patient['data']['identity_verified'])),'Verify patient identity and account association.',403);}
        if($rx)need($patient && $rx['patient_id']===$patient['id'] && $rx['state']==='issued','Choose this patient’s currently issued prescription.');
        $external=!empty($d['external_document'])?get($d['external_document'],'document'):null;
        if($external)need($external['data']['kind']==='prescription' && ($external['author']===get_current_user_id() || $isPharmacist) && $external['branch_id']===$b,'External prescription association is invalid.');
        need(!($rx && $external),'Choose one prescription source.');$lines=[];$seen=[];$rawLines=(array)($d['lines']??[]);need(count($rawLines)>0 && count($rawLines)<=50,'Request 1–50 products.');
        foreach($rawLines as $raw) {
            $product=get(required($raw,'product_id'),'product');$p=$product['data'];need($product['branch_id']===$b && $product['state']==='approved','Only approved branch products may be requested.');
            need(in_array($p['sale_eligibility'],['otc','prescription_required'],true),'Product eligibility is not approved.');$q=amount($raw['quantity']??'',3);need($q>0 && $q%$p['step']===0,'Use the verified sale increment.');
            $line=['product_id'=>$product['id'],'requested_quantity'=>$q,'approved_quantity'=>0,'product_signature'=>product_signature($product),'name'=>$p['name'],'sale_unit'=>$p['sale_unit'],'course_id'=>'','authorized_quantity'=>0];
            if($p['sale_eligibility']==='prescription_required') {
                need($rx || $external,'An appropriate prescription is required.');
                if($rx) {
                    $position=null;
                    foreach($rx['data']['medicines'] as $i=>$candidate)if(!isset($seen[$candidate['course_id']]) && prescribed_product($p,$candidate)){$position=$i;break;}
                    need($position!==null,$p['name'].' does not match a medicine on this prescription. Name, strength, form and sale unit must be the same. A pharmacist must resolve any substitution separately.');$medicine=$rx['data']['medicines'][$position];
                    $line['course_id']=$medicine['course_id'];$line['authorized_quantity']=$medicine['quantity'];$line['prescription_line']=$position;
                } else {$line['course_id']='external:'.$external['id'].':'.$product['id'];}
            }
            $unique=$line['course_id']?:$product['id'];need(!isset($seen[$unique]),'Duplicate product/course lines are not allowed.');$seen[$unique]=true;$lines[]=$line;
        }
        return write('order',['recipient'=>required($d,'recipient',160),'lines'=>$lines,'prescription_id'=>$rx['id']??'','external_document'=>$external['id']??'','review_state'=>'pending','quote_version'=>0,'quote_total'=>0,'collection'=>'branch','payment'=>'branch'],['branch_id'=>$b,'patient_id'=>$patient['id']??'','owner'=>get_current_user_id(),'state'=>'requested']);
      case 'order.review':
        $r=get(required($d,'id'),'order');$b=$r['branch_id'];require_role(['pharmacist'],$b);credential(get_current_user_id(),'pharmacist');require_live($b,'pharmacy');revision($r,$d);
        need(in_array($r['state'],['requested','quoted','review_required'],true),'This order cannot be reviewed in its current state.');$source=order_source($r);$data=$r['data'];$total=0;
        $quantities=(array)($d['quantities']??[]);
        foreach($data['lines'] as $i=>&$line) {
            $product=get($line['product_id'],'product');need($product['state']==='approved' && hash_equals($line['product_signature'],product_signature($product)),'Product identity changed; create a reviewed replacement request.');
            $q=amount($quantities[$i]['quantity']??'',3);need($q>0 && $q<=$line['requested_quantity'] && $q%$product['data']['step']===0,'Approved quantity must be within the requested sale increments.');
            if($source && $source['kind']==='document' && $line['course_id']) {
                $limit=amount($quantities[$i]['authorized_quantity']??'',3);need($limit>0 && $q<=$limit,'Record the verified external prescription’s authorized quantity.');
                $sourceData=$source['data'];$existingLimit=$sourceData['authorized_courses'][$line['product_id']]??null;
                need($existingLimit===null || (int)$existingLimit===$limit,'The source prescription quantity is already recorded. A changed source requires a new, reviewed prescription document.');
                if($existingLimit===null){$sourceData['authorized_courses'][$line['product_id']]=$limit;$source=write('document',$sourceData,[],$source);}
                $line['authorized_quantity']=$limit;
            }
            $line['approved_quantity']=$q;$line['unit_price']=$product['data']['unit_price'];$line['line_total']=intdiv($q*$line['unit_price']+500,1000);$total+=$line['line_total'];
        }unset($line);
        $data['quote_total']=$total;$data['quote_version']++;$data['review_state']='approved';$data['review_note']=required($d,'review_note');$data['reviewed_by']=get_current_user_id();$data['reviewed_at']=gmdate('c');
        return write('order',$data,['state'=>'quoted'],$r);
      case 'order.reserve':
        $r=get(required($d,'id'),'order');$b=$r['branch_id'];need($r['owner']===get_current_user_id() || role(['pharmacist'],$b),'Order not found.',404);require_live($b,'pharmacy',!role(['pharmacist'],$b));
        need($r['state']==='quoted' && $r['data']['review_state']==='approved' && (int)$d['quote_version']===(int)$r['data']['quote_version'],'Review and accept the current pharmacist quote.');order_source($r);
        foreach($r['data']['lines'] as $line) {
            $product=get($line['product_id'],'product');need($product['state']==='approved' && hash_equals(product_signature($product),$line['product_signature']),'Product identity changed; quote needs review.');
            validate_course($r,$line,$line['approved_quantity']);$remaining=$line['approved_quantity'];$batches=array_filter(records('batch',['branch_id'=>$b],5000),fn($batch)=>$batch['data']['product_id']===$product['id'] && $batch['state']==='available' && $batch['data']['expires_on']>today());
            usort($batches,fn($a,$b)=>strcmp($a['data']['expires_on'],$b['data']['expires_on']));
            foreach($batches as $batch) {
                $take=min($remaining,$batch['data']['on_hand']-$batch['data']['reserved']);if($take<=0)continue;
                $bd=$batch['data'];$bd['reserved']+=$take;write('batch',$bd,[],$batch);
                write('reservation',['order_id'=>$r['id'],'batch_id'=>$batch['id'],'quantity'=>$take,'course_id'=>$line['course_id']],index_for($r,['owner'=>$r['owner'],'state'=>'active']));$remaining-=$take;if(!$remaining)break;
            }need($remaining===0,'Insufficient saleable stock. No quantities were reserved.');
        }
        $data=$r['data'];$invoice=write('invoice',['order_id'=>$r['id'],'lines'=>$data['lines'],'total'=>$data['quote_total'],'currency'=>'BDT','posted_at'=>gmdate('c')],index_for($r,['owner'=>$r['owner'],'state'=>'posted','unique_ref'=>'order-invoice:'.$r['id']]));
        $data['invoice_id']=$invoice['id'];$data['accepted_at']=gmdate('c');$data['accepted_by']=get_current_user_id();return write('order',$data,['state'=>'reserved'],$r);
      case 'order.dispense':
        $r=get(required($d,'id'),'order');require_role(['pharmacist'],$r['branch_id']);credential(get_current_user_id(),'pharmacist');require_live($r['branch_id'],'pharmacy');
        need($r['state']==='reserved' && $r['data']['review_state']==='approved','Reserve the approved order before supply.');order_source($r);$invoice=get($r['data']['invoice_id'],'invoice');need(paid_total($invoice)>=invoice_total($invoice),'Confirmed, unrefunded branch payment is required before handover.');
        foreach(records('reservation',['branch_id'=>$r['branch_id']],5000) as $hold) if($hold['data']['order_id']===$r['id'] && $hold['state']==='active') {
            $batch=get($hold['data']['batch_id'],'batch');need($batch['state']==='available' && $batch['data']['expires_on']>today(),'Reserved stock is no longer saleable.');$bd=$batch['data'];$q=$hold['data']['quantity'];
            need($bd['on_hand']>=$q && $bd['reserved']>=$q,'Stock integrity check failed.',409);$bd['on_hand']-=$q;$bd['reserved']-=$q;write('batch',$bd,[],$batch);write('reservation',$hold['data'],['state'=>'supplied'],$hold);
            write('stock_movement',['kind'=>'dispensed','order_id'=>$r['id'],'batch_id'=>$batch['id'],'quantity'=>-$q],index_for($r,['state'=>'posted']));
        }
        $data=$r['data'];$data['handover_note']=required($d,'handover_note');$data['dispensed_by']=get_current_user_id();$data['dispensed_at']=gmdate('c');return write('order',$data,['state'=>'dispensed'],$r);
      case 'order.cancel':
        $r=get(required($d,'id'),'order');need($r['owner']===get_current_user_id() || role(['pharmacist','manager'],$r['branch_id']),'Order not found.',404);need($r['state']!=='dispensed','Supplied medicines require a reviewed return/refund workflow.');required($d,'reason');return release_order($r);
      case 'invoice.create':
        $b=required($d,'branch_id');require_role(['cashier','finance'],$b);require_live($b,'outpatient');$p=!empty($d['patient_id'])?get($d['patient_id'],'patient'):null;if($p){need($p['branch_id']===$b,'Patient branch mismatch.');require_patient($p,'billing');}
        [$lines,$total,$unlisted]=billed_lines($b,(array)($d['lines']??[]));$basis=$unlisted?required($d,'authorization'):(sanitize_textarea_field($d['authorization']??'')?:'Price list');
        return write('invoice',['lines'=>$lines,'total'=>$total,'currency'=>'BDT','authorization'=>$basis,'posted_at'=>gmdate('c')],['branch_id'=>$b,'patient_id'=>$p['id']??'','owner'=>$p['owner']??0,'state'=>'posted']);
      case 'shift.open':
        $b=required($d,'branch_id');require_role(['cashier'],$b);foreach(records('shift',['branch_id'=>$b,'owner'=>get_current_user_id()]) as $shift)need($shift['state']!=='open','Close the existing cash shift first.');
        return write('shift',['opening_cash'=>amount($d['opening_cash']??'0'),'opened_at'=>gmdate('c')],['branch_id'=>$b,'owner'=>get_current_user_id(),'state'=>'open']);
      case 'payment.record':
        $invoice=get(required($d,'invoice_id'),'invoice');$b=$invoice['branch_id'];require_role(['cashier'],$b);require_live($b,!empty($invoice['data']['order_id'])?'pharmacy':'outpatient');need($invoice['state']==='posted','The invoice is not posted.');
        $shift=get(required($d,'shift_id'),'shift');need($shift['branch_id']===$b && $shift['owner']===get_current_user_id() && $shift['state']==='open','Use your own open cash shift.');
        $value=amount($d['amount']??'');need($value>0 && $value<=invoice_total($invoice)-paid_total($invoice),'Payment exceeds the outstanding balance.');
        $method=$d['method']??'cash';need(in_array($method,['cash','branch_bank_transfer'],true),'Only confirmed branch payment is supported.');if($method!=='cash')required($d,'reference');
        $number=next_number('MR',get($b,'branch'));
        return write('payment',['receipt_no'=>$number,'invoice_id'=>$invoice['id'],'amount'=>$value,'method'=>$method,'reference'=>sanitize_text_field($d['reference']??''),'shift_id'=>$shift['id'],'received_at'=>gmdate('c')],index_for($invoice,['owner'=>$invoice['owner'],'state'=>'recorded','unique_ref'=>'number:'.$number]));
      case 'shift.close':
        $shift=get(required($d,'id'),'shift');require_role(['cashier'],$shift['branch_id']);need($shift['owner']===get_current_user_id() && $shift['state']==='open','Close your own open shift.');$expected=$shift['data']['opening_cash'];
        foreach(records('payment',['branch_id'=>$shift['branch_id']],5000) as $payment)if($payment['data']['shift_id']===$shift['id'] && $payment['data']['method']==='cash')$expected+=$payment['data']['amount'];
        foreach(records('refund',['branch_id'=>$shift['branch_id']],5000) as $refund)if(($refund['data']['shift_id']??'')===$shift['id'] && ($refund['data']['payout_method']??'')==='cash' && $refund['state']==='approved')$expected-=$refund['data']['amount'];
        $expected+=drawer_balance($shift);
        $data=$shift['data'];$data['expected_cash']=$expected;$data['counted_cash']=amount($d['counted_cash']??'');$data['variance']=$data['counted_cash']-$expected;$data['close_note']=required($d,'close_note');$data['closed_at']=gmdate('c');return write('shift',$data,['state'=>'closed'],$shift);
      case 'refund.request':
        $payment=get(required($d,'payment_id'),'payment');require_role(['cashier','finance'],$payment['branch_id']);$value=amount($d['amount']??'');$allocated=0;
        foreach(records('refund',['branch_id'=>$payment['branch_id']],5000) as $refund)if($refund['data']['payment_id']===$payment['id'] && in_array($refund['state'],['requested','approved'],true))$allocated+=$refund['data']['amount'];
        need($value>0 && $value+$allocated<=$payment['data']['amount'],'Refund exceeds the remaining payment.');return write('refund',['payment_id'=>$payment['id'],'invoice_id'=>$payment['data']['invoice_id'],'amount'=>$value,'reason'=>required($d,'reason'),'requested_by'=>get_current_user_id()],index_for($payment,['owner'=>$payment['owner'],'state'=>'requested']));
      case 'refund.approve':
        $r=get(required($d,'id'),'refund');require_role(['finance'],$r['branch_id']);need($r['state']==='requested' && $r['data']['requested_by']!==get_current_user_id(),'A different finance approver is required.');
        $data=$r['data'];$data['approved_by']=get_current_user_id();$data['manual_payment_reference']=required($d,'reference');$data['approved_at']=gmdate('c');
        $method=$d['payout_method']??'branch_bank_transfer';need(in_array($method,['cash','branch_bank_transfer'],true),'Select the actual completed branch refund method.');$data['payout_method']=$method;
        if($method==='cash'){$shift=get(required($d,'shift_id'),'shift');require_role(['cashier'],$r['branch_id']);need($shift['branch_id']===$r['branch_id'] && $shift['owner']===get_current_user_id() && $shift['state']==='open','Use your own open shift for a cash refund.');$data['shift_id']=$shift['id'];}
        write('credit_note',['invoice_id'=>$data['invoice_id'],'refund_id'=>$r['id'],'amount'=>$data['amount'],'reason'=>$data['reason']],index_for($r,['owner'=>$r['owner'],'state'=>'posted','unique_ref'=>'refund-credit:'.$r['id']]));
        return write('refund',$data,['state'=>'approved'],$r);
      default: throw new Failure('Unknown financial workflow.');
    }
}
