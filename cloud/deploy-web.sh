#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
P=$(gcloud config get-value project)
[[ "$P" == project-79406c61-3574-48e6-817 ]] || { echo 'Select the Smart Asset project first.'; exit 1; }
R=us-central1
WEB=smartasset-web@$P.iam.gserviceaccount.com
DB="$P:$R:smart-asset-db"
REG="$R-docker.pkg.dev"
IMG="$REG/$P/smart-asset-repo/app-processor:$(date -u +%Y%m%d%H%M%S)"
if [[ ${1:-} == --setup-mail ]]; then
  python3 cloud/mail-setup.py
  gcloud secrets add-iam-policy-binding smartasset-web-mail --member="serviceAccount:$WEB" --role=roles/secretmanager.secretAccessor --quiet --format=none
fi
gcloud secrets versions describe latest --secret=smartasset-web-mail --format=none || { echo 'Run bash cloud/deploy-web.sh --setup-mail first.'; exit 1; }
gcloud auth configure-docker "$REG" --quiet >/dev/null 2>&1 || { echo 'Docker authentication setup failed'; exit 1; }
docker build -t "$IMG" .
docker push "$IMG"
NUMBER=$(gcloud projects describe "$P" --format='value(projectNumber)')
URL="https://app-processor-$NUMBER.$R.run.app"
gcloud run deploy app-processor --image="$IMG" --region="$R" --service-account="$WEB"  --allow-unauthenticated --port=8080 --max-instances=2 --concurrency=5 --memory=1Gi --cpu=1 --timeout=120  --set-cloudsql-instances="$DB"  --set-secrets=DB_PASSWORD=smartasset-web-db-password:latest,MAIL_CONFIG=smartasset-web-mail:latest  --set-env-vars="ENV_MODE=CLOUD,GOOGLE_CLOUD_PROJECT=$P,ASSET_BUCKET=$P-smart-assets,DB_HOST=/cloudsql/$DB,DB_NAME=smart_assets,DB_USER=asset_web,APP_URL=$URL" --quiet
URL=$(gcloud run services describe app-processor --region="$R" --format='value(status.url)')
gcloud run services update app-processor --region="$R" --update-env-vars="APP_URL=$URL" --quiet
echo "Web app $URL"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
for i in 1 2; do
  curl --retry 4 --retry-all-errors -fsS -b "$tmp/cookies" -c "$tmp/cookies" "$URL/login.php" -o "$tmp/$i"
done
python3 - "$tmp" <<'PY'
import re,sys,pathlib
def token(i):
    page=(pathlib.Path(sys.argv[1])/i).read_text()
    m=re.search(r'name="csrf_token"\s+value="\s*([a-f0-9]{64})',page)
    if not m: sys.exit('Login form check failed')
    return m[1]
if token('1')!=token('2'): sys.exit('Session check failed')
print('PASS: login and shared session')
PY
[[ $(curl -sS -o /dev/null -w '%{http_code}' "$URL/library.php") == 302 ]] || { echo 'Check anonymous library access'; exit 1; }
echo "PASS: anonymous library redirect. Open $URL/register.php"
