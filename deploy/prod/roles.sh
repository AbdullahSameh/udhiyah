#!/bin/bash
# Run once by PostgreSQL, when its volume is empty.
# udhiyah_owner changes tables (migrations). udhiyah_app only reads and writes rows.
set -euo pipefail

psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d postgres \
    -v owner_password="$DB_OWNER_PASSWORD" -v app_password="$DB_APP_PASSWORD" <<'SQL'
CREATE ROLE udhiyah_owner LOGIN PASSWORD :'owner_password';
CREATE ROLE udhiyah_app LOGIN PASSWORD :'app_password';
CREATE DATABASE udhiyah OWNER udhiyah_owner;
REVOKE ALL ON DATABASE udhiyah FROM PUBLIC;
GRANT CONNECT ON DATABASE udhiyah TO udhiyah_app;
\connect udhiyah
ALTER SCHEMA public OWNER TO udhiyah_owner;
REVOKE CREATE ON SCHEMA public FROM PUBLIC;
GRANT USAGE ON SCHEMA public TO udhiyah_app;
ALTER DEFAULT PRIVILEGES FOR ROLE udhiyah_owner IN SCHEMA public
    GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO udhiyah_app;
ALTER DEFAULT PRIVILEGES FOR ROLE udhiyah_owner IN SCHEMA public
    GRANT USAGE, SELECT ON SEQUENCES TO udhiyah_app;
SQL
