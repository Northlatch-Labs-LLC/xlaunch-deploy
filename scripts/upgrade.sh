#!/bin/bash
## Do not modify this file. You will lose the ability to autoupdate!

# The upgrade pulls images and restarts system containers; refuse to run
# unprivileged so failures surface here instead of deep inside docker commands.
if [ "$(id -u)" -ne 0 ]; then
    echo "This upgrade script must be run as root (try: sudo bash $0)."
    exit 1
fi

CDN="https://cdn.projectxprotocol.dev/xlaunch"
LATEST_IMAGE=${1:-latest}
LATEST_HELPER_VERSION=${2:-latest}
ENV_FILE="/data/xlaunch/source/.env"
if [ -n "${3+x}" ]; then
    REGISTRY_URL="$3"
elif [ -f "$ENV_FILE" ] && grep -q "^REGISTRY_URL=" "$ENV_FILE"; then
    REGISTRY_URL=$(grep "^REGISTRY_URL=" "$ENV_FILE" | cut -d '=' -f2- | head -n1)
else
    REGISTRY_URL="docker.io"
fi
SKIP_BACKUP=${4:-false}
STATUS_FILE="/data/xlaunch/source/.upgrade-status"

DATE=$(date +%Y-%m-%d-%H-%M-%S)
LOGFILE="/data/xlaunch/source/upgrade-${DATE}.log"

# Helper function to log with timestamp
log() {
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] $1" >>"$LOGFILE"
}

# Helper function to log section headers
log_section() {
    echo "" >>"$LOGFILE"
    echo "============================================================" >>"$LOGFILE"
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] $1" >>"$LOGFILE"
    echo "============================================================" >>"$LOGFILE"
}

# Helper function to write upgrade status for API polling
write_status() {
    local step="$1"
    local message="$2"
    echo "${step}|${message}|$(date -Iseconds)" > "$STATUS_FILE"
}

# Download a CDN artifact and its published "<sha256>  <filename>" checksum,
# then verify before use. Fail closed: a missing checksum file or a mismatch
# aborts the upgrade — these artifacts run as root or configure what does.
fetch_verified_artifact() {
    local url="$1"
    local dest="$2"
    local name
    name=$(basename "$dest")

    if ! curl -fsSL -L "$url" -o "$dest"; then
        log "ERROR: Failed to download ${url}"
        write_status "error" "Failed to download ${name}"
        echo "     ERROR: Failed to download ${name}. Aborting upgrade."
        exit 1
    fi

    if ! curl -fsSL -L "${url}.sha256" -o "${dest}.sha256"; then
        log "ERROR: No published checksum for ${name} (${url}.sha256)"
        write_status "error" "Missing checksum for ${name}"
        echo "     ERROR: No published checksum for ${name}. Aborting upgrade (fail closed)."
        exit 1
    fi

    if (cd "$(dirname "$dest")" && sha256sum --check --strict "$(basename "${dest}.sha256")") >>"$LOGFILE" 2>&1; then
        log "Checksum verified: ${dest}"
    else
        log "ERROR: Checksum verification failed for ${dest}"
        write_status "error" "Checksum mismatch for ${name}"
        echo "     ERROR: Checksum mismatch for ${name}. Aborting upgrade."
        exit 1
    fi
}

echo ""
echo "=========================================="
echo "   Xlaunch Upgrade - ${DATE}"
echo "=========================================="
echo ""

# Initialize log file with header
echo "============================================================" >>"$LOGFILE"
echo "Xlaunch Upgrade Log" >>"$LOGFILE"
echo "Started: $(date '+%Y-%m-%d %H:%M:%S')" >>"$LOGFILE"
echo "Target Version: ${LATEST_IMAGE}" >>"$LOGFILE"
echo "Helper Version: ${LATEST_HELPER_VERSION}" >>"$LOGFILE"
echo "Registry URL: ${REGISTRY_URL}" >>"$LOGFILE"
echo "============================================================" >>"$LOGFILE"

log_section "Step 1/6: Downloading configuration files"
write_status "1" "Downloading configuration files"
echo "1/6 Downloading latest configuration files..."
log "Downloading docker-compose.yml from ${CDN}/docker-compose.yml"
fetch_verified_artifact "${CDN}/docker-compose.yml" /data/xlaunch/source/docker-compose.yml
log "Downloading docker-compose.prod.yml from ${CDN}/docker-compose.prod.yml"
fetch_verified_artifact "${CDN}/docker-compose.prod.yml" /data/xlaunch/source/docker-compose.prod.yml
# .env.production is never fetched from the CDN: it is merged into the live
# .env, so its contents must come from the machine, not the network. The
# template ships with the release as .env.production.example; without it the
# existing .env itself is the template (the merge below becomes a no-op).
if [ -f /data/xlaunch/source/.env.production.example ]; then
    cp /data/xlaunch/source/.env.production.example /data/xlaunch/source/.env.production
    log "Rendered .env.production from local .env.production.example"
elif [ -f "$ENV_FILE" ]; then
    cp "$ENV_FILE" /data/xlaunch/source/.env.production
    log "WARNING: .env.production.example not found; using the existing .env as template (no CDN fetch)"
else
    : > /data/xlaunch/source/.env.production
    log "WARNING: No .env.production.example and no existing .env; starting from an empty template"
fi
log "Downloading upgrade-postgres.sh from ${CDN}/upgrade-postgres.sh"
fetch_verified_artifact "${CDN}/upgrade-postgres.sh" /data/xlaunch/source/upgrade-postgres.sh
chmod +x /data/xlaunch/source/upgrade-postgres.sh
log "Configuration files downloaded successfully"
echo "     Done."

# Extract all images from docker-compose configuration
log "Extracting all images from docker-compose configuration..."
COMPOSE_FILES="-f /data/xlaunch/source/docker-compose.yml -f /data/xlaunch/source/docker-compose.prod.yml"

# Check if custom compose file exists
if [ -f /data/xlaunch/source/docker-compose.custom.yml ]; then
    COMPOSE_FILES="$COMPOSE_FILES -f /data/xlaunch/source/docker-compose.custom.yml"
    log "Including custom docker-compose.yml in image extraction"
fi

# Check if PostgreSQL upgrade override exists
if [ -f /data/xlaunch/source/docker-compose.postgres-upgrade.yml ]; then
    COMPOSE_FILES="$COMPOSE_FILES -f /data/xlaunch/source/docker-compose.postgres-upgrade.yml"
    log "Including PostgreSQL upgrade compose override in image extraction"
fi

# Get all unique images from docker compose config
# LATEST_IMAGE env var is needed for image substitution in compose files
IMAGES=$(REGISTRY_URL=${REGISTRY_URL} LATEST_IMAGE=${LATEST_IMAGE} docker compose --env-file "$ENV_FILE" $COMPOSE_FILES config --images 2>/dev/null | sort -u)

if [ -z "$IMAGES" ]; then
    log "ERROR: Failed to extract images from docker-compose files"
    write_status "error" "Failed to parse docker-compose configuration"
    echo "     ERROR: Failed to parse docker-compose configuration. Aborting upgrade."
    exit 1
fi

log "Images to pull:"
echo "$IMAGES" | while read img; do log "  - $img"; done

# Backup existing .env file before making any changes
if [ "$SKIP_BACKUP" != "true" ]; then
    if [ -f "$ENV_FILE" ]; then
        echo "     Creating backup of .env file..."
        log "Creating backup of .env file to .env-$DATE"
        cp "$ENV_FILE" "$ENV_FILE-$DATE"
        log "Backup created: ${ENV_FILE}-${DATE}"
    else
        log "WARNING: No existing .env file found to backup"
    fi
fi

log_section "Step 2/6: Updating environment configuration"
write_status "2" "Updating environment configuration"
echo ""
echo "2/6 Updating environment configuration..."
log "Merging .env.production values into .env"
awk -F '=' '!seen[$1]++' "$ENV_FILE" /data/xlaunch/source/.env.production > "$ENV_FILE.tmp" && mv "$ENV_FILE.tmp" "$ENV_FILE"
log "Environment file merged successfully"

update_env_var() {
    local key="$1"
    local value="$2"

    # If variable "key=" exists but has no value, update the value of the existing line
    if grep -q "^${key}=$" "$ENV_FILE"; then
        sed -i "s|^${key}=$|${key}=${value}|" "$ENV_FILE"
        log "Updated ${key} (was empty)"
    # If variable "key=" doesn't exist, append it to the file with value
    elif ! grep -q "^${key}=" "$ENV_FILE"; then
        printf '%s=%s\n' "$key" "$value" >>"$ENV_FILE"
        log "Added ${key} (was missing)"
    fi
}

set_env_var() {
    local key="$1"
    local value="$2"

    if grep -q "^${key}=" "$ENV_FILE"; then
        sed -i "s|^${key}=.*|${key}=${value}|" "$ENV_FILE"
        log "Updated ${key}"
    else
        printf '%s=%s\n' "$key" "$value" >>"$ENV_FILE"
        log "Added ${key}"
    fi
}

log "Checking environment variables..."
set_env_var "REGISTRY_URL" "$REGISTRY_URL"
update_env_var "PUSHER_APP_ID" "$(openssl rand -hex 32)"
update_env_var "PUSHER_APP_KEY" "$(openssl rand -hex 32)"
update_env_var "PUSHER_APP_SECRET" "$(openssl rand -hex 32)"
log "Environment variables check complete"
echo "     Done."

# Make sure xlaunch network exists
# It is created when starting Xlaunch with docker compose
log "Checking Docker network 'xlaunch'..."
if ! docker network inspect xlaunch >/dev/null 2>&1; then
    log "Network 'xlaunch' does not exist, creating..."
    if ! docker network create --attachable --ipv6 xlaunch 2>/dev/null; then
        log "Failed to create network with IPv6, trying without IPv6..."
        docker network create --attachable xlaunch 2>/dev/null
        log "Network 'xlaunch' created without IPv6"
    else
        log "Network 'xlaunch' created with IPv6 support"
    fi
else
    log "Network 'xlaunch' already exists"
fi

mkdir -p /data/xlaunch/images/{avatars,project-icons}
chown -R 9999:root /data/xlaunch/images
chmod -R 700 /data/xlaunch/images

# Fix SSH directory ownership if not owned by container user UID 9999 (fixes #6621)
# Only changes owner — preserves existing group to respect custom setups
SSH_OWNER=$(stat -c '%u' /data/xlaunch/ssh 2>/dev/null || echo "unknown")
if [ "$SSH_OWNER" != "9999" ]; then
    log "Fixing SSH directory ownership (was owned by UID $SSH_OWNER)"
    chown -R 9999 /data/xlaunch/ssh
    chmod -R 700 /data/xlaunch/ssh
fi

# Check if Docker config file exists
DOCKER_CONFIG_MOUNT=""
if [ -f /root/.docker/config.json ]; then
    DOCKER_CONFIG_MOUNT="-v /root/.docker/config.json:/root/.docker/config.json"
    log "Docker config mount enabled: /root/.docker/config.json"
fi

log_section "Step 3/6: Pulling Docker images"
write_status "3" "Pulling Docker images"
echo ""
echo "3/6 Pulling Docker images..."
echo "     This may take a few minutes depending on your connection."

# The helper image runs root-level docker commands during the upgrade, so a
# mutable tag is a supply-chain risk. Default fail-closed: the digest must be
# pinned via HELPER_IMAGE_DIGEST; pulling by tag requires an explicit
# ALLOW_MUTABLE_HELPER_IMAGES=true downgrade.
HELPER_IMAGE_DIGEST="${HELPER_IMAGE_DIGEST:-}"
ALLOW_MUTABLE_HELPER_IMAGES="${ALLOW_MUTABLE_HELPER_IMAGES:-false}"
if [ -f "$ENV_FILE" ]; then
    if grep -q "^HELPER_IMAGE_DIGEST=" "$ENV_FILE"; then
        HELPER_IMAGE_DIGEST=$(grep "^HELPER_IMAGE_DIGEST=" "$ENV_FILE" | cut -d '=' -f2- | head -n1 | tr -d '"' | tr -d "'")
    fi
    if grep -q "^ALLOW_MUTABLE_HELPER_IMAGES=" "$ENV_FILE"; then
        ALLOW_MUTABLE_HELPER_IMAGES=$(grep "^ALLOW_MUTABLE_HELPER_IMAGES=" "$ENV_FILE" | cut -d '=' -f2- | head -n1 | tr -d '"' | tr -d "'")
    fi
fi

if [ -n "$HELPER_IMAGE_DIGEST" ]; then
    if ! echo "$HELPER_IMAGE_DIGEST" | grep -Eq '^sha256:[a-f0-9]{64}$'; then
        log "ERROR: HELPER_IMAGE_DIGEST is malformed: ${HELPER_IMAGE_DIGEST}"
        write_status "error" "Malformed HELPER_IMAGE_DIGEST"
        echo "     ERROR: HELPER_IMAGE_DIGEST must look like sha256:<64 hex characters>."
        echo "            Find the digest with: docker buildx imagetools inspect ${REGISTRY_URL}/northlatch/xlaunch-helper:${LATEST_HELPER_VERSION}"
        echo "            Then set HELPER_IMAGE_DIGEST=sha256:... in ${ENV_FILE} and retry the upgrade."
        exit 1
    fi
    HELPER_IMAGE_REF="${REGISTRY_URL}/northlatch/xlaunch-helper@${HELPER_IMAGE_DIGEST}"
    log "Helper image pinned by digest: ${HELPER_IMAGE_REF}"
elif [ "$ALLOW_MUTABLE_HELPER_IMAGES" = "true" ]; then
    echo "     WARNING: ALLOW_MUTABLE_HELPER_IMAGES=true — the helper image is pulled by MUTABLE TAG."
    echo "              This weakens supply-chain protection. Pin HELPER_IMAGE_DIGEST in ${ENV_FILE} instead."
    log "WARNING: mutable helper image tag allowed explicitly (ALLOW_MUTABLE_HELPER_IMAGES=true)"
    HELPER_IMAGE_REF="${REGISTRY_URL}/northlatch/xlaunch-helper:${LATEST_HELPER_VERSION}"
else
    log "ERROR: HELPER_IMAGE_DIGEST is not set; refusing to pull the helper image by mutable tag"
    write_status "error" "HELPER_IMAGE_DIGEST is not set"
    echo "     ERROR: HELPER_IMAGE_DIGEST is not set. The upgrade refuses to pull the helper image by"
    echo "            mutable tag (fail closed). To fix:"
    echo "              1. Run: docker buildx imagetools inspect ${REGISTRY_URL}/northlatch/xlaunch-helper:${LATEST_HELPER_VERSION}"
    echo "              2. Add HELPER_IMAGE_DIGEST=sha256:<digest> to ${ENV_FILE}"
    echo "              3. Retry the upgrade."
    echo "            Temporary escape hatch (NOT recommended): ALLOW_MUTABLE_HELPER_IMAGES=true in ${ENV_FILE}."
    exit 1
fi

# Also pull the helper image (not in compose files but needed for upgrade)
echo "     - Pulling $HELPER_IMAGE_REF..."
log "Pulling image: $HELPER_IMAGE_REF"
if docker pull "$HELPER_IMAGE_REF" >>"$LOGFILE" 2>&1; then
    log "Successfully pulled $HELPER_IMAGE_REF"
else
    log "ERROR: Failed to pull $HELPER_IMAGE_REF"
    write_status "error" "Failed to pull $HELPER_IMAGE_REF"
    echo "     ERROR: Failed to pull $HELPER_IMAGE_REF. Aborting upgrade."
    exit 1
fi

# Pull all images from compose config
# Using a for loop to avoid subshell issues with exit
for IMAGE in $IMAGES; do
    if [ -n "$IMAGE" ]; then
        echo "     - Pulling $IMAGE..."
        log "Pulling image: $IMAGE"
        if docker pull "$IMAGE" >>"$LOGFILE" 2>&1; then
            log "Successfully pulled $IMAGE"
        else
            log "ERROR: Failed to pull $IMAGE"
            write_status "error" "Failed to pull $IMAGE"
            echo "     ERROR: Failed to pull $IMAGE. Aborting upgrade."
            exit 1
        fi
    fi
done

log "All images pulled successfully"
echo "     All images pulled successfully."

set_env_var "LATEST_IMAGE" "$LATEST_IMAGE"
set_env_var "XLAUNCH_VERSION" "$LATEST_IMAGE"

log_section "Step 4/6: Stopping and restarting containers"
write_status "4" "Stopping containers"
echo ""
echo "4/6 Stopping containers and starting new ones..."
echo "     This step will restart all Xlaunch containers."
echo "     Check the log file for details: ${LOGFILE}"

# From this point forward, we need to ensure the script continues even if
# the SSH connection is lost (which happens when xlaunch container stops)
# We use a subshell with nohup to ensure completion
log "Starting container restart sequence (detached)..."

nohup bash -c "
    LOGFILE='$LOGFILE'
    STATUS_FILE='$STATUS_FILE'
    DOCKER_CONFIG_MOUNT='$DOCKER_CONFIG_MOUNT'
    REGISTRY_URL='$REGISTRY_URL'
    HELPER_IMAGE_REF='$HELPER_IMAGE_REF'
    LATEST_IMAGE='$LATEST_IMAGE'

    log() {
        echo \"[\$(date '+%Y-%m-%d %H:%M:%S')] \$1\" >>\"\$LOGFILE\"
    }

    write_status() {
        echo \"\$1|\$2|\$(date -Iseconds)\" > \"\$STATUS_FILE\"
    }

    # Stop and remove containers
    for container in xlaunch xlaunch-db xlaunch-redis xlaunch-realtime; do
        if docker ps -a --format '{{.Names}}' | grep -q \"^\${container}\$\"; then
            log \"Stopping container: \${container}\"
            docker stop \"\$container\" >>\"\$LOGFILE\" 2>&1 || true
            log \"Removing container: \${container}\"
            docker rm \"\$container\" >>\"\$LOGFILE\" 2>&1 || true
            log \"Container \${container} stopped and removed\"
        else
            log \"Container \${container} not found (skipping)\"
        fi
    done
    log \"Container cleanup complete\"

    # Start new containers
    echo '' >>\"\$LOGFILE\"
    echo '============================================================' >>\"\$LOGFILE\"
    log 'Step 5/6: Starting new containers'
    echo '============================================================' >>\"\$LOGFILE\"
    write_status '5' 'Starting new containers'

    COMPOSE_FILES='-f /data/xlaunch/source/docker-compose.yml -f /data/xlaunch/source/docker-compose.prod.yml'
    if [ -f /data/xlaunch/source/docker-compose.custom.yml ]; then
        log 'Using custom docker-compose.yml'
        COMPOSE_FILES=\"\$COMPOSE_FILES -f /data/xlaunch/source/docker-compose.custom.yml\"
    fi
    if [ -f /data/xlaunch/source/docker-compose.postgres-upgrade.yml ]; then
        log 'Using PostgreSQL upgrade compose override'
        COMPOSE_FILES=\"\$COMPOSE_FILES -f /data/xlaunch/source/docker-compose.postgres-upgrade.yml\"
    fi

    log 'Running docker compose up...'
    docker run -v /data/xlaunch/source:/data/xlaunch/source -v /var/run/docker.sock:/var/run/docker.sock \${DOCKER_CONFIG_MOUNT} --rm \${HELPER_IMAGE_REF} bash -c \"LATEST_IMAGE=\${LATEST_IMAGE} docker compose --env-file /data/xlaunch/source/.env \${COMPOSE_FILES} up -d --remove-orphans --wait --wait-timeout 60\" >>\"\$LOGFILE\" 2>&1
    log 'Docker compose up completed'

    # Final log entry
    echo '' >>\"\$LOGFILE\"
    echo '============================================================' >>\"\$LOGFILE\"
    log 'Step 6/6: Upgrade complete'
    echo '============================================================' >>\"\$LOGFILE\"
    write_status '6' 'Upgrade complete'
    log 'Xlaunch upgrade completed successfully'
    log \"Version: \${LATEST_IMAGE}\"
    echo '' >>\"\$LOGFILE\"
    echo '============================================================' >>\"\$LOGFILE\"
    echo \"Upgrade completed: \$(date '+%Y-%m-%d %H:%M:%S')\" >>\"\$LOGFILE\"
    echo '============================================================' >>\"\$LOGFILE\"

    # Clean up status file after a short delay to allow frontend to read completion
    sleep 10
    rm -f \"\$STATUS_FILE\"
    log 'Status file cleaned up'
" >>"$LOGFILE" 2>&1 &

# Give the background process a moment to start
sleep 2
log "Container restart sequence started in background (PID: $!)"
echo ""
echo "5/6 Containers are being restarted in the background..."
echo "6/6 Upgrade process initiated!"
echo ""
echo "=========================================="
echo "   Xlaunch upgrade to ${LATEST_IMAGE} in progress"
echo "=========================================="
echo ""
echo "   The upgrade will continue in the background."
echo "   Xlaunch will be available again shortly."
echo "   Log file: ${LOGFILE}"
