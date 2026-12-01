#!/bin/bash
# CI ONLY: installed root-owned before execution; refuses an existing application.
set -Eeuo pipefail
umask 0022
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C
[[ "$(id -u)" == 0 && "$(cat /proc/1/comm)" == systemd ]]
[[ "${1:-}" == normal || "${1:-}" == loss-document || "${1:-}" == loss-science ]]
SCENARIO=$1
FIXTURE=$(dirname "$(realpath "$0")")
[[ "$FIXTURE" == /run/stateoftheart-web-fixture-* ]]
[[ "$(stat -c %u "$FIXTURE")" == 0 && "$(stat -c %a "$FIXTURE")" == 700 ]]
# Never run on EC2 or a developer installation, even by mistake.
[[ ! -e /var/www/stateoftheart && ! -e /etc/stateoftheart ]]
RUN=$((10000000 + RANDOM))
SHA=$(printf '%s' "$FIXTURE/$RUN" | sha1sum | cut -d' ' -f1)
APP=/var/www/stateoftheart/releases/$SHA
STORAGE=/var/www/stateoftheart/shared/storage
SUP=stateoftheart-web-analysis@$RUN.service
DOC=stateoftheart-document@$RUN.service
SCI=stateoftheart-science@$RUN.service
CG_DOCUMENT=''
CG_SCIENCE=''
BASE_CREATED=0
ETC_CREATED=0
UNITS=()
cleanup() {
  local rc=$?
  trap - EXIT
  for unit in "${UNITS[@]}"; do systemctl stop "$unit" || rc=1; done
  # Preserve only bounded lifecycle properties/journal, never fixture contents.
  for unit in "${UNITS[@]}"; do
    systemctl show "$unit" -p Id -p InvocationID -p ActiveState -p Result -p MainPID -p ExecMainStatus -p BindsTo -p ControlGroup -p KillMode
    journalctl -u "$unit" --no-pager -n 20 -o cat
    rm -- "/run/systemd/system/$unit"
    systemctl reset-failed "$unit" >/dev/null 2>&1 || : # teardown only, never validation
  done
  systemctl daemon-reload
  if [[ "$BASE_CREATED" == 1 ]]; then rm -rf -- /var/www/stateoftheart; fi
  if [[ "$ETC_CREATED" == 1 ]]; then rm -rf -- /etc/stateoftheart; fi
  exit "$rc"
}
trap cleanup EXIT
mkdir /var/www/stateoftheart
BASE_CREATED=1
mkdir /etc/stateoftheart
ETC_CREATED=1
if ! getent group stateoftheart-runtime >/dev/null; then
  groupadd --non-unique --gid "$(id -g stateoftheart-worker)" stateoftheart-runtime
fi
[[ "$(id -u stateoftheart-worker)" != 0 ]]
install -d -m 0755 "$APP" /var/www/stateoftheart/shared /etc/stateoftheart/file-search-trial
# mkdir ancestors inherit root 0755, no worker-writable executable or parents.
install -d -o root -g stateoftheart-runtime -m 2770 "$STORAGE"
install -o root -g root -m 0644 "$FIXTURE/step.php" "$APP/artisan"
install -o root -g stateoftheart-runtime -m 0660 /dev/null /etc/stateoftheart/file-search-trial/state.jsonl
# Reproduce FPM's supplemental runtime GID: group membership must not grant ledger access.
LEDGER=/etc/stateoftheart/file-search-trial/state.jsonl
setfacl --set="u::rw-,u:stateoftheart-worker:rw-,u:www-data:---,g::---,m::rw-,o::---" "$LEDGER"
setpriv --reuid="$(id -u stateoftheart-worker)" --regid="$(id -g stateoftheart-worker)" --clear-groups -- /usr/bin/test -r "$LEDGER"
setpriv --reuid="$(id -u stateoftheart-worker)" --regid="$(id -g stateoftheart-worker)" --clear-groups -- /usr/bin/test -w "$LEDGER"
setpriv --reuid="$(id -u www-data)" --regid="$(id -g www-data)" --groups="$(id -g www-data),$(id -g stateoftheart-worker)" -- /usr/bin/test ! -r "$LEDGER"
setpriv --reuid="$(id -u www-data)" --regid="$(id -g www-data)" --groups="$(id -g www-data),$(id -g stateoftheart-worker)" -- /usr/bin/test ! -w "$LEDGER"
[[ "$(stat -c %a "$LEDGER")" == 660 ]]
printf 'synthetic_ledger_acl_isolation_verified\n'
getfacl --absolute-names --numeric "$LEDGER"
printf document > "$STORAGE/target"
chmod 0644 "$STORAGE/target"
printf 'TRIAL_RELEASE_SHA=%s\nTRIAL_AUTHORIZATION_SHA256=%064d\n' "$SHA" 0 > "/etc/stateoftheart/web-analysis-$RUN.env"
chmod 0600 "/etc/stateoftheart/web-analysis-$RUN.env"
for kind in document science; do
  unit=stateoftheart-$kind@$RUN.service
  [[ ! -e /run/systemd/system/$unit && ! -L /run/systemd/system/$unit && ! -e /etc/systemd/system/$unit && ! -L /etc/systemd/system/$unit ]]
  cat > "/run/systemd/system/$unit" <<UNIT
[Unit]
BindsTo=$SUP
After=$SUP
[Service]
Type=exec
User=stateoftheart-worker
Group=stateoftheart-runtime
WorkingDirectory=$APP
ExecStart=/usr/bin/php $APP/artisan --fixture-worker=$kind
KillMode=control-group
KillSignal=SIGKILL
SendSIGKILL=yes
TimeoutStopSec=1s
NoNewPrivileges=yes
CapabilityBoundingSet=
AmbientCapabilities=
ProtectSystem=strict
ReadWritePaths=$STORAGE
IPAddressDeny=any
UMask=0007
UNIT
  UNITS+=("$unit")
done
# Use the exact production executable already installed and verified by CI.
# Keep temporary fixture data private; do not execute scripts from /run.
[[ ! -L /usr/local/libexec/stateoftheart-web-analysis ]]
[[ "$(stat -c %u:%g:%a /usr/local/libexec/stateoftheart-web-analysis)" == 0:0:755 ]]
cmp "$FIXTURE/supervisor.sh" /usr/local/libexec/stateoftheart-web-analysis
[[ ! -e /run/systemd/system/$SUP && ! -L /run/systemd/system/$SUP && ! -e /etc/systemd/system/$SUP && ! -L /etc/systemd/system/$SUP ]]
install -o root -g root -m 0644 "$FIXTURE/supervisor.service" "/run/systemd/system/$SUP"
printf '\nIPAddressDeny=any\n' >> "/run/systemd/system/$SUP"
UNITS+=("$SUP")
systemd-analyze verify "/run/systemd/system/$SUP" "/run/systemd/system/$DOC" "/run/systemd/system/$SCI"
systemctl daemon-reload
wait_for() {
  local end=$((SECONDS+35))
  until "$@"; do [[ "$SECONDS" -lt "$end" ]]; sleep 0.1; done
}
worker_ready() { [[ -f "$STORAGE/$1.pids" && "$(wc -l < "$STORAGE/$1.pids")" == 2 ]]; }
state_is() { [[ "$(systemctl show --value -p ActiveState "$1")" == "$2" ]]; }
assert_gone() {
  local kind=$1 pid
  [[ "$(systemctl show --value -p MainPID "stateoftheart-$kind@$RUN.service")" == 0 ]] || return 1
  while read -r pid; do [[ ! -e /proc/$pid ]] || return 1; done < "$STORAGE/$kind.pids"
  local cg="$CG_DOCUMENT"
  if [[ "$kind" == science ]]; then cg="$CG_SCIENCE"; fi
  [[ "$cg" == /system.slice/* && "$cg" != *..* ]] || return 1
  if [[ -d "/sys/fs/cgroup$cg" ]]; then grep -qx 'populated 0' "/sys/fs/cgroup$cg/cgroup.events" || return 1; fi
  return 0
}
systemctl start "$SUP"
wait_for worker_ready document
CG_DOCUMENT=$(systemctl show --value -p ControlGroup "$DOC")
[[ "$(systemctl show --value -p ActiveState "$DOC")" == active ]]
[[ " $(systemctl show --value -p BindsTo "$DOC") " == *" $SUP "* ]]
[[ " $(systemctl show --value -p BindsTo "$SCI") " == *" $SUP "* ]]
# A real transient step must have observed busy while the document worker was alive.
wait_for grep -qx document:busy "$STORAGE/steps"
if [[ "$SCENARIO" != loss-document ]]; then
  printf science > "$STORAGE/target"
  wait_for worker_ready science
  CG_SCIENCE=$(systemctl show --value -p ControlGroup "$SCI")
  wait_for assert_gone document
  [[ "$(systemctl show --value -p ActiveState "$DOC")" == failed ]]
  [[ "$(systemctl show --value -p Result "$DOC")" == signal ]]
  [[ "$(systemctl show --value -p ExecMainStatus "$DOC")" == 9 ]]
  # Wait another real supervisor iteration; expected failed must not abort science.
  wait_for grep -qx science:busy "$STORAGE/steps"
fi
if [[ "$SCENARIO" == normal ]]; then
  printf done > "$STORAGE/target"
  wait_for state_is "$SUP" inactive
  [[ "$(systemctl show --value -p Result "$SUP")" == success ]]
  journalctl -u "$SUP" --no-pager -o cat | grep -qx "products_verified run=$RUN"
else
  # No trap can execute in the killed shell: stopping must come from systemd BindsTo.
  steps_before=$(wc -l < "$STORAGE/steps")
  systemctl kill --kill-who=main --signal=SIGKILL "$SUP"
  wait_for state_is "$SUP" failed
  wait_for assert_gone "${SCENARIO#loss-}"
  [[ "$(systemctl show --value -p ExecMainStatus "$SUP")" == 9 ]]
  sleep 1
  [[ "$(wc -l < "$STORAGE/steps")" == "$steps_before" ]]
fi
assert_gone document
if [[ "$SCENARIO" != loss-document ]]; then assert_gone science; fi
printf 'native_supervisor_verified scenario=%s transport=none database=none\n' "$SCENARIO"
