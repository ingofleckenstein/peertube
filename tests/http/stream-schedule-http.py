# HTTP integration tests for an explicitly disposable, loopback-only
# HumHub + database + PeerTube API double. See tests/README.md.
import os,time,requests,subprocess
if os.getenv('HUMHUB_TEST_DISPOSABLE') != '1':
    raise SystemExit('Run only with HUMHUB_TEST_DISPOSABLE=1 on a disposable instance.')
from bs4 import BeautifulSoup
from urllib.parse import urljoin
url='http://127.0.0.1:33317/index.php'
s=requests.Session(); s.trust_env=False
def get(path,params=None): return s.get(path,params=params,timeout=45)
def post(path, data, **kw): return s.post(path,data=data,timeout=45,**kw)
def form(r,selector):
 b=BeautifulSoup(r.text,'html.parser')
 f=b.select_one(selector); assert f is not None, (r.status_code,r.url,b.title.text if b.title else '',r.text[:500])
 return f, {x['name']:x.get('value','') for x in f.select('input[type=hidden][name]')}
for i in range(25):
 try:
  r=get(url,{'r':'user/auth/login'});break
 except requests.RequestException:time.sleep(.4)
f,data=form(r,'#account-login-form');data['Login[username]']='admin'
r=post(urljoin(url,f['action']),data)
print('step2',r.status_code,r.url)
b=BeautifulSoup(r.text,'html.parser')
f=b.select_one('form:has(input[type=password])'); assert f is not None
data={x['name']:x.get('value','') for x in f.select('input[type=hidden][name]')}
data[f.select_one('input[type=password]')['name']]='test'
r=post(urljoin(url,f['action']),data)
print('authenticated',r.status_code,r.url)
db=['mariadb','--no-defaults','-h127.0.0.1','-P33316','-uhumhubtest','-pisolated-test-only','humhubtest','-N','-B','-e']
configured_remote=subprocess.check_output(db+["SELECT value FROM setting WHERE module_id='peertube' AND name='baseUrl'"]).decode().strip()
assert configured_remote=='http://127.0.0.1:33318', 'Refusing to upload: PeerTube double is not configured in the disposable database.'
guid=subprocess.check_output(db+["SELECT guid FROM user WHERE username='admin'"]).decode().strip()
r=get(url,{'r':'peertube/media/upload','cguid':guid})
print('upload',r.status_code,r.url)
b=BeautifulSoup(r.text,'html.parser'); print('title',b.title.text if b.title else '', 'forms',[x.get('id') for x in b.find_all('form')]); print('schedule',bool(b.select_one('input[name="UploadForm[scheduleEnabled]"][type="checkbox"]')))
assert r.status_code == 200 and b.select_one('input[name="UploadForm[scheduleEnabled]"][type="checkbox"]'), 'Upload checkbox not rendered'
from datetime import datetime,timezone,timedelta
from io import BytesIO
import wave,uuid,json
remote='http://127.0.0.1:33318'
def route(action,**params): return requests.Request('GET',url,params={'r':'peertube/media/'+action,'cguid':guid,**params}).prepare().url
def check(condition,msg):
 assert condition,msg
 print('PASS:',msg)
def row(token):
 sql="SELECT m.id,m.stream_scheduled_at,m.publish_to_stream,IFNULL(c.stream_channel,'NULL'),c.visibility,m.peertube_uuid,m.password_encrypted FROM peertube_media m JOIN content c ON c.object_id=m.id AND c.object_model LIKE '%Media' WHERE m.upload_token='"+token+"'"
 out=subprocess.check_output(db+[sql]).decode().strip()
 return out.split('\t') if out else []
def draft(plan):
 r=get(route('upload'))
 f,values=form(r,'#peertube-upload-form')
 token=values['UploadForm[uploadToken]']
 when=datetime.now(timezone.utc)+timedelta(days=2)
 values.update({'UploadForm[title]':'HTTP scheduling fixture '+token[:10],'UploadForm[description]':'Test','UploadForm[consentConfirmed]':'1','UploadForm[publishToStream]':'1','UploadForm[scheduleEnabled]':'1' if plan else '0','UploadForm[scheduleDate]':when.strftime('%Y-%m-%d'),'UploadForm[scheduleTime]':when.strftime('%H:%M'),'UploadForm[scheduleTimezone]':'UTC'})
 return f,values,token
audio=BytesIO()
with wave.open(audio,'wb') as w: w.setnchannels(1);w.setsampwidth(2);w.setframerate(8000);w.writeframes(b'\x00\x00'*800)
audio=audio.getvalue()
# Test scheduled and immediate classic fallback uploads.
for plan in [True,False]:
 f,values,token=draft(plan)
 r=post(urljoin(url,f['action']),values,files={'UploadForm[mediaFile]':('test.wav',audio,'audio/wav')})
 result=row(token);check(bool(result),'Fallback upload persisted, planned='+str(plan))
 check((result[1]!='NULL') == plan and result[2]==('0' if plan else '1') and result[3]==('NULL' if plan else 'default'),'Fallback stream membership correct')
 if plan: fallback=result;fallback_token=token
# Test direct init -> mock data transfer -> signed finalize, ignore altered client scheduling on finalization.
for plan in [True,False]:
 f,values,token=draft(plan)
 r=post(urljoin(url,f['data-direct-init-url']),dict(values,fileName='test.wav',fileType='audio/wav',fileSize=len(audio)))
 init=r.json();check(init.get('success'),'Direct init successful')
 assert init['uploadUrl'].startswith(remote+'/'), 'Refusing a non-local simulated upload URL'
 finished=s.put(init['uploadUrl'],data=audio,timeout=20).json()
 v=finished['video']
 changed=dict(values,uploadToken=token,completionProof=finished['_humhubProof'])
 changed.update({'video[id]':v['id'],'video[uuid]':v['uuid'],'UploadForm[scheduleEnabled]':'0' if plan else '1'})
 r=post(urljoin(url,f['data-direct-finalize-url']),changed)
 check(r.json().get('success'),'Direct finalize successful')
 result=row(token);check((result[1]!='NULL')==plan and result[2]==('0' if plan else '1') and result[3]==('NULL' if plan else 'default'),'Direct upload honors server-persisted plan, not modified finalize payload')
 if plan: direct=result;direct_token=token
# Scheduling operations must perform exactly zero PeerTube calls.
before=get(remote+'/state').json()
mediaid=fallback[0]
r=s.get(route('stream-plan',id=mediaid),allow_redirects=False,timeout=45)
check(r.status_code==405,'Scheduling endpoint does not accept GET')
r=s.post(route('stream-plan',id=mediaid),data={'streamAction':'now'},allow_redirects=False,timeout=45)
check(r.status_code==400,'Scheduling endpoint rejects POST without CSRF token')
check(row(fallback_token)==fallback,'Invalid HTTP requests do not change schedule')
mediaid=fallback[0]
r=get(route('edit',id=mediaid));f,vals=form(r,'#peertube-stream-plan-form')
check(bool(f.select_one('input[name="StreamPlanForm[scheduleDate]"]')),'Edit planning form rendered')
when=datetime.now(timezone.utc)+timedelta(days=3)
vals.update({'streamAction':'plan','StreamPlanForm[scheduleDate]':when.strftime('%Y-%m-%d'),'StreamPlanForm[scheduleTime]':'18:00','StreamPlanForm[scheduleTimezone]':'UTC'})
r=post(urljoin(url,f['action']),vals)
res=row(fallback_token);check(res[1]!=fallback[1] and res[3]=='NULL','HTTP reschedule updates saved date and stays out of stream')
r=get(route('edit',id=mediaid));f,vals=form(r,'#peertube-stream-plan-form')
r=post(urljoin(url,f['action']),dict(vals,streamAction='cancel'))
res=row(fallback_token);check(res[1]=='NULL' and res[3]=='NULL' and res[4:]==fallback[4:],'HTTP cancellation preserves access and remote identity')
r=get(route('edit',id=direct[0]));f,vals=form(r,'#peertube-stream-plan-form')
r=post(urljoin(url,f['action']),dict(vals,streamAction='now'))
res=row(direct_token);check(res[1]=='NULL' and res[3]=='default' and res[4:]==direct[4:],'HTTP immediate release preserves access and remote identity')
after=get(remote+'/state').json();check(before==after,'No PeerTube API call or remote metadata/privacy/password change during schedule operations')
check(all(x['privacy']==5 and x['videoPasswords'] for x in after['videos'].values()),'All uploaded mock PeerTube videos retain password-protected visibility')
