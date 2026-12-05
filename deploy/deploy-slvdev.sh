#!/usr/bin/env bash
# GridFrames (gridframes.app) slvdev Tailscale pipeline (100.80.196.5).
set -euo pipefail

SLVDEV_HOST="${SLVDEV_HOST:-slvdev}"
REMOTE_PATH='export PATH="/usr/local/bin:/opt/homebrew/bin:$HOME/.orbstack/bin:$PATH"'

remote() {
  ssh -o BatchMode=yes -o ConnectTimeout=10 "$SLVDEV_HOST" "$REMOTE_PATH; $1"
}

check_host() {
  echo "==> Probing GridFrames PaaS on $SLVDEV_HOST (Tailscale 100.80.196.5)..."
  remote "
    set -euo pipefail
    echo \"Host: \$(hostname) (\$(uname -m))\"
    reg=\$(curl -sS -o /dev/null -w '%{http_code}' http://127.0.0.1:5000/v2/)
    echo \"Registry localhost:5000 -> HTTP \$reg\"
    [ \"\$reg\" = '200' ] || { echo 'ERROR: registry offline'; exit 1; }
    docker ps --filter 'name=^/(xlaunch|xlaunch-db|xlaunch-redis|xlaunch-proxy|registry)$' --format '  {{.Names}}: {{.Image}} ({{.Status}})'
    ver=\$(docker exec xlaunch php artisan tinker --execute='echo config(\"constants.xlaunch.version\");' 2>/dev/null | tail -n 1)
    echo \"Panel running version: \$ver\"
    docker exec xlaunch-db psql -U xlaunch -d xlaunch -c 'SELECT id, uuid, name, fqdn, COALESCE(docker_registry_image_tag, '\''<unset>'\'') AS tag FROM applications ORDER BY id;'
    local_code=\$(curl -sk -o /dev/null -w '%{http_code}' -H 'Host: gridframes.app' https://127.0.0.1:443/login)
    echo \"Local Traefik gridframes.app/login -> HTTP \$local_code\"
  "
  pub_code=$(curl -sS -o /dev/null -w '%{http_code}' --max-time 15 https://gridframes.app/login || echo '000')
  echo "Public edge https://gridframes.app/login -> HTTP ${pub_code}"
}

deploy_release() {
  local version="${1:?usage: deploy-slvdev.sh --deploy <version> [image-tag]}"
  local image_tag="${2:-$version}"
  echo "==> Deploying GridFrames release ${version} (image tag ${image_tag}) on ${SLVDEV_HOST}..."
  remote "
    set -euo pipefail
    docker pull \"localhost:5000/northlatch/xlaunch:${image_tag}\" >/dev/null
    ~/gridframes-server/release-deploy.sh \"${version}\" \"${image_tag}\"
    docker exec xlaunch php artisan migrate --force
    code=\$(curl -sk -o /dev/null -w '%{http_code}' -H 'Host: gridframes.app' https://127.0.0.1:443/login)
    echo \"Local Traefik gridframes.app/login -> HTTP \$code\"
    [ \"\$code\" = '200' ] || exit 1
  "
  pub_code=$(curl -sS -o /dev/null -w '%{http_code}' --max-time 15 https://gridframes.app/login || echo '000')
  echo "Public edge https://gridframes.app/login -> HTTP ${pub_code}"
}

case "${1:---check}" in
  --check)
    check_host
    ;;
  --deploy)
    shift
    deploy_release "$@"
    ;;
  *)
    echo "Usage: deploy-slvdev.sh [--check | --deploy <version> [image-tag]]" >&2
    exit 2
    ;;
esac
