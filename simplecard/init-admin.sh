#!/bin/sh
set -eu
cd /home/ubuntu/sydneyai
umask 077
if [ -e admin-credentials ]; then
  echo "Administrator credentials already exist; no changes made."
  exit 1
fi
admin_password=$(openssl rand -hex 24)
docker compose -f docker-compose.sydney.yml exec -T db psql -v ON_ERROR_STOP=1 -U sydneyai -d sydneyai >/dev/null <<SQL
CREATE EXTENSION IF NOT EXISTS pgcrypto;
INSERT INTO users (id, username, email, password_hash, role, points, is_deleted, failed_login_attempts, lock_until, created_at, updated_at)
SELECT gen_random_uuid(), 'admin', 'admin@localhost.invalid',
       crypt('$admin_password', gen_salt('bf', 10)), 'ADMIN', 0, 0, 0, NULL, NOW(), NOW()
WHERE NOT EXISTS (SELECT 1 FROM users WHERE username = 'admin');
SQL
printf 'username=admin\npassword=%s\n' "$admin_password" > admin-credentials
echo "Administrator credentials created in the protected server file."
