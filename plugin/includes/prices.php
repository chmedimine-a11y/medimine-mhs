<?php
namespace MHS;
defined('ABSPATH') || exit;

// One price list for every branch. The central owner keeps the names and standard prices; a branch may charge its own
// price for a service or not offer it. A bill copies the price when it is made, so later changes never alter old bills.
const SERVICE_CATEGORIES=['laboratory','consultation','imaging','procedure','health_package','home_service','other'];

function service_key(string $name): string { return mb_strtolower(trim((string)preg_replace('/\s+/u',' ',$name))); }
/** Every service, by comparable name. */
function services(): array { $found=[];foreach(all_records('service','') as $r)$found[service_key($r['data']['name'])]=$r;return $found; }
/** Price at a branch in paisa, or null when the branch does not offer it. */
function service_price(array $service,string $branch): ?int {
    if($service['state']!=='active' || in_array($branch,$service['data']['not_offered'],true))return null;
    return $service['data']['branch_prices'][$branch]??$service['data']['price'];
}
function service_category(string $value): string {
    $value=str_replace([' ','-'],'_',mb_strtolower(trim($value)));need(in_array($value,SERVICE_CATEGORIES,true),'Use one of these categories: '.str_replace('_',' ',implode(', ',SERVICE_CATEGORIES)).'.');return $value;
}
function listed_amount(string $value): int { $price=amount($value);need($price>0,'The price must be more than zero.');return $price; }
/** One pasted line: name, category, price. Columns copied from a spreadsheet are separated by tabs. */
function service_line(string $line): array {
    $cells=str_contains($line,"\t")?explode("\t",$line):explode(str_contains($line,'|')?'|':',',$line);
    $cells=array_map('trim',$cells);need(count($cells)===3,'Write the name, the category and the price.');
    $price=trim((string)preg_replace('/^(bdt|tk\.?|৳)|(taka|tk\.?|\/-)$/iu','',$cells[2]));if(preg_match('/^\d{1,3}(,\d{2,3})+(\.\d+)?$/D',$price))$price=str_replace(',','',$price);
    return ['name'=>required(['name'=>$cells[0]],'name',160),'category'=>service_category($cells[1]),'price'=>listed_amount($price)];
}
function service_action(string $action,array $d): array {
    if($action==='service.branch') {
        $r=get(required($d,'id'),'service');$b=required($d,'branch_id');require_role(['owner','manager'],$b);get($b,'branch');revision($r,$d);$data=$r['data'];
        unset($data['branch_prices'][$b]);if(($d['branch_price']??'')!=='')$data['branch_prices'][$b]=listed_amount((string)$d['branch_price']);
        $data['not_offered']=array_values(array_diff($data['not_offered'],[$b]));if(empty($d['offered']))$data['not_offered'][]=$b;
        return write('service',$data,[],$r);
    }
    need(network_owner(),'Only a central owner can change the shared price list.',403);$listed=services();
    if($action==='service.save') {
        $old=!empty($d['id'])?get($d['id'],'service'):null;if($old)revision($old,$d);$name=trim((string)preg_replace('/\s+/u',' ',required($d,'name',160)));
        $same=$listed[service_key($name)]??null;need(!$same || ($old && $same['id']===$old['id']),'This service is already on the price list.');
        return write('service',['name'=>$name,'category'=>service_category(required($d,'category')),'price'=>listed_amount((string)($d['price']??''))]+($old['data']??['branch_prices'=>[],'not_offered'=>[]]),['branch_id'=>'','state'=>empty($d['active'])?'inactive':'active'],$old);
    }
    $lines=preg_split('/\R/u',(string)($d['rows']??''))?:[];$rows=[];
    foreach($lines as $i=>$line) {
        if(trim($line)==='')continue;
        try{$row=service_line($line);}catch(Failure $e){throw new Failure('Line '.($i+1).': '.$e->getMessage().' Nothing was saved.');}
        $key=service_key($row['name']);need(!isset($rows[$key]),'Line '.($i+1).': '.$row['name'].' is in the list twice. Nothing was saved.');$rows[$key]=$row;
    }
    need($rows && count($rows)<=500,'Paste between 1 and 500 services at a time.');$added=$changed=0;
    foreach($rows as $key=>$row) {
        $old=$listed[$key]??null;if($old && $old['state']==='active' && $old['data']['price']===$row['price'] && $old['data']['category']===$row['category'])continue;
        write('service',$row+($old['data']??['branch_prices'=>[],'not_offered'=>[]]),['branch_id'=>'','state'=>'active'],$old);$old?$changed++:$added++;
    }
    return ['added'=>$added,'changed'=>$changed,'unchanged'=>count($rows)-$added-$changed];
}
/** The price list as staff of the given branches see it. */
function price_list(): array {
    $branches=led_branches(ROLES,null);need($branches || network_owner(),'The price list is for staff.',403);$rows=[];
    foreach(services() as $r) {
        $prices=[];foreach($branches as $b)$prices[$b['id']]=service_price($r,$b['id']);
        $rows[]=['id'=>$r['id'],'name'=>$r['data']['name'],'category'=>$r['data']['category'],'price'=>$r['data']['price'],'state'=>$r['state'],'prices'=>$prices];
    }
    usort($rows,fn($a,$b)=>[array_search($a['category'],SERVICE_CATEGORIES,true),service_key($a['name'])]<=>[array_search($b['category'],SERVICE_CATEGORIES,true),service_key($b['name'])]);
    return ['services'=>$rows];
}
/** Bill lines with prices taken from the list. Only accounts or the manager may bill something that is not on it. */
function billed_lines(string $branch,array $input): array {
    need(count($input)>0,'Add billable services.');$listed=services();$lines=[];$total=0;$unlisted=false;
    foreach($input as $line) {
        $name=required($line,'name',250);$q=amount(($line['quantity']??'')===''?'1':$line['quantity'],3);need($q>0,'Quantity must be positive.');$service=$listed[service_key($name)]??null;$typed=(string)($line['unit_price']??'');
        if($service) {
            $price=service_price($service,$branch);need($price!==null,$service['data']['name'].' is not offered at this branch.');need($typed==='' || amount($typed)===$price,$service['data']['name'].' is on the price list at '.bdt($price).'. Leave its price empty.');$name=$service['data']['name'];
        } else {
            need(role(['finance'],$branch),$name.' is not on the price list. Ask accounts or the manager to bill it.',403);need($typed!=='',$name.' is not on the price list. Enter its price.');$price=amount($typed);$unlisted=true;
        }
        $sum=intdiv($q*$price+500,1000);$lines[]=['name'=>$name,'quantity'=>$q,'unit_price'=>$price,'line_total'=>$sum]+($service?['service_id'=>$service['id']]:[]);$total+=$sum;
    }
    return [$lines,$total,$unlisted];
}
