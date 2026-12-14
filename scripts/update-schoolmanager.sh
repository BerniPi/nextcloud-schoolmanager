#!/usr/bin/env bash
set -euo pipefail

REF="${1:-main}"
REPO="BerniPi/nextcloud-schoolmanager"
URL="https://codeload.github.com/${REPO}/tar.gz/${REF}"
CUSTOM_APPS_DIR="/var/lib/docker/volumes/nextcloud_aio_nextcloud/_data/custom_apps"
TARGET_DIR="${CUSTOM_APPS_DIR}/schoolmanager"
BACKUP_DIR="${CUSTOM_APPS_DIR}/.schoolmanager.bak.$$"
CONTAINER="nextcloud-aio-nextcloud"

TMP_DIR="$(mktemp -d)"
cleanup() {
  rm -rf "${TMP_DIR}" "${BACKUP_DIR}"
}
trap cleanup EXIT

echo "==> Lade ${REPO} (${REF}) von GitHub ..."
curl -fsSL "${URL}" -o "${TMP_DIR}/repo.tar.gz"
tar -xzf "${TMP_DIR}/repo.tar.gz" -C "${TMP_DIR}"

SRC_DIR="$(find "${TMP_DIR}" -mindepth 2 -maxdepth 2 -type d -name 'schoolmanager' | head -n 1)"
if [[ -z "${SRC_DIR}" || ! -f "${SRC_DIR}/appinfo/info.xml" || ! -f "${SRC_DIR}/js/schoolmanager-main.js" ]]; then
  echo "Fehler: Ungültige Paketstruktur (appinfo/info.xml oder js/schoolmanager-main.js fehlt)." >&2
  exit 1
fi

STAGE_DIR="${TMP_DIR}/stage"
mkdir -p "${STAGE_DIR}"
for sub in appinfo css img js lib templates; do
  if [[ -d "${SRC_DIR}/${sub}" ]]; then
    cp -a "${SRC_DIR}/${sub}" "${STAGE_DIR}/"
  fi
done

if [[ -d "${TARGET_DIR}" ]]; then
  mv "${TARGET_DIR}" "${BACKUP_DIR}"
fi

if ! mv "${STAGE_DIR}" "${TARGET_DIR}"; then
  echo "Fehler beim Verschieben nach ${TARGET_DIR}, stelle Backup wieder her ..." >&2
  if [[ -d "${BACKUP_DIR}" ]]; then
    mv "${BACKUP_DIR}" "${TARGET_DIR}"
  fi
  exit 1
fi

echo "==> Setze Berechtigungen und prüfe PHP-Syntax ..."
docker exec "${CONTAINER}" chown -R www-data:www-data /var/www/html/custom_apps/schoolmanager
if ! docker exec "${CONTAINER}" find /var/www/html/custom_apps/schoolmanager -name '*.php' -exec php -l {} +; then
  echo "Fehler: PHP-Syntaxfehler erkannt, stelle Backup wieder her ..." >&2
  rm -rf "${TARGET_DIR}"
  if [[ -d "${BACKUP_DIR}" ]]; then
    mv "${BACKUP_DIR}" "${TARGET_DIR}"
    docker exec "${CONTAINER}" chown -R www-data:www-data /var/www/html/custom_apps/schoolmanager
  fi
  exit 1
fi

rm -rf "${BACKUP_DIR}"

echo "==> Führe Nextcloud occ upgrade aus ..."
docker exec --user www-data "${CONTAINER}" php occ upgrade

echo "==> Aktive App-Version:"
docker exec --user www-data "${CONTAINER}" php occ app:list | grep -i schoolmanager || true
echo "==> Fertig."
