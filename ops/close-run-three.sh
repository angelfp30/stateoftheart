#!/usr/bin/env bash
# Root-owned, finite administrative run3 intervention. No old permission is renewed.
set -euo pipefail
set +x
umask 077
[[ $(id -u) == 0 ]]
MODE=${1:?collect|clean|import|backup|archive}
OLD=/var/www/stateoftheart/releases/f344024109ecb32cb556c0b8e2e21f3774159360
BASE=/etc/stateoftheart/incidents
AUTH=/etc/stateoftheart/file-search-trial
TOOL=/usr/local/libexec/stateoftheart-run3/run-three-incident.php
LOCK=/run/lock/stateoftheart-trial-install.lock
[[ ! -L "$LOCK" && $(stat -c '%u:%g:%a' "$LOCK") == 0:0:600 ]]
exec 9>>"$LOCK"; flock -n 9
PSQL=(runuser -u postgres -- psql -X -qAt -v ON_ERROR_STOP=1 -d stateoftheart)
[[ $("${PSQL[@]}" -c "SELECT count(*) FROM jobs;") == 0 ]]
[[ $("${PSQL[@]}" -c "SELECT count(*) FROM run_file_search WHERE lease_token IS NOT NULL;") == 0 ]]
[[ $("${PSQL[@]}" -c "SELECT count(*) FROM run_scientific_processing WHERE lease_token IS NOT NULL;") == 0 ]]
[[ $("${PSQL[@]}" -c "SELECT count(*) FROM file_search_provider_controls WHERE busy_run_id IS NOT NULL OR busy_intent_id IS NOT NULL OR pause_code IS NOT NULL;") == 0 ]]
# Freeze the physical provider scope without replacing its inode. Import owns its own lock.
if [[ "$MODE" == collect || "$MODE" == clean ]]; then
    [[ $(readlink -f /var/www/stateoftheart/current) == "$OLD" ]]
    PROVIDER_HASH=$(printf %s projects/391514188143 | sha256sum); PROVIDER_HASH=${PROVIDER_HASH%% *}
    PHYSICAL=/var/www/stateoftheart/shared/storage/app/private/file-search-locks/$PROVIDER_HASH.lock
    [[ -f "$PHYSICAL" && ! -L "$PHYSICAL" ]]
    exec 8<>"$PHYSICAL"; flock -n 8
fi
# No active delivery/physical owner above. Stop only the run3 idle units, never reset-failed.
if [[ "$MODE" == collect ]]; then
    systemctl stop stateoftheart-science@3.service stateoftheart-document@3.service
    if [[ $(systemctl show stateoftheart-web-analysis@3.service -p LoadState --value) != not-found ]]; then
        systemctl stop stateoftheart-web-analysis@3.service
    fi
fi
for kind in document science; do
    unit=stateoftheart-$kind@3.service
    state=$(systemctl show "$unit" -p ActiveState --value)
    [[ "$state" == inactive || "$state" == failed ]]
    [[ $(systemctl show "$unit" -p MainPID --value) == 0 ]]
    cg=$(systemctl show "$unit" -p ControlGroup --value)
    if [[ -n "$cg" && -d /sys/fs/cgroup$cg ]]; then grep -qx 'populated 0' "/sys/fs/cgroup$cg/cgroup.events"; fi
done
if pgrep -u stateoftheart-worker >/dev/null; then echo 'worker UID still active'; exit 1; fi
[[ $("${PSQL[@]}" -c "SELECT count(*) FROM pg_stat_activity WHERE application_name LIKE 'sota:%';") == 0 ]]
if [[ "$MODE" == collect ]]; then
    # Laravel local.root is storage/app/private; A uses logical private/file-search-trials.
    # Physical provider locks are outside that logical prefix and keep a single private.
    CUT_A=/var/www/stateoftheart/shared/storage/app/private/private/file-search-trials/3/cut-A.json
    [[ ! -L "$BASE" ]]
    for source in "$OLD/vendor/autoload.php" "$TOOL" "${TOOL%/*}/run-three-evidence.php" "$CUT_A"; do
        [[ -f "$source" && -r "$source" && ! -L "$source" ]]
    done
    for file in approved.json approved.sha256 packet.json authority.pub state.jsonl; do
        [[ -f "$AUTH/$file" && -r "$AUTH/$file" && ! -L "$AUTH/$file" ]]
    done
    command -v python3 >/dev/null
    command -v openssl >/dev/null
    install -d -o root -g stateoftheart-runtime -m 0750 "$BASE"
    [[ ! -e "$BASE/run-3" && ! -L "$BASE/run-3" ]]
    [[ -z $(find "$BASE" -maxdepth 1 -type d -name '.run-3-*' -print -quit) ]] || { echo 'Expediente previo: conservar y revisar; no crear otra autorizacion'; exit 1; }
    DIR="$BASE/.run-3-$(openssl rand -hex 12)"
    [[ ! -e "$DIR" && ! -L "$DIR" ]]
    # No administrative authorization or HTTP request exists during collection.
    # Publish by same-filesystem rename only after every read/copy/hash check succeeds.
    COLLECT_TMP=$(mktemp -d "$BASE/.collect-run-3-XXXXXXXX")
    trap 'if [[ -n ${COLLECT_TMP:-} ]]; then for file in inspect.json approved.json approved.sha256 packet.json authority.pub state.jsonl cut-A.json; do rm -f -- "$COLLECT_TMP/$file"; done; rmdir -- "$COLLECT_TMP"; fi' EXIT
    runuser -u stateoftheart-worker -g stateoftheart-runtime -- env APP_ENV=production /usr/bin/php "$TOOL" snapshot "$OLD" > "$COLLECT_TMP/inspect.json"
    for file in approved.json approved.sha256 packet.json authority.pub state.jsonl; do
        install -o root -g root -m 0600 "$AUTH/$file" "$COLLECT_TMP/$file"
        cmp "$AUTH/$file" "$COLLECT_TMP/$file"
    done
    install -o root -g root -m 0600 "$CUT_A" "$COLLECT_TMP/cut-A.json"
    python3 - "$COLLECT_TMP/inspect.json" <<'PY'
import hashlib,json,pathlib,sys
p=pathlib.Path(sys.argv[1]); x=json.loads(p.read_bytes()); assert x['provider_project_key']=='projects/391514188143'
assert x['provider_free'] and x['queued_jobs']==0 and x['other_unresolved'] is False
assert len(x['documents'])==7 and len(x['historical_unresolved'])<=1
for filename,key in [('cut-A.json','cut_a'),('approved.json','authorization')]:
    assert hashlib.sha256((p.parent/filename).read_bytes()).hexdigest()==x['canonical'][key]
print('historical_unresolved=',x['historical_unresolved'],'shared_remaining=',x['shared_remaining'])
print('store=',x['store'],'project=',x['manifest']['project_id'],'owner=',x['manifest']['owner_id'])
for d in x['documents']: print(d['run_document_id'],d['name'],d['status'],d['size_bytes'])
PY
    mv -T -- "$COLLECT_TMP" "$DIR"
    COLLECT_TMP=
    echo "STAGED=$DIR"
    echo 'Inspectar raiz pendiente, store y siete bindings; siguiente paso clean con consentimiento independiente.'
    exit
fi
DIR=${2:?staging directory}
[[ "$DIR" =~ ^/etc/stateoftheart/incidents/\.run-3-[a-f0-9]{24}$ && ! -L "$DIR" && $(stat -c '%u:%a' "$DIR") == 0:700 ]]
if [[ "$MODE" == clean ]]; then
    # Reinspect current state; never reuse a snapshot after another operation changed it.
    current=$(mktemp)
    trap 'unlink "$current"' EXIT
    runuser -u stateoftheart-worker -g stateoftheart-runtime -- env APP_ENV=production /usr/bin/php "$TOOL" snapshot "$OLD" > "$current"
    python3 - "$DIR/inspect.json" "$current" <<'PY'
import json,sys
old=json.load(open(sys.argv[1])); new=json.load(open(sys.argv[2]))
assert old['canonical']==new['canonical'] and old['documents']==new['documents']
assert new['provider_free'] and new['queued_jobs']==0 and new['other_unresolved'] is False
assert new['shared_remaining']>=old['shared_remaining']
PY
    timeout --foreground --kill-after=5s 1850s /usr/bin/php "$TOOL" clean "$OLD" "$DIR"
    for file in approved.json approved.sha256 packet.json authority.pub state.jsonl; do cmp "$AUTH/$file" "$DIR/$file"; done
    echo 'Ausencia verificada. No hay cierre de BD ni B: importar con la nueva release acreditada.'
    exit
fi
SHA=${3:?new reviewed release SHA}
[[ "$SHA" =~ ^[a-f0-9]{40}$ ]]
APP=/var/www/stateoftheart/releases/$SHA
[[ -d "$APP" && $(readlink -f "$APP/storage") == /var/www/stateoftheart/shared/storage ]]
[[ $(runuser -u deploy -- git -C "$APP" rev-parse HEAD) == "$SHA" ]]
if [[ "$MODE" == import ]]; then
    cmp "$TOOL" "$APP/ops/run-three-incident.php"
    cmp /usr/local/libexec/stateoftheart-run3/run-three-evidence.php "$APP/app/Services/FileSearch/RunThreeClosureEvidence.php"
    read -r -p "Ambos CI completos de $SHA aprobados y expediente revisado. Escribe IMPORTAR-RUN-3: " answer </dev/tty
    [[ "$answer" == IMPORTAR-RUN-3 ]]
    if [[ ! -e "$BASE/run-3" && ! -L "$BASE/run-3" ]]; then
        install -d -o root -g stateoftheart-runtime -m 0750 "$BASE/run-3"
        for file in "$DIR"/*; do
            [[ -f "$file" && ! -L "$file" ]]
            install -o root -g stateoftheart-runtime -m 0640 "$file" "$BASE/run-3/$(basename "$file")"
        done
    else
        for file in "$DIR"/*; do cmp "$file" "$BASE/run-3/$(basename "$file")"; done
    fi
    digest=$(sha256sum "$BASE/run-3/closure.json"); digest=${digest%% *}
    runuser -u stateoftheart-worker -g stateoftheart-runtime -- env APP_ENV=production /usr/bin/php "$APP/artisan" \
        file-search:close-run-three --receipt-sha256="$digest" --confirm="CLOSE-RUN-3:$digest"
    echo 'Importado: operaciones nuevas contabilizadas, raiz antigua intacta, ciencia fallida, sin B.'
    exit
fi
[[ "$MODE" == archive || "$MODE" == backup ]]
result=$(runuser -u stateoftheart-worker -g stateoftheart-runtime -- env APP_ENV=production /usr/bin/php "$APP/artisan" file-search:close-run-three --inspect)
python3 - "$result" <<'PY'
import json,sys
x=json.loads(sys.argv[1]); assert x['administratively_closed'] and x['archive_verified']
PY
for file in approved.json approved.sha256 packet.json authority.pub state.jsonl; do cmp "$AUTH/$file" "$BASE/run-3/$file"; done
# Transport closes independently; original signed evidence is never rewritten.
python3 - <<'PY'
import json,os,stat,tempfile
p='/etc/stateoftheart/supervised-trial.json'; assert not os.path.islink(p); s=os.stat(p)
x=json.load(open(p)); x['enabled']=False
fd,t=tempfile.mkstemp(dir=os.path.dirname(p),prefix='.run3-close-')
with os.fdopen(fd,'w') as f:
 os.fchown(f.fileno(),s.st_uid,s.st_gid);os.fchmod(f.fileno(),stat.S_IMODE(s.st_mode));json.dump(x,f,separators=(',',':'));f.write('\n');f.flush();os.fsync(f.fileno())
os.replace(t,p)
PY
if [[ "$MODE" == backup ]]; then
    command -v gpg >/dev/null
    CURRENT=$(readlink -f /var/www/stateoftheart/current)
    [[ "$CURRENT" == "$OLD" || "$CURRENT" == "$APP" ]]
    runuser -u deploy -- /usr/bin/php "$CURRENT/artisan" down --env=production
    BACKUP="/var/backups/stateoftheart/run3-administrative-$(date -u +%Y%m%dT%H%M%SZ)"
    install -d -o root -g root -m 0700 /var/backups/stateoftheart
    [[ ! -e "$BACKUP" ]]; mkdir -m 0700 "$BACKUP"
    runuser -u postgres -- pg_dump -Fc stateoftheart > "$BACKUP/database.dump"
    runuser -u postgres -- pg_restore --list < "$BACKUP/database.dump" > "$BACKUP/database-list.txt"
    printf '%s\n' "$result" > "$BACKUP/observation.json"
    mapfile -d '' units < <(find /etc/systemd/system -maxdepth 1 -name 'stateoftheart-*' -print0)
    tar --acls --xattrs -cpf "$BACKUP/private-state.tar" -C / \
        var/www/stateoftheart/shared/.env var/www/stateoftheart/shared/storage etc/stateoftheart "${units[@]}"
    (cd "$BACKUP"; sha256sum database.dump private-state.tar observation.json > SHA256SUMS; sha256sum -c SHA256SUMS)
    tar -cpf "$BACKUP/bundle.tar" -C "$BACKUP" database.dump database-list.txt private-state.tar observation.json SHA256SUMS
    gpg --no-symkey-cache --symmetric --cipher-algo AES256 --output "$BACKUP/bundle.tar.gpg" "$BACKUP/bundle.tar" </dev/tty
    sha256sum "$BACKUP/bundle.tar.gpg"
    echo "BACKUP=$BACKUP. Transferir cifrado por canal aprobado; verificar hash, descifrado y SHA256SUMS externamente."
    echo 'AUTH permanece instalado; mantenimiento activo. archive solo despues de custodia externa verificada.'
    exit
fi
read -r -p 'Tras BACKUP ACTUAL de BD/APP_KEY/storage/AUTH/expediente, copia externa cifrada y verificacion, escribe CUSTODIA-EXTERNA-RUN-3: ' answer </dev/tty
[[ "$answer" == CUSTODIA-EXTERNA-RUN-3 ]]
ARCHIVE=/etc/stateoftheart/completed-trials/run-3
[[ ! -e "$ARCHIVE" && ! -L "$ARCHIVE" ]]
install -d -o root -g root -m 0700 /etc/stateoftheart/completed-trials
install -d -o root -g root -m 0700 "$ARCHIVE"
(cd "$AUTH"; find . -maxdepth 1 -type f -print0 | sort -z | xargs -0 sha256sum) > "$ARCHIVE/sha256.txt"
mv -T -- "$AUTH" "$ARCHIVE/authority-directory"
(cd "$ARCHIVE/authority-directory"; sha256sum -c "$ARCHIVE/sha256.txt")
lsattr "$ARCHIVE/authority-directory/state.jsonl"
install -d -o root -g stateoftheart-runtime -m 0750 "$AUTH"
install -o root -g stateoftheart-runtime -m 0640 "$ARCHIVE/authority-directory/authority.pub" "$AUTH/authority.pub"
echo 'Archivo integro conservado. Recalcular capacidad antes de firmar siete PDF desde originals8-14, project4 owner1.'
