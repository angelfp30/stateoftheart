#!/bin/bash
# Install root:root 0755 at /usr/local/libexec/stateoftheart-web-analysis.
# Root executes only fixed systemd actions; Laravel always runs as the worker.
set -euo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin
export LC_ALL=C
umask 0077
RUN="${1:-}"
[[ "$RUN" =~ ^[1-9][0-9]{0,8}$ ]]
[[ "${TRIAL_RELEASE_SHA:-}" =~ ^[a-f0-9]{40}$ ]]
[[ "${TRIAL_AUTHORIZATION_SHA256:-}" =~ ^[a-f0-9]{64}$ ]]
APP="/var/www/stateoftheart/releases/$TRIAL_RELEASE_SHA"
[[ "$(realpath "$APP")" == "$APP" ]]
DOCUMENT="stateoftheart-document@$RUN.service"
SCIENCE="stateoftheart-science@$RUN.service"
SUPERVISOR="stateoftheart-web-analysis@$RUN.service"
STEP=''
cleanup() {
  local status=$?
  trap - EXIT
  # Termination is local, never proof of remote cancellation or a recover/replay.
  if [[ -n "$STEP" ]]; then
    if systemctl stop "$STEP"; then :; else status=1; fi
  fi
  for unit in "$DOCUMENT" "$SCIENCE"; do
    if systemctl stop "$unit"; then :; else status=1; fi
  done
  exit "$status"
}
# Never take over an already active/failed experiment.
for unit in "$DOCUMENT" "$SCIENCE"; do
  [[ " $(systemctl show --value -p BindsTo "$unit") " == *" $SUPERVISOR "* ]]
  [[ "$(systemctl show --value -p ActiveState "$unit")" == inactive ]]
  [[ "$(systemctl show --value -p MainPID "$unit")" == 0 ]]
  [[ "$(realpath "$(systemctl show --value -p WorkingDirectory "$unit")")" == "$APP" ]]
done
# Exclusive host supervisor; the lock path and script are administrator-owned.
exec 9>/run/stateoftheart-web-analysis.lock
flock -n 9
trap cleanup EXIT
trap 'exit 1' TERM INT HUP
DOC_STARTED=0
DOC_STOPPED=0
DOC_INVOCATION=''
DOC_CGROUP=''
DOC_STOP_RESULT=''
DOC_STOP_STATUS=''
# A deliberate SIGKILL stop may leave Result=signal/ActiveState=failed.
# Accept only the exact stopped invocation and immutable stop outcome, never a live group.
document_stopped() {
  [[ "$(systemctl show --value -p MainPID "$DOCUMENT")" == 0 ]]
  [[ "$(systemctl show --value -p InvocationID "$DOCUMENT")" == "$DOC_INVOCATION" ]]
  [[ "$(systemctl show --value -p Result "$DOCUMENT")" == "$DOC_STOP_RESULT" ]]
  [[ "$(systemctl show --value -p ExecMainStatus "$DOCUMENT")" == "$DOC_STOP_STATUS" ]]
  local state
  state=$(systemctl show --value -p ActiveState "$DOCUMENT")
  [[ "$state" == inactive || "$state" == failed ]]
  if [[ -d "/sys/fs/cgroup$DOC_CGROUP" ]]; then
    grep -qx 'populated 0' "/sys/fs/cgroup$DOC_CGROUP/cgroup.events"
  fi
}
SCI_STARTED=0
END=$((SECONDS + 15000))
while (( SECONDS < END )); do
  if [[ "$DOC_STOPPED" == 1 ]]; then
    document_stopped
  else
    [[ "$(systemctl show --value -p ActiveState "$DOCUMENT")" != failed ]]
  fi
  [[ "$(systemctl show --value -p ActiveState "$SCIENCE")" != failed ]]
  # Existing runtime accepts exactly this transient name. No LoadCredential: the step has no HTTP.
  PHASE=wait
  if [[ "$DOC_STARTED" == 1 ]]; then PHASE=document; fi
  if [[ "$SCI_STARTED" == 1 ]]; then PHASE=science; fi
  STEP="stateoftheart-trial-$(cat /proc/sys/kernel/random/uuid | tr -d '-' | cut -c1-24).service"
  RESULT=$(systemd-run --quiet --wait --pipe --collect --service-type=exec --unit="$STEP" \
    --property="BindsTo=$SUPERVISOR" --property="After=$SUPERVISOR" \
    --property=User=stateoftheart-worker --property=Group=stateoftheart-runtime \
    --property="WorkingDirectory=$APP" --property=NoNewPrivileges=yes \
    --property=CapabilityBoundingSet= --property=AmbientCapabilities= \
    --property=ProtectSystem=strict --property=ProtectControlGroups=yes \
    --property=ProtectKernelTunables=yes --property=ProtectKernelModules=yes \
    --property=PrivateTmp=yes --property=UMask=0007 --property=KillMode=control-group \
    --property=SendSIGKILL=yes --property=TimeoutStopSec=1s --property=RuntimeMaxSec=90s \
    --property='ReadWritePaths=/var/www/stateoftheart/shared/storage /etc/stateoftheart/file-search-trial/state.jsonl' \
    --setenv=STATEOFTHEART_PG_CHECK_MS=250 \
    /usr/bin/php "$APP/artisan" file-search:web-step --run="$RUN" \
    --authorization-sha256="$TRIAL_AUTHORIZATION_SHA256" --operator=stateoftheart-worker --phase="$PHASE")
  STEP=''
  case "$RESULT" in
    wait) [[ "$DOC_STARTED" == 0 && "$SCI_STARTED" == 0 ]] ;;
    busy)
      if [[ "$SCI_STARTED" == 1 ]]; then
        [[ "$(systemctl show --value -p ActiveState "$SCIENCE")" == active ]]
      else
        [[ "$DOC_STARTED" == 1 && "$(systemctl show --value -p ActiveState "$DOCUMENT")" == active ]]
      fi ;;
    document)
      [[ "$SCI_STARTED" == 0 ]]
      if [[ "$DOC_STARTED" == 0 ]]; then
        systemctl start "$DOCUMENT"
        DOC_INVOCATION=$(systemctl show --value -p InvocationID "$DOCUMENT")
        DOC_CGROUP=$(systemctl show --value -p ControlGroup "$DOCUMENT")
        [[ "$DOC_INVOCATION" =~ ^[a-f0-9]{32}$ ]]
        [[ "$DOC_CGROUP" == /system.slice/* && "$DOC_CGROUP" != *..* ]]
        DOC_STARTED=1
      else
        [[ "$(systemctl show --value -p ActiveState "$DOCUMENT")" == active ]]
      fi ;;
    science)
      [[ "$DOC_STARTED" == 1 ]]
      if [[ "$DOC_STOPPED" == 0 ]]; then
        # A failure BEFORE our stop is unexpected, even when the canonical phase advanced.
        [[ "$(systemctl show --value -p ActiveState "$DOCUMENT")" == active ]]
        [[ "$(systemctl show --value -p InvocationID "$DOCUMENT")" == "$DOC_INVOCATION" ]]
        systemctl stop "$DOCUMENT"
        DOC_STOP_RESULT=$(systemctl show --value -p Result "$DOCUMENT")
        DOC_STOP_STATUS=$(systemctl show --value -p ExecMainStatus "$DOCUMENT")
        [[ "$DOC_STOP_RESULT:$DOC_STOP_STATUS" == success:0 || "$DOC_STOP_RESULT:$DOC_STOP_STATUS" == signal:9 ]]
        document_stopped
        DOC_STOPPED=1
      fi
      if [[ "$SCI_STARTED" == 0 ]]; then
        systemctl start "$SCIENCE"
        SCI_STARTED=1
      else
        [[ "$(systemctl show --value -p ActiveState "$SCIENCE")" == active ]]
      fi ;;
    done) printf 'products_verified run=%s\n' "$RUN"; exit 0 ;;
    *) printf 'web_execution_halted run=%s\n' "$RUN" >&2; exit 1 ;;
  esac
  sleep 10
done
exit 1
