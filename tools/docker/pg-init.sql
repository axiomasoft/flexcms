-- Initialize disposable test database roles and grants for FlexCMS PG17 clusters.
-- Safe for isolated CI/local test containers only.

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'site_runtime') THEN
        CREATE ROLE site_runtime WITH LOGIN PASSWORD 'site_runtime' NOSUPERUSER NOCREATEDB NOCREATEROLE;
    END IF;
END
$$;

GRANT EXECUTE ON FUNCTION pg_control_system() TO site_runtime;
GRANT EXECUTE ON FUNCTION pg_control_checkpoint() TO site_runtime;
