#!/usr/bin/env bash
set -euo pipefail

# ==============================================================================
# HPanel Isolated phpMyAdmin Installer (Per-Node)
# Idempotently installs phpMyAdmin with Signon SSO on a managed web/db node.
#
# Usage:
#   PMA_DOMAIN=pma2.example.com PANEL_URL=https://panel.example.com NODE_ID=2 \
#     bash install-pma.sh
# Or:
#   bash install-pma.sh --pma-domain pma2.example.com --panel-url https://panel.example.com --node-id 2
# ==============================================================================

PMA_VERSION="${PMA_VERSION:-5.2.2}"
PMA_SHA256="${PMA_SHA256:-}"
PMA_ROOT="/var/www/pma"
PMA_INI_PATH="/etc/hpanel-pma.ini"
ACME_ROOT="/var/www/_acme"
NGINX_CONF="/etc/nginx/sites-available/hpanel-pma.conf"
NGINX_LINK="/etc/nginx/sites-enabled/hpanel-pma.conf"

PMA_DOMAIN="${PMA_DOMAIN:-}"
PANEL_URL="${PANEL_URL:-}"
NODE_ID="${NODE_ID:-}"
PMA_SHARED_SECRET="${PMA_SHARED_SECRET:-}"
CERTBOT_EMAIL="${CERTBOT_EMAIL:-}"
SKIP_CERTBOT="${SKIP_CERTBOT:-false}"

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

usage() {
    cat <<EOF
Usage: $(basename "$0") [OPTIONS]

Options:
  --pma-domain DOMAIN   Public HTTPS hostname for this node's phpMyAdmin (e.g. pma2.example.com)
  --panel-url URL       Panel base HTTPS URL (e.g. https://panel.example.com)
  --node-id ID          Numeric Server ID in HPanel (e.g. 2)
  --email EMAIL         Admin email for Let's Encrypt notifications (defaults to admin@<PMA_DOMAIN>)
  --pma-version VER     phpMyAdmin version (default: ${PMA_VERSION})
  --skip-certbot        Configure HTTP vhost only (useful for staged DNS/testing)
  -h, --help            Show this help message

Environment variables PMA_DOMAIN, PANEL_URL, NODE_ID, PMA_SHARED_SECRET are also supported.
If PMA_SHARED_SECRET is not passed, a hidden prompt will request it securely.
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --pma-domain)
            PMA_DOMAIN="${2:-}"
            shift 2
            ;;
        --panel-url)
            PANEL_URL="${2:-}"
            shift 2
            ;;
        --node-id)
            NODE_ID="${2:-}"
            shift 2
            ;;
        --email)
            CERTBOT_EMAIL="${2:-}"
            shift 2
            ;;
        --pma-version)
            PMA_VERSION="${2:-}"
            shift 2
            ;;
        --skip-certbot)
            SKIP_CERTBOT="true"
            shift
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            echo "Error: Unknown argument '$1'" >&2
            usage >&2
            exit 1
            ;;
    esac
done

if [[ "${EUID}" -ne 0 ]]; then
    echo "Error: install-pma.sh must be run as root." >&2
    exit 1
fi

log() {
    printf '[install-pma] %s\n' "$*"
}

fail() {
    printf '[install-pma] ERROR: %s\n' "$*" >&2
    exit 1
}

read_secret_hidden() {
    local prompt_text="$1"
    local val=""
    if [[ -r /dev/tty ]]; then
        read -r -s -p "${prompt_text}" val </dev/tty
        printf '\n' >/dev/tty
    else
        read -r -s -p "${prompt_text}" val
        printf '\n'
    fi
    printf '%s' "${val}"
}

# Validate required inputs
PMA_DOMAIN="$(printf '%s' "${PMA_DOMAIN}" | tr '[:upper:]' '[:lower:]' | xargs)"
PANEL_URL="$(printf '%s' "${PANEL_URL}" | sed -E 's#/+$##' | xargs)"
NODE_ID="$(printf '%s' "${NODE_ID}" | xargs)"

if [[ -z "${PMA_DOMAIN}" ]]; then
    if [[ -r /dev/tty ]]; then
        read -r -p "phpMyAdmin domain (e.g. pma2.example.com): " PMA_DOMAIN </dev/tty
        PMA_DOMAIN="$(printf '%s' "${PMA_DOMAIN}" | tr '[:upper:]' '[:lower:]' | xargs)"
    fi
fi
[[ "${PMA_DOMAIN}" =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] \
    || fail "Invalid PMA_DOMAIN '${PMA_DOMAIN}'. Must be a valid lowercase FQDN."

if [[ -z "${PANEL_URL}" ]]; then
    if [[ -r /dev/tty ]]; then
        read -r -p "Panel base HTTPS URL (e.g. https://panel.example.com): " PANEL_URL </dev/tty
        PANEL_URL="$(printf '%s' "${PANEL_URL}" | sed -E 's#/+$##' | xargs)"
    fi
fi
[[ "${PANEL_URL}" =~ ^https://[a-zA-Z0-9.-]+(:[0-9]+)?$ ]] \
    || fail "Invalid PANEL_URL '${PANEL_URL}'. Must be an https:// base URL with no path."

if [[ -z "${NODE_ID}" ]]; then
    if [[ -r /dev/tty ]]; then
        read -r -p "HPanel Node ID (integer, e.g. 2): " NODE_ID </dev/tty
        NODE_ID="$(printf '%s' "${NODE_ID}" | xargs)"
    fi
fi
[[ "${NODE_ID}" =~ ^[1-9][0-9]*$ ]] \
    || fail "Invalid NODE_ID '${NODE_ID}'. Must be a positive integer."

if [[ -z "${CERTBOT_EMAIL}" ]]; then
    CERTBOT_EMAIL="admin@${PMA_DOMAIN#pma.}"
fi

# Resolve PANEL_PMA_SHARED_SECRET from env, hidden prompt, or existing /etc/hpanel-pma.ini
if [[ -z "${PMA_SHARED_SECRET}" ]]; then
    if [[ -f "${PMA_INI_PATH}" ]]; then
        existing_secret="$(awk -F'=' '/^[[:space:]]*shared_secret[[:space:]]*=/{sub(/^[^=]*=[[:space:]]*/, ""); gsub(/^["'\'']|["'\'']$/, ""); gsub(/[[:space:]]+$/, ""); print; exit}' "${PMA_INI_PATH}" || true)"
        if [[ -n "${existing_secret}" ]]; then
            input_secret="$(read_secret_hidden "Enter PANEL_PMA_SHARED_SECRET [hidden, leave blank to keep existing]: ")"
            if [[ -n "${input_secret}" ]]; then
                PMA_SHARED_SECRET="${input_secret}"
            else
                PMA_SHARED_SECRET="${existing_secret}"
            fi
        fi
    fi

    if [[ -z "${PMA_SHARED_SECRET}" ]]; then
        PMA_SHARED_SECRET="$(read_secret_hidden "Enter PANEL_PMA_SHARED_SECRET (hidden): ")"
    fi
fi

[[ -n "${PMA_SHARED_SECRET}" ]] || fail "PANEL_PMA_SHARED_SECRET cannot be empty."
if [[ "${PMA_SHARED_SECRET}" == *$'\n'* || "${PMA_SHARED_SECRET}" == *$'\r'* || "${PMA_SHARED_SECRET}" == *'"'* ]]; then
    fail "PANEL_PMA_SHARED_SECRET must not contain newlines or double quotes."
fi

# Ensure required runtime packages exist
export DEBIAN_FRONTEND=noninteractive
missing_pkgs=()
command -v curl >/dev/null 2>&1 || missing_pkgs+=(curl)
command -v nginx >/dev/null 2>&1 || missing_pkgs+=(nginx)
command -v certbot >/dev/null 2>&1 || missing_pkgs+=(certbot)
command -v php >/dev/null 2>&1 || missing_pkgs+=(php-cli)
if [[ ${#missing_pkgs[@]} -gt 0 ]]; then
    log "Installing missing packages: ${missing_pkgs[*]}"
    apt-get update -qq
    apt-get install -y -qq "${missing_pkgs[@]}"
fi

# Ensure PHP cURL/mbstring/mysql extensions exist if using packaged PHP-FPM
PHP_FPM_SOCK="$(find /run/php /var/run/php -maxdepth 1 -type s -name 'php*-fpm.sock' 2>/dev/null | sort -V | tail -n 1 || true)"
if [[ -z "${PHP_FPM_SOCK}" ]]; then
    log "No active PHP-FPM socket detected; installing php-fpm & php-mysql/curl/mbstring..."
    apt-get update -qq
    apt-get install -y -qq php-fpm php-mysql php-curl php-mbstring php-xml php-zip
    systemctl enable --now php*-fpm 2>/dev/null || true
    PHP_FPM_SOCK="$(find /run/php /var/run/php -maxdepth 1 -type s -name 'php*-fpm.sock' 2>/dev/null | sort -V | tail -n 1 || true)"
fi
[[ -n "${PHP_FPM_SOCK}" ]] || fail "Could not locate a PHP-FPM Unix socket under /run/php."

# Ensure shared ACME challenge directory exists (root:root 0755)
mkdir -p "${ACME_ROOT}/.well-known/acme-challenge"
chown -R root:root "${ACME_ROOT}"
chmod 0755 "${ACME_ROOT}" "${ACME_ROOT}/.well-known" "${ACME_ROOT}/.well-known/acme-challenge"

# 1. Download and checksum-verify phpMyAdmin (idempotent by version marker)
VERSION_FILE="${PMA_ROOT}/.hpanel-pma-version"
CURRENT_INSTALLED_VER=""
if [[ -f "${VERSION_FILE}" ]]; then
    CURRENT_INSTALLED_VER="$(cat "${VERSION_FILE}" 2>/dev/null || true)"
fi

if [[ "${CURRENT_INSTALLED_VER}" != "${PMA_VERSION}" || ! -f "${PMA_ROOT}/index.php" ]]; then
    TARBALL="phpMyAdmin-${PMA_VERSION}-all-languages.tar.gz"
    BASE_URL="https://files.phpmyadmin.net/phpMyAdmin/${PMA_VERSION}"
    WORK_TMP="$(mktemp -d)"
    trap 'rm -rf "${WORK_TMP}"' EXIT

    log "Downloading ${TARBALL}..."
    curl --proto '=https' --tlsv1.2 -fsSL "${BASE_URL}/${TARBALL}" -o "${WORK_TMP}/${TARBALL}"

    EXPECTED_HASH="${PMA_SHA256}"
    if [[ -z "${EXPECTED_HASH}" ]]; then
        log "Fetching official SHA-256 checksum for ${TARBALL}..."
        curl --proto '=https' --tlsv1.2 -fsSL "${BASE_URL}/${TARBALL}.sha256" -o "${WORK_TMP}/${TARBALL}.sha256"
        EXPECTED_HASH="$(awk '{print $1}' "${WORK_TMP}/${TARBALL}.sha256")"
    fi

    [[ "${EXPECTED_HASH}" =~ ^[a-fA-F0-9]{64}$ ]] \
        || fail "Invalid SHA-256 checksum format for ${TARBALL}: '${EXPECTED_HASH}'"

    log "Verifying SHA-256 checksum..."
    printf '%s  %s\n' "${EXPECTED_HASH}" "${WORK_TMP}/${TARBALL}" | sha256sum -c -

    log "Extracting phpMyAdmin ${PMA_VERSION}..."
    tar -xzf "${WORK_TMP}/${TARBALL}" -C "${WORK_TMP}"
    EXTRACTED_DIR="${WORK_TMP}/phpMyAdmin-${PMA_VERSION}-all-languages"
    [[ -d "${EXTRACTED_DIR}" ]] || fail "Extracted directory ${EXTRACTED_DIR} missing."

    mkdir -p "${PMA_ROOT}"
    find "${PMA_ROOT}" -mindepth 1 -maxdepth 1 ! -name 'tmp' -exec rm -rf {} +
    cp -a "${EXTRACTED_DIR}/." "${PMA_ROOT}/"
    rm -rf "${PMA_ROOT}/setup" "${PMA_ROOT}/examples"
    printf '%s' "${PMA_VERSION}" > "${VERSION_FILE}"

    rm -rf "${WORK_TMP}"
    trap - EXIT
else
    log "phpMyAdmin ${PMA_VERSION} already installed at ${PMA_ROOT}; updating configuration."
fi

mkdir -p "${PMA_ROOT}/tmp"
chown -R root:www-data "${PMA_ROOT}"
chmod 0755 "${PMA_ROOT}"
chown -R www-data:www-data "${PMA_ROOT}/tmp"
chmod 0750 "${PMA_ROOT}/tmp"

# 2. Write /var/www/pma/config.inc.php (Preserve blowfish_secret if already valid)
BLOWFISH_SECRET=""
if [[ -f "${PMA_ROOT}/config.inc.php" ]]; then
    BLOWFISH_SECRET="$(sed -n "s/.*\['blowfish_secret'\] = '\([^']*\)';.*/\1/p" "${PMA_ROOT}/config.inc.php" | head -n 1 || true)"
fi
if [[ ${#BLOWFISH_SECRET} -lt 32 ]]; then
    BLOWFISH_SECRET="$(openssl rand -hex 24)"
fi

cat > "${PMA_ROOT}/config.inc.php" <<EOF
<?php
declare(strict_types=1);

\$cfg['blowfish_secret'] = '${BLOWFISH_SECRET}';

\$i = 1;
\$cfg['Servers'][\$i]['auth_type'] = 'signon';
\$cfg['Servers'][\$i]['SignonSession'] = 'hpanel_pma';
\$cfg['Servers'][\$i]['SignonURL'] = '/signon.php';
\$cfg['Servers'][\$i]['LogoutURL'] = '${PANEL_URL}/pma/logout';
\$cfg['Servers'][\$i]['host'] = '127.0.0.1';
\$cfg['Servers'][\$i]['port'] = '3306';
\$cfg['Servers'][\$i]['connect_type'] = 'tcp';
\$cfg['Servers'][\$i]['compress'] = false;
\$cfg['Servers'][\$i]['AllowNoPassword'] = false;
\$cfg['Servers'][\$i]['AllowRoot'] = false;
\$cfg['Servers'][\$i]['hide_db'] = '^(information_schema|performance_schema|mysql|sys)$';

\$cfg['AllowArbitraryServer'] = false;
\$cfg['TempDir'] = '/var/www/pma/tmp';
\$cfg['SendErrorReports'] = 'never';
\$cfg['VersionCheck'] = false;
EOF
chown root:www-data "${PMA_ROOT}/config.inc.php"
chmod 0640 "${PMA_ROOT}/config.inc.php"
php -l "${PMA_ROOT}/config.inc.php" >/dev/null

# 3. Write /etc/hpanel-pma.ini (root:www-data 0640) outside webroot
rm -f "${PMA_ROOT}/signon_config.php"
INI_TMP="$(mktemp /etc/hpanel-pma.ini.XXXXXX)"
chmod 0640 "${INI_TMP}"
chown root:www-data "${INI_TMP}"
cat > "${INI_TMP}" <<EOF
; HPanel per-node phpMyAdmin SSO credentials (Node ${NODE_ID})
panel_url = "${PANEL_URL}"
node_id = "${NODE_ID}"
shared_secret = "${PMA_SHARED_SECRET}"
EOF
mv -f "${INI_TMP}" "${PMA_INI_PATH}"
chown root:www-data "${PMA_INI_PATH}"
chmod 0640 "${PMA_INI_PATH}"

# 4. Install signon.php into /var/www/pma/signon.php
LOCAL_SIGNON="${SCRIPT_DIR}/pma/signon.php"
if [[ -f "${LOCAL_SIGNON}" ]]; then
    cp "${LOCAL_SIGNON}" "${PMA_ROOT}/signon.php"
else
    log "Downloading signon.php from ${PANEL_URL}/deploy/pma/signon.php..."
    curl --proto '=https' --tlsv1.2 -fsSL "${PANEL_URL}/deploy/pma/signon.php" -o "${PMA_ROOT}/signon.php"
fi
chown root:www-data "${PMA_ROOT}/signon.php"
chmod 0640 "${PMA_ROOT}/signon.php"
php -l "${PMA_ROOT}/signon.php" >/dev/null

# 5. Write Nginx vhost & issue TLS certificate cleanly
write_http_vhost() {
    cat > "${NGINX_CONF}" <<EOF
server {
    listen 80;
    listen [::]:80;
    server_name ${PMA_DOMAIN};

    location ^~ /.well-known/acme-challenge/ {
        root ${ACME_ROOT};
        default_type text/plain;
        try_files \$uri =404;
    }

    root ${PMA_ROOT};
    index index.php;

    location ~ /\.(?!well-known) {
        deny all;
    }

    location ~* ^/(tmp|libraries|templates|setup|vendor)/ {
        deny all;
    }

    location = /config.inc.php {
        deny all;
    }

    location ~ \.php$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_pass unix:${PHP_FPM_SOCK};
    }
}
EOF
}

write_https_vhost() {
    local cert_dir="/etc/letsencrypt/live/${PMA_DOMAIN}"
    cat > "${NGINX_CONF}" <<EOF
server {
    listen 80;
    listen [::]:80;
    server_name ${PMA_DOMAIN};

    location ^~ /.well-known/acme-challenge/ {
        root ${ACME_ROOT};
        default_type text/plain;
        try_files \$uri =404;
    }

    location / {
        return 301 https://\$host\$request_uri;
    }
}

server {
    listen 443 ssl;
    listen [::]:443 ssl;
    http2 on;
    server_name ${PMA_DOMAIN};

    ssl_certificate ${cert_dir}/fullchain.pem;
    ssl_certificate_key ${cert_dir}/privkey.pem;
    ssl_protocols TLSv1.2 TLSv1.3;

    root ${PMA_ROOT};
    index index.php;

    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "strict-origin-when-cross-origin" always;

    location ^~ /.well-known/acme-challenge/ {
        root ${ACME_ROOT};
        default_type text/plain;
        try_files \$uri =404;
    }

    location ~ /\.(?!well-known) {
        deny all;
    }

    location ~* ^/(tmp|libraries|templates|setup|vendor)/ {
        deny all;
    }

    location = /config.inc.php {
        deny all;
    }

    location / {
        try_files \$uri \$uri/ /index.php?\$args;
    }

    location ~ \.php$ {
        try_files \$uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$document_root\$fastcgi_script_name;
        fastcgi_pass unix:${PHP_FPM_SOCK};
    }
}
EOF
}

ln -sf "${NGINX_CONF}" "${NGINX_LINK}"

if [[ "${SKIP_CERTBOT}" == "true" ]]; then
    write_http_vhost
    nginx -t
    systemctl reload nginx
else
    CERT_PATH="/etc/letsencrypt/live/${PMA_DOMAIN}/fullchain.pem"
    if [[ ! -f "${CERT_PATH}" ]]; then
        log "Configuring HTTP challenge vhost for ${PMA_DOMAIN}..."
        write_http_vhost
        nginx -t
        systemctl reload nginx

        log "Requesting Let's Encrypt certificate for ${PMA_DOMAIN}..."
        certbot certonly --webroot -w "${ACME_ROOT}" \
            -d "${PMA_DOMAIN}" \
            --non-interactive --agree-tos \
            -m "${CERTBOT_EMAIL}" \
            --keep-until-expiring
    fi

    log "Writing TLS Nginx vhost for ${PMA_DOMAIN}..."
    write_https_vhost
    nginx -t
    systemctl reload nginx
fi

# 6. Verify signon.php without a token returns HTTP 403
if [[ "${SKIP_CERTBOT}" == "true" ]]; then
    VERIFY_URL="http://${PMA_DOMAIN}/signon.php"
    RESOLVE_FLAG="--resolve ${PMA_DOMAIN}:80:127.0.0.1"
else
    VERIFY_URL="https://${PMA_DOMAIN}/signon.php"
    RESOLVE_FLAG="--resolve ${PMA_DOMAIN}:443:127.0.0.1"
fi

# shellcheck disable=SC2086
HTTP_STATUS="$(curl -ksS -o /dev/null -w '%{http_code}' ${RESOLVE_FLAG} "${VERIFY_URL}" || true)"
if [[ "${HTTP_STATUS}" != "403" ]]; then
    fail "Verification failed: expected HTTP 403 from ${VERIFY_URL} without token, got HTTP '${HTTP_STATUS}'."
fi

log "SUCCESS: phpMyAdmin ${PMA_VERSION} SSO verified on https://${PMA_DOMAIN} (HTTP ${HTTP_STATUS} without token)."
log "Next step in HPanel: edit Node #${NODE_ID} under Server Nodes, set phpMyAdmin URL to 'https://${PMA_DOMAIN}', and click 'Test phpMyAdmin'."
