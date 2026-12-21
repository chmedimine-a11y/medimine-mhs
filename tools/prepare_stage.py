import base64
import os
from pathlib import Path
import secrets

root=Path(__file__).resolve().parents[1]
target=root/'.env'
if target.exists(): raise SystemExit('Environment already exists; refusing to replace secrets.')
values={'MHS_WP_DATA_KEY':base64.b64encode(secrets.token_bytes(32)).decode(),
        'MHS_WP_DB_PASSWORD':secrets.token_urlsafe(32),'MHS_WP_DB_ROOT_PASSWORD':secrets.token_urlsafe(32),
        'MHS_SCANNER_HOST':'mhsapp-clamav-1','MHS_PRIVATE_ROOT':'/var/mhs-private'}
for name in ['AUTH_KEY','SECURE_AUTH_KEY','LOGGED_IN_KEY','NONCE_KEY','AUTH_SALT','SECURE_AUTH_SALT','LOGGED_IN_SALT','NONCE_SALT']:
    values['WORDPRESS_'+name]=secrets.token_urlsafe(64)
descriptor=os.open(target,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
with os.fdopen(descriptor,'w') as stream:
    stream.write(''.join(f'{key}={value}\n' for key,value in values.items()))
print('Private WordPress staging environment created.')
