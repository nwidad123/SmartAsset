#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
P=$(gcloud config get-value project)
[[ "$P" == project-79406c61-3574-48e6-817 ]] || { echo 'Select the Smart Asset project first.'; exit 1; }
R=us-central1
W=smartasset-worker@$P.iam.gserviceaccount.com
S=smartasset-push@$P.iam.gserviceaccount.com
DB="$P:$R:smart-asset-db"
IMG="$R-docker.pkg.dev/$P/smart-asset-repo/ai-worker:$(date -u +%Y%m%d%H%M%S)"
gcloud auth configure-docker "$R-docker.pkg.dev" --quiet
docker build -t "$IMG" worker
docker push "$IMG"
gcloud run deploy ai-worker --image="$IMG" --region="$R" --service-account="$W" \
 --no-allow-unauthenticated --max-instances=2 --concurrency=2 --memory=1Gi --cpu=1 --timeout=270 \
 --set-cloudsql-instances="$DB" --set-secrets=DB_PASSWORD=smartasset-worker-db-password:latest \
 --set-env-vars="GOOGLE_CLOUD_PROJECT=$P,ASSET_BUCKET=$P-smart-assets,DB_HOST=/cloudsql/$DB" --quiet
URL=$(gcloud run services describe ai-worker --region="$R" --format='value(status.url)')
gcloud run services add-iam-policy-binding ai-worker --region="$R" --member="serviceAccount:$S" --role=roles/run.invoker --quiet
if gcloud pubsub subscriptions describe asset-worker-sub >/dev/null 2>&1; then
  gcloud pubsub subscriptions modify-push-config asset-worker-sub --push-endpoint="$URL/" --push-auth-service-account="$S" --push-auth-token-audience="$URL"
else
  gcloud pubsub subscriptions create asset-worker-sub --topic=asset-upload-topic --push-endpoint="$URL/" \
    --push-auth-service-account="$S" --push-auth-token-audience="$URL" --ack-deadline=300 --min-retry-delay=15s --max-retry-delay=120s
fi
echo 'Worker deployed. Checking the live event path.'
python3 verify-worker.py
