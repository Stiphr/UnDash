<?php
/* End-to-end test of the Docker version's own sign-in: setup with the code, skipping the password, and setting, changing
 * and removing it later from Settings. php tests/docker_auth_test.php */
$SB = sys_get_temp_dir() . '/undash-da-' . getmypid();
foreach (["$SB/flash", "$SB/tmp", "$SB/php", "$SB/fs/var/local/emhttp"] as $d) @mkdir($d, 0777, true);
$port = 9800 + getmypid() % 150;
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", __DIR__ . '/router_harness.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null,
  ['UND_SANDBOX' => $SB, 'HOST_HOSTNAME' => 'nas', 'UNDASH_ALLOWED_HOSTS' => 'dash.example.com, *.home.example.net', 'PATH' => getenv('PATH')]);
usleep(600000);
$pass = 0; $fail = 0;
function t($n, $c, $d = '') { global $pass, $fail; if ($c) $pass++; else { $fail++; echo "FAIL $n" . ($d !== '' ? " -- $d" : '') . "\n"; } }
/** A tiny browser: keeps cookies, does not follow redirects. */
$JAR = [];
function req($method, $path, $form = null, $headers = []) {
  global $port, $JAR;
  $ck = []; foreach ($JAR as $k => $v) $ck[] = "$k=$v";
  $own = (bool)preg_grep('/^Host:/i', $headers);
  $h = array_merge($own ? [] : ['Host: nas.local:9099'], $ck ? ['Cookie: ' . implode('; ', $ck)] : [], $form !== null ? ['Content-Type: application/x-www-form-urlencoded'] : [], $headers);
  $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $h), 'content' => $form === null ? null : http_build_query($form), 'ignore_errors' => true, 'follow_location' => 0]]);
  $out = @file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
  $hh = $http_response_header ?? []; preg_match('#HTTP/\S+ (\d+)#', $hh[0] ?? '', $m);
  $loc = '';
  foreach ($hh as $l) {
    if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i', $l, $c)) { if ($c[2] === '' || $c[2] === 'deleted') unset($JAR[$c[1]]); else $JAR[$c[1]] = $c[2]; }
    if (preg_match('/^Location:\s*(\S+)/i', $l, $c)) $loc = $c[1];
  }
  return ['code' => (int)($m[1] ?? 0), 'body' => (string)$out, 'loc' => $loc];
}
function pre($html) { return preg_match('/name="pre" value="([a-f0-9]+)"/', $html, $m) ? $m[1] : ''; }
function csrf() { $r = req('GET', '/assets/boot.js'); return preg_match('/UND_CSRF="([a-f0-9]+)"/', $r['body'], $m) ? $m[1] : ''; }
function apicall($action, $data = []) { $c = csrf(); $r = req('POST', '/api', ['action' => $action, 'csrf_token' => $c] + $data, ["X-CSRF-Token: $c"]); return ['code' => $r['code'], 'j' => json_decode($r['body'], true)]; }
define('UND_DIR', "$SB/flash"); define('UND_TMP', "$SB/tmp"); define('UND_ROOT', dirname(__DIR__) . '/src');
require UND_ROOT . '/include/lib.php'; require UND_ROOT . '/include/auth.php';
und_setup_code_ensure();
$code = trim(file_get_contents(und_setup_file()));

// first start: the setup page offers a password (with the code) or going without one
$r = req('GET', '/');
t('first visit goes to setup', $r['code'] === 303 && $r['loc'] === '/setup');
$r = req('GET', '/setup');
t('setup page offers to skip, and recommends a password', strpos($r['body'], 'Continue without a password') !== false && strpos($r['body'], 'Recommended') !== false && strpos($r['body'], 'name="code"') !== false);
$p = pre($r['body']);
$r = req('POST', '/setup', ['pre' => 'forged', 'skip' => '1']);
t('skipping needs the page\'s own form token', $r['code'] === 200 && strpos($r['body'], 'The form expired') !== false && und_auth_kind() === 'none');
$r = req('GET', '/setup'); $p = pre($r['body']);
$r = req('POST', '/setup', ['pre' => $p, 'skip' => '1']);
t('skipping signs in without a code or password', $r['code'] === 303 && $r['loc'] === '/' && und_auth_kind() === 'open' && trim((string)@file_get_contents(und_setup_file())) === $code);
$r = req('GET', '/');
t('the dashboard opens', $r['code'] === 200 && strpos($r['body'], 'app.js') !== false);
t('boot reports that there is no password', (apicall('boot')['j']['auth'] ?? '') === 'open');
// another browser (no cookies) is let in too: that is what "no password" means
$mine = $JAR; $JAR = [];
t('without a password any browser gets in', req('GET', '/')['code'] === 200);
$other = $JAR; $JAR = $mine;
$JAR = [];
t('without a password a host name of someone else\'s is refused (DNS rebinding)', req('GET', '/', null, ['Host: evil.example:9099'])['code'] === 421 && !isset($JAR['undash_sid']));
t('... and so is the API, even with a session cookie', (function () use ($mine) { global $JAR; $JAR = $mine; return req('POST', '/api', ['action' => 'boot'], ['Host: tower.evil.example'])['code'] === 421; })());
$JAR = [];
t('the server\'s IP address, its name and the allowed names still work', req('GET', '/', null, ['Host: 192.168.1.10:9099'])['code'] === 200 && req('GET', '/', null, ['Host: nas:9099'])['code'] === 200
  && req('GET', '/', null, ['Host: dash.example.com'])['code'] === 200 && req('GET', '/', null, ['Host: ui.home.example.net'])['code'] === 200 && req('GET', '/', null, ['Host: home.example.net'])['code'] === 421);
t('the health check answers on any name', req('GET', '/health', null, ['Host: evil.example'])['code'] === 200);
t('without a password the .env (every key) cannot be downloaded', (function () use ($mine) { global $JAR; $JAR = $mine; $r = apicall('export', ['kind' => 'env']); return $r['code'] === 403 && strpos($r['j']['error'], 'password') !== false; })());
$JAR = $mine;
t('/setup and /login lead to the dashboard once signed in', req('GET', '/setup')['loc'] === '/' && req('GET', '/login')['loc'] === '/');

// add a password later from Settings
t('a short password is refused', apicall('password_set', ['code' => $code, 'password' => 'short', 'password2' => 'short'])['code'] === 400 && und_auth_kind() === 'open');
t('mismatched passwords are refused', apicall('password_set', ['code' => $code, 'password' => 'a long password 1', 'password2' => 'a long password 2'])['code'] === 400);
$r = apicall('password_set', ['password' => 'correct horse battery', 'password2' => 'correct horse battery']);
t('a visitor cannot lock the owner out: the first password needs the setup code', $r['code'] === 403 && und_auth_kind() === 'open' && apicall('password_set', ['code' => 'AAAA-BBBB-CCCC', 'password' => 'correct horse battery', 'password2' => 'correct horse battery'])['code'] === 403 && und_auth_kind() === 'open');
$r = apicall('password_set', ['code' => strtolower($code), 'password' => 'correct horse battery', 'password2' => 'correct horse battery']);
t('a password can be added with the setup code', $r['code'] === 200 && $r['j']['kind'] === 'file' && und_password_ok('correct horse battery'));
t('this browser stays signed in', req('GET', '/')['code'] === 200);
t('with a password any host name may ask (it still has to sign in)', (function () use ($mine) { global $JAR; $JAR = []; $c = req('GET', '/', null, ['Host: undash.example.org'])['code']; $JAR = $mine; return $c === 303; })());
t('with a password the .env can be downloaded', apicall('export', ['kind' => 'env'])['code'] === 200);
$JAR = $other;
$r = req('GET', '/');
t('the other browser that came in without a password is signed out', $r['code'] === 303 && $r['loc'] === '/login');
$JAR = $mine;

// change and remove need the current password
t('changing needs the current password', apicall('password_set', ['current' => 'nope', 'password' => 'another long one', 'password2' => 'another long one'])['code'] === 403 && und_password_ok('correct horse battery'));
t('changing with it works', apicall('password_set', ['current' => 'correct horse battery', 'password' => 'another long one', 'password2' => 'another long one'])['code'] === 200 && und_password_ok('another long one'));
t('removing needs confirmation', apicall('password_remove', ['current' => 'another long one'])['code'] === 400 && und_auth_kind() === 'file');
t('removing with the current password and confirmation goes back to no password', apicall('password_remove', ['current' => 'another long one', 'confirm' => 'yes'])['j']['kind'] === 'open');
t('a new setup code is ready for the next password', ($code2 = trim((string)@file_get_contents(und_setup_file()))) !== '' && $code2 !== $code);
t('wrong current passwords are throttled', (function () use ($code2) { apicall('password_set', ['code' => $code2, 'password' => 'third long password', 'password2' => 'third long password']);
  for ($i = 0; $i < 5; $i++) apicall('password_remove', ['current' => 'wrong', 'confirm' => 'yes']);
  return apicall('password_remove', ['current' => 'third long password', 'confirm' => 'yes'])['code'] === 429 && und_auth_kind() === 'file'; })());

// the real Save, through the whole API: settings come back the way the page sends them
$cfg = apicall('settings')['j']['config'];
t('settings as the page sees them save unchanged', apicall('save', ['config' => json_encode($cfg), 'creds' => '{}'])['code'] === 200);
$cfg['groups'][] = ['id' => 'abcd0001', 'name' => 'Test', 'columns' => 3, 'header' => true, 'section' => false, 'services' => [['id' => 'abcd1234', 'name' => 'Radarr', 'type' => 'radarr', 'url' => 'http://10.0.0.2:7878', 'href' => '', 'icon' => '', 'zone' => 'arr', 'options' => (object)[]]]];
$r = apicall('save', ['config' => json_encode($cfg), 'creds' => json_encode(['abcd1234' => ['key' => 'first-key-value']])]);
t('an app and its key save', $r['code'] === 200, json_encode($r['j']));
$cfg = apicall('settings')['j']['config'];
t('saving again with the key kept works', apicall('save', ['config' => json_encode($cfg), 'creds' => '{}'])['code'] === 200);
foreach ($cfg['groups'] as &$g) foreach ($g['services'] as &$sv) if ($sv['id'] === 'abcd1234') $sv['url'] = 'http://198.51.100.1:7878';
unset($g, $sv);
$r = apicall('save', ['config' => json_encode($cfg), 'creds' => '{}']);
t('a new address with the kept key is refused', $r['code'] === 400 && strpos((string)$r['j']['error'], 'Radarr') !== false, json_encode($r['j']));
t('so is Test, which would send it there', apicall('test', ['id' => 'abcd1234', 'config' => json_encode($cfg), 'creds' => '{}'])['code'] === 400);
t('and the card builder', apicall('probe', ['id' => 'abcd1234', 'config' => json_encode($cfg), 'creds' => '{}'])['code'] === 400);
t('a key inside the address is refused too', (function () use ($cfg) { foreach ($cfg['groups'] as &$g) foreach ($g['services'] as &$sv) if ($sv['id'] === 'abcd1234') { $sv['url'] = 'http://198.51.100.1/{{RADARR_API_KEY}}'; $sv['key'] = ''; } return apicall('test', ['id' => 'abcd1234', 'config' => json_encode($cfg), 'creds' => json_encode(['abcd1234' => ['key' => '']])])['code'] === 400; })());
t('typing the key again moves it', apicall('save', ['config' => json_encode($cfg), 'creds' => json_encode(['abcd1234' => ['key' => 'second-key-value']])])['code'] === 200);

/* ---- a VM's console address ---- */
$u = apicall('prefs', ['kind' => 'vms', 'key' => 'Automation', 'value' => json_encode(['console' => 'http://192.168.88.50/plugins/dynamix.vm.manager/vnc.html?autoconnect=true&host=192.168.88.50&port=&path=/wsproxy/5701/'])]);
t('a pasted console address is saved as its path', ($u['j']['layout']['vms']['items']['Automation']['console'] ?? '') === '/wsproxy/5701/', json_encode($u['j']['layout']['vms']['items'] ?? $u));
$u = apicall('prefs', ['kind' => 'vms', 'key' => 'Automation', 'value' => json_encode(['console' => 'javascript:alert(1)'])]);
t('anything else is refused', $u['code'] !== 200 && strpos((string)($u['j']['error'] ?? ''), 'console address') !== false);
$u = apicall('prefs', ['kind' => 'docker', 'key' => 'plex', 'value' => json_encode(['console' => '/wsproxy/5701/'])]);
t('containers have no console address', !isset($u['j']['layout']['docker']['items']['plex']['console']));
$u = apicall('prefs', ['kind' => 'vms', 'key' => 'Automation', 'value' => json_encode(['console' => ''])]);
t('it can be forgotten', !isset($u['j']['layout']['vms']['items']['Automation']));
/* ---- connecting a TrueNAS server through Settings ---- */
$u = apicall('unraid_save', ['url' => 'http://nas.test', 'key' => 'tn-secret-key', 'type' => 'truenas', 'user' => 'dash']);
t('a TrueNAS address without https is refused', $u['code'] !== 200 && strpos((string)($u['j']['error'] ?? ''), 'https://') !== false, json_encode($u));
$u = apicall('unraid_save', ['url' => 'https://nas.test', 'key' => 'tn-secret-key', 'type' => 'truenas', 'user' => 'bad name;']);
t('an odd user name is refused', $u['code'] !== 200);
$u = apicall('unraid_save', ['url' => 'https://nas.test', 'key' => 'tn-secret-key', 'type' => 'truenas', 'user' => 'dash']);
t('a TrueNAS connection saves', !empty($u['j']['ok']), json_encode($u));
$v = apicall('unraid_conf');
t('it comes back without its key', ($v['j']['type'] ?? '') === 'truenas' && ($v['j']['user'] ?? '') === 'dash' && ($v['j']['url'] ?? '') === 'https://nas.test' && !empty($v['j']['key_set']) && strpos(json_encode($v['j']), 'tn-secret-key') === false, json_encode($v));
t('the page is told what it is talking to', (apicall('boot')['j']['caps']['platform'] ?? '') === 'truenas');
$u = apicall('unraid_save', ['url' => 'https://nas.test/graphql', 'key' => '__KEEP__', 'type' => 'unraid', 'user' => '']);
t('the saved key is not handed to another kind of server', $u['code'] !== 200 && strpos((string)($u['j']['error'] ?? ''), 'Enter the API key again') !== false, json_encode($u));
$u = apicall('unraid_save', ['url' => 'https://other.test', 'key' => '__KEEP__', 'type' => 'truenas', 'user' => 'dash']);
t('nor to another address', $u['code'] !== 200);
$u = apicall('unraid_save', ['url' => '', 'key' => '', 'type' => 'unraid', 'user' => '']);
t('the connection can be cleared', !empty($u['j']['ok']) && (apicall('boot')['j']['caps']['platform'] ?? '') === 'unraid', json_encode($u));
proc_terminate($proc);
exec('rm -rf ' . escapeshellarg($SB));
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
