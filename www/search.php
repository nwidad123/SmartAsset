<?php
// Included only after library authentication. The owner comes from the server session.
if (!defined('LIBRARY_SEARCH')) {http_response_code(404);exit;}
if (!$cloud) reply(['error'=>'Search requires the cloud library.'],400);
if (!is_string($_POST['csrf_token']??null) || !hash_equals($csrf,$_POST['csrf_token'])) reply(['error'=>'Reload your library and try again.'],403);
$text=is_string($_POST['query']??null)?trim($_POST['query']):'';
$image=$_FILES['reference']??[];
$hasImage=($image['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE;
$source=$_POST['similar']??null;
if ($source!==null && (!is_string($source)||!preg_match('/^[0-9a-f-]{36}$/D',$source))) reply(['error'=>'Invalid file.'],400);
if ($source!==null) {
    $hasImage=false;
    $text='similar';
}
if ($hasImage && $text!=='') reply(['error'=>'Choose either an image or a description.'],400);
if ($hasImage) {
    if ($image['error']!==UPLOAD_ERR_OK || $image['size']>5*1024*1024 || !$image['size'])
        reply(['error'=>'Choose an image up to 5 MB.'],413);
    $info=@getimagesize($image['tmp_name']);
    if (!$info || !in_array($info['mime'],['image/jpeg','image/png'],true))
        reply(['error'=>'Choose a JPEG or PNG image.'],415);
    $mime=$info['mime'];
    $size=1408;
    $input=file_get_contents($image['tmp_name']);
} else {
    if ($text==='' || strlen($text)>1500 || !preg_match('//u',$text))
        reply(['error'=>'Enter a short description or choose a reference image.'],400);
    $mime='text/plain';
    $size=($_POST['mode']??'')==='summary'?768:1408;
    $input=$text;
}
$now=time();
$requests=array_filter($_SESSION['search_times']??[],fn($t)=>$t>$now-60);
if (count($requests)>=10) reply(['error'=>'Ten searches per minute. Please wait a minute.'],429);
$requests[]=$now;
$_SESSION['search_times']=array_values($requests);
session_write_close();
function keywordResults(PDO $pdo,$owner,$text,$fallback) {
    $sql=<<<'SQL'
    WITH terms AS (
        SELECT DISTINCT word FROM regexp_split_to_table(lower(?), '[^[:alnum:]]+') AS word
        WHERE length(word)>1 AND word NOT IN ('the','is','of','to','and','an','for','with','on','in','that','as','at','or','by','from')
        LIMIT 30
    ), documents AS (
        SELECT id,filename,mime_type,status,summary,extracted_metadata,
        to_tsvector('english',concat_ws(' ',translate(filename,'_-.','   '),summary,
          extracted_metadata->>'tags',extracted_metadata->>'transcript')) AS doc
        FROM assets WHERE owner_id=? AND status='COMPLETED'
    )
    SELECT id,filename,mime_type,status,summary,extracted_metadata,
        (SELECT count(*) FROM terms WHERE doc @@ plainto_tsquery('english',word)) AS hits
    FROM documents WHERE EXISTS(SELECT 1 FROM terms WHERE doc @@ plainto_tsquery('english',word))
    ORDER BY hits DESC,filename LIMIT 12
    SQL;
    $q=$pdo->prepare($sql);
    $q->execute([$text,$owner]);
    reply(['kind'=>'keywords','fallback'=>$fallback,'rows'=>$q->fetchAll()]);
}
try {
    if ($source!==null) {
        $q=$pdo->prepare("SELECT multimodal_embedding FROM assets WHERE id::text=? AND owner_id=? AND status='COMPLETED'");
        $q->execute([$source,$owner]);
        $output=$q->fetchColumn();
        if (!$output) reply(['error'=>'This file has no saved embedding.'],404);
        $size=1408;
    } else {
    if (!$hasImage && ($_POST['mode']??'')==='keywords') keywordResults($pdo,$owner,$text,false);
    $proc=proc_open(['/opt/search/bin/python','/opt/search/query.py',$mime,(string)$size],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,
        null,['GOOGLE_CLOUD_PROJECT'=>getenv('GOOGLE_CLOUD_PROJECT'),'PATH'=>'/usr/local/bin:/usr/bin:/bin','LANG'=>'C.UTF-8']);
    if (!is_resource($proc)) throw new RuntimeException();
    $written=@fwrite($pipes[0],$input);
    fclose($pipes[0]);
    $output=stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $diagnostic=stream_get_contents($pipes[2]); fclose($pipes[2]);
    if (preg_match('/AI_DIAG [a-zA-Z_0-9=. ]{1,280}/',$diagnostic,$d)) error_log($d[0]);
    if (preg_match('/Query failed [a-zA-Z]+ [0-9]+/',$diagnostic,$match)) error_log($match[0]);
    $status=proc_close($proc);
    if ($status!==0 && !$hasImage) keywordResults($pdo,$owner,$text,true);
    if ($status!==0 && str_contains($diagnostic,'ClientError 403')) reply(['error'=>'Image search was denied (403). Try Find similar on a saved file.'],503);
    if ($status===42) reply(['error'=>'AI search is busy. Try again in a minute.'],429);
    if ($status!==0 || $written!==strlen($input) || count(json_decode($output,true)??[])!==$size) throw new RuntimeException();
    }
    $column=$size===768?'text_embedding':'multimodal_embedding';
    $pdo->beginTransaction();
    $pdo->exec("SET LOCAL hnsw.iterative_scan = 'strict_order'");
    $q=$pdo->prepare("SELECT id,filename,mime_type,status,summary,extracted_metadata,
        $column <=> CAST(? AS vector) AS distance FROM assets
        WHERE owner_id=? AND id::text<>? AND status='COMPLETED' AND $column IS NOT NULL
        ORDER BY distance LIMIT 12");
    $q->execute([trim($output),$owner,$source??'']);
    $rows=$q->fetchAll();
    $pdo->commit();
    reply($rows);
} catch(Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('Library search unavailable '.get_class($e).' '.$e->getCode());
    reply(['error'=>'Search is temporarily unavailable. You can still browse your files.'],503);
}
