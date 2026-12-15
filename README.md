# Smart Asset

[Open Smart Asset](https://app-processor-428558974564.us-central1.run.app/login.php) · [View GitHub Actions](https://github.com/nwidad123/SmartAsset/actions)

Smart Asset is a personal media library that lets you search for files by what they contain. For example, searching for “a computer component that executes instructions” ranked a photo of an Intel processor ahead of a motherboard, a dog and a car in a four-image test.

## Try the cloud app

1. Register with an email address you can access. Open the verification email, sign in and enroll an authenticator app.
2. Open **My library** and select **Upload file**. Use a non-sensitive JPG, PNG, PDF, TXT, MP3, WAV or MP4 up to 20 MB. Cloud processing sends file content to Vertex AI.
3. Keep browsing while the worker processes the file. Completed items show a summary and tags, with previews for JPG and PNG. Select **Download** to retrieve the original.
4. Add several different files and compare the search modes below. Use **Clear search** to return to recent files.

| Search mode | What it compares |
| --- | --- |
| Images and descriptions | A text query against 1,408-dimensional vectors built from images or descriptions |
| Summaries, tags and transcripts | A text query against 768-dimensional vectors of extracted text |
| Search by image | A JPG or PNG up to 5 MB against saved multimodal vectors. The reference goes to Vertex AI and stays out of the library. |
| Find similar | A completed file against other saved vectors in the same account |
| Keywords only | Words in filenames, summaries, tags and transcripts using PostgreSQL full-text search |

Vector results show cosine similarity. Higher scores mean closer matches. Only completed files owned by the signed-in user are eligible. The dashboard shows up to 100 recent files and search returns up to 12 matches.

**Known limitation.** Vertex AI has intermittently returned HTTP 403 for billing eligibility on the trial project. If a text embedding request fails, the app labels the fallback results as keyword matches. Keywords can miss synonyms. Find similar and Keywords only work without new AI requests. New file analysis and reference image queries still require model access. After a failed upload analysis, wait 20 seconds and select **Retry analysis** to queue the stored file again.

## How uploads work

1. The PHP web service validates the file, records the owner in Cloud SQL and writes the original to a private Cloud Storage bucket.
2. An object finalization event reaches the private Python worker through an authenticated Pub/Sub push subscription. The browser can return to the library while analysis runs.
3. The worker uses the Google Gen AI SDK with Gemini 3.5 Flash Lite for descriptions, tags and transcripts, then Gemini Embedding 2 for vectors. PostgreSQL 17 stores the metadata as JSONB and indexes the vectors with pgvector HNSW.
4. The dashboard checks pending items for status changes. The worker records attempts and uses a processing lease to handle duplicate deliveries.

The web service and worker use separate runtime identities and database roles. Secret Manager supplies credentials. Cloud sessions are stored in PostgreSQL. The account system includes email verification, authenticator codes, password resets and admin approval.

## Run locally on Windows

Start Docker Desktop in Linux container mode. In PowerShell, from the repository root, run

~~~powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\scripts\Start-Local.ps1
~~~

The script creates a local `.env` with random passwords on first use, starts the [Compose stack](compose.yaml) and runs the account, authenticator, upload and access checks. Use [the local app](http://localhost:8090) and [Mailpit](http://localhost:8025) to open test emails. Local accounts and uploads are separate from cloud data. The local PHP worker inspects files on a shared volume. AI search runs in the cloud version.

To create the first local administrator, apply through `adminRegister.php`, verify the address in Mailpit, enroll an authenticator and sign in. Run `.\scripts\First-Admin.ps1` and enter the verified applicant's address. Subsequent requests can be managed in the admin interface.

Run `docker compose stop` to stop the local stack and keep its volumes. Keep credentials, QR codes and reset links out of commits and screenshots.

## Deployment and verification

The scripts under [cloud](cloud/) target the existing Smart Asset Google Cloud project in us-central1. They assume a configured project, registry, storage notification, service identities, database and secrets. Running cloud services and model requests can incur charges.

- [Database setup](cloud/bootstrap.py) configures the schema, roles, vector indexes and secrets.
- [Worker deployment](cloud/deploy-worker.sh) configures the private service and subscription, then tests the event path with a generated image.
- [Web deployment](cloud/deploy-web.sh) deploys the public app and checks login sessions and anonymous redirects. Use `--setup-mail` for initial sender configuration.
- [Diagnostics](cloud/diagnose.sh) reports recent processing and search errors. Run `python3 tests/search_query.py` with the worker dependencies installed to check query formatting using mocked embeddings.

The [GitHub Actions workflow](.github/workflows/checks.yml) runs the local checks for pull requests and pushes to `main`. Deployment requires the `SMARTASSET_PROVIDER` repository variable from [the GitHub connection script](cloud/connect-github.sh). The workflow uses Workload Identity Federation for Google Cloud authentication.

After a successful check on a push to `main`, the deployment job builds both images, tags them with the commit SHA, pushes them to Artifact Registry and updates the worker and web services in sequence. It then checks the login form and anonymous library redirect. Review both Cloud Run revisions if a deployment fails partway through. Database migrations are separate.
