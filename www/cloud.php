<?php
// Shared sessions across Cloud Run instances. Never store the raw cookie ID.
final class DbSession implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface {
    function __construct(private PDO $db) {}
    function open(string $path,string $name):bool {return true;}
    function close():bool { $this->db->query('SELECT pg_advisory_unlock_all()');return true; }
    private function run(string $sql,array $args):PDOStatement {
        $q=$this->db->prepare($sql);
        $q->execute($args);
        return $q;
    }
    function validateId(string $id):bool {
        $key=hash('sha256',$id);
        $this->run('SELECT pg_advisory_lock(hashtextextended(?,42))',[$key]);
        return (bool)$this->run('SELECT 1 FROM web_sessions WHERE id_hash=? AND expires_at>now()',[$key])->fetchColumn();
    }
    function read(string $id):string|false {
        $value=$this->run('SELECT payload FROM web_sessions WHERE id_hash=? AND expires_at>now()',[hash('sha256',$id)])->fetchColumn();
        return $value===false?'':base64_decode($value,true);
    }
    function write(string $id,string $data):bool {
        $this->run("INSERT INTO web_sessions VALUES (?,?,now()+interval '1 hour')
            ON CONFLICT(id_hash) DO UPDATE SET payload=excluded.payload, expires_at=excluded.expires_at",
            [hash('sha256',$id),base64_encode($data)]);
        return true;
    }
    function updateTimestamp(string $id,string $data):bool {return $this->write($id,$data);}
    function destroy(string $id):bool {
        $this->run('DELETE FROM web_sessions WHERE id_hash=?',[hash('sha256',$id)]);
        return true;
    }
    function gc(int $max_lifetime):int|false {return $this->db->exec('DELETE FROM web_sessions WHERE expires_at<=now()');}
}
function cloudRequest(string $url,string $headers,?string $body=null):string {
    $options=['method'=>$body===null?'GET':'POST','header'=>$headers,
              'timeout'=>45,'follow_location'=>0,'ignore_errors'=>true];
    if ($body!==null) $options['content']=$body;
    $result=@file_get_contents($url,false,stream_context_create(['http'=>$options]));
    $status=explode(' ',$http_response_header[0]??'')[1]??'0';
    if ($result===false || !str_starts_with($status,'2')) {
        error_log('Cloud request failed, HTTP '.$status);
        throw new RuntimeException('Cloud request failed');
    }
    return $result;
}
function storageObject(string $uri,?string $file=null,string $mime='',bool $marker=false):string {
    $bucket=getenv('ASSET_BUCKET');
    $prefix='gs://'.$bucket.'/';
    if (!$bucket || !str_starts_with($uri,$prefix)) throw new RuntimeException('Bad bucket');
    $name=rawurlencode(substr($uri,strlen($prefix)));
    $token=json_decode(cloudRequest('http://metadata.google.internal/computeMetadata/v1/instance/service-accounts/default/token',
        'Metadata-Flavor: Google'),true)['access_token']??'';
    if (!$token) throw new RuntimeException('Missing identity');
    $header='Authorization: Bearer '.$token;
    $path="/storage/v1/b/$bucket/o";
    if (!$marker && $file===null) return cloudRequest("https://storage.googleapis.com$path/$name?alt=media",$header);
    $data=$marker?'retry':file_get_contents($file);
    if ($data===false) throw new RuntimeException('Unreadable file');
    return cloudRequest("https://storage.googleapis.com/upload$path?uploadType=media&ifGenerationMatch=0&name=$name",
        $header."\r\nContent-Type: ".$mime,$data);
}
