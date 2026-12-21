#! /bin/bash

set -e

echo "Waiting for database..."

timeout=${APP_DB_WAIT_TIMEOUT:-60}
elapsed=0

until last_error=$(php /app/bin/console dbal:run-sql "SELECT 1" 2>&1 >/dev/null); do
    if (( elapsed >= timeout )); then
        echo "Database connection timeout after ${timeout}s."
        echo "Last error:"
        echo "${last_error}"
        exit 1
    fi

    sleep 1
    ((++elapsed))
done

echo "Database is ready."

if [[ ${APP_RUN_MIGRATIONS:-true} == "true" ]]; then
    echo "Running migrations..."
    php /app/bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
else
    echo "Skip running migrations due to APP_RUN_MIGRATIONS = ${APP_RUN_MIGRATIONS}"
    echo "If needed, manually run the migrations using this command:"
    echo "  php /app/bin/console doctrine:migrations:migrate --allow-no-migration"
fi

chown -R www-data: /app/var
