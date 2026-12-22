#!/usr/bin/env bash
# ==============================================================================
# Radio CRM - Safe Server Uninstaller
#
# Local usage:
#   sudo /opt/suitecrm/uninstall_radio_crm.sh
#   sudo /opt/suitecrm/uninstall_radio_crm.sh --yes
#   sudo /opt/suitecrm/uninstall_radio_crm.sh --yes --purge-all
#
# 1-Line remote usage:
#   curl -fsSL https://raw.githubusercontent.com/userxan/Radio-suitecrm/master/uninstall_radio_crm.sh | sudo bash -s -- --yes
# ==============================================================================
set -euo pipefail

TARGET_DIR="/opt/suitecrm"
WEB_ROOT="/var/www/html"
EXPORT_DIR="/srv/myriad_exports"
BACKUP_DIR="/srv/radio_crm_backups"
ASSUME_YES=0
PURGE_ALL=0
SKIP_BACKUP=0

usage() {
    cat << 'EOF'
Radio CRM — Uninstaller

Usage:
  sudo ./uninstall_radio_crm.sh [OPTIONS]

Options:
  -y, --yes               Skip interactive confirmation prompt
      --purge-all         Also delete /srv/myriad_exports and /srv/radio_crm_backups
                          (by default, backups and Myriad exports are preserved)
      --no-backup         Skip taking a final pre-uninstall database snapshot
      --target-dir PATH   Radio CRM repository path (default: /opt/suitecrm)
  -h, --help              Show this help message and exit

Examples:
  # Interactive uninstall (creates a final backup & preserves /srv/radio_crm_backups):
  sudo /opt/suitecrm/uninstall_radio_crm.sh

  # Non-interactive uninstall (1-line command, keeps backups & Myriad exports):
  curl -fsSL https://raw.githubusercontent.com/userxan/Radio-suitecrm/master/uninstall_radio_crm.sh | sudo bash -s -- --yes

  # Complete wipe (removes containers, DB volume, app files, exports & backups):
  curl -fsSL https://raw.githubusercontent.com/userxan/Radio-suitecrm/master/uninstall_radio_crm.sh | sudo bash -s -- --yes --purge-all
EOF
}

while [ $# -gt 0 ]; do
    case "$1" in
        -y|--yes)
            ASSUME_YES=1
            shift
            ;;
        --purge-all)
            PURGE_ALL=1
            shift
            ;;
        --no-backup)
            SKIP_BACKUP=1
            shift
            ;;
        --target-dir)
            if [ $# -lt 2 ]; then
                echo "ERROR: --target-dir requires a directory path." >&2
                exit 1
            fi
            TARGET_DIR="$2"
            shift 2
            ;;
        -h|--help)
            usage
            exit 0
            ;;
        *)
            echo "ERROR: Unknown option '$1'. Run with --help for usage." >&2
            exit 1
            ;;
    esac
done

if [ "$(id -u)" -ne 0 ]; then
    echo "ERROR: Please run as root or with sudo:" >&2
    echo "  sudo ${0} --yes" >&2
    exit 1
fi

echo "=================================================================="
echo "  Radio CRM — Server Uninstaller"
echo "=================================================================="
echo "  Repository Dir : ${TARGET_DIR}"
echo "  SuiteCRM Root  : ${WEB_ROOT}"
if [ "${PURGE_ALL}" -eq 1 ]; then
    echo "  Exports/Backups: WILL BE DELETED (${EXPORT_DIR}, ${BACKUP_DIR})"
else
    echo "  Exports/Backups: PRESERVED (${EXPORT_DIR}, ${BACKUP_DIR})"
fi
echo "=================================================================="

if [ "${ASSUME_YES}" -ne 1 ]; then
    if [ ! -t 0 ]; then
        echo "ERROR: Non-interactive stdin detected without --yes." >&2
        echo "Re-run with: ... | sudo bash -s -- --yes" >&2
        exit 1
    fi
    printf "Type 'UNINSTALL' to permanently remove Radio CRM containers, database volume, and web files: "
    read -r CONFIRM
    if [ "${CONFIRM}" != "UNINSTALL" ]; then
        echo "Aborted. Nothing was modified."
        exit 0
    fi
fi

# 1. Final safety backup before tearing down MariaDB (unless --purge-all or --no-backup)
if [ "${PURGE_ALL}" -eq 0 ] && [ "${SKIP_BACKUP}" -eq 0 ]; then
    if [ -x "${TARGET_DIR}/scripts/backup.sh" ] && command -v docker >/dev/null 2>&1 && docker ps --format '{{.Names}}' | grep -qx 'radio_crm_mariadb'; then
        echo "[1/5] Creating final safety snapshot in ${BACKUP_DIR}..."
        "${TARGET_DIR}/scripts/backup.sh" pre_uninstall || echo "  ! Warning: pre-uninstall backup could not complete; continuing..."
    else
        echo "[1/5] Skipping pre-uninstall DB snapshot (database container not running)."
    fi
else
    echo "[1/5] Skipping pre-uninstall DB snapshot."
fi

# 2. Stop and remove Radio CRM Docker Compose stack, containers, and DB volume
echo "[2/5] Stopping and removing Radio CRM Docker containers and volumes..."
if command -v docker >/dev/null 2>&1; then
    if [ -f "${TARGET_DIR}/docker-compose.yml" ] && docker compose version >/dev/null 2>&1; then
        (cd "${TARGET_DIR}" && docker compose down -v --rmi local --remove-orphans) || true
    fi
    for cname in radio_crm_web radio_crm_mariadb; do
        if docker ps -a --format '{{.Names}}' | grep -qx "${cname}"; then
            docker rm -f "${cname}" >/dev/null 2>&1 || true
        fi
    done
    for vname in suitecrm_mariadb_data mariadb_data; do
        if docker volume ls --format '{{.Name}}' | grep -qx "${vname}"; then
            docker volume rm "${vname}" >/dev/null 2>&1 || true
        fi
    done
else
    echo "  = Docker not installed; skipping container teardown."
fi

# 3. Remove scheduled Radio CRM backup cron entries if present
echo "[3/5] Cleaning up scheduled Radio CRM cron entries..."
rm -f /etc/cron.d/radio-crm-backup /etc/cron.daily/radio-crm-backup 2>/dev/null || true
if crontab -l >/dev/null 2>&1; then
    EXISTING_CRON="$(crontab -l 2>/dev/null || true)"
    if printf '%s
' "${EXISTING_CRON}" | grep -q "${TARGET_DIR}/scripts/backup.sh"; then
        printf '%s
' "${EXISTING_CRON}" | grep -v "${TARGET_DIR}/scripts/backup.sh" | crontab - || true
    fi
fi

# 4. Remove SuiteCRM web root (/var/www/html) and repository directory (/opt/suitecrm)
echo "[4/5] Removing SuiteCRM application files..."
if [ -d "${WEB_ROOT}" ]; then
    if [ -f "${WEB_ROOT}/bin/console" ] || [ -f "${WEB_ROOT}/public/legacy/suitecrm_version.php" ]; then
        rm -rf "${WEB_ROOT:?}"/* "${WEB_ROOT:?}"/.[!.]* "${WEB_ROOT:?}"/..?* 2>/dev/null || true
        rmdir "${WEB_ROOT}" 2>/dev/null || true
        echo "  = Removed SuiteCRM files from ${WEB_ROOT}"
    else
        echo "  = Skipping ${WEB_ROOT} (does not appear to be a SuiteCRM installation)."
    fi
fi

if [ -d "${TARGET_DIR}" ] && [ "${TARGET_DIR}" != "/" ]; then
    cd /
    rm -rf "${TARGET_DIR}"
    echo "  = Removed repository directory ${TARGET_DIR}"
fi

# 5. Handle Myriad exports and backups
if [ "${PURGE_ALL}" -eq 1 ]; then
    echo "[5/5] Purging Myriad export and backup directories (--purge-all)..."
    rm -rf "${EXPORT_DIR}" "${BACKUP_DIR}"
    echo "  = Removed ${EXPORT_DIR} and ${BACKUP_DIR}"
else
    echo "[5/5] Preserved data directories:"
    [ -d "${BACKUP_DIR}" ] && echo "  = Backups kept at: ${BACKUP_DIR}" || true
    [ -d "${EXPORT_DIR}" ] && echo "  = Myriad exports kept at: ${EXPORT_DIR}" || true
fi

echo "=================================================================="
echo "  ✓ Radio CRM has been uninstalled."
echo "  (Docker Engine itself was left intact.)"
echo "=================================================================="
