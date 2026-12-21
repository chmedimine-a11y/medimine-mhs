import base64
import os
from pathlib import Path
import secrets

target=Path('/docker/mhs-wordpress/.backup.env')
if target.exists():
    print('Existing separate backup key retained.')
else:
    descriptor=os.open(target,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
    with os.fdopen(descriptor,'w') as output:
        output.write('MHS_WP_BACKUP_KEY='+base64.b64encode(secrets.token_bytes(32)).decode()+'\n')
    print('Separate private WordPress recovery key generated. Off-server recovery is not configured.')
