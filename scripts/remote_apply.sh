#!/usr/bin/env bash
set -Eeuo pipefail

archive="${1:?archive required}"
expected_archive_sha="${2:?archive sha required}"
work_dir="${3:?work directory required}"
remote_root="${4:?remote root required}"
backup_root="${5:?backup root required}"
credential_file="${6:?credential file required}"
health_url="${7:?health URL required}"

[[ "$remote_root" == "/var/www/dung.pro" ]] || { echo "Unexpected remote root" >&2; exit 20; }
[[ "$work_dir" == /tmp/dung-pro-deploy-*/work ]] || { echo "Unexpected work directory" >&2; exit 21; }
[[ "$(readlink -f "$remote_root")" == "$remote_root" ]] || { echo "Remote root mismatch" >&2; exit 22; }
[[ "${DUNG_DEPLOY_APPROVAL_SHA256:-}" =~ ^[0-9A-Fa-f]{64}$ ]] || { echo "Approval hash missing" >&2; exit 23; }

actual_archive_sha="$(sha256sum "$archive" | awk '{print toupper($1)}')"
[[ "$actual_archive_sha" == "${expected_archive_sha^^}" ]] || { echo "Archive checksum mismatch" >&2; exit 24; }
actual_manifest_sha="$(sha256sum "$work_dir/deploy-manifest.json" | awk '{print toupper($1)}')"
[[ "$actual_manifest_sha" == "${DUNG_DEPLOY_APPROVAL_SHA256^^}" ]] || { echo "Approval does not match candidate" >&2; exit 25; }

cd "$work_dir"
sha256sum -c payload.sha256 >/dev/null

while IFS= read -r relative; do
  [[ -n "$relative" ]] || continue
  [[ "$relative" != /* && "$relative" != *".."* ]] || { echo "Unsafe deploy path" >&2; exit 26; }
  case "$relative" in
    devices.json|logs/*|.well-known/*|_backup_*/*|*.zip|.env|.env.*) echo "Persistent path in candidate" >&2; exit 27 ;;
  esac
done < deploy-files.txt

if [[ -s remote-baseline.sha256 ]]; then
  (cd "$remote_root" && sha256sum -c "$work_dir/remote-baseline.sha256") >/dev/null
fi
while IFS= read -r relative; do
  [[ -n "$relative" ]] || continue
  [[ ! -e "$remote_root/$relative" ]] || { echo "Added path already exists: $relative" >&2; exit 28; }
done < added-files.txt

while IFS= read -r php_file; do
  php -l "$php_file" >/dev/null
done < <(find "$work_dir/payload" -type f -name '*.php' | sort)
php -l "$work_dir/tools/migrate_employee_credentials.php" >/dev/null

if [[ "${DUNG_DEPLOY_PREFLIGHT_ONLY:-0}" == "1" ]]; then
  echo "Remote preflight passed; production was not changed"
  exit 0
fi

if [[ ! -s "$credential_file" ]]; then
  php "$work_dir/tools/migrate_employee_credentials.php" \
    --source-config="$remote_root/config.php" \
    --output="$credential_file"
fi
[[ -s "$credential_file" ]] || { echo "Credential migration failed" >&2; exit 29; }

deploy_id="$(date -u +%Y%m%dT%H%M%SZ)-${DUNG_DEPLOY_APPROVAL_SHA256:0:12}"
backup_dir="$backup_root/$deploy_id"
mkdir -p "$backup_dir/files"
chmod 700 "$backup_dir"
: > "$backup_dir/existing-files.txt"
: > "$backup_dir/added-files.txt"

rollback() {
  local relative
  while IFS= read -r relative; do
    [[ -n "$relative" ]] || continue
    install -D -m 0644 "$backup_dir/files/$relative" "$remote_root/$relative"
  done < "$backup_dir/existing-files.txt"
  while IFS= read -r relative; do
    [[ -n "$relative" ]] || continue
    [[ "$relative" != /* && "$relative" != *".."* ]] || continue
    rm -f -- "$remote_root/$relative"
  done < "$backup_dir/added-files.txt"
}

while IFS= read -r relative; do
  [[ -n "$relative" ]] || continue
  if [[ -f "$remote_root/$relative" ]]; then
    mkdir -p "$backup_dir/files/$(dirname "$relative")"
    cp -a "$remote_root/$relative" "$backup_dir/files/$relative"
    printf '%s\n' "$relative" >> "$backup_dir/existing-files.txt"
  else
    printf '%s\n' "$relative" >> "$backup_dir/added-files.txt"
  fi
done < deploy-files.txt

cp deploy-manifest.json "$backup_dir/deploy-manifest.json"
cp remote-baseline.sha256 "$backup_dir/remote-baseline.sha256"

if ! while IFS= read -r relative; do
  [[ -n "$relative" ]] || continue
  install -D -m 0644 "$work_dir/payload/$relative" "$remote_root/$relative"
done < deploy-files.txt; then
  rollback
  echo "File installation failed; rollback completed" >&2
  exit 30
fi

if ! curl -fsS --max-time 15 -o /dev/null "$health_url"; then
  rollback
  echo "Health check failed; rollback completed" >&2
  exit 31
fi

printf '%s\n' "$actual_manifest_sha" > "$backup_dir/APPROVAL_SHA256.txt"
echo "Deployment completed: $deploy_id"
