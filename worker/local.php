<?php
if (PHP_SAPI !== 'cli' || getenv('ENV_MODE') !== 'LOCAL') exit(1);
require is_file('/var/www/html/db.php') ? '/var/www/html/db.php' : dirname(__DIR__).'/www/db.php';
session_write_close();
$claim = $pdo->prepare("UPDATE assets SET status='PROCESSING', attempts=attempts+1,
    lease_until=now()+interval '2 minutes', updated_at=now()
    WHERE id=(SELECT id FROM assets WHERE status='PENDING' OR
    (status='PROCESSING' AND lease_until < now())
    ORDER BY created_at LIMIT 1 FOR UPDATE SKIP LOCKED)
    RETURNING id,storage_uri,mime_type,attempts");
$finish=$pdo->prepare('UPDATE assets SET status=?,summary=?,extracted_metadata=?,error_message=?,
    updated_at=now(),lease_until=NULL WHERE id=? AND attempts=?');
while (true) {
    $claim->execute();
    $job=$claim->fetch();
    if (!$job) {sleep(1);continue;}
    $file=$job['storage_uri'];
    try {
        if (!is_readable($file)) throw new RuntimeException();
        $meta=['bytes'=>filesize($file),'sha256'=>hash_file('sha256',$file),'processor'=>'Local file inspection'];
        $type=$job['mime_type'];
        if (str_starts_with($type,'image/')) {
            $size=getimagesize($file);
            if (!$size) throw new RuntimeException();
            $meta['dimensions']="$size[0] × $size[1]";
        }
        if ($type==='text/plain') {
            $meta['words']=str_word_count(file_get_contents($file));
        }
        $summary=$meta['dimensions'] ?? (isset($meta['words']) ? $meta['words'].' words' : $type);
        $finish->execute(['COMPLETED',$summary.' · '.number_format($meta['bytes']).' bytes',json_encode($meta),null,$job['id'],$job['attempts']]);
        echo "Completed ".$job['id'].PHP_EOL;
    } catch (Throwable $e) {
        $finish->execute(['FAILED',null,null,'Cannot inspect file. Try uploading it again.',$job['id'],$job['attempts']]);
    }
}
