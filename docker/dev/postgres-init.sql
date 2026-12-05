-- Cada empresa tiene su propia base, creada por la app: PostGIS y pgcrypto en template1 para que
-- toda base nueva las herede (las migraciones solo hacen CREATE EXTENSION IF NOT EXISTS).
\c template1
CREATE EXTENSION IF NOT EXISTS postgis;
CREATE EXTENSION IF NOT EXISTS pgcrypto;
\c central_db
CREATE EXTENSION IF NOT EXISTS postgis;
CREATE EXTENSION IF NOT EXISTS pgcrypto;
