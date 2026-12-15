#!/usr/bin/env bash
set -eu
gcloud logging read 'resource.type="cloud_run_revision" AND (resource.labels.service_name="ai-worker" OR resource.labels.service_name="app-processor") AND (textPayload:"AI_DIAG" OR textPayload:"error ClientError" OR textPayload:"Library search unavailable")' --freshness=20m --limit=20 --format='value(timestamp,resource.labels.service_name,textPayload)'
