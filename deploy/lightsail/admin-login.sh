#!/usr/bin/env bash
# Bruce's sign-in page at admin.vhwpt.com/login: installs the server side, and sets the password.
# Run on the server, from this folder in the repo checkout (deploy.sh puts the branch there):
#
#   sudo bash admin-login.sh install       copy the existing password hash for PHP (if not there yet),
#                                          install the Caddy site file and the fail2ban filter, with a
#                                          backup of each; restores the old Caddy file if it fails.
#   sudo bash admin-login.sh set-password  ask for a new password (not shown, not saved anywhere else)
#                                          and store its hash for user bruce.
#
# No password or hash is ever printed. See "Admin area" in README.md.
set -euo pipefail

HERE=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
PRIVATE=/srv/sites/vhwpt/private
USERS="$PRIVATE/vhwpt-admin-users.json"
OLD_AUTH=/etc/caddy/private/vhwpt-admin-auth.caddy
CADDY_SITE=/etc/caddy/sites/vhwpt.caddy
FILTER=/etc/fail2ban/filter.d/vhwpt-admin.conf
STAMP=$(date -u +%Y%m%d-%H%M%S)

die() { printf 'STOP: %s\n' "$*" >&2; exit 1; }
[[ $EUID -eq 0 ]] || die "run with sudo"

write_users() { # the bcrypt hash comes on stdin, never in argv
  local tmp; tmp=$(mktemp "$PRIVATE/.users.XXXXXX")
  php -r '$h = trim(stream_get_contents(STDIN)); if (!preg_match("/^\\$2[aby]\\$\\d\\d\\$/", $h)) exit(1); echo json_encode(["bruce" => $h], JSON_UNESCAPED_SLASHES), "\n";' > "$tmp" \
    || { rm -f "$tmp"; die "that is not a bcrypt hash"; }
  chown www-data:www-data "$tmp"; chmod 600 "$tmp"; mv -f "$tmp" "$USERS"
}

case "${1:-}" in
  install)
    if [[ -s "$USERS" ]]; then
      echo "password: $USERS already there, left as is"
    else
      [[ -s "$OLD_AUTH" ]] || die "no $OLD_AUTH to copy the password from; run set-password instead"
      awk '$1 == "bruce" { print $2 }' "$OLD_AUTH" | write_users
      echo "password: copied Bruce's existing hash to $USERS (www-data, 600)"
    fi

    install -d -m 755 /etc/caddy/sites-backup
    cp -a "$CADDY_SITE" "/etc/caddy/sites-backup/vhwpt.caddy.$STAMP"
    install -m 644 "$HERE/sites/vhwpt.caddy" "$CADDY_SITE"
    if ! caddy validate --adapter caddyfile --config /etc/caddy/Caddyfile >/dev/null 2>&1; then
      cp -a "/etc/caddy/sites-backup/vhwpt.caddy.$STAMP" "$CADDY_SITE"
      caddy validate --adapter caddyfile --config /etc/caddy/Caddyfile 2>&1 | tail -5 >&2 || true
      die "the new Caddy file did not validate; the old one is back in place"
    fi
    systemctl reload caddy
    echo "caddy: installed and reloaded (backup /etc/caddy/sites-backup/vhwpt.caddy.$STAMP)"

    if [[ -f "$FILTER" ]]; then cp -a "$FILTER" "$FILTER.bak-$STAMP"; fi
    install -m 644 "$HERE/fail2ban/filter.d/vhwpt-admin.conf" "$FILTER"
    fail2ban-client reload vhwpt-admin >/dev/null && echo "fail2ban: filter installed, jail reloaded"
    ;;
  set-password)
    read -r -s -p "New password for bruce: " pw; echo
    read -r -s -p "Again: " pw2; echo
    [[ "$pw" == "$pw2" ]] || die "the two did not match; nothing changed"
    [[ ${#pw} -ge 10 ]] || die "use at least 10 characters; nothing changed"
    printf '%s' "$pw" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_BCRYPT, ["cost" => 12]);' | write_users
    unset pw pw2
    echo "password: changed. Bruce's current sign-in keeps working until it expires (12 hours)."
    ;;
  *)
    sed -n '2,12p' "$0"; exit 1 ;;
esac
