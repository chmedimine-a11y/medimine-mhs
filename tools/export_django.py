"""Run in the source application. Redirect only to a protected server-local file."""
import os
import json
os.environ.setdefault('DJANGO_SETTINGS_MODULE','config.settings')
import django
django.setup()
from django.core.serializers.json import DjangoJSONEncoder
from mhs.models import User, Patient, Encounter, Prescription, Branch, DrugReference, InvestigationReference, RoleAssignment, AccountActivation, SitePolicy
from django_otp.plugins.otp_totp.models import TOTPDevice
from django.apps import apps
from mhs.models import LegalEntity, Capability

if Patient.objects.exists() or Encounter.objects.exists() or Prescription.objects.exists():
    raise SystemExit('Clinical data now exists. Use a full reviewed record migration; source was not changed.')
allowed={'User','LegalEntity','Branch','RoleAssignment','Capability','SitePolicy','DrugReference','InvestigationReference','AuditEvent','AccountActivation','CommandReceipt'}
for model in apps.get_app_config('mhs').get_models():
    if model.__name__ not in allowed and model.objects.exists():
        raise SystemExit('New '+model.__name__+' records require an expanded migration; source was not changed.')
if User.objects.count()!=1 or RoleAssignment.objects.exclude(role='owner').exists():
    raise SystemExit('Staff scope changed during staging. Review and migrate the additional identities before cutover.')
payload={'format':'mhs-wordpress-migration-1','users':list(User.objects.values('id','username','email','display_name','password','is_active')),
         'devices':list(TOTPDevice.objects.values('user_id','key','confirmed','last_t')),
         'activations':list(AccountActivation.objects.filter(consumed_at__isnull=True).values('user_id','token_hash','expires_at')),
         'entities':list(LegalEntity.objects.values()),'capabilities':list(Capability.objects.values()),
         'branches':list(Branch.objects.values()),'assignments':list(RoleAssignment.objects.values()),
         'drugs':list(DrugReference.objects.values()),'investigations':list(InvestigationReference.objects.values()),
         'policy':SitePolicy.objects.values().get(pk=1)}
print(json.dumps(payload,cls=DjangoJSONEncoder,ensure_ascii=False,separators=(',',':')))
