import argparse
import json
import re
import time
import urllib.error
import urllib.request

parser=argparse.ArgumentParser()
parser.add_argument('--base',default='https://mhs.dr-kayes.com')
parser.add_argument('--internal',action='store_true')
parser.add_argument('--wait',action='store_true',help='Allow the proxy to finish its graceful reload, for at most 15 seconds.')
args=parser.parse_args()
headers={'Host':'mhs.dr-kayes.com'}
if args.internal: headers['X-Forwarded-Proto']='https'
class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self,*args,**kwargs):return None
opener=urllib.request.build_opener(NoRedirect())
def fetch(path):
    try:
        with opener.open(urllib.request.Request(args.base+path,headers=headers),timeout=20) as response:
            return response.status,response.headers,response.read().decode('utf-8',errors='replace')
    except urllib.error.HTTPError as error:
        return error.code,error.headers,error.read().decode('utf-8',errors='replace')

if args.wait:
    deadline=time.monotonic()+15
    while True:
        code,_,body=fetch('/wp-json/mhs/v1/health')
        try:ready=code==200 and json.loads(body).get('platform')=='WordPress'
        except (json.JSONDecodeError,AttributeError):ready=False
        if ready:break
        if time.monotonic()>=deadline:raise RuntimeError('Public WordPress route did not become ready.')
        time.sleep(0.5)
for path in ['/wp-json/mhs/v1/health','/health/']:
    code,_,body=fetch(path)
    assert code==200 and json.loads(body)['platform']=='WordPress',path
for path in ['/','/about/','/contact/','/pharmacy/','/wp-login.php','/activate/']:
    code,response_headers,body=fetch(path)
    assert code==200 and ('MHS' in body or 'Medimine' in body),path
    for asset in set(re.findall(r'(?:href|src)=[\"\'](?:https://mhs\.dr-kayes\.com)?(/wp-content/[^\"\']+)[\"\']',body)):
        assert fetch(asset.replace('&amp;','&'))[0]==200,asset
code,_,body=fetch('/wp-json/mhs/v1/records/patient')
assert code==401 and 'Sign in' in body,'Anonymous patient API must be denied'
code,_,_=fetch('/wp-json/mhs/v1/users')
assert code==401,'Anonymous staff directory must be denied'
for path in ['/portal/','/wp-admin/','/mhs-authenticator/']:
    code,response_headers,_=fetch(path)
    assert code in [301,302] and '/wp-login.php' in response_headers.get('Location',''),path
code,_,_=fetch('/wp-admin/admin-post.php?action=mhs_download&id=00000000-0000-0000-0000-000000000000')
assert code in [401,403],'Anonymous clinical download must be denied'
print('PASS WordPress HTTPS/routes/assets, native login, activation, private portal, patient API, staff directory and downloads.')
