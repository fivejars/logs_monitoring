#!/usr/bin/env bash
#
# drush-healthcheck.sh - proves scheduled Drush execution works on this site.
#
# Runs "drush logs-monitoring:heartbeat" for every site. That command performs
# the actual checks (bootstrap, database query, entity query) and records a
# timestamp in Drupal State; this script only handles the things bash is good
# at: locking, timeouts, iterating over a multisite and reporting exit codes.
#
# The heartbeat write is the proof. If Drush is broken the timestamp never
# updates, /admin/reports/drush-monitoring starts answering 503 and your uptime
# monitor alerts. Nothing needs to push a failure anywhere.
#
# This wrapper is optional. A single-site install can call Drush from the
# crontab directly:
#
#   */15 * * * * flock -n /run/lock/lm-hb.lock timeout 120 \
#     /var/www/example.com/vendor/bin/drush logs-monitoring:heartbeat -q
#
# Exit codes:
#   0  all checks passed
#   1  a check failed (see stderr)
#   2  bad usage / configuration
#   3  another instance is already running
#
# Usage:
#   drush-healthcheck.sh [options]
#
# Options:
#   -r, --root PATH        Drupal project root (composer root). Required.
#   -d, --drush PATH       Drush binary. Required.
#   -s, --sites LIST       Comma/space separated site URIs. Required.
#                          "-" means a single-site run with no --uri.
#   -p, --ping-url URL     Dead-man's-switch URL, curled only when every site
#                          passed. "{site}" is replaced by the site URI, and is
#                          mandatory when checking more than one site.
#   -t, --timeout SECONDS  Per-command timeout. Default: 120
#   -c, --config FILE      Config file to source. Default: auto-detect.
#       --no-state         Run the checks but do not record the heartbeat.
#   -q, --quiet            Only output on failure.
#   -h, --help             Show this help.
#
# Environment variables:
#   DRUPAL_ROOT, DRUSH_BIN, DRUSH_HC_SITES, DRUSH_HC_PING_URL, DRUSH_HC_TIMEOUT
#
# Config file (first found wins, unless -c is given):
#   ./drush-healthcheck.conf
#   <script dir>/drush-healthcheck.conf
#   ~/.drush-healthcheck.conf
#   /etc/drush-healthcheck.conf
#
# DRUPAL_ROOT, DRUSH_BIN and DRUSH_HC_SITES have no defaults on purpose. This
# script used to guess them by probing for a docroot and a vendor directory,
# which is a coin flip on any host with more than one checkout - and guessing
# wrong means reporting a different site as healthy. Set them explicitly.

# This is a bash script, and "sh drush-healthcheck.sh" bypasses the shebang -
# leaving dash to report "Bad substitution" and "[[: not found" rather than
# anything about the site's health. Re-exec under bash instead of half-running.
# Kept POSIX so dash can read this far.
if [ -z "${BASH_VERSION:-}" ]; then
  if command -v bash >/dev/null 2>&1; then
    exec bash "$0" "$@"
  fi
  echo "drush-healthcheck.sh requires bash, which was not found." >&2
  exit 2
fi

set -uo pipefail

readonly SCRIPT_NAME="${0##*/}"
SCRIPT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
readonly SCRIPT_DIR

readonly HEARTBEAT_COMMAND="logs-monitoring:heartbeat"

DRUPAL_ROOT="${DRUPAL_ROOT:-}"
DRUSH_BIN="${DRUSH_BIN:-}"
SITES_RAW="${DRUSH_HC_SITES:-}"
PING_URL="${DRUSH_HC_PING_URL:-}"
TIMEOUT="${DRUSH_HC_TIMEOUT:-120}"
CONFIG_FILE=""
DO_STATE=1
QUIET=0

# ---------------------------------------------------------------------------
# Output helpers
# ---------------------------------------------------------------------------

log()  { [[ "${QUIET}" -eq 1 ]] || printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"; }
warn() { printf '%s [WARN] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >&2; }
err()  { printf '%s [FAIL] %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*" >&2; }
die()  { err "$1"; exit "${2:-1}"; }

# Prints the leading comment block, so --help cannot drift out of sync with it.
usage() {
  awk 'NR == 1 { next }
       /^#/ { sub(/^# ?/, ""); print; next }
       { exit }' "${BASH_SOURCE[0]}"
  exit "${1:-0}"
}

# ---------------------------------------------------------------------------
# Argument parsing
# ---------------------------------------------------------------------------

while [[ $# -gt 0 ]]; do
  case "$1" in
    -r|--root)       DRUPAL_ROOT="${2:-}"; shift 2 ;;
    -d|--drush)      DRUSH_BIN="${2:-}";   shift 2 ;;
    -s|--sites)      SITES_RAW="${2:-}";   shift 2 ;;
    -p|--ping-url)   PING_URL="${2:-}";    shift 2 ;;
    -t|--timeout)    TIMEOUT="${2:-}";     shift 2 ;;
    -c|--config)     CONFIG_FILE="${2:-}"; shift 2 ;;
    --no-state)      DO_STATE=0; shift ;;
    -q|--quiet)      QUIET=1;    shift ;;
    -h|--help)       usage 0 ;;
    *) err "Unknown option: $1"; usage 2 ;;
  esac
done

# ---------------------------------------------------------------------------
# Config file
# ---------------------------------------------------------------------------

if [[ -z "${CONFIG_FILE}" ]]; then
  for candidate in \
    "${PWD}/drush-healthcheck.conf" \
    "${SCRIPT_DIR}/drush-healthcheck.conf" \
    "${HOME:-/nonexistent}/.drush-healthcheck.conf" \
    "/etc/drush-healthcheck.conf"
  do
    [[ -r "${candidate}" ]] && { CONFIG_FILE="${candidate}"; break; }
  done
fi

if [[ -n "${CONFIG_FILE}" ]]; then
  [[ -r "${CONFIG_FILE}" ]] || die "Config file not readable: ${CONFIG_FILE}" 2
  # shellcheck disable=SC1090
  source "${CONFIG_FILE}"
  log "Config: ${CONFIG_FILE}"
fi

# ---------------------------------------------------------------------------
# Validate configuration
# ---------------------------------------------------------------------------

[[ "${TIMEOUT}" =~ ^[0-9]+$ ]] || die "Timeout must be an integer: ${TIMEOUT}" 2

[[ -n "${DRUPAL_ROOT}" ]] || die "DRUPAL_ROOT is not set. Pass --root or set it in a config file." 2
[[ -n "${DRUSH_BIN}" ]]   || die "DRUSH_BIN is not set. Pass --drush or set it in a config file." 2
[[ -n "${SITES_RAW}" ]]   || die "DRUSH_HC_SITES is not set. Pass --sites, or \"-\" for a single-site install." 2

[[ -d "${DRUPAL_ROOT}" ]] || die "Drupal root is not a directory: ${DRUPAL_ROOT}" 2
DRUPAL_ROOT="$(cd -- "${DRUPAL_ROOT}" && pwd -P)"

[[ -x "${DRUSH_BIN}" ]] || die "Drush binary is not executable: ${DRUSH_BIN}" 2

# Make it absolute while the original working directory still applies. We cd into
# DRUPAL_ROOT below, and a relative --drush would then resolve against that
# instead - passing the -x check here and failing to execute later, with the
# error coming from timeout rather than from anything mentioning the path.
DRUSH_BIN="$(cd -- "$(dirname -- "${DRUSH_BIN}")" && pwd -P)/$(basename -- "${DRUSH_BIN}")"
[[ -x "${DRUSH_BIN}" ]] || die "Drush binary is not executable: ${DRUSH_BIN}" 2

# Accept comma and/or whitespace separated values.
declare -a SITES=()
IFS=', ' read -r -a SITES <<< "${SITES_RAW}"
[[ ${#SITES[@]} -gt 0 ]] || die "No sites resolved. Pass --sites." 2

# One ping URL shared by several sites cannot say which site it is reporting on,
# so a healthy site would keep the switch green while another is dead.
if [[ -n "${PING_URL}" && ${#SITES[@]} -gt 1 && "${PING_URL}" != *'{site}'* ]]; then
  die "A multisite ping URL must contain {site}, otherwise one healthy site masks a broken one." 2
fi

# ---------------------------------------------------------------------------
# Locking (avoid overlapping cron runs)
# ---------------------------------------------------------------------------

# Not /tmp: the name is derived from the root path, so it is predictable, and in
# a world-writable directory another local user could hold the lock forever or
# symlink it somewhere destructive. Prefer a runtime dir owned by this user.
LOCK_DIR="${XDG_RUNTIME_DIR:-}"
if [[ -z "${LOCK_DIR}" || ! -d "${LOCK_DIR}" ]]; then
  LOCK_DIR="${DRUPAL_ROOT}/.drush-healthcheck"
fi
mkdir -p -m 0700 "${LOCK_DIR}" 2>/dev/null || die "Cannot create lock directory: ${LOCK_DIR}" 2

LOCK_ID="$(printf '%s' "${DRUPAL_ROOT}" | cksum | cut -d' ' -f1)"
LOCK_PATH="${LOCK_DIR}/${SCRIPT_NAME}.${LOCK_ID}.lock"

if command -v flock >/dev/null 2>&1; then
  exec 9>"${LOCK_PATH}" || die "Cannot open lock file: ${LOCK_PATH}" 2
  flock -n 9 || die "Another instance is already running (${LOCK_PATH})" 3
else
  # No flock (macOS, minimal images): fall back to a directory lock, clearing
  # one that is older than an hour so a killed run cannot block forever.
  if ! mkdir "${LOCK_PATH}" 2>/dev/null; then
    if find "${LOCK_PATH}" -maxdepth 0 -mmin +60 2>/dev/null | grep -q .; then
      warn "Clearing stale lock: ${LOCK_PATH}"
      rmdir "${LOCK_PATH}" 2>/dev/null || true
      mkdir "${LOCK_PATH}" 2>/dev/null || die "Could not acquire lock: ${LOCK_PATH}" 3
    else
      die "Another instance is already running (${LOCK_PATH})" 3
    fi
  fi
  trap 'rmdir "${LOCK_PATH}" 2>/dev/null || true' EXIT INT TERM
fi

# ---------------------------------------------------------------------------
# Command runner
# ---------------------------------------------------------------------------

# Prefer `timeout` when available so a hung database never wedges cron.
if command -v timeout >/dev/null 2>&1; then
  run() { timeout --signal=TERM --kill-after=10s "${TIMEOUT}s" "$@"; }
else
  run() { "$@"; }
fi

# drush_run <site-uri-or-dash> <drush args...>
drush_run() {
  local site="$1"; shift
  if [[ "${site}" == "-" ]]; then
    run "${DRUSH_BIN}" "$@"
  else
    run "${DRUSH_BIN}" --uri="${site}" "$@"
  fi
}

do_ping() {
  local site="$1" url="${PING_URL}"
  [[ -n "${url}" ]] || return 0
  command -v curl >/dev/null 2>&1 || { warn "curl not found; skipping ping"; return 0; }
  url="${url//\{site\}/${site}}"
  curl -fsS --max-time 15 --retry 3 --retry-delay 2 "${url}" >/dev/null 2>&1 \
    || warn "Heartbeat ping failed for ${site}"
}

# ---------------------------------------------------------------------------
# Checks
# ---------------------------------------------------------------------------

cd -- "${DRUPAL_ROOT}" || die "Cannot cd into ${DRUPAL_ROOT}" 2

log "Root:    ${DRUPAL_ROOT}"
log "Drush:   ${DRUSH_BIN}"
log "Sites:   ${SITES[*]}"

# Does the binary execute at all? No bootstrap, no database. This is what
# catches a broken vendor/, an autoload mismatch or a PHP fatal such as an
# incompatible Drush/Symfony pair - none of which would produce a useful error
# message from a bootstrapping command.
if ! version_out="$(run "${DRUSH_BIN}" version --format=string 2>&1)"; then
  die "Drush binary failed to execute.
  binary: ${DRUSH_BIN}
  run in: ${DRUPAL_ROOT}
${version_out}"
fi
log "Drush version: ${version_out}"

declare -a HEARTBEAT_ARGS=("${HEARTBEAT_COMMAND}")
[[ "${DO_STATE}" -eq 0 ]] && HEARTBEAT_ARGS+=("--no-state")

FAILED=0
declare -a FAILED_SITES=()
declare -a PASSED_SITES=()

for site in "${SITES[@]}"; do
  label="${site}"
  [[ "${site}" == "-" ]] && label="(default)"

  # Everything else - bootstrap, database query, entity query and the
  # heartbeat write - happens inside this single command, so a site costs one
  # Drupal bootstrap rather than one per check.
  if ! out="$(drush_run "${site}" "${HEARTBEAT_ARGS[@]}" 2>&1)"; then
    err "${label}: ${HEARTBEAT_COMMAND} failed:
${out}"
    FAILED=1; FAILED_SITES+=("${label}"); continue
  fi

  log "${label}: OK${out:+ - ${out}}"
  PASSED_SITES+=("${site}")
done

# Ping only once the whole run is known to be clean. Pinging inside the loop
# would report healthy for a site that passed while a later site was failing,
# which is exactly the blind spot an external dead man's switch exists to
# remove.
if [[ "${FAILED}" -ne 0 ]]; then
  err "Healthcheck FAILED for: ${FAILED_SITES[*]}"
  [[ -n "${PING_URL}" ]] && log "Skipping ping: not every site passed."
  exit 1
fi

for site in "${PASSED_SITES[@]}"; do
  do_ping "${site}"
done

log "All sites healthy (${#SITES[@]})"
exit 0
