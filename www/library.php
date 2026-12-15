<?php
require __DIR__.'/db.php';
header('Cache-Control: no-store');
$owner=$_SESSION['userID']??0;
$q=$pdo->prepare("SELECT 1 FROM users WHERE userid=? AND emailverified=1 AND totpsecret IS NOT NULL");
$q->execute([$owner]);
if (!$q->fetchColumn()) {header('Location: login.php');exit;}
$csrf=$_SESSION['library_token']??=bin2hex(random_bytes(32));
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_GET['search'])) {
    define('LIBRARY_SEARCH',true);
    require __DIR__.'/search.php';
    exit;
}
session_write_close();
function reply($value,$code=200){
    header('Content-Type: application/json');
    http_response_code($code);
    echo json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if (isset($_GET['list'])) {
    $q=$pdo->prepare('SELECT id,filename,mime_type,status,summary,error_message,extracted_metadata FROM assets WHERE owner_id=? ORDER BY created_at DESC LIMIT 100');
    $q->execute([$owner]);reply($q->fetchAll());
}
if (isset($_GET['file'])) {
    $q=$pdo->prepare("SELECT storage_uri,filename,mime_type FROM assets WHERE owner_id=? AND id::text=? AND status='COMPLETED'");
    $q->execute([$owner,(string)$_GET['file']]);$row=$q->fetch();
    if (!$row || (!$cloud && !is_readable($row['storage_uri']))) reply(['error'=>'File unavailable'],404);
    $preview=isset($_GET['preview']);
    if ($preview && !in_array($row['mime_type'],['image/png','image/jpeg'],true)) reply(['error'=>'Preview unavailable'],415);
    if ($cloud) {
        try {$bytes=storageObject($row['storage_uri']);}
        catch(Throwable $e){reply(['error'=>'Download unavailable'],503);}
    }
    header('X-Content-Type-Options: nosniff');
    if ($preview) {
        header('Content-Type: '.$row['mime_type']);
        header('Content-Security-Policy: default-src '.chr(39).'none'.chr(39).'; sandbox');
        if ($cloud) echo $bytes; else readfile($row['storage_uri']);
        exit;
    }
    header('Content-Type: application/octet-stream');
    header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode($row['filename']));
    if ($cloud) echo $bytes; else readfile($row['storage_uri']);exit;
}
if ($_SERVER['REQUEST_METHOD']==='POST') {
    if (!is_string($_POST['csrf_token']??null)||!hash_equals($csrf,$_POST['csrf_token'])) reply(['error'=>'Reload the page and retry.'],403);
    if ($cloud && isset($_POST['retry'])) {
        $id=$_POST['retry'];
        if (!is_string($id)) reply(['error'=>'Invalid file.'],400);
        try {
            $q=$pdo->prepare("UPDATE assets SET status='PENDING', attempts=0, error_message=NULL,
                lease_until=NULL, updated_at=now()
                WHERE id::text=? AND owner_id=? AND status='FAILED'
                AND storage_uri LIKE ? AND updated_at<now()-interval '20 seconds'
                RETURNING storage_uri");
            $q->execute([$id,$owner,'gs://'.getenv('ASSET_BUCKET').'/uploads/%']);
            $uri=$q->fetchColumn();
            if (!$uri) reply(['error'=>'Wait 20 seconds after a failure before retrying.'],409);
            $key=basename($uri);
            if (!preg_match('/^[a-f0-9]{40}$/D',$key)) throw new RuntimeException();
            $marker='gs://'.getenv('ASSET_BUCKET').'/retry/'.$key.'/'.bin2hex(random_bytes(12));
            storageObject($marker,null,'text/plain',true);
            reply(['status'=>'PENDING'],202);
        } catch(Throwable $e) {
            if (!empty($uri)) $pdo->prepare("UPDATE assets SET status='FAILED',error_message='Could not queue retry.'
                WHERE owner_id=? AND id::text=? AND status='PENDING'")->execute([$owner,$id]);
            reply(['error'=>'Could not queue retry.'],503);
        }
    }
    $f=$_FILES['asset']??[];
    if (($f['error']??1)!==UPLOAD_ERR_OK || !$f['size'] || $f['size']>20*1024*1024) reply(['error'=>'Choose a nonempty file up to 20 MB.'],413);
    $types=['image/jpeg'=>['jpg','jpeg'],'image/png'=>['png'],'application/pdf'=>['pdf'],'audio/mpeg'=>['mp3'],'audio/x-wav'=>['wav'],'audio/wav'=>['wav'],'video/mp4'=>['mp4'],'text/plain'=>['txt']];
    $name=basename($f['name']);
    $mime=mime_content_type($f['tmp_name']);
    if (!in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),$types[$mime]??[],true)) reply(['error'=>'File type unsupported or extension does not match its contents.'],415);
    $path=$cloud ? 'gs://'.getenv('ASSET_BUCKET').'/uploads/'.bin2hex(random_bytes(20)) : (getenv('UPLOAD_DIR')?:'/data/uploads').'/'.bin2hex(random_bytes(20));
    try {
        $pdo->beginTransaction();
        $pdo->prepare('SELECT pg_advisory_xact_lock(?)')->execute([$owner]);
        $q=$pdo->prepare("SELECT count(*) FROM assets WHERE owner_id=? AND created_at>now()-interval '1 minute'");
        $q->execute([$owner]);
        if ($q->fetchColumn()>=10) {$pdo->rollBack();reply(['error'=>'Ten uploads per minute. Please wait.'],429);}
        if (!$cloud && !move_uploaded_file($f['tmp_name'],$path)) throw new RuntimeException();
        $q=$pdo->prepare('INSERT INTO assets(owner_id,filename,mime_type,storage_uri,status) VALUES (?,?,?,?,?) RETURNING id');
        $q->execute([$owner,$name,$mime,$path,$cloud?"UPLOADING":"PENDING"]);$id=$q->fetchColumn();
        $pdo->commit();
        if ($cloud) {
            storageObject($path,$f['tmp_name'],$mime);
            $pdo->prepare("UPDATE assets SET status='PENDING' WHERE id=? AND status='UPLOADING'")->execute([$id]);
        }
        reply(['id'=>$id,'status'=>'PENDING'],202);
    } catch(Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($cloud && isset($id)) $pdo->prepare("UPDATE assets SET status='FAILED',error_message='Upload interrupted' WHERE id=? AND status='UPLOADING'")->execute([$id]);
        if (!$cloud && is_file($path)) unlink($path);
        reply(['error'=>'Upload could not be saved. Please try again.'],503);
    }
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>My library · Smart Asset</title>
<link rel="stylesheet" href="library.css?v=17"></head>
<body><header><nav><b><i aria-hidden="true">◈</i> Smart Asset</b><a href="dashboard.php">My account</a></nav></header>
<main><div class="top"><h1>My library</h1><button id="add">＋ Upload file</button></div>
<dialog id="uploadBox"><button id="close" aria-label="Close">×</button>
<form id="upload"><h2>Upload a file</h2>
<label for="asset">JPG, PNG, PDF, TXT, MP3, WAV or MP4 up to 20 MB</label>
<input type="hidden" name="csrf_token" value="<?= $csrf ?>">
<input type="file" id="asset" name="asset" required>
<button>Upload</button><p id="uploadError" role="alert"></p></form></dialog>
<div id="message" role="status"></div>
<?php if ($cloud): ?>
<form id="search">
<input type="hidden" name="csrf_token" value="<?= $csrf ?>">
<div class="fields"><label>Search your files<input type="search" name="query" id="query" maxlength="375" placeholder="Describe what you’re looking for"></label>
<label>Match against<select name="mode" id="mode"><option value="all">Images and descriptions</option><option value="summary">Summaries, tags and transcripts</option><option value="keywords">Keywords only</option></select></label>
<label>Or search by image<input type="file" name="reference" id="reference" accept="image/jpeg,image/png"></label>
<button>Search</button></div>
<div class="hint"><small>Reference images go to Vertex AI for matching and stay out of your library. JPG or PNG up to 5 MB.</small>
<button type="reset">Clear search</button></div>
<div id="feedback" role="status"></div></form>
<?php endif; ?>
<div class="top"><h2 id="heading">Recent files</h2>
<select id="filter" aria-label="Filter by file type"><option value="">All file types</option><option value="image">Images</option><option value="application">PDFs</option><option value="text">Text</option><option value="audio">Audio</option><option value="video">Video</option></select></div>
<div id="files">Loading…</div></main>
<script>
const modal=document.querySelector('#uploadBox'),errBox=document.querySelector('#uploadError'),filter=document.querySelector('#filter');
document.querySelector('#add').onclick=()=>{errBox.textContent='';modal.showModal()};
document.querySelector('#close').onclick=()=>modal.close();
let rowsShown=[],lastView='';
filter.onchange=()=>render(rowsShown);
const files=document.querySelector('#files'),form=document.querySelector('#upload'),msg=document.querySelector('#message');
let version=0, searching=false;
async function refresh(){
 if(searching)return;
 const current=++version;
 try{
 const r=await fetch('?list');if(r.redirected){location.href='login.php';return}
 if(!r.ok)throw Error();const rows=await r.json();
 if(current===version){
 render(rows);
 if(!rows.some(r=>['PENDING','UPLOADING','PROCESSING','RETRYING'].includes(r.status)) && /^(Retry queued|Upload received)/.test(msg.textContent))msg.textContent='';
 }
 }catch{if(current===version){lastView='';files.textContent='Could not load files. Retrying…';setTimeout(refresh,5000)}}
}
function render(rows){
 rowsShown=rows;
 const view=JSON.stringify([rows,filter.value,searching]);
 if(lastView===view)return;
 lastView=view;
 rows=rows.filter(r=>!filter.value||r.mime_type.startsWith(filter.value+'/'));
 files.replaceChildren();if(!rows.length)files.textContent=filter.value?'No matches for this file type.':searching?'No matching files. Try another search.':'Your library is empty.';
 for(const item of rows){
 const line=document.createElement('div'),name=document.createElement(item.status==='COMPLETED'?'a':'strong'),badge=document.createElement('span'),note=document.createElement('div');
 line.className='tile';name.textContent=item.filename;
 const preview=document.createElement('div');preview.className='preview';preview.textContent=item.filename.split('.').pop().slice(0,5).toUpperCase();
 if(item.status==='COMPLETED' && ['image/jpeg','image/png'].includes(item.mime_type)){
  const img=new Image();img.alt='';img.loading='lazy';img.onerror=()=>{preview.replaceChildren('Preview unavailable',badge)};
  img.src='?file='+encodeURIComponent(item.id)+'&preview=1';preview.replaceChildren(img);
 }
 line.append(preview);
 if(item.status==='COMPLETED')name.href='?file='+encodeURIComponent(item.id);
 badge.className='badge ms-2 text-bg-'+({COMPLETED:'success',FAILED:'danger',PROCESSING:'primary'}[item.status]||'secondary');
 preview.append(badge);
 badge.textContent=item.status;note.textContent=item.error_message||item.summary||'Waiting for inspection';note.className='small mt-1';
 if(item.distance!=null){
 const score=document.createElement('span');score.className='float-end small text-secondary';
 score.textContent='Cosine similarity '+(1-Number(item.distance)).toFixed(3);line.append(score);
 }
 line.append(name,note);
 if(item.extracted_metadata){
 const meta=JSON.parse(item.extracted_metadata);
 const tags=document.createElement('div');tags.className='tags';
 for(const tag of (meta.tags||[]).slice(0,5)){const chip=document.createElement('span');chip.textContent=tag;tags.append(chip)}
 line.append(tags);
 for(const value of [meta.transcript]){
 if(value){const detail=document.createElement('div');detail.className='small text-secondary mt-2';detail.textContent=value;line.append(detail)}
 }}
 if(search && item.status==='COMPLETED'){
  const btn=document.createElement('button');btn.className='btn btn-sm btn-outline-primary mt-2';btn.textContent='Find similar';
  btn.onclick=()=>{if(!searching || !search.querySelector('button').disabled){
    search.reset();const body=new FormData(search);body.set('similar',item.id);runSearch(body,item.filename);
  }};
  line.append(btn);
 }
 if(search && item.status==='FAILED'){
  const btn=document.createElement('button');btn.className='btn btn-outline-primary btn-sm mt-2';btn.textContent='Retry analysis';
  btn.onclick=async()=>{
   btn.disabled=true;msg.textContent='Queueing retry…';
   try{
    const r=await fetch('library.php',{method:'POST',body:new URLSearchParams({retry:item.id,csrf_token:form.elements.csrf_token.value})});
    if(r.redirected){location.href='login.php';return}
    const result=await r.json();msg.textContent=r.ok?'Retry queued.':result.error;
    await refresh();
   }catch{msg.textContent='Could not confirm retry. Check the file status.'}
   finally{btn.disabled=false}
  };line.append(btn);
 }
 if(item.status==='COMPLETED'){
 const download=document.createElement('a');download.href=name.href;download.className='download';download.textContent='Download ↓';line.append(download);
 }
 files.append(line);
 }
}
const search=document.querySelector('#search'),feedback=document.querySelector('#feedback'),heading=document.querySelector('#heading');
let runSearch;
if(search){
 const image=search.elements.reference,query=search.elements.query,mode=search.elements.mode,submit=search.querySelector('button');
 image.onchange=()=>{mode.disabled=!!image.files.length;if(mode.disabled){query.value='';mode.value='all'}};
 query.oninput=()=>{image.value='';mode.disabled=false};
 search.onreset=()=>{filter.value="";version++;searching=false;mode.disabled=false;submit.disabled=false;feedback.textContent='';heading.textContent='Recent files';refresh()};
 search.onsubmit=async e=>{
  e.preventDefault();runSearch(new FormData(search));
 };
 runSearch=async function(body,source=''){
  msg.textContent='';filter.value='';
  const current=++version;searching=true;submit.disabled=true;feedback.textContent='Comparing completed files…';
  try{
   const r=await fetch('?search',{method:'POST',body});
   if(r.redirected){location.href='login.php';return}
   const data=await r.json();if(current!==version)return;
   if(!r.ok)throw Error(data.error);
   if(data.kind==='keywords'){
    heading.textContent='Keyword matches';render(data.rows);
    feedback.textContent=(data.fallback?'AI search unavailable. ':'')+'Showing keyword matches from saved filenames, summaries, tags and transcripts.';
    return;
   }
   heading.textContent=source?'Similar to '+source:'Closest matches';render(data);
   feedback.textContent=(source?'Saved vectors':body.get('reference')?.size?'Reference image':body.get('mode')==='summary'?'Summary search':'Images and descriptions')+' · Showing '+data.length+(data.length===1?' result':' results')+' ranked by similarity. Higher scores indicate closer matches.';
  }catch(err){if(current===version){feedback.textContent=err.message;heading.textContent='Recent files';searching=false;refresh()}}
  finally{submit.disabled=false}
 };
}
form.onsubmit=async e=>{
 e.preventDefault();const btn=form.querySelector('button');btn.disabled=true;errBox.textContent='Uploading…';
 try{const r=await fetch('library.php',{method:'POST',body:new FormData(form)});
 if(r.redirected){location.href='login.php';return}
 const data=await r.json();if(!r.ok){errBox.textContent=data.error;return}
 modal.close();msg.textContent='Upload received. Processing in the background.';filter.value='';
 if(r.ok){form.reset();if(search)search.reset();else await refresh()}
 }catch{errBox.textContent='Upload failed. Check the connection.'}finally{btn.disabled=false}
};
refresh();setInterval(()=>{if(!document.hidden && rowsShown.some(x=>!['FAILED','COMPLETED'].includes(x.status)))refresh()},3500);
window.addEventListener('focus',refresh);
</script></body></html>
