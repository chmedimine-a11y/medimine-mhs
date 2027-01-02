<?php
namespace MHS;
defined('ABSPATH') || exit;

function private_root(): string {
    $root=(string)getenv('MHS_PRIVATE_ROOT');need($root!=='' && $root[0]==='/' && !str_starts_with($root,rtrim(ABSPATH,'/').'/'),'Private file storage is unavailable.',503);
    if(!is_dir($root))need(mkdir($root,0700,true),'Cannot prepare private storage.',503);return rtrim($root,'/');
}
function document_allowed(array $doc): bool {
    if(network_owner())return true;
    if(!empty($doc['patient_id']) && patient_access(get($doc['patient_id'],'patient'),'investigations'))return true;
    if((int)($doc['data']['assigned_to']??0)===get_current_user_id() && role(['technologist','lab_signatory'],$doc['branch_id']))return true;
    if(($doc['data']['kind']??'')==='prescription') {
        if($doc['author']===get_current_user_id())return true;
        foreach(records('order',['branch_id'=>$doc['branch_id']],5000) as $order)if(($order['data']['external_document']??'')===$doc['id'] && role(['pharmacist'],$doc['branch_id']))return true;
    }return false;
}
function store_blob(string $id,string $raw): array {
    $name=bin2hex(random_bytes(16)).'.bin';$nonce=random_bytes(24);
    $bytes='MHSW1'.$nonce.sodium_crypto_secretbox($id."\0".$raw,$nonce,encryption_key());
    $path=private_root().'/'.$name;$handle=fopen($path,'xb');need((bool)$handle,'Unable to store private file.',503);chmod($path,0600);
    try{need(fwrite($handle,$bytes)===strlen($bytes),'Private file write incomplete.',503);fflush($handle);if(function_exists('fsync'))fsync($handle);}finally{fclose($handle);}
    return ['storage_key'=>$name,'sha256'=>hash('sha256',$raw)];
}
function delete_blob(string $name): void {
    if(preg_match('/^[a-f0-9]{32}\.bin$/D',$name) && is_file(private_root().'/'.$name))unlink(private_root().'/'.$name);
}
function decrypt_document(array $document): string {
    $name=$document['data']['storage_key']??'';need((bool)preg_match('/^[a-f0-9]{32}\.bin$/D',$name),'Invalid file reference.',503);
    $bytes=file_get_contents(private_root().'/'.$name);need(is_string($bytes) && substr($bytes,0,5)==='MHSW1','Invalid encrypted file.',503);
    $plain=sodium_crypto_secretbox_open(substr($bytes,29),substr($bytes,5,24),encryption_key());
    need($plain!==false && str_starts_with($plain,$document['id']."\0"),'File authentication failed.',503);$raw=substr($plain,strlen($document['id'])+1);
    need(hash_equals($document['data']['sha256'],hash('sha256',$raw)),'File digest did not match.',503);return $raw;
}
function upload_report(array $d,array $file): array {
    $b=required($d,'branch_id');$kind=$d['kind']??'investigation';need(in_array($kind,['investigation','prescription'],true),'Invalid document purpose.');
    $patient=!empty($d['patient_id'])?get($d['patient_id'],'patient'):null;
    if($kind==='investigation') {need((bool)$patient,'Select the verified patient association.');require_patient($patient,'investigations');require_live($b,'outpatient');}
    else {if($patient)need(own_patient($patient) || (role(['pharmacist'],$b) && !empty($patient['data']['identity_verified'])),'Patient association is not verified.',403);require_live($b,'pharmacy',!role(['pharmacist'],$b));}
    if($patient)need($patient['branch_id']===$b,'Patient branch mismatch.');
    need(($file['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_OK && (int)$file['size']>0 && (int)$file['size']<=20*1024*1024 && is_uploaded_file($file['tmp_name']),'Upload one PDF, PNG or JPEG, up to 20 MB.');
    $raw=file_get_contents($file['tmp_name']);$mime=(new \finfo(FILEINFO_MIME_TYPE))->buffer($raw);need(in_array($mime,['application/pdf','image/png','image/jpeg'],true),'Only PDF, PNG and JPEG reports are supported.');
    $id=wp_generate_uuid4();$blob=store_blob($id,$raw);
    // Store an explicitly chosen ID so ciphertext is authenticated to this record.
    global $wpdb;$data=array_merge($blob,['kind'=>$kind,'title'=>required($d,'title',200),'mime'=>$mime,'size'=>strlen($raw),'recipient'=>sanitize_text_field($d['recipient']??''),'ocr_text'=>'','extraction'=>[]]);
    $record=['id'=>$id,'kind'=>'document','branch_id'=>$b,'patient_id'=>$patient['id']??'','author'=>get_current_user_id(),'owner'=>get_current_user_id(),'state'=>'quarantined','revision'=>1,'unique_ref'=>null,'payload'=>seal($data),'created_at'=>now(),'updated_at'=>now()];
    need($wpdb->insert(table('records'),$record)===1,'Document registration failed.',503);$doc=get($id);event('document.quarantined',$doc);
    wp_schedule_single_event(time()+1,'mhs_process_document',[$id]);return public_record($doc);
}
function scan_bytes(string $raw): void {
    $host=getenv('MHS_SCANNER_HOST')?:'';need($host!=='','Scanner unavailable; report remains quarantined.',503);
    $socket=@stream_socket_client('tcp://'.$host.':3310',$number,$message,10);need((bool)$socket,'Scanner unavailable; report remains quarantined.',503);stream_set_timeout($socket,60);
    try {
        $write=function(string $data)use($socket){$offset=0;while($offset<strlen($data)){$written=fwrite($socket,substr($data,$offset));need($written!==false && $written>0,'Scanner transmission failed.',503);$offset+=$written;}};
        $write("zINSTREAM\0");for($i=0;$i<strlen($raw);$i+=65536){$block=substr($raw,$i,65536);$write(pack('N',strlen($block)).$block);}$write(pack('N',0));
        $reply=stream_get_contents($socket,4096);need(is_string($reply) && trim($reply," \t\r\n\0")==='stream: OK','File checks did not pass; report remains quarantined.');
    } finally {fclose($socket);}
}
function run_tool(array $arguments,int $seconds=60,int $limit=200000): string {
    $pipes=[];$process=proc_open(array_merge(['timeout',(string)$seconds],$arguments),[0=>['pipe','r'],1=>['pipe','w'],2=>['file','/dev/null','a']],$pipes);
    need(is_resource($process),'Local report processor unavailable.',503);fclose($pipes[0]);$output=stream_get_contents($pipes[1],$limit);fclose($pipes[1]);$code=proc_close($process);need($code===0,'Local report processing failed or timed out.');return (string)$output;
}
function extract_text(string $raw,string $mime): string {
    $directory=sys_get_temp_dir().'/mhs-'.bin2hex(random_bytes(16));need(mkdir($directory,0700),'Report temporary storage unavailable.',503);
    try {
        $source=$directory.'/source';file_put_contents($source,$raw);chmod($source,0600);
        if($mime!=='application/pdf') {$image=getimagesize($source);need($image && $image[0]*$image[1]<=25000000,'Report image exceeds the supported dimensions.');return run_tool(['tesseract',$source,'stdout','-l','eng+ben']);}
        $info=run_tool(['pdfinfo',$source],20,4000);need((bool)preg_match('/^Pages:\s+(\d+)/m',$info,$matches) && (int)$matches[1]<=20 && !preg_match('/^Encrypted:\s+yes/m',$info),'Use an unencrypted PDF with at most 20 pages.');
        $text=run_tool(['pdftotext','-layout',$source,'-'],45);
        if(mb_strlen(trim($text))>=40*(int)$matches[1])return $text;
        run_tool(['pdftoppm','-png','-scale-to','1800','-f','1','-l','20',$source,$directory.'/page'],90,1000);$text='';
        foreach(glob($directory.'/page-*.png') as $image) {$text.=run_tool(['tesseract',$image,'stdout','-l','eng+ben'],45)."\n";if(strlen($text)>200000)break;}
        return substr($text,0,200000);
    } finally {foreach(glob($directory.'/*') as $file)if(is_file($file))unlink($file);rmdir($directory);}
}
function extraction_candidates(string $text): array {
    global $wpdb;$names=$wpdb->get_col('SELECT name FROM '.table('references')." WHERE kind='investigation' AND review='Approved' LIMIT 5000");$rows=[];
    foreach(preg_split('/\R/u',$text) as $line)foreach($names as $name)if(mb_stripos(trim($line),$name)===0) {
        $tail=trim(mb_substr(trim($line),mb_strlen($name))," \t:|");
        if(preg_match('/^([<>≤≥]?\s*\d+(?:\.\d+)?|positive|negative|reactive|non[- ]reactive)\b/iu',$tail,$match))$rows[]=['name'=>$name,'value'=>$match[1],'unit'=>'','interval'=>'','measured_at'=>'','source_location'=>mb_substr($line,0,150)];
        break;
    }return array_slice($rows,0,150);
}
add_action('mhs_process_document',__NAMESPACE__.'\\process_document',10,1);
add_filter('cron_schedules',function($schedules){$schedules['mhs_five_minutes']=['interval'=>300,'display'=>'MHS recovery checks'];return $schedules;});
add_action('init',function(){if(!wp_next_scheduled('mhs_recover_documents'))wp_schedule_event(time()+300,'mhs_five_minutes','mhs_recover_documents');});
add_action('mhs_recover_documents',function(){foreach(records('document',[],5000) as $doc)if(in_array($doc['state'],['quarantined','scanning'],true) && strtotime($doc['updated_at'].' UTC')<time()-600 && !wp_next_scheduled('mhs_process_document',[$doc['id']]))wp_schedule_single_event(time()+1,'mhs_process_document',[$doc['id']]);});
function process_document(string $id): void {
    global $wpdb;$lock='mhs-doc-'.$id;
    if((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,0)',$lock))!==1)return;
    $actor=get_current_user_id();
    try {
        $doc=get($id,'document');if(!in_array($doc['state'],['quarantined','scan_error','extraction_error','scanning'],true))return;
        wp_set_current_user($doc['author']);need(document_allowed($doc),'Uploader access was revoked.',403);
        $doc=atomic(fn()=>write('document',$doc['data'],['state'=>'scanning'],$doc));$raw=decrypt_document($doc);scan_bytes($raw);
        $doc=atomic(fn()=>write('document',$doc['data'],['state'=>'clean'],get($id,'document')));
        if($doc['data']['kind']==='investigation') {
            $text=extract_text($raw,$doc['data']['mime']);$data=$doc['data'];$data['ocr_text']=$text;$data['extraction']=extraction_candidates($text);
            atomic(fn()=>write('document',$data,['state'=>'extracted'],get($id,'document')));
        }
    } catch(\Throwable $error) {
        try {atomic(function()use($id){$doc=get($id,'document');$data=$doc['data'];$data['processing_error']='Local file checks or extraction were unsuccessful. Review and retry; no results were accepted.';write('document',$data,['state'=>$doc['state']==='clean'?'extraction_error':'scan_error'],$doc);});}catch(\Throwable){}
    } finally {wp_set_current_user($actor);$wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock));}
}
function verify_report(array $d): array {
    $doc=get(required($d,'id'),'document');need(document_allowed($doc),'Source report not found.',404);need($doc['data']['kind']==='investigation','Prescription uploads cannot become investigation results.');
    need(in_array($doc['state'],['clean','extracted','extraction_error'],true),'The source must pass malware checks before verification.');
    $patient=get($doc['patient_id'],'patient');$doctor=care($patient,$doc['branch_id']) && role(['doctor'],$doc['branch_id']);$lab=role(['technologist','lab_signatory'],$doc['branch_id']) && (int)($doc['data']['assigned_to']??0)===get_current_user_id();need($doctor || $lab,'An assigned qualified reviewer must verify the report.',403);
    if($doctor)credential(get_current_user_id(),'doctor');require_live($doc['branch_id'],'outpatient');need(!empty($d['source_authorized']),'Confirm source identity and authorization against the original report.');
    $issuer=required($d,'issuer',200);$rows=result_rows((array)($d['results']??[]));$results=[];
    foreach($rows as $i=>$result)$results[]=write('result',array_merge($result,['document_id'=>$doc['id'],'issuer'=>$issuer,'verified_by'=>get_current_user_id(),'verified_at'=>gmdate('c')]),index_for($doc,['state'=>'accepted','unique_ref'=>'source-result:'.$doc['id'].':'.$i]));
    $data=$doc['data'];$data['issuer']=$issuer;$data['source_authorized']=true;$data['verified_by']=get_current_user_id();$data['verified_at']=gmdate('c');write('document',$data,['state'=>'accepted'],$doc);
    return ['document_id'=>$doc['id'],'results'=>$results];
}
function prescription_allowed(array $rx): bool {
    return read_allowed($rx) && ($rx['state']!=='draft' || $rx['owner']===get_current_user_id());
}
function prescription_html(array $rx): string {
    $data=$rx['data'];$s=$data['snapshot'];$html=document_brand().'<h2>'.esc_html($s['branch']['name']).'</h2><p>'.esc_html($s['branch']['address']??'').'</p><hr><p>Patient: '.esc_html($s['patient']['name']).' · '.esc_html($s['patient']['number']).'</p><p>Prescription '.esc_html($rx['id']).' · Version '.(int)$data['version'].' · '.esc_html($rx['state']).' · '.esc_html($data['issued_at']).'</p><p>Allergies: '.esc_html($s['encounter']['allergies']??$s['patient']['allergies']??'Unknown').'</p><table width="100%" border="1" cellpadding="8"><thead><tr><th>Medicine</th><th>Directions</th><th>Quantity</th></tr></thead><tbody>';
    foreach($data['medicines'] as $m)$html.='<tr><td>'.esc_html($m['name'].' '.$m['strength'].' '.$m['form']).'</td><td>'.nl2br(esc_html(implode(' · ',[$m['dose'],$m['route'],$m['frequency'],$m['duration'],$m['instructions']]))).'</td><td>'.esc_html(number_format($m['quantity']/1000,3).' '.$m['sale_unit']).'</td></tr>';
    $html.='</tbody></table><h3>Advice</h3><p>'.nl2br(esc_html($data['advice'])).'</p>'.(patient_access(get($rx['patient_id'],'patient'))?'<h3>Investigations</h3><p>'.nl2br(esc_html($data['investigations'])).'</p>':'').'<p>'.esc_html($s['doctor']['name'].' · '.$s['doctor']['qualification'].' · Registration: '.$s['doctor']['registration']).'</p><br><br><p>Doctor’s handwritten signature: __________________________</p><p>This prescription does not require purchase from an MHS pharmacy.</p>';
    return $html;
}
function pdf_bytes(string $html,string $branch=''): string {
    require_once '/opt/mhs-vendor/vendor/autoload.php';$tmp=sys_get_temp_dir().'/mhs-pdf';if(!is_dir($tmp))mkdir($tmp,0700,true);
    $defaults=(new \Mpdf\Config\ConfigVariables())->getDefaults();$fonts=(new \Mpdf\Config\FontVariables())->getDefaults();
    $pdf=new \Mpdf\Mpdf(['tempDir'=>$tmp,'fontDir'=>array_merge($defaults['fontDir'],['/usr/share/fonts/truetype/noto']),
        'fontdata'=>$fonts['fontdata']+['notobengali'=>['R'=>'NotoSansBengali-Regular.ttf','useOTL'=>0xFF]],'autoScriptToLang'=>true,'autoLangToFont'=>true,'default_font'=>'dejavusans']);
    $pdf->WriteHTML('<style>body{font-family:dejavusans;font-size:10pt}h1{color:#087d75}table{border-collapse:collapse}th{text-align:left}</style>'.(trial() || trial_branch_id($branch)?'<p style="text-align:center;color:#b3372f"><b>'.(trial()?'PRACTICE COPY':'TRIAL').'. NOT A REAL DOCUMENT.</b></p>':'').$html);
    return $pdf->Output('','S');
}
function lab_html(array $report): string {
    $d=$report['data'];$s=$d['snapshot'];$html=document_brand().'<h2>'.esc_html($s['branch']['name']).'</h2><p>'.esc_html($s['branch']['address']??'').'</p><h3>Laboratory report</h3><p>'.esc_html($s['patient']['name'].' · '.$s['patient']['number']).'</p><p>'.esc_html($d['test_name'].' · '.$d['specimen'].' · '.$d['barcode']).'</p><p>Status: '.esc_html($report['state']).' · Authorized: '.esc_html($d['released_at']).'</p>';
    if(!empty($d['amendment_reason']))$html.='<p>Amendment reason: '.esc_html($d['amendment_reason']).'</p>';
    $html.='<table width="100%" border="1" cellpadding="7"><tr><th>Investigation</th><th>Result</th><th>Unit</th><th>Source interval</th><th>Measured</th></tr>';
    foreach($d['results'] as $r)$html.='<tr><td>'.esc_html($r['name']).'</td><td>'.esc_html($r['value'].' '.($r['source_flag']??'')).'</td><td>'.esc_html($r['unit']).'</td><td>'.esc_html($r['interval']).'</td><td>'.esc_html($r['measured_at']).'</td></tr>';
    return $html.'</table><p>Authorized by '.esc_html($s['signatory']['name'].' · '.$s['signatory']['qualification'].' · '.$s['signatory']['registration']).'</p>';
}
add_action('admin_post_mhs_download',function(){
    try {
        auth_required();need(wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce']??'')),'mhs_download')!==false,'Download link expired.',403);$id=sanitize_text_field(wp_unslash($_GET['id']??''));$r=get($id);
        if($r['kind']==='document') {need(document_allowed($r),'Document not found.',404);need(in_array($r['state'],['clean','extracted','extraction_error','accepted'],true),'Document remains quarantined.',403);$raw=decrypt_document($r);$mime=$r['data']['mime'];$name='MHS-report-'.substr($r['id'],0,8).($mime==='application/pdf'?'.pdf':($mime==='image/png'?'.png':'.jpg'));}
        elseif($r['kind']==='lab_order'){need(read_allowed($r) && !empty($r['data']['released_at']),'Released laboratory report not found.',404);$raw=pdf_bytes(lab_html($r),$r['branch_id']);$mime='application/pdf';$name='MHS-laboratory-'.substr($r['id'],0,8).'.pdf';}
        elseif($r['kind']==='payment'){need(read_allowed($r),'Receipt not found.',404);$raw=pdf_bytes(receipt_html($r),$r['branch_id']);$mime='application/pdf';$name=($r['data']['receipt_no']??'MHS-receipt-'.substr($r['id'],0,8)).'.pdf';}
        elseif($r['kind']==='payroll'){$person=sanitize_text_field(wp_unslash($_GET['employee']??''));$raw=pdf_bytes(payslip_html($r,$person),$r['branch_id']);$mime='application/pdf';$name='MHS-payslip-'.$r['data']['month'].'.pdf';}
        elseif($r['kind']==='voucher'){need(read_allowed($r),'Voucher not found.',404);$raw=pdf_bytes(voucher_html($r),$r['branch_id']);$mime='application/pdf';$name=$r['data']['number'].'.pdf';}
        else {need($r['kind']==='prescription' && prescription_allowed($r) && !empty($r['data']['issued_at']),'Issued prescription not found.',404);$raw=pdf_bytes(prescription_html($r),$r['branch_id']);$mime='application/pdf';$name='MHS-prescription-'.substr($r['id'],0,8).'.pdf';}
        atomic(fn()=>event('document.downloaded',$r));nocache_headers();header('Content-Type: '.$mime);header('Content-Disposition: attachment; filename="'.$name.'"');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');echo $raw;exit;
    }catch(Failure $failure){wp_die(esc_html($failure->getMessage()),'MHS',['response'=>$failure->status]);}
});
add_action('admin_post_nopriv_mhs_download',function(){nocache_headers();wp_die('Sign in to your MHS account to access this private document.','MHS',['response'=>403]);});
