<?php
namespace MHS;
defined('ABSPATH') || exit;

final class Failure extends \RuntimeException {
    public function __construct(string $message, public int $status=422) { parent::__construct($message); }
}
function need(bool $condition, string $message, int $status=422): void {
    if (!$condition) throw new Failure($message, $status);
}
function table(string $name): string { global $wpdb; return $wpdb->prefix.'mhs_'.$name; }
function install_tables(): void {
    global $wpdb;
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    $charset=$wpdb->get_charset_collate();
    $schemas=[
      'records'=>"id char(36) NOT NULL,\nkind varchar(40) NOT NULL,\nbranch_id char(36) NOT NULL DEFAULT '',\npatient_id char(36) NOT NULL DEFAULT '',\nauthor bigint unsigned NOT NULL DEFAULT 0,\nowner bigint unsigned NOT NULL DEFAULT 0,\nstate varchar(30) NOT NULL DEFAULT 'draft',\nrevision bigint unsigned NOT NULL DEFAULT 1,\nunique_ref varchar(190) DEFAULT NULL,\npayload longtext NOT NULL,\ncreated_at datetime NOT NULL,\nupdated_at datetime NOT NULL,\nPRIMARY KEY  (id),\nUNIQUE KEY unique_ref (unique_ref),\nKEY kind_branch (kind,branch_id,state),\nKEY patient_kind (patient_id,kind),\nKEY owner_kind (owner,kind)",
      'events'=>"id bigint unsigned NOT NULL AUTO_INCREMENT,\nrecord_id char(36) NOT NULL,\nkind varchar(40) NOT NULL,\naction varchar(80) NOT NULL,\nactor bigint unsigned NOT NULL DEFAULT 0,\nbranch_id char(36) NOT NULL DEFAULT '',\npatient_id char(36) NOT NULL DEFAULT '',\nrevision bigint unsigned NOT NULL DEFAULT 0,\npayload longtext NOT NULL,\nprevious_hash char(64) NOT NULL,\nevent_hash char(64) NOT NULL,\ncreated_at datetime NOT NULL,\nPRIMARY KEY  (id),\nKEY record_version (record_id,revision),\nKEY patient_events (patient_id,id)",
      'references'=>"id varchar(100) NOT NULL,\nkind varchar(30) NOT NULL,\nname varchar(500) NOT NULL,\ngeneric varchar(500) NOT NULL DEFAULT '',\nreview varchar(20) NOT NULL DEFAULT 'Pending',\nsource_hash char(64) NOT NULL,\npayload longtext NOT NULL,\nevidence text NOT NULL,\nreviewed_by bigint unsigned NOT NULL DEFAULT 0,\nPRIMARY KEY  (id),\nKEY kind_review (kind,review),\nKEY name_search (name(160)),\nKEY generic_search (generic(160))",
      'commands'=>"receipt char(64) NOT NULL,\nrequest_hash char(64) NOT NULL,\nresult longtext NOT NULL,\ncreated_at datetime NOT NULL,\nPRIMARY KEY  (receipt)",
    ];
    foreach ($schemas as $name=>$columns) {
        dbDelta('CREATE TABLE '.table($name)." (\n$columns\n) ENGINE=InnoDB $charset;");
    }
}
function encryption_key(): string {
    $key=base64_decode((string)getenv('MHS_WP_DATA_KEY'),true);
    need(is_string($key) && strlen($key)===32, 'Private storage encryption is not configured.',503);
    return $key;
}
function seal(array $value): string {
    $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return base64_encode($nonce.sodium_crypto_secretbox(wp_json_encode($value, JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$nonce,encryption_key()));
}
function unseal(string $encoded): array {
    $bytes=base64_decode($encoded,true);
    need(is_string($bytes) && strlen($bytes)>SODIUM_CRYPTO_SECRETBOX_NONCEBYTES,'Private record is invalid.',503);
    $plain=sodium_crypto_secretbox_open(substr($bytes,24),substr($bytes,0,24),encryption_key());
    need($plain!==false,'Private record integrity check failed.',503);
    return json_decode($plain,true,512,JSON_THROW_ON_ERROR);
}
function now(): string { return gmdate('Y-m-d H:i:s'); }
function today(): string { return wp_date('Y-m-d', null, new \DateTimeZone('Asia/Dhaka')); }
function row(array $raw): array {
    $data=unseal($raw['payload']); unset($raw['payload']);
    $raw['data']=$data; $raw['revision']=(int)$raw['revision'];
    $raw['author']=(int)$raw['author']; $raw['owner']=(int)$raw['owner'];
    return $raw;
}
function get(string $id, ?string $kind=null): array {
    global $wpdb;
    $raw=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.table('records').' WHERE id=%s',$id),ARRAY_A);
    need((bool)$raw && (!$kind || $raw['kind']===$kind),'Record not found.',404);
    return row($raw);
}
function records(string $kind, array $where=[], int $limit=500): array {
    global $wpdb;
    $sql='SELECT * FROM '.table('records').' WHERE kind=%s'; $params=[$kind];
    foreach ($where as $field=>$value) {
        need(in_array($field,['branch_id','patient_id','owner','author','state'],true),'Unsupported record filter.');
        $sql.=" AND $field=%s"; $params[]=(string)$value;
    }
    $sql.=' ORDER BY created_at DESC LIMIT %d'; $params[]=min(5000,max(1,$limit));
    return array_map(__NAMESPACE__.'\\row',$wpdb->get_results($wpdb->prepare($sql,...$params),ARRAY_A));
}
function write(string $kind,array $data,array $index=[],?array $old=null): array {
    global $wpdb;
    need(!empty($GLOBALS['mhs_transaction']),'A transaction is required.',500);
    $id=$old['id']??wp_generate_uuid4();
    if ($old && in_array($old['kind'],['observation','result','payment','stock_movement','consent','evaluation'],true)) {
        throw new Failure('This record is append-only; create a correction.');
    }
    if ($old && in_array($old['kind'],['prescription','lab_order','encounter','invoice'],true)
        && (in_array($old['state'],['issued','released','signed','posted'],true) || !empty($old['data']['issued_at']) || !empty($old['data']['released_at']) || !empty($old['data']['signed_at'])) && $data!==$old['data']) {
        throw new Failure('Authorized content is immutable; create a linked amendment.');
    }
    $value=['kind'=>$kind,'branch_id'=>$index['branch_id']??$old['branch_id']??'',
        'patient_id'=>$index['patient_id']??$old['patient_id']??'', 'owner'=>$index['owner']??$old['owner']??0,
        'author'=>$old['author']??get_current_user_id(),'state'=>$index['state']??$old['state']??'draft',
        'revision'=>($old['revision']??0)+1,'payload'=>seal($data),'updated_at'=>now()];
    if ($old) {
        $changed=$wpdb->update(table('records'),$value,['id'=>$id,'revision'=>$old['revision']]);
        need($changed===1,'This record changed. Reload and review before saving.',409);
    } else {
        $value['id']=$id; $value['unique_ref']=$index['unique_ref']??null; $value['created_at']=now();
        need($wpdb->insert(table('records'),$value)===1,'A duplicate or invalid record was refused.',409);
    }
    $record=get($id);
    event($old?'record.updated':'record.created',$record,$data);
    return $record;
}
function event(string $action, ?array $record=null, array $details=[]): void {
    global $wpdb;
    $previous=(string)$wpdb->get_var('SELECT event_hash FROM '.table('events').' ORDER BY id DESC LIMIT 1');
    $payload=seal($details);
    $value=['record_id'=>$record['id']??'', 'kind'=>$record['kind']??'security', 'action'=>$action,
        'actor'=>get_current_user_id(),'branch_id'=>$record['branch_id']??'', 'patient_id'=>$record['patient_id']??'',
        'revision'=>$record['revision']??0,'payload'=>$payload,'previous_hash'=>$previous,'created_at'=>now()];
    $value['event_hash']=hash_hmac('sha256',wp_json_encode($value),encryption_key());
    need($wpdb->insert(table('events'),$value)===1,'Audit write failed.',503);
}
function atomic(callable $operation): mixed {
    global $wpdb;
    if (!empty($GLOBALS['mhs_transaction'])) {
        static $sequence=0;$savepoint='mhs_sp_'.(++$sequence);$wpdb->query('SAVEPOINT '.$savepoint);
        try{$result=$operation();$wpdb->query('RELEASE SAVEPOINT '.$savepoint);return $result;}
        catch(\Throwable $error){$wpdb->query('ROLLBACK TO SAVEPOINT '.$savepoint);$wpdb->query('RELEASE SAVEPOINT '.$savepoint);throw $error;}
    }
    $lock='mhs-write-'.substr(hash('sha256',DB_NAME.$wpdb->prefix),0,32);
    need((int)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s,10)',$lock))===1,'System busy. Retry shortly.',409);
    $wpdb->query('START TRANSACTION'); $GLOBALS['mhs_transaction']=true;
    try { $result=$operation(); need($wpdb->query('COMMIT')!==false,'Commit failed.',503); return $result; }
    catch (\Throwable $error) { $wpdb->query('ROLLBACK'); throw $error; }
    finally { $GLOBALS['mhs_transaction']=false; $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$lock)); }
}
function command(string $action,array $payload,string $key,callable $operation): mixed {
    need((bool)preg_match('/^[a-f0-9-]{36}$/i',$key),'A unique command identifier is required.');
    return atomic(function() use($action,$payload,$key,$operation) {
        global $wpdb;
        $receipt=hash('sha256',get_current_user_id().':'.$action.':'.$key);
        $hash=hash('sha256',wp_json_encode($payload));
        $old=$wpdb->get_row($wpdb->prepare('SELECT * FROM '.table('commands').' WHERE receipt=%s',$receipt),ARRAY_A);
        if ($old) { need(hash_equals($old['request_hash'],$hash),'Command identifier reused with changed input.',409); return unseal($old['result'])['result']; }
        $result=$operation();
        need($wpdb->insert(table('commands'),['receipt'=>$receipt,'request_hash'=>$hash,'result'=>seal(['result'=>$result]),'created_at'=>now()])===1,'Command receipt failed.',503);
        return $result;
    });
}
function required(array $data,string $key,int $max=2000): string {
    $value=trim((string)($data[$key]??''));
    need($value!=='' && mb_strlen($value)<=$max,'Enter a valid '.str_replace('_',' ',$key).'.');
    return plain($value);
}
function plain(mixed $value): string {
    // Clinical comparison signs and source text must survive storage. All rendering escapes text.
    return trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u','',wp_check_invalid_utf8((string)$value,true)));
}
function amount(mixed $value,int $places=2): int {
    $text=(string)$value;
    need((bool)preg_match('/^\d{1,9}(?:\.\d{1,'.$places.'})?$/D',$text),'Enter a non-negative decimal with at most '.$places.' decimal places.');
    [$whole,$fraction]=array_pad(explode('.',$text,2),2,'');
    return (int)$whole*(10**$places)+(int)str_pad($fraction,$places,'0');
}
