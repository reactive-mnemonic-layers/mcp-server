#!/usr/bin/env bash
#
# Runs the server scenarios of the MCP conformance suite against server.php. Needs PHP and Node.js.
# Arguments are passed on to the suite, for example: --scenario tools-list --verbose
#
set -euo pipefail
cd "$(dirname "$0")"

version=0.2.0
port="$(php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); echo explode(":", stream_socket_get_name($s, false))[1];')"
url="http://127.0.0.1:$port/mcp"

# Workers, because the suite sends some requests at the same time.
PHP_CLI_SERVER_WORKERS=4 php -S "127.0.0.1:$port" server.php 2> >(grep --line-buffered -vE ' (Accepted|Closing)$' >&2) &
server=$!
trap 'kill "$server" 2>/dev/null || true' EXIT

for _ in $(seq 50); do
    if curl --silent --output /dev/null "$url"; then
        break
    fi
    sleep 0.1
done
# Another program could have taken the port in the meantime.
if ! kill -0 "$server" 2>/dev/null || ! curl --silent --output /dev/null "$url"; then
    echo "The server did not start on port $port" >&2
    exit 1
fi

npx --yes "@modelcontextprotocol/conformance@$version" server \
    --url "$url" --suite all --spec-version 2026-07-28 --expected-failures expected-failures.yml "$@"
