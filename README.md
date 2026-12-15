# Smart Asset • Local account foundation

This checkpoint ports the Lab 4 account system to PostgreSQL 17 and adds the assets schema with pgvector. It is for local testing only. Cloud media processing, search, shared cloud sessions and deployment are still pending.

Start Docker Desktop in Linux container mode. From this folder in PowerShell run

    powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\Start-Local.ps1

On first run the script creates a private .env with random local passwords. Keep it with this installation. A fresh volume initializes the database once. Later schema changes need migrations. No Lab 4 data is imported.

Visit http://localhost:8090 and use http://localhost:8025 for the local test inbox. Mailpit catches mail without sending it externally. Use test accounts only. The tests create temporary accounts, exercise the registration, login, admin and reset routes, and remove their records. Test email may remain in the local inbox. The access tests seed authenticator secrets for test users and supply a known reset token hash to test consumption. Manually check QR enrollment and actual mail links separately.

Run docker compose stop to stop the stack without deleting data. Keep .env, QR codes, reset links and database contents out of Git and screenshots.

## Local upload checkpoint

Open My library after signing in. A separate PHP worker claims queued uploads in PostgreSQL, inspects files on a shared volume and updates the dashboard. This checkpoint has no Gemini calls or semantic search. The two new services share a local volume, with read-only worker access. Keep both pgdata and shared-uploads when restarting. The access suite includes seven media checks and requires the worker to be running.

To make the first local admin, register a separate account through adminRegister.php, verify its email through Mailpit, enroll its own authenticator, and finish signing in. From the root run

    powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\First-Admin.ps1

Enter the applicant email. Expect UPDATE 1 and refresh the dashboard. Only the first verified pending applicant selected by the operator can be promoted this way. Use the admin UI for subsequent approvals.

## Cloud web checkpoint

For the existing Smart Asset project after database setup and worker verification, run bash cloud/retries.sh to inspect recent worker errors, then bash cloud/deploy-web.sh --setup-mail in Cloud Shell. Use a dedicated Gmail sender with two-step verification and a new app password. The SMTP login is tested before storing a secret version. Repeat deployments can omit --setup-mail. The script builds from the root, pushes the image, makes the web service publicly reachable, sets its email link origin and checks session continuity and anonymous redirects. The worker stays private. Cloud services and model requests can consume billable resources.

Register using a real inbox, verify, enroll a new authenticator, then upload a non-sensitive image from My library. Look for COMPLETED, a Gemini summary and a working download. Local Mailpit and accounts remain separate. The sender address is visible to recipients. Revoke the app password when retiring the deployment. Automated deployment is still pending.

## Search on Cloud Run

Run bash cloud/deploy-web.sh once the email secret exists. No database migration or worker change is required. Each authenticated search invokes the Google Gen AI SDK using the service identity and the worker's embedding model. The default uses 1408 dimensions for images and descriptions. The summary mode uses 768 dimensions for generated text. Only completed assets belonging to the signed-in owner are eligible. Up to 12 nearest results are shown with cosine similarity, not a probability. Reference images go to Vertex AI without creating a library entry. Search limits are 5 MB per reference image and 10 requests per session per minute.

Run python3 tests/search_query.py with google-genai installed to test input mapping and vector checks. For a live test, upload a CPU photo, a text document about desktop processors and an unrelated photo. Search for a desktop computing chip, then try a second CPU image as the reference. Compare the ranking and clear search to resume the live list.

## Retry an existing cloud upload

From the extracted project root run bash cloud/deploy-recovery.sh. It updates the worker image first, then deploys the web app. It assumes the earlier setup including the bucket notification, subscription and mail secret. No IAM expansion or database migration is required. After a failure, wait 20 seconds and select Retry analysis. A conditional owner-scoped update resets the attempt counter, and a five-byte object under retry/ triggers the existing notification route. The worker fetches the original upload. Control objects remain in the bucket. Use bash cloud/diagnose.sh for recent AI operation, error code and available reason labels. An unknown reason requires more investigation.

## Search during an AI outage

Deploy the web service with bash cloud/deploy-web.sh. Choose Keywords only to search completed files by stored terms. Failed text embedding requests also return explicitly labeled keyword results. These results use PostgreSQL English full-text matching, so synonyms can be missed. Find similar compares existing 1408-dimensional vectors for the signed-in account, excluding the selected item. Neither option requests a new embedding. New reference images and new upload analysis still depend on Vertex AI eligibility. A denied request is not evidence that the uploaded file is invalid.

## Dashboard and continuous deployment

Deploy the dashboard from the extracted SmartAsset directory with bash cloud/deploy-web.sh. Private previews use the authenticated owner download route for completed JPG and PNG files. They load the original bytes on demand. The list shows the latest 100 uploads and filters the current results. Click Upload file for the upload dialog.

To enable GitHub delivery for this existing project, push the contents of SmartAsset to the root of a public repository you control. Include .github/workflows/checks.yml. Never commit .env or credentials. Keep main protected and review workflow changes. In Cloud Shell run bash cloud/connect-github.sh with the exact owner/repository. This authorizes main push events from that workflow to update both live services and publish images. It creates a deploy identity, a GitHub OIDC provider and resource-scoped bindings. Anyone who controls main can deploy code with the runtime identities. No JSON keys are required.

Set the printed SMARTASSET_PROVIDER value under repository Settings → Secrets and variables → Actions → Variables. Allow time for IAM propagation. Merge a small README change into main. Check Actions for passing local tests followed by both Cloud Run updates and the login and redirect checks. Pull requests run tests only. Updates are sequential, so check both services if a deployment fails. The deployment workflow assumes the services already exist. No SQL migrations or secret edits are performed.
