"""Interactive, no credential files or command-line passwords."""
import getpass, json, re, smtplib, ssl, subprocess, sys
sender=input('Dedicated Gmail sender address: ').strip()
if not re.fullmatch(r'[a-zA-Z0-9.]+@gmail\.com',sender):
    sys.exit('Enter a personal @gmail.com address.')
password=''.join(getpass.getpass('Gmail app password (hidden): ').split())
if not re.fullmatch('[A-Za-z]{16}',password):
    sys.exit('Use a 16-letter Google app password.')
try:
    with smtplib.SMTP('smtp.gmail.com',587,timeout=20) as smtp:
        smtp.ehlo()
        smtp.starttls(context=ssl.create_default_context())
        smtp.login(sender,password)
except (OSError,smtplib.SMTPException):
    sys.exit('Gmail SMTP sign-in failed. Check connectivity, sender and app password.')
print('Gmail sign-in passed.')
name='smartasset-web-mail'
if subprocess.run(['gcloud','secrets','describe',name],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL).returncode:
    subprocess.run(['gcloud','secrets','create',name,'--replication-policy=automatic'],check=True)
subprocess.run(['gcloud','secrets','versions','add',name,'--data-file=-'],
    input=json.dumps(dict(sender=sender,password=password)).encode(),check=True)
