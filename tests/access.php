<?php
if (PHP_SAPI !== 'cli' || getenv('ENV_MODE') !== 'LOCAL') exit(1);
$web = is_file('/var/www/html/db.php') ? '/var/www/html' : __DIR__.'/../www';
require $web.'/db.php';
require $web.'/GoogleAuthenticator.php';
$base = $argv[1] ?? 'http://127.0.0.1:8080';
if (!in_array($base, ['http://127.0.0.1:8080','http://127.0.0.1:8090'], true)) exit(1);
function expect($condition,$label) {
    if (!$condition) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}
function page(&$cookie,$path,$form=null) {
    global $base;
    $opts = ['ignore_errors'=>true,'follow_location'=>0,'timeout'=>15,
        'header'=>"Cookie: $cookie\r\nContent-Type: application/x-www-form-urlencoded\r\n"];
    if ($form !== null) {
        $opts['method']='POST';
        $opts['content']=http_build_query($form);
    }
    $html=file_get_contents("$base/$path",false,stream_context_create(['http'=>$opts]));
    foreach ($http_response_header as $h) {
        if (preg_match('/^Set-Cookie: (smartasset=[^;]+)/i',$h,$m)) $cookie=$m[1];
    }
    if ($html===false || preg_match('/Warning:|Fatal error:/',strip_tags($html))) throw new RuntimeException("Request failed: $path");
    return [(int)explode(' ',$http_response_header[0])[1],$html];
}
function csrf(&$cookie,$path) {
    [, $html]=page($cookie,$path);
    if (!preg_match('/name="csrf_token"\s+value="([a-f0-9]+)"/',$html,$m)) throw new RuntimeException("Missing CSRF on $path");
    return $m[1];
}
$tag=bin2hex(random_bytes(10));
$pass=bin2hex(random_bytes(12));
$ga=new PHPGangsta_GoogleAuthenticator();
$emails=[]; $cookies=[]; $ids=[];
try {
    foreach (['member','admin','pending','reject'] as $name) {
        $cookie='';
        $emails[]=$email="$name-$tag@example.invalid";
        $path=in_array($name,['pending','reject'])?'adminRegister.php':'register.php';
        $token=csrf($cookie,$path);
        page($cookie,$path,['csrf_token'=>$token,'firstname'=>'Test','lastname'=>$name,
            'email'=>$email,'password'=>$pass,'role'=>'admin','Role'=>'admin']);
        $q=$pdo->prepare('SELECT * FROM users WHERE email=?');
        $q->execute([$email]); $row=$q->fetch();
        expect($row && $row['role']==='user' && $row['adminrequeststatus']===($path==='register.php'?'none':'pending'),"$name registration ignores supplied role");
        $ids[$name]=$row['userid'];
        page($cookie,'verify_email.php',['token'=>$row['emailverificationtoken']]);
        $secret=$ga->createSecret(32);
        $pdo->prepare('UPDATE users SET totpsecret=? WHERE userid=?')->execute([$secret,$ids[$name]]);
        if ($name==='admin') $pdo->prepare("UPDATE users SET role='admin',adminrequeststatus='approved' WHERE userid=?")->execute([$ids[$name]]);
        $token=csrf($cookie,'login.php');
        page($cookie,'login.php',['email'=>strtoupper($email),'password'=>$pass,'csrf_token'=>$token]);
        page($cookie,'verify_2fa.php',['pin'=>$ga->getCode($secret)]);
        expect(page($cookie,'dashboard.php')[0]===200,"$name verified sign-in");
        $cookies[$name]=$cookie;
    }
    foreach (['member','pending'] as $name) {
        [$code,$html]=page($cookies[$name],'admin.php');
        expect($code===403 && str_contains($html,'bootstrap.min.css'),"$name receives styled 403");
    }
    expect(page($cookies['member'],'admin.php',['action'=>'approve','user_id'=>$ids['pending']])[0]===403,'Non-admin action denied');
    foreach (['approve','revoke','reject'] as $action) {
        $target=$action==='reject'?'reject':'pending';
        $token=csrf($cookies['admin'],'admin.php');
        [$status]=page($cookies['admin'],'admin.php',['csrf_token'=>$token,'action'=>$action,'user_id'=>$ids[$target]]);
        $check=$pdo->prepare('SELECT adminrequeststatus FROM users WHERE userid=?');
        $check->execute([$ids[$target]]);
        expect($status===303 && $check->fetchColumn()===['approve'=>'approved','revoke'=>'revoked','reject'=>'rejected'][$action]
            && page($cookies[$target],'admin.php')[0]===($action==='approve'?200:403),"$action changes access on next request");
    }
    $cookie='';
    for ($i=0;$i<2;$i++) {
        $token=csrf($cookie,'reset.php');
        page($cookie,'reset.php',['action'=>'request','email'=>$emails[0],'csrf_token'=>$token]);
        $q=$pdo->prepare('SELECT tokenhash FROM password_reset_tokens WHERE userid=? AND expiresat>now()');
        $q->execute([$ids['member']]); $hash=$q->fetchColumn();
        expect($hash && $hash!==($old??null),'Reset request stores a fresh token hash');
        $old=$hash;
    }
    $raw=bin2hex(random_bytes(32));
    $pdo->prepare('UPDATE password_reset_tokens SET tokenhash=? WHERE userid=?')->execute([hash('sha256',$raw),$ids['member']]);
    $token=csrf($cookie,'reset.php');
    $new=bin2hex(random_bytes(12));
    [, $html]=page($cookie,'reset.php',['action'=>'change','csrf_token'=>$token,'token'=>$raw,'new_password'=>$new,'confirm_password'=>$new]);
    $q=$pdo->prepare('SELECT password FROM users WHERE userid=?');
    $q->execute([$ids['member']]);
    expect(password_verify($new,$q->fetchColumn()) && str_contains($html,'password has been updated'),'Password changed');
    expect(str_contains(page($cookie,"reset.php?token=$raw")[1],'This reset link is invalid'),'Used reset link rejected');

    $member=$cookies['member'];
    $csrf=csrf($member,'library.php');
    function sendFile($cookie,$csrf,$filename) {
        global $base;
        $sep=bin2hex(random_bytes(16));
        $body="--$sep\r\nContent-Disposition: form-data; name=\"csrf_token\"\r\n\r\n$csrf\r\n".
            "--$sep\r\nContent-Disposition: form-data; name=\"asset\"; filename=\"$filename\"\r\nContent-Type: text/plain\r\n\r\nSmart Asset test\r\n--$sep--\r\n";
        $ctx=stream_context_create(['http'=>['method'=>'POST','ignore_errors'=>true,'follow_location'=>0,
            'header'=>"Cookie: $cookie\r\nContent-Type: multipart/form-data; boundary=$sep\r\n",'content'=>$body]]);
        $result=file_get_contents("$base/library.php",false,$ctx);
        return [(int)explode(' ',$http_response_header[0])[1],json_decode($result,true)];
    }
    expect(page($cookie,'library.php')[0]===302,'Anonymous library request redirected');
    expect(sendFile($member,$csrf,'wrong.zip')[0]===415,'Unsupported extension refused');
    [$code,$job]=sendFile($member,$csrf,'sample.txt');
    expect($code===202 && $job['status']==='PENDING','Upload accepted asynchronously');
    $id=$job['id'];
    expect(!str_contains(page($cookies['pending'],'library.php?list')[1],$id),'Other account cannot list upload');
    for ($i=0;$i<30;$i++) {
        $rows=json_decode(page($member,'library.php?list')[1],true);
        if (($rows[0]['status']??'')==='COMPLETED') break;
        usleep(500000);
    }
    expect(($rows[0]['id']??'')===$id && str_contains($rows[0]['summary']??'','3 words'),'Background worker inspected uploaded text');
    expect(page($cookies['pending'],"library.php?file=$id")[0]===404,'Other account cannot download file');
    expect(page($member,"library.php?file=$id")[1]==='Smart Asset test','Owner download matches original');
} finally {
    if (isset($ids['member'])) {
        $del=$pdo->prepare('DELETE FROM assets WHERE owner_id=? RETURNING storage_uri');
        $del->execute([$ids['member']]);
        foreach ($del->fetchAll(PDO::FETCH_COLUMN) as $path) if (is_file($path)) unlink($path);
    }
    foreach ($emails as $email) $pdo->prepare('DELETE FROM users WHERE email=?')->execute([$email]);
}
