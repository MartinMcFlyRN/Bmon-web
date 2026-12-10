#!/bin/sh
# bmon-update.sh — installs the configuration published for this host in
# Bmon-web (AgentConf → Publish). Run by the "Bmon auto-update" check of Monit:
# every N cycles, and at once with "start" (AgentConf → Update now).
#
#   bmon-update.sh --url https://bmon.example.com --conf-dir /etc/monit/conf.d \
#                  --monitrc /etc/monit/monitrc [--monit /path/to/monit] [--script-dir DIR]
#                  [--cacert FILE] [--now]
#
# 1. asks Bmon-web whether a new version is published, signing the request with
#    HMAC-SHA256 keyed with the Monit httpd password ("allow user:password" of
#    the Bmon configuration in --conf-dir, else of monitrc);
# 2. checks the signature and the SHA-256 of the package (tar.gz) it receives;
# 3. backs up --conf-dir and --script-dir, empties them (they belong to Bmon),
#    installs it, runs "monit -t" and restores the backup if it fails;
# 4. reports the result to Bmon-web and reloads Monit (restarts it when the
#    "set httpd" settings changed, e.g. a new certificate).
#
# When Bmon-web cannot be reached (network, or HTTP 502/503/504) the script ends with status 0,
# so Monit does not alert from every agent at once: Bmon-web shows the last contact of each agent.
#
# Bmon-web can also ask for one-off tasks (header X-Bmon-Tasks): "ports" sends
# the listening TCP/UDP sockets (ss -tulpn, or netstat -tulpn) to Bmon-web;
# "monit" installs another Monit binary (Agent → Manage → Update Monit) at the
# --monit path, and restarts Monit with it: it is signed like the configuration, must run
# here ("monit -V") and accept the configuration ("monit -t"); the old binary
# is kept next to it (<monit>.previous) and put back if the new Monit daemon is
# not running 30 seconds after the restart (watched as a process, not through
# httpd, which often does not allow localhost). Its temporary files stay in that
# directory too.
#
# Needs: sh, curl, tar, gzip, openssl, od (no unzip: the configuration comes as a
# tar.gz). The password never appears on a command
# line (ps), only in files of a private temporary directory.
#
# Part of Bmon-web (AGPL-3.0). Exit 0 = installed or already up to date.

PROTO='bmon-update/1'
STATE_DIR=${BMON_UPDATE_STATE:-/var/lib/bmon-update}
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
export PATH
umask 077

URL='' CONF='' RC='' SDIR='' CACERT='' MONIT='' MODE='poll'
while [ $# -gt 0 ]; do
    case $1 in
        --url) URL=${2%/}; shift ;;
        --conf-dir) CONF=${2%/}; shift ;;
        --monitrc) RC=$2; shift ;;
        --script-dir) SDIR=${2%/}; shift ;;
        --cacert) CACERT=$2; shift ;;
        --monit) MONIT=$2; shift ;;
        --now) MODE='now' ;;
        *) echo "bmon-update: unknown option $1"; exit 2 ;;
    esac
    shift
done
[ -n "$SDIR" ] || SDIR=$(cd "$(dirname "$0")" && pwd)

fail() { echo "bmon-update: $*"; exit 1; }
[ -n "$URL" ] && [ -n "$CONF" ] && [ -n "$RC" ] || fail "usage: --url URL --conf-dir DIR --monitrc FILE"
for c in curl tar gzip openssl od; do
    command -v $c >/dev/null 2>&1 || fail "$c is required"
done

# --- run from a private copy: the installation replaces this very file ------------
TMP=$(mktemp -d "${TMPDIR:-/tmp}/bmon-update.XXXXXX") || fail "cannot create a temporary directory"
if [ -z "$BMON_UPDATE_COPY" ] || [ ! -f "$BMON_UPDATE_COPY/self.sh" ]; then
    cp "$0" "$TMP/self.sh" || fail "cannot copy myself"
    BMON_UPDATE_COPY=$TMP exec sh "$TMP/self.sh" --url "$URL" --conf-dir "$CONF" --monitrc "$RC" \
        --script-dir "$SDIR" ${CACERT:+--cacert "$CACERT"} ${MONIT:+--monit "$MONIT"} $( [ "$MODE" = now ] && echo --now )
fi
rmdir "$TMP" 2>/dev/null; TMP=$BMON_UPDATE_COPY
unset BMON_UPDATE_COPY   # not inherited by Monit when this script restarts it
LOCK="$STATE_DIR/lock"
cleanup() { rm -rf "$TMP"; [ -n "$LOCKED" ] && rmdir "$LOCK" 2>/dev/null; }
trap cleanup EXIT
trap 'exit 1' INT TERM HUP

mkdir -p "$STATE_DIR" && chmod 700 "$STATE_DIR" || fail "cannot create $STATE_DIR"
if ! mkdir "$LOCK" 2>/dev/null; then
    # stale lock (older than 15 minutes)?
    if [ -n "$(find "$LOCK" -maxdepth 0 -mmin +15 2>/dev/null)" ]; then
        rmdir "$LOCK" 2>/dev/null; mkdir "$LOCK" 2>/dev/null || fail "another run is in progress"
    else
        echo "bmon-update: another run is in progress"; exit 0
    fi
fi
LOCKED=1

# --- safety: the two directories are emptied, so they must be Bmon's only ----------
RCDIR=$(cd "$(dirname "$RC")" 2>/dev/null && pwd) || fail "monitrc $RC not found"
[ -f "$RC" ] || fail "monitrc $RC not found"
for d in "$CONF" "$SDIR"; do
    case $d in
        /|/etc|/usr|/usr/local|/usr/bin|/usr/sbin|/usr/local/bin|/usr/local/sbin|/bin|/sbin|/var|/var/lib|/opt|/home|/root|/tmp|/boot|/lib|/srv|"$RCDIR"|'')
            fail "refusing to empty $d: the include and script directories must be used only by Bmon" ;;
        /*) ;;
        *) fail "$d is not an absolute path" ;;
    esac
done

# --- monit, Monit ID, httpd credentials --------------------------------------------
MONIT_GIVEN=$MONIT
if [ -n "$MONIT" ]; then
    [ -x "$MONIT" ] || fail "--monit $MONIT is not an executable"
else
    MONIT=$(command -v monit 2>/dev/null)
fi
for m in /usr/local/bin/monit /usr/bin/monit /usr/local/monit/bin/monit /opt/monit/bin/monit; do
    [ -n "$MONIT" ] && break
    [ -x "$m" ] && MONIT=$m
done
[ -n "$MONIT" ] || fail "monit binary not found"
# Monit updates install the binary at the --monit path (the "Monit binary on the agents" of
# Bmon-web), and keep their files next to it: the previous binary and the restart helper.
if [ -n "$MONIT_GIVEN" ]; then MTARGET=$MONIT_GIVEN; else MTARGET=$(readlink -f "$MONIT" 2>/dev/null || echo "$MONIT"); fi
MDIR=$(dirname "$MTARGET")

IDFILE=$(sed -n 's/^[[:space:]]*set[[:space:]]\{1,\}idfile[[:space:]]\{1,\}"\{0,1\}\([^"[:space:]]*\).*/\1/p' "$RC" | tail -n 1)
for f in "$IDFILE" /var/lib/monit/id "$HOME/.monit.id" /root/.monit.id; do
    [ -n "$f" ] && [ -s "$f" ] && { MONIT_ID=$(tr -cd 'A-Za-z0-9' < "$f"); break; }
done
[ -n "$MONIT_ID" ] || fail "Monit ID not found (set idfile in monitrc?)"

# "allow user:password" of the file with "set httpd": first the Bmon configuration
creds_from() {
    sed -n 's/^[[:space:]]*allow[[:space:]]\{1,\}\([A-Za-z0-9._-]\{1,\}\):"\([^"]*\)".*/\1 \2/p
            s/^[[:space:]]*allow[[:space:]]\{1,\}\([A-Za-z0-9._-]\{1,\}\):\([^"[:space:]]\{1,\}\).*/\1 \2/p' "$1" | head -n 1
}
CREDS=''
for f in "$CONF"/* "$RC"; do
    [ -f "$f" ] && grep -qi '^[[:space:]]*set[[:space:]]\{1,\}httpd' "$f" 2>/dev/null || continue
    CREDS=$(creds_from "$f")
    [ -n "$CREDS" ] && { CREDS_FILE=$f; break; }
done
[ -n "$CREDS" ] || fail "no \"allow user:password\" in the set httpd of $CONF or $RC"
HUSER=${CREDS%% *}
printf '%s' "${CREDS#* }" > "$TMP/key"
CREDS=''

# --- HMAC-SHA256 with the key in a file (RFC 2104, 64-byte blocks) -----------------
sha256_hex() { openssl dgst -sha256 -r | cut -d' ' -f1; }
pad_key() {    # $1 = xor byte (54 ipad, 92 opad) -> 64 bytes on stdout
    k="$TMP/key"
    if [ "$(wc -c < "$k")" -gt 64 ]; then
        openssl dgst -sha256 -binary < "$TMP/key" > "$TMP/key.h"; k="$TMP/key.h"
    fi
    n=0
    for b in $(od -An -v -tu1 "$k"); do
        printf "\\$(printf '%03o' $((b ^ $1)))"; n=$((n + 1))
    done
    while [ $n -lt 64 ]; do printf "\\$(printf '%03o' "$1")"; n=$((n + 1)); done
}
hmac() {       # data on stdin -> hex
    pad_key 54 > "$TMP/ipad"; pad_key 92 > "$TMP/opad"
    cat "$TMP/ipad" - | openssl dgst -sha256 -binary > "$TMP/inner"
    cat "$TMP/opad" "$TMP/inner" | sha256_hex
}

CURL="curl -sS --max-time 120 --proto =https,http"
[ -n "$CACERT" ] && CURL="$CURL --cacert $CACERT"

report() {     # $1 status, $2 version, message in $TMP/msg
    rts=$(date +%s)
    { printf '%s|result|%s|%s|%s|%s\n' "$PROTO" "$MONIT_ID" "$rts" "$2" "$1"; cat "$TMP/msg"; } | hmac > "$TMP/rsig"
    $CURL -o "$TMP/report.out" -w '%{http_code}' \
        --data-urlencode "id=$MONIT_ID" --data-urlencode "user=$HUSER" --data-urlencode "ts=$rts" \
        --data-urlencode "version=$2" --data-urlencode "status=$1" --data-urlencode "message@$TMP/msg" \
        --data-urlencode "sig=$(cat "$TMP/rsig")" "$URL/agent/v1/result" > "$TMP/report.code" 2>&1
}

# --- the lines "monit -t" complains about ---------------------------------------------
# $1 = output of monit -t. For each "file:line:" it names (up to 3), prints that line with the
# three before and the one after, numbered, passwords of "allow user:password" and of URLs masked.
conf_context() {
    grep -o '^/[^:]*:[0-9]\{1,\}:' "$1" 2>/dev/null | awk '!seen[$0]++' | head -n 3 | while IFS= read -r ref; do
        f=${ref%:*:}; l=${ref%:}; l=${l##*:}
        [ -f "$f" ] || continue
        n=$(wc -l < "$f" | tr -d ' ')
        if [ "$l" -gt "$n" ]; then
            # past the end of the file: the statement is in the next included file (the error names
            # the last line read before it); show the start of the files that follow in the directory
            nf=$(ls -1 "$(dirname "$f")" 2>/dev/null | LC_ALL=C sort | awk -v b="$(basename "$f")" 'p { print; exit } $0 == b { p = 1 }')
            echo; echo "--- $f has $n lines: line $l is after its end, the problem is in the next included file"
            if [ -n "$nf" ] && [ -f "$(dirname "$f")/$nf" ]; then
                f="$(dirname "$f")/$nf"; echo "--- start of $f:"
                awk '{ printf "  %5d  %s\n", NR, $0 } NR >= 25 { exit }' "$f" | conf_mask
            else   # the last included file: what follows is in monitrc, after the include
                echo "--- it is the last file of its directory: $RC after the include of it:"
                awk -v d="$(dirname "$f")" 'p && n < 25 { printf "  %5d  %s\n", NR, $0; n++ } !p && /^[[:space:]]*include[[:space:]]/ && index($0, d) { p = 1; printf "  %5d  %s\n", NR, $0 }' "$RC" | conf_mask
            fi
            continue
        fi
        echo; echo "--- $f, around line $l:"
        awk -v a=$((l - 3)) -v b=$((l + 1)) -v l="$l" 'NR >= a && NR <= b { printf "%s%5d  %s\n", (NR == l ? ">" : " "), NR, $0 }' "$f" | conf_mask
    done
}
conf_mask() {
    sed -e 's/\(allow[[:space:]]\{1,\}[A-Za-z0-9._-]\{1,\}:\)"[^"]*"/\1"******"/' \
                  -e 's/\(allow[[:space:]]\{1,\}[A-Za-z0-9._-]\{1,\}:\)[^"[:space:]]\{1,\}/\1******/' \
                  -e 's#\(://[^:/@[:space:]]\{1,\}:\)[^@[:space:]]\{1,\}@#\1******@#'
}

# --- Monit update (task "monit") -----------------------------------------------------
monit_report() {   # $1 status (installed|same|failed|rolled_back), $2 version, message in $TMP/mmsg
    mts=$(date +%s)
    { printf '%s|monit-result|%s|%s|%s|%s\n' "$PROTO" "$MONIT_ID" "$mts" "$2" "$1"; cat "$TMP/mmsg"; } | hmac > "$TMP/mrsig"
    $CURL -o /dev/null --data-urlencode "id=$MONIT_ID" --data-urlencode "user=$HUSER" --data-urlencode "ts=$mts" \
        --data-urlencode "version=$2" --data-urlencode "status=$1" --data-urlencode "message@$TMP/mmsg" \
        --data-urlencode "sig=$(cat "$TMP/mrsig")" "$URL/agent/v1/monit-result" 2>/dev/null
}
monit_fail() {     # $1 version, $2 message
    rm -f "$MDIR/.bmon-monit.new"
    echo "$2" > "$TMP/mmsg"; monit_report failed "$1"; echo "bmon-update: Monit update: $2"
}
monit_version_of() { "$1" -V 2>/dev/null | sed -n 's/.*[Vv]ersion \([0-9][0-9.]*\).*/\1/p' | head -n 1; }
monit_update() {
    NEWBIN="$MDIR/.bmon-monit.new"   # downloaded next to the binary: checked there, then renamed over it
    mts=$(date +%s)
    msig=$(printf '%s|monit|%s|%s' "$PROTO" "$MONIT_ID" "$mts" | hmac)
    mcode=$($CURL -o "$NEWBIN" -D "$TMP/mheaders" -w '%{http_code}' \
        "$URL/agent/v1/monit?id=$MONIT_ID&user=$HUSER&ts=$mts&sig=$msig" 2>"$TMP/curl.err")
    [ "$mcode" = 200 ] || { echo "bmon-update: Monit update: Bmon-web answered $mcode: $(head -c 200 "$NEWBIN" 2>/dev/null)"; rm -f "$NEWBIN"; return 1; }
    MVER=$(header X-Bmon-Monit-Version "$TMP/mheaders" | tr -cd '0-9.')
    MSHA=$(header X-Bmon-Monit-Sha256 "$TMP/mheaders" | tr -cd '0-9a-f')
    [ -n "$MVER" ] && [ "$(sha256_hex < "$NEWBIN")" = "$MSHA" ] || { monit_fail "$MVER" "the binary does not match its SHA-256: download corrupted?"; return 1; }
    MWANT=$(printf '%s|monit-bin|%s|%s|%s|%s' "$PROTO" "$MONIT_ID" "$mts" "$MSHA" "$MVER" | hmac)
    [ "$(header X-Bmon-Signature "$TMP/mheaders" | tr -cd '0-9a-f')" = "$MWANT" ] || { monit_fail "$MVER" "wrong signature on the binary: not from Bmon-web, refused"; return 1; }
    chmod 755 "$NEWBIN"
    OLDV=$(monit_version_of "$MONIT")
    NEWV=$(monit_version_of "$NEWBIN")
    if [ "$NEWV" != "$MVER" ]; then
        monit_fail "$MVER" "the new binary does not run here (monit -V: $("$NEWBIN" -V 2>&1 | head -n 1)): wrong architecture or missing libraries?"
        return 1
    fi
    REAL=$MTARGET
    if [ "$OLDV" = "$MVER" ] && cmp -s "$MONIT" "$NEWBIN"; then
        rm -f "$NEWBIN"
        echo "Monit $MVER is already installed as $REAL" > "$TMP/mmsg"; monit_report same "$MVER"
        echo "bmon-update: Monit $MVER already installed"; return 0
    fi
    if ! "$NEWBIN" -c "$RC" -t > "$TMP/mcheck" 2>&1; then
        monit_fail "$MVER" "Monit $MVER rejects the configuration (monit -t): $(grep -v 'syntax OK' "$TMP/mcheck" | head -n 5)
$(conf_context "$TMP/mcheck")"
        return 1
    fi
    cp -p "$MONIT" "$REAL.previous" || { monit_fail "$MVER" "cannot back up $MONIT to $REAL.previous"; return 1; }
    if ! mv -f "$NEWBIN" "$REAL"; then
        monit_fail "$MVER" "cannot replace $REAL"; return 1
    fi
    # restart detached (Monit kills its children when it stops), watch it, put the old binary back if needed
    SYSD=no
    command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet monit 2>/dev/null && SYSD=yes
    PIDF=$(cat "$RC" "$CONF"/* 2>/dev/null | sed -n 's/^[[:space:]]*set[[:space:]]\{1,\}pidfile[[:space:]]\{1,\}"\{0,1\}\([^"[:space:]]*\).*/\1/p' | tail -n 1)
    q() { printf "'%s'" "$(printf '%s' "$1" | sed "s/'/'\\\\''/g")"; }
    {
        echo '#!/bin/sh'
        echo 'PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin'
        echo "BIN=$(q "$REAL") RC=$(q "$RC") MDIR=$(q "$MDIR") SYSD=$SYSD NEWV=$(q "$MVER") OLDV=$(q "$OLDV") PIDF=$(q "$PIDF")"
        cat <<'HELPER'
# Monit's own httpd is not used to tell whether it runs: the command line ("monit summary")
# needs "allow localhost", which the Bmon configuration usually does not have. The daemon is
# watched as a process instead: the one of the pid file, or any process running this binary.
LOG="$MDIR/.bmon-monit-restart.log"
log() { echo "$(date '+%Y-%m-%d %H:%M:%S') $*" >> "$LOG"; }
BINREAL=$(readlink -f "$BIN" 2>/dev/null || echo "$BIN")
daemon_pid() {
    for f in $PIDF /var/run/monit.pid /run/monit.pid "$HOME/.monit.pid"; do   # "set pidfile", else the defaults
        [ -s "$f" ] || continue
        p=$(tr -cd '0-9' < "$f")
        [ -n "$p" ] && kill -0 "$p" 2>/dev/null && [ "$(cat "/proc/$p/comm" 2>/dev/null)" = monit ] && { echo "$p"; return; }
    done
    for d in /proc/[0-9]*; do
        e=$(readlink "$d/exe" 2>/dev/null) || continue
        case $e in "$BINREAL"|"$BINREAL (deleted)") echo "${d#/proc/}"; return ;; esac
    done
}
restart() {
    if [ "$SYSD" = yes ]; then
        log "systemctl restart monit"; systemctl restart monit >> "$LOG" 2>&1
        return
    fi
    old=$(daemon_pid)
    log "stopping Monit (pid ${old:-none})"
    "$BIN" -c "$RC" quit >> "$LOG" 2>&1 || { [ -n "$old" ] && kill "$old" 2>/dev/null; }
    i=0
    while [ -n "$old" ] && kill -0 "$old" 2>/dev/null && [ $i -lt 30 ]; do sleep 1; i=$((i + 1)); done
    if [ -n "$old" ] && kill -0 "$old" 2>/dev/null; then log "pid $old still running after 30 s: killed"; kill -9 "$old" 2>/dev/null; sleep 1; fi
    log "starting $BIN -c $RC"
    "$BIN" -c "$RC" >> "$LOG" 2>&1
}
running() {    # the daemon runs this binary and is still running 30 s later
    i=0 p=''
    while [ $i -lt 30 ]; do
        sleep 1; i=$((i + 1))
        if [ "$SYSD" = yes ]; then
            systemctl is-active --quiet monit && p=$(systemctl show -p MainPID --value monit 2>/dev/null) && [ "${p:-0}" != 0 ] && break
        else
            p=$(daemon_pid); [ -n "$p" ] && [ "$(readlink "/proc/$p/exe" 2>/dev/null)" = "$BINREAL" ] && break
        fi
        p=''
    done
    [ -n "$p" ] || { log "no Monit daemon running $BINREAL"; return 1; }
    log "Monit running, pid $p ($(readlink "/proc/$p/exe" 2>/dev/null))"
    sleep 30
    kill -0 "$p" 2>/dev/null || { log "pid $p stopped within 30 s"; return 1; }
    log "pid $p still running after 30 s: ok"
}
: > "$LOG"
log "Monit $OLDV -> $NEWV"
sleep 2
restart
if ! running; then
    log "putting Monit $OLDV back"
    cp -p "$BIN.previous" "$BIN.bmon-old" && mv -f "$BIN.bmon-old" "$BIN"
    restart
    if running; then r="Monit $OLDV restored and running"; else r="Monit $OLDV restored, but it is not running either: start it by hand"; fi
    { echo "Monit $NEWV did not stay running after the restart: $r."; echo; echo "Restart log ($LOG):"; cat "$LOG"; } > "$MDIR/.bmon-monit-failed"
    echo "$NEWV" > "$MDIR/.bmon-monit-failed.version"
fi
rm -f "$0"
HELPER
    } > "$MDIR/.bmon-monit-restart.sh"
    chmod 700 "$MDIR/.bmon-monit-restart.sh"
    echo "Monit ${OLDV:-?} -> $MVER installed as $REAL (old binary kept as $REAL.previous); restarting Monit with it." > "$TMP/mmsg"
    monit_report installed "$MVER"
    if [ $SYSD = yes ] && command -v systemd-run >/dev/null 2>&1; then
        systemd-run --quiet --no-block --collect sh "$MDIR/.bmon-monit-restart.sh"
    else
        S=''; command -v setsid >/dev/null 2>&1 && S=setsid
        $S nohup sh "$MDIR/.bmon-monit-restart.sh" </dev/null >/dev/null 2>&1 &
    fi
    echo "bmon-update: Monit $OLDV -> $MVER installed, restarting Monit"
    return 0
}
# a Monit update put back after the last restart: tell Bmon-web
if [ -s "$MDIR/.bmon-monit-failed" ]; then
    cp "$MDIR/.bmon-monit-failed" "$TMP/mmsg"
    monit_report rolled_back "$(tr -cd '0-9.' < "$MDIR/.bmon-monit-failed.version" 2>/dev/null)"
    rm -f "$MDIR/.bmon-monit-failed" "$MDIR/.bmon-monit-failed.version"
fi

# --- ask Bmon-web --------------------------------------------------------------------
HAVE=$(cat "$STATE_DIR/version" 2>/dev/null | tr -cd '0-9a-f')
TS=$(date +%s)
SIG=$(printf '%s|config|%s|%s|%s' "$PROTO" "$MONIT_ID" "$TS" "$HAVE" | hmac)
CODE=$($CURL -o "$TMP/pkg" -D "$TMP/headers" -w '%{http_code}' \
    "$URL/agent/v1/config?id=$MONIT_ID&user=$HUSER&ts=$TS&have=$HAVE&caps=ports,monit,tar&sig=$SIG" 2>"$TMP/curl.err")
header() { tr -d '\r' < "${2:-$TMP/headers}" | awk -v h="$1" 'BEGIN { h = tolower(h) }
    { i = index($0, ":"); if (i && tolower(substr($0, 1, i - 1)) == h) { v = substr($0, i + 1); sub(/^[ \t]+/, "", v) } }
    END { print v }'; }
# one-off tasks asked by Bmon-web (done whatever the answer about the configuration)
TASKS=$(header X-Bmon-Tasks | tr -cd 'a-z,')
case ",$TASKS," in
    *,ports,*)
        if command -v ss >/dev/null 2>&1; then
            { echo "TOOL ss"; ss -tulpn 2>&1; } > "$TMP/ports"
        elif command -v netstat >/dev/null 2>&1; then
            { echo "TOOL netstat"; netstat -tulpn 2>&1; } > "$TMP/ports"
        else
            echo "TOOL none" > "$TMP/ports"
        fi
        pts=$(date +%s)
        { printf '%s|ports|%s|%s\n' "$PROTO" "$MONIT_ID" "$pts"; cat "$TMP/ports"; } | hmac > "$TMP/psig"
        $CURL -o /dev/null --data-urlencode "id=$MONIT_ID" --data-urlencode "user=$HUSER" --data-urlencode "ts=$pts" \
            --data-urlencode "output@$TMP/ports" --data-urlencode "sig=$(cat "$TMP/psig")" "$URL/agent/v1/ports" 2>/dev/null \
            || echo "bmon-update: cannot send the listening ports"
        ;;
esac
case ",$TASKS," in
    *,monit,*)
        # the configuration, if a new one is published, is installed at the next run
        if monit_update; then exit 0; else exit 1; fi
        ;;
esac

case $CODE in
    204) echo "up to date (version $(echo "$HAVE" | cut -c1-12))"; exit 0 ;;
    200) ;;
    # Bmon-web unreachable or down: not an error of this host (the agent page of Bmon-web shows
    # the last contact), so the check stays ok instead of alerting from every agent at once
    000) echo "bmon-update: cannot reach $URL ($(head -c 200 "$TMP/curl.err")): will try again at the next run"; exit 0 ;;
    502|503|504) echo "bmon-update: $URL answered $CODE (Bmon-web unavailable): will try again at the next run"; exit 0 ;;
    *) fail "Bmon-web answered $CODE: $(head -c 300 "$TMP/pkg")" ;;
esac

VERSION=$(header X-Bmon-Version | tr -cd '0-9a-f')
[ -n "$VERSION" ] || fail "no version in the answer of Bmon-web"
[ "$(header X-Bmon-Format)" = tgz ] || fail "Bmon-web did not send a tar.gz: update Bmon-web to 0.42.0 or later"
# the release is stored as a zip (its SHA-256 is the version): the tar.gz has its own hash, signed with it
GOT=$(sha256_hex < "$TMP/pkg")
WANT=$(printf '%s|tgz|%s|%s|%s|%s' "$PROTO" "$MONIT_ID" "$TS" "$VERSION" "$GOT" | hmac)
[ "$(header X-Bmon-Signature | tr -cd '0-9a-f')" = "$WANT" ] || fail "wrong signature on the package: not from Bmon-web or download corrupted, refused"
SHORT=$(echo "$VERSION" | cut -c1-12)
if [ "$MODE" = poll ] && [ "$(cat "$STATE_DIR/rejected" 2>/dev/null)" = "$VERSION" ]; then
    fail "version $SHORT was rejected by monit -t here: publish a fixed one (or use Update now to try again)"
fi

mkdir "$TMP/new" && (cd "$TMP/new" && gzip -dc "$TMP/pkg" | tar -xf -) || fail "cannot extract the package"
rm -f "$TMP/new/README.txt"
ls "$TMP/new"/*.conf >/dev/null 2>&1 || fail "the package has no checks: refused"

# --- back up, install, monit -t --------------------------------------------------------
SDIR_INSIDE=no
case $SDIR/ in "$CONF"/*) SDIR_INSIDE=yes ;; esac
rm -rf "$STATE_DIR/backup" && mkdir -p "$STATE_DIR/backup/conf" "$STATE_DIR/backup/scripts" || fail "cannot prepare the backup"
[ -d "$CONF" ] && cp -pR "$CONF"/. "$STATE_DIR/backup/conf/"
[ $SDIR_INSIDE = no ] && [ -d "$SDIR" ] && cp -pR "$SDIR"/. "$STATE_DIR/backup/scripts/"

httpd_conf() {  # "set httpd" settings in a directory + monitrc, to tell a reload from a restart
    for f in "$1"/* "$RC"; do
        [ -f "$f" ] && grep -qi '^[[:space:]]*set[[:space:]]\{1,\}httpd' "$f" && cat "$f"
    done | grep -v '^[[:space:]]*#' | sha256_hex
}
OLD_HTTPD=$(httpd_conf "$CONF")

empty_dir() { mkdir -p "$1" && find "$1" -mindepth 1 -maxdepth 1 -exec rm -rf {} + ; }
restore() {
    empty_dir "$CONF"; cp -pR "$STATE_DIR/backup/conf"/. "$CONF/"
    if [ $SDIR_INSIDE = no ]; then empty_dir "$SDIR"; cp -pR "$STATE_DIR/backup/scripts"/. "$SDIR/"; fi
}

empty_dir "$CONF" || fail "cannot empty $CONF"
[ $SDIR_INSIDE = no ] && { empty_dir "$SDIR" || { restore; fail "cannot empty $SDIR"; }; }
mkdir -p "$SDIR"
for f in "$TMP/new"/*; do
    [ -f "$f" ] || continue
    cp "$f" "$CONF/" && chmod 600 "$CONF/$(basename "$f")"
done
if [ -d "$TMP/new/bmon-scripts" ]; then
    for f in "$TMP/new/bmon-scripts"/* "$TMP/new/bmon-scripts"/.bmon-files; do
        [ -f "$f" ] || continue
        cp "$f" "$SDIR/" && chmod 755 "$SDIR/$(basename "$f")"
    done
    chmod 644 "$SDIR/.bmon-files" 2>/dev/null
fi
NFILES=$(ls "$TMP/new"/*.conf | wc -l | tr -d ' ')

if ! "$MONIT" -c "$RC" -t > "$TMP/check" 2>&1; then
    conf_context "$TMP/check" > "$TMP/context"     # before the files are put back
    restore
    if "$MONIT" -c "$RC" -t > "$TMP/check2" 2>&1; then rb='previous configuration restored'; else rb='previous configuration restored, but monit -t still fails'; fi
    { echo "monit -t rejected version $SHORT, $rb:"; cat "$TMP/check" "$TMP/context"; } > "$TMP/msg"
    echo "$VERSION" > "$STATE_DIR/rejected"
    report rolled_back "$VERSION"
    fail "monit -t rejected version $SHORT: $rb"
fi

echo "$VERSION" > "$STATE_DIR/version"
rm -f "$STATE_DIR/rejected"
if [ "$(httpd_conf "$CONF")" != "$OLD_HTTPD" ]; then ACTION=restart; else ACTION=reload; fi
{ echo "version $SHORT installed ($NFILES checks, run: $MODE), Monit $ACTION."; grep -v 'syntax OK' "$TMP/check"; } > "$TMP/msg"
report installed "$VERSION"
[ "$(cat "$TMP/report.code" 2>/dev/null)" = 200 ] || echo "bmon-update: warning, cannot report to Bmon-web ($(cat "$TMP/report.code" 2>/dev/null))"

if [ $ACTION = reload ]; then
    "$MONIT" -c "$RC" reload >/dev/null 2>&1
else
    # httpd settings changed: a reload keeps the old ones, Monit must restart.
    # Detached, since Monit kills this program when it stops.
    if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet monit 2>/dev/null; then
        if command -v systemd-run >/dev/null 2>&1; then
            systemd-run --quiet --no-block --collect systemctl restart monit
        else
            nohup sh -c 'sleep 2; systemctl restart monit' </dev/null >/dev/null 2>&1 &
        fi
    else
        S=''; command -v setsid >/dev/null 2>&1 && S=setsid
        $S nohup sh -c "sleep 2; '$MONIT' -c '$RC' quit; sleep 5; '$MONIT' -c '$RC'" </dev/null >/dev/null 2>&1 &
    fi
fi
echo "installed version $SHORT ($NFILES checks), Monit $ACTION"
exit 0
