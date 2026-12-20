#!/usr/bin/env bash
# Packet's MCP tools over HTTP on a throwaway Kanboard, with the settings page and a website form in a browser.
# Usage: PLAYWRIGHT=<playwright package> bash Test/e2e/mcp.sh /path/to/McpServer
# KB_IMAGE, MCP_TEST_PORT and MCP_TEST_SUBNET (for when Docker's address pools are full) are optional.
set -euo pipefail
cd "$(dirname "$0")/../.."
mcp=$(cd "${1:?Pass a McpServer 0.7.0 checkout}" && pwd)
name=kb-mcp-packet-$$
work=$(mktemp -d)
cleanup() {
    docker rm -fv "$name" >/dev/null 2>&1 || true
    docker volume rm "$name" >/dev/null 2>&1 || true
    docker network rm "$name" >/dev/null 2>&1 || true
    rm -rf "$work"
}
trap cleanup EXIT
free_port() {
    for port in $(seq 18200 18299); do
        (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null || { echo "$port"; return; }
    done
    echo 'No free port in 18200-18299' >&2
    return 1
}
port=${MCP_TEST_PORT:-$(free_port)}
network=()
if [[ -n "${MCP_TEST_SUBNET:-}" ]]; then
    docker network create --subnet "$MCP_TEST_SUBNET" "$name" >/dev/null
    network=(--network "$name")
fi
cat >"$work/entry.sh" <<'ENTRY'
chown -R nginx:nginx /var/www/app/data
mkdir -p /etc/nginx/ssl
openssl req -x509 -nodes -newkey rsa:2048 -keyout /etc/nginx/ssl/kanboard.key -out /etc/nginx/ssl/kanboard.crt -subj /CN=test 2>/dev/null
exec /usr/bin/s6-svscan /etc/services.d
ENTRY
chmod -R a+rX "$work"
docker run --pull=never -d --name "$name" "${network[@]}" -p "127.0.0.1:$port:80" -e LOG_DRIVER=stderr \
    -v "$name:/var/www/app/data" --tmpfs /var/www/app/plugins:mode=0777 \
    -v "$mcp:/var/www/app/plugins/McpServer:ro" -v "$PWD:/var/www/app/plugins/Packet:ro" -v "$work/entry.sh:/tmp/entry.sh:ro" \
    --entrypoint /bin/sh "${KB_IMAGE:-kanboard/kanboard:latest}" /tmp/entry.sh >/dev/null
for i in {1..60}; do
    if curl -fs "http://127.0.0.1:$port/mcp/health" | grep '"status":"ok"'; then break; fi
    if [[ $i == 60 ]]; then docker logs "$name" 2>&1 | tail -20 >&2; exit 1; fi
    sleep 1
done

umask 077
docker exec -i -e PORT="$port" -u nginx "$name" php >"$work/seed.json" <<'PHP'
<?php
require '/var/www/app/app/common.php';
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\McpServer\Auth\TokenStore;

$container['configModel']->save(['application_url' => 'http://127.0.0.1:'.getenv('PORT').'/', 'mcpserver_limit_user_per_min' => 5000]);
$project = $container['projectModel']->create(['name' => 'Website']);
$other = $container['projectModel']->create(['name' => 'Hidden']);
$tokens = new TokenStore($container['db']);
$issued = [];
foreach (['operator' => [Role::APP_ADMIN, $project], 'outside' => [Role::APP_ADMIN, $other], 'member' => [Role::APP_USER, $project], 'manager' => [Role::APP_USER, $project]] as $user => [$role, $in]) {
    $id = $container['userModel']->create(['username' => $user, 'password' => 'fixture-'.$user, 'role' => $role]);
    $container['projectUserRoleModel']->addUser($in, $id, $user === 'manager' ? Role::PROJECT_MANAGER : Role::PROJECT_MEMBER);
    if ($user === 'manager') {
        $personal = bin2hex(random_bytes(32));
        $container['db']->table('users')->eq('id', $id)->update(['api_access_token' => $personal]);
        $issued['rpc'] = base64_encode($user.':'.$personal);
    }
    $issued[$user] = $user.':'.$tokens->issue($id, 'e2e', 'write', null)['token'];
    $issued[$user.'Read'] = $user.':'.$tokens->issue($id, 'e2e read', 'read', null)['token'];
}
echo json_encode(['project' => $project, 'other' => $other, 'tokens' => $issued], JSON_THROW_ON_ERROR);
PHP
BOARD="http://127.0.0.1:$port/" node Test/e2e/mcp.mjs "$work/seed.json"
if docker logs "$name" 2>&1 | grep -E 'refused provider|PHP (Warning|Fatal|Deprecated)|failed with|-byte input schema'; then
    echo 'Unexpected lines in the server log' >&2
    exit 1
fi
echo 'PASS nothing refused and no PHP errors in the server log'
