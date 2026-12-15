"""Generate a test graphic and verify a real notification, inference and vector write."""
import subprocess, secrets, time, struct, zlib, tempfile, pathlib, sys
from google.cloud.sql.connector import Connector
P='project-79406c61-3574-48e6-817'
def run(*args):
    return subprocess.check_output(['gcloud',*args,'--project='+P],text=True).strip()
def chunk(tag,data):
    return struct.pack('>I',len(data))+tag+data+struct.pack('>I',zlib.crc32(tag+data))
def graphic():
    data=b''.join(b'\0'+b''.join(b'\xff\x22\x22' if (x-128)**2+(y-128)**2<80**2 else b'\xff\xff\xff' for x in range(256)) for y in range(256))
    return b'\x89PNG\r\n\x1a\n'+chunk(b'IHDR',struct.pack('>IIBBBBB',256,256,8,2,0,0,0))+chunk(b'IDAT',zlib.compress(data))+chunk(b'IEND',b'')
with Connector(refresh_strategy='LAZY') as connector:
    conn=connector.connect(P+':us-central1:smart-asset-db','pg8000',user='asset_web',
        password=run('secrets','versions','access','latest','--secret=smartasset-web-db-password'),db='smart_assets')
    conn.autocommit=True
    cur=conn.cursor()
    key=secrets.token_hex(16)
    uri=f'gs://{P}-smart-assets/checks/{key}.png'
    cur.execute("INSERT INTO users(firstname,lastname,email,password) VALUES ('Worker','Check',%s,'!') ON CONFLICT DO NOTHING",('worker-check@example.invalid',))
    cur.execute("""INSERT INTO assets(owner_id,filename,mime_type,storage_uri,status)
         SELECT userid,'red-circle.png','image/png',%s,'PENDING' FROM users
         WHERE email='worker-check@example.invalid' AND password='!' RETURNING id""",(uri,))
    asset=cur.fetchone()[0]
    with tempfile.TemporaryDirectory() as tmp:
        path=pathlib.Path(tmp)/'red-circle.png'
        path.write_bytes(graphic())
        run('storage','cp',str(path),uri)
    print('Uploaded red-circle.png. Asset',asset,flush=True)
    previous=None
    for _ in range(75):
        cur.execute("""SELECT status,attempts,summary,vector_dims(text_embedding),vector_dims(multimodal_embedding)
            FROM assets WHERE id=%s""",(asset,))
        state,attempts,summary,first,second=cur.fetchone()
        if previous!=(state,attempts): print(state,'attempts',attempts,flush=True)
        previous=(state,attempts)
        if state=='COMPLETED':
            print('Summary:',summary,'\nVector dimensions:',first,second)
            if (first,second)!=(768,1408) or not summary: sys.exit('Unexpected AI output')
            print('PASS: Storage -> Pub/Sub -> Cloud Run -> Vertex AI -> Cloud SQL')
            break
        if state=='FAILED': sys.exit('Worker failed. Check the service logs.')
        time.sleep(4)
    else: sys.exit('No completion after 5 minutes. Check delivery and worker logs before retrying.')
    conn.close()
