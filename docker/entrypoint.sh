#!/bin/sh
set -e

# Persistent data directory + cache
mkdir -p /app/data /app/var/cache

PHP_BIN="$(command -v php)"
PHP_BIN="$(readlink -f "$PHP_BIN" 2>/dev/null || echo "$PHP_BIN")"

if [ "$(id -u)" = "0" ]; then
  chown -R www-data:www-data /app/data /app/var/cache 2>/dev/null || true
  chmod 770 /app/data /app/var/cache 2>/dev/null || true

  # Drop root when PHP can bind privileged ports (setcap) or DNS uses a high port.
  # Note: /usr/sbin is often missing from PATH in minimal images.
  CAN_DROP=0
  GETCAP_BIN="$(command -v getcap 2>/dev/null || true)"
  [ -x /usr/sbin/getcap ] && GETCAP_BIN=/usr/sbin/getcap
  if [ -n "$GETCAP_BIN" ] && "$GETCAP_BIN" "$PHP_BIN" 2>/dev/null | grep -q 'cap_net_bind_service'; then
    CAN_DROP=1
  fi
  case "${DNS_PORT:-53}" in
    ''|*[!0-9]*) ;;
    *) [ "${DNS_PORT:-53}" -gt 1023 ] && CAN_DROP=1 ;;
  esac

  if [ "$CAN_DROP" = "1" ]; then
    if [ -x /usr/sbin/runuser ]; then
      exec /usr/sbin/runuser -u www-data -- "$@"
    fi
    if command -v runuser >/dev/null 2>&1; then
      exec runuser -u www-data -- "$@"
    fi
  fi
fi

chmod 770 /app/data /app/var/cache 2>/dev/null || true
exec "$@"
