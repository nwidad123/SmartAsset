#!/usr/bin/env bash
# Run once as project administrator, only for a public repository you control.
set -euo pipefail
p=project-79406c61-3574-48e6-817
[[ $(gcloud config get-value project) == "$p" ]] || exit 1
read -rp 'Your public GitHub repository (owner/repo): ' repo
[[ "$repo" =~ ^[a-zA-Z0-9-]+/[a-zA-Z0-9_.-]+$ ]] || exit 1
info=$(curl -fsS "https://api.github.com/repos/$repo")
read -r rid oid full <<<"$(python3 -c 'import sys,json; r=json.load(sys.stdin); print(r["id"],r["owner"]["id"],r["full_name"])' <<<"$info")"
[[ "$rid" =~ ^[0-9]+$ && "$oid" =~ ^[0-9]+$ && "$full" == "$repo" ]] || { echo 'Use the exact repository name, including capitalization.';exit 1; }
echo "Pushes to $full main will be allowed to deploy both services after you set the GitHub variable."
read -rp 'Type the exact owner/repo again to confirm: ' confirm
[[ "$confirm" == "$full" ]] || exit 1
number=$(gcloud projects describe "$p" --format='value(projectNumber)')
pool="smartasset-$rid"
sa="smartasset-deploy@$p.iam.gserviceaccount.com"
gcloud services enable sts.googleapis.com iamcredentials.googleapis.com
gcloud iam service-accounts describe "$sa" >/dev/null 2>&1 || gcloud iam service-accounts create smartasset-deploy
gcloud iam workload-identity-pools describe "$pool" --location=global >/dev/null 2>&1 || gcloud iam workload-identity-pools create "$pool" --location=global
providers=(gcloud iam workload-identity-pools providers)
args=(github --location=global --workload-identity-pool="$pool")
op=create-oidc
if "${providers[@]}" describe "${args[@]}" >/dev/null 2>&1; then op=update-oidc; fi
"${providers[@]}" "$op" "${args[@]}" --issuer-uri=https://token.actions.githubusercontent.com \
 --attribute-mapping='google.subject=assertion.sub,attribute.repository_id=assertion.repository_id' \
 --attribute-condition="assertion.repository_id=='$rid' && assertion.repository_owner_id=='$oid' && assertion.ref=='refs/heads/main' && assertion.event_name=='push' && assertion.workflow_ref=='$full/.github/workflows/checks.yml@refs/heads/main'"
root="projects/$number/locations/global/workloadIdentityPools/$pool"
gcloud iam service-accounts add-iam-policy-binding "$sa" --role=roles/iam.workloadIdentityUser \
 --member="principalSet://iam.googleapis.com/$root/attribute.repository_id/$rid" --format=none
member="serviceAccount:$sa"
gcloud artifacts repositories add-iam-policy-binding smart-asset-repo --location=us-central1 --member="$member" --role=roles/artifactregistry.writer --format=none
for svc in app-processor ai-worker;do
 gcloud run services add-iam-policy-binding "$svc" --region=us-central1 --role=roles/run.developer --member="$member" --format=none
done
for account in smartasset-web smartasset-worker;do
 gcloud iam service-accounts add-iam-policy-binding "$account@$p.iam.gserviceaccount.com" --role=roles/iam.serviceAccountUser --member="$member" --format=none
done
echo "SMARTASSET_PROVIDER=$root/providers/github"
