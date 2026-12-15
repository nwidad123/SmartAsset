#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
P=$(gcloud config get-value project)
[[ "$P" == project-79406c61-3574-48e6-817 ]] || exit 1
R=us-central1
IMG="$R-docker.pkg.dev/$P/smart-asset-repo/ai-worker:recovery-$(date -u +%Y%m%d%H%M%S)"
gcloud auth configure-docker "$R-docker.pkg.dev" --quiet >/dev/null 2>&1
docker build -t "$IMG" worker
docker run --rm "$IMG" python -c 'import ai_errors'
docker push "$IMG"
gcloud run services update ai-worker --region="$R" --image="$IMG" --quiet
bash deploy-web.sh
