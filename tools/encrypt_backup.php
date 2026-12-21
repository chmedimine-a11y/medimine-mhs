<?php
// Independent streaming encryption for server recovery snapshots. Does not bootstrap WordPress.
if(PHP_SAPI!=='cli' || $argc!==3)exit(1);
$source=$argv[1];$destination=$argv[2];$key=base64_decode((string)getenv('MHS_WP_BACKUP_KEY'),true);
$dataKey=base64_decode((string)getenv('MHS_WP_DATA_KEY'),true);
if(!is_string($key) || strlen($key)!==SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES || ($dataKey && hash_equals($key,$dataKey)))throw new RuntimeException('A separate 32-byte backup key is required.');
$input=fopen($source,'rb');$output=fopen($destination,'xb');if(!$input || !$output)throw new RuntimeException('Backup input/output unavailable.');chmod($destination,0600);
[$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($key);$digest=hash_init('sha256');
$write=function(string $bytes)use($output,$digest){$offset=0;while($offset<strlen($bytes)){$length=fwrite($output,substr($bytes,$offset));if($length===false || $length===0)throw new RuntimeException('Backup write incomplete.');$offset+=$length;}hash_update($digest,$bytes);};
$plainDigest=hash_init('sha256');$write('MHSWPB1'.$header);
while(!feof($input)){$block=fread($input,1024*1024);if($block===false)throw new RuntimeException('Backup input read failed.');if($block==='')break;hash_update($plainDigest,$block);$cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,$block);$write(pack('N',strlen($cipher)).$cipher);}
$cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,'','',SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);$write(pack('N',strlen($cipher)).$cipher);fflush($output);if(function_exists('fsync'))fsync($output);fclose($input);fclose($output);
$expected=hash_final($plainDigest);$cipherHash=hash_final($digest);$incoming=fopen($destination,'rb');
if(fread($incoming,7)!=='MHSWPB1')throw new RuntimeException('Backup header invalid.');$decrypt=sodium_crypto_secretstream_xchacha20poly1305_init_pull(fread($incoming,24),$key);$actual=hash_init('sha256');$final=false;
while(!feof($incoming)){
    $length=fread($incoming,4);if($length==='')break;if(strlen($length)!==4)throw new RuntimeException('Backup frame truncated.');$size=unpack('N',$length)[1];if($size<17 || $size>1024*1024+17)throw new RuntimeException('Backup frame invalid.');$encoded='';while(strlen($encoded)<$size){$block=fread($incoming,$size-strlen($encoded));if($block===false || $block==='')throw new RuntimeException('Backup truncated.');$encoded.=$block;}
    $result=sodium_crypto_secretstream_xchacha20poly1305_pull($decrypt,$encoded);if($result===false)throw new RuntimeException('Backup authentication failed.');[$plain,$tag]=$result;hash_update($actual,$plain);
    if($tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL){$final=true;if(fread($incoming,1)!=='')throw new RuntimeException('Unexpected trailing backup data.');break;}
}fclose($incoming);if(!$final || !hash_equals($expected,hash_final($actual)))throw new RuntimeException('Encrypted backup verification failed.');
echo json_encode(['format'=>'MHS WordPress encrypted backup v1','created_at'=>gmdate('c'),'ciphertext_sha256'=>$cipherHash,'archive_sha256'=>$expected,'bytes'=>filesize($destination),'encryption_verified'=>true,'off_server_verified'=>false],JSON_PRETTY_PRINT)."\n";
