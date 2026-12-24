#!/bin/sh
# Render the optional HLS reverse-proxy location from HLS_PROXY_PREFIX and
# HLS_PROXY_UPSTREAM. Both variables must be set together; otherwise the
# included snippet is empty and no proxy location is registered.
set -eu

SNIPPET="/etc/nginx/snippets/hls-proxy.conf"
PREFIX="${HLS_PROXY_PREFIX:-}"
UPSTREAM="${HLS_PROXY_UPSTREAM:-}"

if [ -z "$PREFIX" ] && [ -z "$UPSTREAM" ]; then
    : > "$SNIPPET"
    exit 0
fi

if [ -z "$PREFIX" ] || [ -z "$UPSTREAM" ]; then
    echo "HLS proxy error: set both HLS_PROXY_PREFIX and HLS_PROXY_UPSTREAM (or leave both empty)" >&2
    exit 1
fi

PREFIX="$(printf '%s' "$PREFIX" | sed 's:/*$::')"
UPSTREAM="$(printf '%s' "$UPSTREAM" | sed 's:/*$::')"

case "$PREFIX" in
    /?*) ;;
    *)
        echo "HLS proxy error: HLS_PROXY_PREFIX must start with '/' and contain a path (e.g. /hls)" >&2
        exit 1
        ;;
esac

case "$PREFIX" in
    *[!A-Za-z0-9/_.-]*)
        echo "HLS proxy error: HLS_PROXY_PREFIX contains unsupported characters" >&2
        exit 1
        ;;
esac

case "$UPSTREAM" in
    http://?*|https://?*) ;;
    *)
        echo "HLS proxy error: HLS_PROXY_UPSTREAM must be an http(s) origin (e.g. https://example.com)" >&2
        exit 1
        ;;
esac

case "$UPSTREAM" in
    *[!A-Za-z0-9:/._-]*)
        echo "HLS proxy error: HLS_PROXY_UPSTREAM contains unsupported characters" >&2
        exit 1
        ;;
esac

UPSTREAM_HOST="${UPSTREAM#*://}"
case "$UPSTREAM_HOST" in
    ""|*/*)
        echo "HLS proxy error: HLS_PROXY_UPSTREAM must be an origin without a path" >&2
        exit 1
        ;;
esac

cat > "$SNIPPET" <<NGINX
location ^~ ${PREFIX}/ {
    proxy_pass ${UPSTREAM}/;
    proxy_http_version 1.1;
    proxy_set_header Host \$proxy_host;
    proxy_set_header Connection "";
    proxy_set_header X-Real-IP \$remote_addr;
    proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto \$scheme;
    proxy_ssl_server_name on;
    proxy_buffering off;
    proxy_read_timeout 60s;
    access_log off;
}
NGINX
