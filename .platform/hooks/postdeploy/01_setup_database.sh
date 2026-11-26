#!/bin/bash
# Runs after every deployment (as root, in the application folder).
# Prepares the database using database/setup.php. It is safe to run repeatedly.
# It never fails the deployment: read the result in /var/log/eb-hooks.log.

for name in DB_HOST DB_PORT DB_NAME DB_USER DB_PASSWORD SETUP_DB_USER SETUP_DB_PASSWORD ADMIN_EMAIL ADMIN_PASSWORD ADMIN_PASSWORD_HASH; do
    value="$(/opt/elasticbeanstalk/bin/get-config environment -k "$name" 2>/dev/null)"
    if [ -n "$value" ]; then
        export "$name=$value"
    fi
done

if [ -z "$SETUP_DB_USER" ]; then
    echo "[setup] SETUP_DB_USER is not set: database setup skipped."
    exit 0
fi

php database/setup.php || echo "[setup] database/setup.php reported a problem (see lines above)."
exit 0
