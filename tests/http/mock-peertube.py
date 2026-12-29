# Local-only PeerTube API double for the disposable HumHub HTTP tests.
import os,json,hmac,hashlib,uuid
if os.getenv('HUMHUB_TEST_DISPOSABLE') != '1':
    raise SystemExit('Run only with HUMHUB_TEST_DISPOSABLE=1 on a disposable instance.')
from http.server import BaseHTTPRequestHandler,ThreadingHTTPServer
from urllib.parse import urlparse,parse_qs
from email.parser import BytesParser
from email.policy import default
STATE={'videos':{},'uploads':{},'calls':[]}
secret=b'isolated-test-direct-upload-secret-0123456789'
class Server(BaseHTTPRequestHandler):
 def log_message(self, fmt, *args):
  pass # Do not log upload tickets or request parameters.
 def data(self):
  raw=self.rfile.read(int(self.headers.get('Content-Length',0)))
  ct=self.headers.get('Content-Type','')
  if 'application/json' in ct:return json.loads(raw or b'{}')
  if 'multipart/form-data' in ct:
   msg=BytesParser(policy=default).parsebytes(b'Content-Type: '+ct.encode()+b'\r\n\r\n'+raw)
   return {p.get_param('name',header='content-disposition'):p.get_payload(decode=True).decode('utf-8','replace') for p in msg.iter_parts() if not p.get_filename()}
  if 'application/x-www-form-urlencoded' in ct:return {k:v[0] for k,v in parse_qs(raw.decode()).items()}
  return {}
 def out(self,v=None,status=200,headers=None):
  raw=json.dumps(v if v is not None else {}).encode()
  self.send_response(status);self.send_header('Content-Type','application/json');self.send_header('Content-Length',str(len(raw)))
  for k,val in (headers or {}).items():self.send_header(k,val)
  self.end_headers();self.wfile.write(raw)
 def make_video(self,d):
  uid=str(uuid.uuid4()); vid=len(STATE['videos'])+1
  assert str(d['privacy'])=='5' and (d.get('videoPasswords') or d.get('videoPasswords[0]'))
  STATE['videos'][uid]={'id':vid,'uuid':uid,'name':d['name'],'description':d.get('description',''),'privacy':5,'videoPasswords':d.get('videoPasswords') or [d['videoPasswords[0]']]}
  return STATE['videos'][uid]
 def do_GET(self):
  path=urlparse(self.path).path
  if path=='/state': return self.out(STATE)
  STATE['calls'].append(['GET',path])
  if path=='/api/v1/oauth-clients/local':return self.out({'client_id':'fake','client_secret':'fake'})
  if path.startswith('/api/v1/videos/'):return self.out(STATE['videos'].get(path.split('/')[-1],{}))
  if path.startswith('/api/v1/video-playlists/'):return self.out({'data':[]})
  return self.out({},404)
 def do_POST(self):
  path=urlparse(self.path).path;d=self.data();STATE['calls'].append(['POST',path])
  if path=='/api/v1/users/token':return self.out({'access_token':'fake','expires_in':3600})
  if path=='/api/v1/videos/upload':return self.out({'video':self.make_video(d)})
  if path=='/api/v1/videos/upload-resumable':
   u=str(uuid.uuid4());STATE['uploads'][u]=d;return self.out({},201,{'Location':'/api/v1/videos/upload-resumable?upload_id='+u})
  if path=='/api/v1/video-playlists':return self.out({'videoPlaylist':{'id':1,'uuid':'mock-playlist'}})
  if path.startswith('/api/v1/video-playlists/'):return self.out({})
  return self.out({},404)
 def do_PUT(self):
  path=urlparse(self.path).path;d=self.data();STATE['calls'].append(['PUT',path])
  if path=='/plugins/humhub-permalinks/router/direct-upload':
   u=list(STATE['uploads'])[-1];v=self.make_video(STATE['uploads'][u])
   proof=hmac.new(secret,(u+'\0'+v['uuid']+'\0'+str(v['id'])).encode(),hashlib.sha256).hexdigest()
   return self.out({'video':v,'_humhubProof':proof})
  if path.endswith('/embed-privacy'):return self.out({})
  if path.startswith('/api/v1/videos/'):
   v=STATE['videos'][path.split('/')[-1]]
   assert str(d['privacy'])=='5'
   for k in ['name','description']:
    if k in d:v[k]=d[k] or ''
   v['videoPasswords']=d.get('videoPasswords') or [d['videoPasswords[0]']]
   return self.out({})
  return self.out({},404)
 def do_DELETE(self):
  self.data();path=urlparse(self.path).path;STATE['calls'].append(['DELETE',path]); STATE['videos'].pop(path.split('/')[-1],None);return self.out({})
ThreadingHTTPServer(('127.0.0.1',33318),Server).serve_forever()
