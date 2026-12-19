#!/bin/sh
# Starts a built image and checks the web server in it. sh tests/image_test.sh IMAGE
# Needs Docker. The container has no network: every request is made from inside it.
set -u
IMG="$1"; NAME="undash-image-test-$$"; FAILED=0
trap 'docker rm -f "$NAME" > /dev/null 2>&1' EXIT
ok() { if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: got '$2', expected '$3'"; FAILED=1; fi; }
in_c() { docker exec "$NAME" "$@"; }
healthy() { n=0; until [ "$(in_c wget -q -O - http://127.0.0.1:9099/health 2>/dev/null)" = ok ]; do n=$((n + 1)); [ $n -gt 40 ] && { docker logs "$NAME"; return 1; }; sleep 0.5; done; }

docker run -d --name "$NAME" --network none --cap-drop ALL --security-opt no-new-privileges:true --memory 1g --tmpfs /config:uid=99,gid=100 "$IMG" > /dev/null || exit 1
healthy; ok "it starts as an unprivileged user and answers" "$?" 0
ok "it runs as uid 99" "$(in_c id -u)" 99

cat <<'PHP' | docker exec -i "$NAME" php
<?php
$bad = 0;
function t($n, $c, $d = '') { global $bad; if (!$c) $bad++; echo ($c ? 'ok   ' : 'FAIL ') . $n . ($c || $d === '' ? '' : " -- $d") . "\n"; }
function raw($req, $wait = 10) { $s = stream_socket_client('tcp://127.0.0.1:9099', $a, $b, 5); if (!$s) return ''; stream_set_timeout($s, $wait); fwrite($s, $req); $o = ''; while (!feof($s) && ($x = fread($s, 8192)) !== false) { $o .= $x; if ($x === '' ) break; } fclose($s); return $o; }
function code($r) { return (int)substr($r, 9, 3); }
$JAR = [];
function req($m, $p, $body = null, $h = []) {
  global $JAR; $c = []; foreach ($JAR as $k => $v) $c[] = "$k=$v";
  $q = "$m $p HTTP/1.1\r\nHost: 127.0.0.1:9099\r\nConnection: close\r\n" . ($c ? 'Cookie: ' . implode('; ', $c) . "\r\n" : '') . implode('', array_map(function ($x) { return "$x\r\n"; }, $h));
  if ($body !== null) $q .= "Content-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($body) . "\r\n";
  $r = raw($q . "\r\n" . $body);
  if (preg_match_all('/^Set-Cookie: ([^=]+)=([^;\r\n]*)/mi', $r, $mm, PREG_SET_ORDER)) foreach ($mm as $x) $JAR[$x[1]] = $x[2];
  return $r;
}
// the finding: one request that claims a huge body ended a server process
$codes = [];
foreach (['999999999999', '9223372036854775807', '34359738368', '13000000'] as $n) for ($i = 0; $i < 10; $i++) $codes[code(raw("POST /login HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\nContent-Length: $n\r\n\r\n"))] = 1;
t('a huge Content-Length is refused', array_keys($codes) === [413], json_encode($codes));
$r = raw("POST /login HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\nTransfer-Encoding: chunked\r\n\r\n" . str_repeat("100000\r\n" . str_repeat('a', 1048576) . "\r\n", 13) . "0\r\n\r\n");
t('so is a body that says nothing about its size', code($r) === 413 || $r === '', substr($r, 0, 60));
$r = raw("GET /health HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
t('it still answers after that', code($r) === 200 && preg_match('/^ok\r?$/m', $r) === 1, $r);      // the body may come in chunks
// slow clients do not hold the PHP workers
$open = []; for ($i = 0; $i < 40; $i++) { $s = stream_socket_client('tcp://127.0.0.1:9099'); fwrite($s, "POST /login HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 1000\r\n\r\na"); $open[] = $s; }
$t0 = microtime(true); $r = raw("GET /health HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
t('forty unfinished requests do not block it', code($r) === 200 && microtime(true) - $t0 < 2); foreach ($open as $s) fclose($s);
// the application behind it
t('the first visit goes to setup', strpos(req('GET', '/'), 'Location: /setup') !== false);
$p = preg_match('/name="pre" value="([a-f0-9]+)"/', req('GET', '/setup'), $m) ? $m[1] : '';
t('going without a password works', code(req('POST', '/setup', "pre=$p&skip=1")) === 303);
$csrf = preg_match('/UND_CSRF="([a-f0-9]+)"/', req('GET', '/assets/boot.js'), $m) ? $m[1] : '';
$api = function ($b) use ($csrf) { return req('POST', '/api', $b, ["X-CSRF-Token: $csrf"]); };
t('the API answers', strpos($api('action=boot'), '"auth":"open"') !== false);
$r = $api('action=wallpaper_upload&data=' . str_repeat('A', 11000000));
t('a large upload within the limit reaches UnDash', code($r) === 422, substr($r, 0, 200));
t('static files are compressed', stripos(req('GET', '/assets/app.css', null, ['Accept-Encoding: gzip']), 'Content-Encoding: gzip') !== false);
t('the version of PHP is not shown', stripos(req('GET', '/'), 'X-Powered-By') === false);
t('odd paths reach the router unchanged', code(req('GET', '/state/plugins/dynamix.docker.manager/images/..%2F..%2Fetc%2Fpasswd')) === 404 && code(req('GET', '//include/config.php')) !== 200);
exit($bad ? 1 : 0);
PHP
ok "requests" "$?" 0
ok "the log has the visitor's address" "$(docker logs "$NAME" 2>&1 | grep -c 'password skipped from 127.0.0.1')" 1
ok "background jobs use the command line PHP" "$(in_c sh -c 'test -x /usr/local/bin/php && echo yes')" yes

# a PHP worker that dies is replaced
in_c sh -c 'for p in /proc/[0-9]*; do tr "\0" " " < $p/cmdline 2>/dev/null | grep -q "pool undash" && kill -9 ${p#/proc/}; done; true'
healthy; ok "it answers after every PHP worker was killed" "$?" 0

t0=$(date +%s); docker stop -t 20 "$NAME" > /dev/null; t1=$(date +%s)
ok "it stops promptly" "$([ $((t1 - t0)) -lt 10 ] && echo yes)" yes
docker start "$NAME" > /dev/null; healthy; ok "it starts again" "$?" 0
in_c sh -c 'kill -9 $(cat /tmp/undash-web/nginx.pid)'
ok "without its web server the container stops, so the restart policy can act" "$(timeout 20 docker wait "$NAME")" 1
exit $FAILED
