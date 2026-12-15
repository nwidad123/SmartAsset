#!/bin/sh
set -eu
psql -v ON_ERROR_STOP=1 -U postgres -d smart_assets <<'SQL'
\getenv app_password APP_PASSWORD
CREATE ROLE asset_app LOGIN PASSWORD :'app_password';
GRANT USAGE ON SCHEMA public TO asset_app;
GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public TO asset_app;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public TO asset_app;
SQL
