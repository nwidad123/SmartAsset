#!/usr/bin/env bash
gcloud logging read 'resource.type="cloud_run_revision" AND resource.labels.service_name="ai-worker" AND textPayload:"attempt"' --freshness=1d --limit=12 --format='value(timestamp,textPayload)'
