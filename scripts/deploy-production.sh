#!/bin/sh
set -eu

if [ "$#" -ne 1 ]; then
    echo "Usage: $0 /chemin/vers/.env.prod" >&2
    exit 2
fi

ENV_FILE=$1
COMPOSE_FILE=${COMPOSE_FILE:-compose.prod.yaml}

if [ ! -f "$ENV_FILE" ]; then
    echo "Missing environment file: $ENV_FILE" >&2
    exit 2
fi

echo ">> Validating production configuration..."
docker compose --env-file "$ENV_FILE" -f "$COMPOSE_FILE" config >/dev/null

echo ">> Pulling published images..."
docker compose --env-file "$ENV_FILE" -f "$COMPOSE_FILE" pull

echo ">> Starting the production stack..."
docker compose --env-file "$ENV_FILE" -f "$COMPOSE_FILE" up -d --wait

echo ">> Verifying the public front entrypoint..."
FRONT_PORT=$(grep '^FRONT_PORT=' "$ENV_FILE" | cut -d= -f2-)
FRONT_PORT=${FRONT_PORT:-8080}
tries=0
until curl -fsS "http://127.0.0.1:${FRONT_PORT}/health" >/dev/null 2>&1; do
    tries=$((tries + 1))
    if [ "$tries" -ge 30 ]; then
        echo "Production health check failed on port ${FRONT_PORT}." >&2
        docker compose --env-file "$ENV_FILE" -f "$COMPOSE_FILE" ps
        exit 1
    fi
    sleep 2
done

echo "Production deployment is healthy."
