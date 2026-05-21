<?php
/**
 * filemanager.php — Single-file modern PHP file manager
 * No dependencies. Works on PHP 7.4+.
 */

// ============================================================
// 1. CONFIGURATION
// ============================================================
define('ROOT_DIR', __DIR__);
define('MAX_UPLOAD_MB', 100);
define('APP_TITLE', 'File Manager');

$users = [
    'admin' => 'your_password',
    'user'  => 'pass456',
];

$BLOCKED_EXT = ['php','phtml','phar','php3','php4','php5','php7','pht','exe','sh','bat','cmd','com','dll','so','msi','jsp','asp','aspx','cgi','pl'];
$EDITABLE_EXT = ['php','js','mjs','cjs','html','htm','css','scss','less','json','xml','md','txt','sh','yaml','yml','ini','log','sql','env','conf','config','py','rb','go','java','c','cpp','h','hpp','ts','tsx','jsx','vue','svelte','toml','dockerfile','gitignore','htaccess','lock','svg'];
$IMAGE_EXT = ['jpg','jpeg','png','gif','webp','svg','bmp','ico','avif'];
$VIDEO_EXT = ['mp4','webm','ogv','mov'];
$AUDIO_EXT = ['mp3','ogg','wav','m4a','flac','aac'];
$ARCHIVE_EXT = ['zip'];

// ============================================================
// 2. SESSION & AUTH
// ============================================================
session_name('fmsess');
session_start();

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
$CSRF = $_SESSION['csrf'];

function logged_in(): bool {
    return !empty($_SESSION['user']);
}

function check_csrf(): void {
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf'] ?? $_GET['csrf'] ?? '';
    if (!hash_equals($_SESSION['csrf'] ?? '', $token)) {
        json_response(['ok' => false, 'error' => 'Invalid CSRF token'], 403);
    }
}

// Logout
if (isset($_GET['logout'])) {
    $_SESSION = [];
    session_destroy();
    header('Location: ?');
    exit;
}

// Login submit
$login_error = '';
if (!logged_in() && isset($_POST['login_user'])) {
    $u = trim($_POST['login_user']);
    $p = $_POST['login_pass'] ?? '';
    if (isset($users[$u]) && hash_equals((string)$users[$u], $p)) {
        session_regenerate_id(true);
        $_SESSION['user'] = $u;
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        header('Location: ?');
        exit;
    }
    $login_error = 'Invalid username or password.';
}

// ============================================================
// 3. HELPERS
// ============================================================
function json_response(array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data);
    exit;
}

/**
 * Resolve a path safely under ROOT_DIR.
 * Returns absolute path or false. If $must_exist is false, validates the parent only.
 */
function safe_path(string $rel, bool $must_exist = true) {
    $rel = str_replace(['\\', "\0"], ['/', ''], $rel);
    $rel = ltrim($rel, '/');
    $full = rtrim(ROOT_DIR, '/\\') . DIRECTORY_SEPARATOR . $rel;
    $rootReal = realpath(ROOT_DIR);
    if ($rootReal === false) return false;

    if ($must_exist) {
        $real = realpath($full);
        if ($real === false) return false;
        if (strncmp($real, $rootReal, strlen($rootReal)) !== 0) return false;
        return $real;
    } else {
        $parent = dirname($full);
        $parentReal = realpath($parent);
        if ($parentReal === false) return false;
        if (strncmp($parentReal, $rootReal, strlen($rootReal)) !== 0) return false;
        return $parentReal . DIRECTORY_SEPARATOR . basename($full);
    }
}

function rel_path(string $abs): string {
    $rootReal = realpath(ROOT_DIR);
    $rel = ltrim(substr($abs, strlen($rootReal)), '/\\');
    return str_replace('\\', '/', $rel);
}

function format_bytes(int $b): string {
    $units = ['B','KB','MB','GB','TB'];
    $i = 0; $n = (float)$b;
    while ($n >= 1024 && $i < count($units) - 1) { $n /= 1024; $i++; }
    return ($i === 0 ? (int)$n : number_format($n, 1)) . ' ' . $units[$i];
}

function get_ext(string $name): string {
    return strtolower(pathinfo($name, PATHINFO_EXTENSION));
}

function is_blocked_ext(string $name): bool {
    global $BLOCKED_EXT;
    $ext = get_ext($name);
    return in_array($ext, $BLOCKED_EXT, true);
}

function rrmdir(string $dir): bool {
    if (!is_dir($dir)) return @unlink($dir);
    foreach (scandir($dir) as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $dir . DIRECTORY_SEPARATOR . $f;
        is_dir($p) ? rrmdir($p) : @unlink($p);
    }
    return @rmdir($dir);
}

function rcopy(string $src, string $dst): bool {
    if (is_dir($src)) {
        if (!is_dir($dst) && !@mkdir($dst, 0755, true)) return false;
        foreach (scandir($src) as $f) {
            if ($f === '.' || $f === '..') continue;
            if (!rcopy($src . DIRECTORY_SEPARATOR . $f, $dst . DIRECTORY_SEPARATOR . $f)) return false;
        }
        return true;
    }
    return @copy($src, $dst);
}

function file_kind(string $path, string $name): string {
    global $IMAGE_EXT, $VIDEO_EXT, $AUDIO_EXT, $EDITABLE_EXT, $ARCHIVE_EXT;
    if (is_dir($path)) return 'dir';
    $ext = get_ext($name);
    if (in_array($ext, $IMAGE_EXT, true)) return 'image';
    if (in_array($ext, $VIDEO_EXT, true)) return 'video';
    if (in_array($ext, $AUDIO_EXT, true)) return 'audio';
    if ($ext === 'pdf') return 'pdf';
    if (in_array($ext, $ARCHIVE_EXT, true)) return 'archive';
    if (in_array($ext, $EDITABLE_EXT, true)) return 'text';
    return 'file';
}

function dir_size(string $dir): int {
    $size = 0;
    if (!is_dir($dir)) return 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) { if ($f->isFile()) $size += $f->getSize(); }
    return $size;
}

// ============================================================
// 3b. INLINE SVG ICONS (single source for PHP markup and JS)
// ============================================================
$ICONS = [
    'folder'        => '<path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
    'folder-open'   => '<path d="m6 14 1.5-2.9A2 2 0 0 1 9.24 10H20a2 2 0 0 1 1.94 2.5l-1.54 6a2 2 0 0 1-1.95 1.5H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h3.9a2 2 0 0 1 1.69.9l.81 1.2a2 2 0 0 0 1.67.9H18a2 2 0 0 1 2 2v2"/>',
    'folder-plus'   => '<path d="M12 10v6"/><path d="M9 13h6"/><path d="M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z"/>',
    'file'          => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/>',
    'file-text'     => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/>',
    'file-plus'     => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M9 15h6"/><path d="M12 12v6"/>',
    'image'         => '<rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.1-3.1a2 2 0 0 0-2.8 0L6 21"/>',
    'video'         => '<path d="m22 8-6 4 6 4V8Z"/><rect width="14" height="12" x="2" y="6" rx="2" ry="2"/>',
    'music'         => '<path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/>',
    'package'       => '<path d="M16.5 9.4 7.5 4.21"/><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
    'upload'        => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" x2="12" y1="3" y2="15"/>',
    'download'      => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>',
    'refresh'       => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>',
    'grid'          => '<rect width="7" height="7" x="3" y="3" rx="1"/><rect width="7" height="7" x="14" y="3" rx="1"/><rect width="7" height="7" x="14" y="14" rx="1"/><rect width="7" height="7" x="3" y="14" rx="1"/>',
    'list'          => '<line x1="8" x2="21" y1="6" y2="6"/><line x1="8" x2="21" y1="12" y2="12"/><line x1="8" x2="21" y1="18" y2="18"/><line x1="3" x2="3.01" y1="6" y2="6"/><line x1="3" x2="3.01" y1="12" y2="12"/><line x1="3" x2="3.01" y1="18" y2="18"/>',
    'search'        => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
    'home'          => '<path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
    'moon'          => '<path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/>',
    'sun'           => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/>',
    'logout'        => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/>',
    'menu'          => '<line x1="4" x2="20" y1="12" y2="12"/><line x1="4" x2="20" y1="6" y2="6"/><line x1="4" x2="20" y1="18" y2="18"/>',
    'trash'         => '<path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" x2="10" y1="11" y2="17"/><line x1="14" x2="14" y1="11" y2="17"/>',
    'scissors'      => '<circle cx="6" cy="6" r="3"/><path d="M8.12 8.12 12 12"/><path d="M20 4 8.12 15.88"/><circle cx="6" cy="18" r="3"/><path d="M14.8 14.8 20 20"/>',
    'copy'          => '<rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
    'x'             => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
    'save'          => '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/>',
    'pencil'        => '<path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/><path d="m15 5 4 4"/>',
    'external'      => '<path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>',
    'more'          => '<circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/><circle cx="5" cy="12" r="1"/>',
    'chevron-right' => '<path d="m9 18 6-6-6-6"/>',
    'chevron-down'  => '<path d="m6 9 6 6 6-6"/>',
    'alert'         => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
    'arrow-up'      => '<path d="m5 12 7-7 7 7"/><path d="M12 19V5"/>',
    'arrow-down'    => '<path d="M12 5v14"/><path d="m19 12-7 7-7-7"/>',
];

function icon(string $name, int $size = 18): string {
    global $ICONS;
    $inner = $ICONS[$name] ?? '';
    return '<svg class="ico" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" '
         . 'fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" '
         . 'stroke-linejoin="round" aria-hidden="true">' . $inner . '</svg>';
}

// ============================================================
// 4. AJAX / ACTION HANDLER
// ============================================================
$action = $_REQUEST['action'] ?? $_REQUEST['do'] ?? '';

if ($action !== '') {
    if (!logged_in()) json_response(['ok' => false, 'error' => 'Not authenticated'], 401);

    // Streaming actions (download / preview / get_file inline)
    $streaming = ['download', 'raw', 'thumb', 'download_zip'];
    if (!in_array($action, $streaming, true)) {
        // Mutating endpoints require CSRF
        $mutating = ['upload','delete','rename','mkdir','mkfile','move','save_file','zip','unzip'];
        if (in_array($action, $mutating, true)) check_csrf();
    }

    try {
        switch ($action) {

            case 'list_dir': {
                $rel = $_GET['path'] ?? '';
                $abs = safe_path($rel);
                if ($abs === false || !is_dir($abs)) json_response(['ok' => false, 'error' => 'Invalid directory']);
                $items = [];
                $entries = @scandir($abs);
                if ($entries === false) json_response(['ok' => false, 'error' => 'Cannot read directory']);
                foreach ($entries as $e) {
                    if ($e === '.' || $e === '..') continue;
                    $p = $abs . DIRECTORY_SEPARATOR . $e;
                    $isDir = is_dir($p);
                    $items[] = [
                        'name'  => $e,
                        'path'  => rel_path($p),
                        'type'  => $isDir ? 'dir' : 'file',
                        'kind'  => file_kind($p, $e),
                        'size'  => $isDir ? 0 : (int)@filesize($p),
                        'mtime' => (int)@filemtime($p),
                        'ext'   => $isDir ? '' : get_ext($e),
                    ];
                }
                $_SESSION['last_dir'] = rel_path($abs);
                json_response([
                    'ok'    => true,
                    'cwd'   => rel_path($abs),
                    'items' => $items,
                ]);
            }

            case 'tree': {
                // Returns top-level + one level deep tree starting at given path
                $rel = $_GET['path'] ?? '';
                $abs = safe_path($rel);
                if ($abs === false || !is_dir($abs)) json_response(['ok' => false, 'error' => 'Invalid path']);
                $build = function($dir, $depth) use (&$build) {
                    $out = [];
                    $entries = @scandir($dir);
                    if (!$entries) return $out;
                    foreach ($entries as $e) {
                        if ($e === '.' || $e === '..') continue;
                        $p = $dir . DIRECTORY_SEPARATOR . $e;
                        if (!is_dir($p)) continue;
                        $node = ['name' => $e, 'path' => rel_path($p), 'children' => []];
                        if ($depth > 0) $node['children'] = $build($p, $depth - 1);
                        $out[] = $node;
                    }
                    return $out;
                };
                json_response(['ok' => true, 'tree' => $build($abs, 1)]);
            }

            case 'upload': {
                $relDir = $_POST['path'] ?? '';
                $abs = safe_path($relDir);
                if ($abs === false || !is_dir($abs)) json_response(['ok' => false, 'error' => 'Invalid directory']);
                if (empty($_FILES['files'])) json_response(['ok' => false, 'error' => 'No files']);
                $files = $_FILES['files'];
                $count = is_array($files['name']) ? count($files['name']) : 1;
                $uploaded = [];
                $maxBytes = MAX_UPLOAD_MB * 1024 * 1024;
                for ($i = 0; $i < $count; $i++) {
                    $name = is_array($files['name']) ? $files['name'][$i] : $files['name'];
                    $tmp  = is_array($files['tmp_name']) ? $files['tmp_name'][$i] : $files['tmp_name'];
                    $err  = is_array($files['error']) ? $files['error'][$i] : $files['error'];
                    $size = is_array($files['size']) ? $files['size'][$i] : $files['size'];
                    if ($err !== UPLOAD_ERR_OK) continue;
                    if ($size > $maxBytes) continue;
                    $name = basename($name);
                    if ($name === '' || $name[0] === '.') continue;
                    if (is_blocked_ext($name)) continue;
                    $dest = $abs . DIRECTORY_SEPARATOR . $name;
                    // ensure unique
                    $base = pathinfo($name, PATHINFO_FILENAME);
                    $ext  = pathinfo($name, PATHINFO_EXTENSION);
                    $n = 1;
                    while (file_exists($dest)) {
                        $newName = $base . ' (' . $n . ')' . ($ext ? '.' . $ext : '');
                        $dest = $abs . DIRECTORY_SEPARATOR . $newName;
                        $n++;
                    }
                    if (@move_uploaded_file($tmp, $dest)) $uploaded[] = basename($dest);
                }
                json_response(['ok' => true, 'uploaded' => $uploaded]);
            }

            case 'delete': {
                $items = json_decode($_POST['items'] ?? '[]', true);
                if (!is_array($items) || empty($items)) json_response(['ok' => false, 'error' => 'No items']);
                $deleted = 0;
                foreach ($items as $rel) {
                    $abs = safe_path($rel);
                    if ($abs === false || $abs === realpath(ROOT_DIR)) continue;
                    if (is_dir($abs) ? rrmdir($abs) : @unlink($abs)) $deleted++;
                }
                json_response(['ok' => true, 'deleted' => $deleted]);
            }

            case 'rename': {
                $rel = $_POST['path'] ?? '';
                $newName = basename($_POST['new_name'] ?? '');
                if ($newName === '' || strpbrk($newName, '/\\') !== false) json_response(['ok' => false, 'error' => 'Invalid name']);
                $abs = safe_path($rel);
                if ($abs === false) json_response(['ok' => false, 'error' => 'Invalid path']);
                if (!is_dir($abs) && is_blocked_ext($newName)) json_response(['ok' => false, 'error' => 'Blocked extension']);
                $newAbs = dirname($abs) . DIRECTORY_SEPARATOR . $newName;
                if (file_exists($newAbs)) json_response(['ok' => false, 'error' => 'Target already exists']);
                if (!@rename($abs, $newAbs)) json_response(['ok' => false, 'error' => 'Rename failed']);
                json_response(['ok' => true, 'path' => rel_path($newAbs)]);
            }

            case 'mkdir': {
                $relDir = $_POST['path'] ?? '';
                $name = basename($_POST['name'] ?? '');
                if ($name === '' || strpbrk($name, '/\\') !== false) json_response(['ok' => false, 'error' => 'Invalid name']);
                $abs = safe_path($relDir);
                if ($abs === false || !is_dir($abs)) json_response(['ok' => false, 'error' => 'Invalid directory']);
                $target = $abs . DIRECTORY_SEPARATOR . $name;
                if (file_exists($target)) json_response(['ok' => false, 'error' => 'Already exists']);
                if (!@mkdir($target, 0755)) json_response(['ok' => false, 'error' => 'Cannot create']);
                json_response(['ok' => true]);
            }

            case 'mkfile': {
                $relDir = $_POST['path'] ?? '';
                $name = basename($_POST['name'] ?? '');
                if ($name === '' || strpbrk($name, '/\\') !== false) json_response(['ok' => false, 'error' => 'Invalid name']);
                if (is_blocked_ext($name)) json_response(['ok' => false, 'error' => 'Blocked extension']);
                $abs = safe_path($relDir);
                if ($abs === false || !is_dir($abs)) json_response(['ok' => false, 'error' => 'Invalid directory']);
                $target = $abs . DIRECTORY_SEPARATOR . $name;
                if (file_exists($target)) json_response(['ok' => false, 'error' => 'Already exists']);
                if (@file_put_contents($target, '') === false) json_response(['ok' => false, 'error' => 'Cannot create']);
                json_response(['ok' => true]);
            }

            case 'move': {
                $items = json_decode($_POST['items'] ?? '[]', true);
                $relDest = $_POST['dest'] ?? '';
                $mode = $_POST['mode'] ?? 'move'; // move | copy
                $absDest = safe_path($relDest);
                if ($absDest === false || !is_dir($absDest)) json_response(['ok' => false, 'error' => 'Invalid destination']);
                $done = 0;
                foreach ((array)$items as $rel) {
                    $src = safe_path($rel);
                    if ($src === false || $src === realpath(ROOT_DIR)) continue;
                    $name = basename($src);
                    $target = $absDest . DIRECTORY_SEPARATOR . $name;
                    // avoid moving a directory into itself or its own subtree
                    if (is_dir($src) && ($absDest === $src ||
                        strncmp($absDest . DIRECTORY_SEPARATOR, $src . DIRECTORY_SEPARATOR, strlen($src) + 1) === 0)) continue;
                    if (file_exists($target)) {
                        $b = pathinfo($name, PATHINFO_FILENAME);
                        $e = pathinfo($name, PATHINFO_EXTENSION);
                        $i = 1;
                        do {
                            $newName = $b . ' (' . $i . ')' . ($e ? '.' . $e : '');
                            $target = $absDest . DIRECTORY_SEPARATOR . $newName;
                            $i++;
                        } while (file_exists($target));
                    }
                    $ok = $mode === 'copy' ? rcopy($src, $target) : @rename($src, $target);
                    if ($ok) $done++;
                }
                json_response(['ok' => true, 'done' => $done]);
            }

            case 'get_file': {
                $rel = $_GET['path'] ?? '';
                $abs = safe_path($rel);
                if ($abs === false || !is_file($abs)) json_response(['ok' => false, 'error' => 'Not a file']);
                if (filesize($abs) > 5 * 1024 * 1024) json_response(['ok' => false, 'error' => 'File too large for editor (>5MB)']);
                $content = @file_get_contents($abs);
                if ($content === false) json_response(['ok' => false, 'error' => 'Cannot read file']);
                json_response(['ok' => true, 'content' => $content, 'ext' => get_ext($abs)]);
            }

            case 'save_file': {
                $rel = $_POST['path'] ?? '';
                $abs = safe_path($rel);
                if ($abs === false || !is_file($abs)) json_response(['ok' => false, 'error' => 'Not a file']);
                if (is_blocked_ext(basename($abs))) {
                    // Allow editing existing blocked files? Be conservative — disallow saving them.
                    json_response(['ok' => false, 'error' => 'Editing this file type is blocked']);
                }
                $content = $_POST['content'] ?? '';
                if (@file_put_contents($abs, $content) === false) json_response(['ok' => false, 'error' => 'Save failed']);
                json_response(['ok' => true]);
            }

            case 'zip': {
                if (!class_exists('ZipArchive')) json_response(['ok' => false, 'error' => 'ZipArchive not available']);
                $items = json_decode($_POST['items'] ?? '[]', true);
                $relDir = $_POST['path'] ?? '';
                $absDir = safe_path($relDir);
                if ($absDir === false || !is_dir($absDir)) json_response(['ok' => false, 'error' => 'Invalid directory']);
                $zipName = 'archive_' . date('Ymd_His') . '.zip';
                $zipPath = $absDir . DIRECTORY_SEPARATOR . $zipName;
                $zip = new ZipArchive();
                if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true)
                    json_response(['ok' => false, 'error' => 'Cannot create zip']);
                foreach ((array)$items as $rel) {
                    $src = safe_path($rel);
                    if ($src === false) continue;
                    if (is_dir($src)) {
                        $base = basename($src);
                        $zip->addEmptyDir($base);
                        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
                        foreach ($it as $f) {
                            $localPath = $base . '/' . str_replace('\\','/', substr($f->getPathname(), strlen($src) + 1));
                            if ($f->isDir()) $zip->addEmptyDir($localPath);
                            else $zip->addFile($f->getPathname(), $localPath);
                        }
                    } else {
                        $zip->addFile($src, basename($src));
                    }
                }
                $zip->close();
                json_response(['ok' => true, 'zip' => rel_path($zipPath)]);
            }

            case 'unzip': {
                if (!class_exists('ZipArchive')) json_response(['ok' => false, 'error' => 'ZipArchive not available']);
                $rel = $_POST['path'] ?? '';
                $abs = safe_path($rel);
                if ($abs === false || !is_file($abs)) json_response(['ok' => false, 'error' => 'Not a file']);
                $zip = new ZipArchive();
                if ($zip->open($abs) !== true) json_response(['ok' => false, 'error' => 'Cannot open zip']);
                $dest = dirname($abs) . DIRECTORY_SEPARATOR . pathinfo($abs, PATHINFO_FILENAME);
                if (!is_dir($dest)) @mkdir($dest, 0755, true);
                // Validate entries (no traversal, no blocked ext)
                global $BLOCKED_EXT;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entry = $zip->getNameIndex($i);
                    if (strpos($entry, '..') !== false || strpos($entry, ':') !== false) {
                        $zip->close();
                        json_response(['ok' => false, 'error' => 'Unsafe entry in archive']);
                    }
                    $eExt = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
                    if (in_array($eExt, $BLOCKED_EXT, true)) {
                        $zip->close();
                        json_response(['ok' => false, 'error' => 'Archive contains blocked file: ' . $entry]);
                    }
                }
                $zip->extractTo($dest);
                $zip->close();
                json_response(['ok' => true, 'dest' => rel_path($dest)]);
            }

            case 'download': {
                $rel = $_GET['path'] ?? '';
                $abs = safe_path($rel);
                if ($abs === false || !is_file($abs)) { http_response_code(404); exit('Not found'); }
                header('Content-Type: application/octet-stream');
                header('Content-Disposition: attachment; filename="' . basename($abs) . '"');
                header('Content-Length: ' . filesize($abs));
                header('X-Content-Type-Options: nosniff');
                while (ob_get_level() > 0) ob_end_clean();
                readfile($abs);
                exit;
            }

            case 'raw': {
                $rel = $_GET['path'] ?? '';
                $abs = safe_path($rel);
                if ($abs === false || !is_file($abs)) { http_response_code(404); exit; }
                $ext = get_ext($abs);
                $mime = 'application/octet-stream';
                $map = [
                    'jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif',
                    'webp'=>'image/webp','svg'=>'image/svg+xml','bmp'=>'image/bmp','ico'=>'image/x-icon','avif'=>'image/avif',
                    'mp4'=>'video/mp4','webm'=>'video/webm','ogv'=>'video/ogg','mov'=>'video/quicktime',
                    'mp3'=>'audio/mpeg','ogg'=>'audio/ogg','wav'=>'audio/wav','m4a'=>'audio/mp4','flac'=>'audio/flac','aac'=>'audio/aac',
                    'pdf'=>'application/pdf',
                ];
                if (isset($map[$ext])) $mime = $map[$ext];
                header('Content-Type: ' . $mime);
                header('Content-Length: ' . filesize($abs));
                header('X-Content-Type-Options: nosniff');
                if ($ext === 'svg') header('Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\'');
                while (ob_get_level() > 0) ob_end_clean();
                readfile($abs);
                exit;
            }

            case 'download_zip': {
                if (!class_exists('ZipArchive')) { http_response_code(500); exit('No zip support'); }
                $itemsRaw = $_GET['items'] ?? '[]';
                $items = json_decode($itemsRaw, true) ?: [];
                if (empty($items)) { http_response_code(400); exit('No items'); }
                $tmp = tempnam(sys_get_temp_dir(), 'fmzip_');
                @unlink($tmp); $tmp .= '.zip';
                $zip = new ZipArchive();
                if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { http_response_code(500); exit('zip fail'); }
                foreach ($items as $rel) {
                    $src = safe_path($rel);
                    if ($src === false) continue;
                    if (is_dir($src)) {
                        $base = basename($src);
                        $zip->addEmptyDir($base);
                        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
                        foreach ($it as $f) {
                            $localPath = $base . '/' . str_replace('\\','/', substr($f->getPathname(), strlen($src) + 1));
                            if ($f->isDir()) $zip->addEmptyDir($localPath);
                            else $zip->addFile($f->getPathname(), $localPath);
                        }
                    } else {
                        $zip->addFile($src, basename($src));
                    }
                }
                $zip->close();
                $name = 'download_' . date('Ymd_His') . '.zip';
                header('Content-Type: application/zip');
                header('Content-Disposition: attachment; filename="' . $name . '"');
                header('Content-Length: ' . filesize($tmp));
                while (ob_get_level() > 0) ob_end_clean();
                readfile($tmp);
                @unlink($tmp);
                exit;
            }

            default:
                json_response(['ok' => false, 'error' => 'Unknown action: ' . $action], 400);
        }
    } catch (Throwable $e) {
        json_response(['ok' => false, 'error' => $e->getMessage()], 500);
    }
}

// ============================================================
// 5. RENDER LOGIN OR APP
// ============================================================
$LAST_DIR = $_SESSION['last_dir'] ?? '';
$USERNAME = $_SESSION['user'] ?? '';
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="color-scheme" content="light dark">
<title><?= htmlspecialchars(APP_TITLE) ?></title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%236c63ff' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'><path d='M20 20a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-7.9a2 2 0 0 1-1.69-.9L9.6 3.9A2 2 0 0 0 7.93 3H4a2 2 0 0 0-2 2v13a2 2 0 0 0 2 2Z'/></svg>">
<style>
:root {
    --accent: #6c63ff;
    --accent-soft: #6c63ff22;
    --accent-hover: #5a52e0;
    --bg: #f7f7fb;
    --surface: #ffffff;
    --surface-2: #f1f2f7;
    --sidebar: #1e1e2e;
    --sidebar-text: #cdd6f4;
    --sidebar-muted: #7f849c;
    --sidebar-hover: #2a2a3e;
    --sidebar-active: #6c63ff;
    --text: #1e1e2e;
    --text-muted: #6c7086;
    --border: #e5e7eb;
    --border-soft: #eef0f4;
    --danger: #ef4444;
    --success: #10b981;
    --warning: #f59e0b;
    --shadow: 0 1px 2px rgba(0,0,0,.04), 0 4px 12px rgba(0,0,0,.06);
    --shadow-lg: 0 10px 25px -5px rgba(0,0,0,.1), 0 8px 10px -6px rgba(0,0,0,.06);
    --radius: 10px;
    --radius-sm: 6px;
    --transition: 150ms cubic-bezier(.4,0,.2,1);
}
[data-theme="dark"] {
    --bg: #11111b;
    --surface: #181825;
    --surface-2: #1e1e2e;
    --sidebar: #0d0d14;
    --sidebar-hover: #1e1e2e;
    --text: #cdd6f4;
    --text-muted: #9399b2;
    --border: #313244;
    --border-soft: #1e1e2e;
    --shadow: 0 1px 2px rgba(0,0,0,.3), 0 4px 12px rgba(0,0,0,.3);
    --shadow-lg: 0 10px 25px -5px rgba(0,0,0,.5), 0 8px 10px -6px rgba(0,0,0,.4);
}
* { box-sizing: border-box; }
html, body { height: 100%; }
body {
    margin: 0;
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif, "Apple Color Emoji", "Segoe UI Emoji";
    font-size: 14px;
    line-height: 1.5;
    color: var(--text);
    background: var(--bg);
    -webkit-font-smoothing: antialiased;
}
button, input, select, textarea { font: inherit; color: inherit; }
button { cursor: pointer; border: 0; background: transparent; }
a { color: var(--accent); text-decoration: none; }
.ico { display: inline-block; flex-shrink: 0; vertical-align: middle; }

/* ============== LOGIN ============== */
.login-wrap {
    display: flex; align-items: center; justify-content: center;
    min-height: 100vh; padding: 20px;
    background:
        radial-gradient(circle at 20% 20%, rgba(108,99,255,.15), transparent 50%),
        radial-gradient(circle at 80% 80%, rgba(108,99,255,.1), transparent 50%),
        var(--bg);
}
.login-card {
    width: 100%; max-width: 380px;
    background: var(--surface);
    border-radius: 16px;
    padding: 36px 32px;
    box-shadow: var(--shadow-lg);
    border: 1px solid var(--border);
}
.login-logo {
    width: 56px; height: 56px;
    background: linear-gradient(135deg, var(--accent), #8b80ff);
    border-radius: 14px;
    display: grid; place-items: center;
    color: #fff; margin-bottom: 16px;
    box-shadow: 0 8px 20px -6px var(--accent);
}
.login-card h1 { margin: 0 0 4px; font-size: 22px; }
.login-card p { margin: 0 0 24px; color: var(--text-muted); }
.login-card label { display: block; font-size: 12px; font-weight: 600; color: var(--text-muted); margin: 14px 0 6px; text-transform: uppercase; letter-spacing: .04em; }
.login-card input {
    width: 100%; padding: 11px 14px;
    background: var(--surface-2);
    border: 1px solid var(--border);
    border-radius: var(--radius-sm);
    transition: var(--transition);
    outline: none;
}
.login-card input:focus { border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-soft); }
.btn-primary {
    width: 100%; margin-top: 22px; padding: 12px;
    background: var(--accent); color: white;
    border-radius: var(--radius-sm); font-weight: 600;
    transition: var(--transition);
}
.btn-primary:hover { background: var(--accent-hover); }
.login-error {
    background: #fee2e2; color: #991b1b;
    padding: 10px 14px; border-radius: var(--radius-sm);
    margin-bottom: 16px; font-size: 13px;
}
[data-theme="dark"] .login-error { background: #4a1d1d; color: #fca5a5; }

/* ============== APP LAYOUT ============== */
.app {
    display: grid;
    grid-template-columns: 260px 1fr;
    grid-template-rows: 56px 1fr;
    grid-template-areas: "sidebar header" "sidebar main";
    height: 100vh;
}
.sidebar {
    grid-area: sidebar;
    background: var(--sidebar);
    color: var(--sidebar-text);
    display: flex; flex-direction: column;
    overflow: hidden;
}
.sidebar-header {
    padding: 16px 18px; display: flex; align-items: center; gap: 10px;
    border-bottom: 1px solid rgba(255,255,255,.05);
}
.sidebar-logo {
    width: 32px; height: 32px;
    background: linear-gradient(135deg, var(--accent), #8b80ff);
    border-radius: 8px;
    display: grid; place-items: center; color: #fff;
    box-shadow: 0 4px 10px -2px var(--accent);
}
.sidebar-title { font-weight: 600; font-size: 15px; }
.sidebar-section {
    padding: 14px 12px 6px;
    font-size: 11px; font-weight: 700;
    color: var(--sidebar-muted);
    text-transform: uppercase; letter-spacing: .06em;
}
.sidebar-tree { flex: 1; overflow-y: auto; padding: 0 8px 16px; }
.tree-node {
    display: flex; align-items: center;
    padding: 7px 10px; border-radius: 6px;
    cursor: pointer; user-select: none;
    color: var(--sidebar-text);
    font-size: 13.5px;
    transition: background var(--transition);
    gap: 6px;
}
.tree-node:hover { background: var(--sidebar-hover); }
.tree-node.active { background: var(--accent); color: white; }
.tree-node .twisty {
    width: 14px; opacity: .6; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center;
}
.tree-node .icon { flex-shrink: 0; }
.tree-node .label { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.tree-children { padding-left: 14px; }

.sidebar-footer {
    padding: 12px 18px;
    border-top: 1px solid rgba(255,255,255,.05);
    display: flex; align-items: center; gap: 10px;
    font-size: 13px;
}
.user-avatar {
    width: 30px; height: 30px;
    border-radius: 50%;
    background: linear-gradient(135deg, var(--accent), #8b80ff);
    display: grid; place-items: center;
    font-weight: 600; font-size: 12px;
}
.sidebar-footer .name { flex: 1; }
.icon-btn {
    width: 30px; height: 30px;
    display: grid; place-items: center;
    border-radius: 6px; color: var(--sidebar-muted);
    transition: var(--transition);
}
.icon-btn:hover { background: var(--sidebar-hover); color: var(--sidebar-text); }

/* ============== HEADER ============== */
.header {
    grid-area: header;
    background: var(--surface);
    border-bottom: 1px solid var(--border);
    display: flex; align-items: center; gap: 12px;
    padding: 0 18px;
}
.breadcrumb {
    display: flex; align-items: center;
    flex: 1; min-width: 0;
    gap: 4px; font-size: 14px;
}
.crumb {
    padding: 4px 8px; border-radius: 5px;
    color: var(--text-muted);
    transition: var(--transition);
    overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
    max-width: 200px;
}
.crumb:hover { background: var(--surface-2); color: var(--text); }
.crumb.current { color: var(--text); font-weight: 600; }
.crumb-sep { color: var(--text-muted); opacity: .4; user-select: none; }

.search-box {
    position: relative; width: 240px;
}
.search-box input {
    width: 100%; padding: 8px 12px 8px 34px;
    background: var(--surface-2); border: 1px solid transparent;
    border-radius: 7px; outline: none;
    transition: var(--transition);
}
.search-box input:focus { background: var(--surface); border-color: var(--accent); }
.search-box .ico {
    position: absolute;
    left: 10px; top: 50%; transform: translateY(-50%);
    color: var(--text-muted); pointer-events: none;
}
.header-btn {
    width: 36px; height: 36px;
    display: grid; place-items: center;
    border-radius: 7px;
    color: var(--text-muted);
    transition: var(--transition);
}
.header-btn:hover { background: var(--surface-2); color: var(--text); }

/* ============== MAIN ============== */
.main {
    grid-area: main;
    overflow-y: auto;
    position: relative;
    background: var(--bg);
}
.toolbar {
    display: flex; align-items: center; gap: 8px;
    padding: 12px 24px;
    background: var(--surface);
    border-bottom: 1px solid var(--border);
    flex-wrap: wrap;
    position: sticky; top: 0; z-index: 5;
}
.btn {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 7px 12px;
    background: var(--surface-2); color: var(--text);
    border-radius: 6px; font-size: 13px; font-weight: 500;
    transition: var(--transition);
    border: 1px solid transparent;
}
.btn:hover { background: var(--accent-soft); color: var(--accent); }
.btn-accent { background: var(--accent); color: white; }
.btn-accent:hover { background: var(--accent-hover); color: white; }
.btn-danger:hover { background: #fee2e2; color: var(--danger); }
[data-theme="dark"] .btn-danger:hover { background: #4a1d1d; }
.btn[disabled] { opacity: .4; pointer-events: none; }
.divider { width: 1px; height: 22px; background: var(--border); margin: 0 4px; }

.view-toggle {
    display: flex; background: var(--surface-2); border-radius: 6px; padding: 2px;
}
.view-toggle button {
    padding: 5px 8px; border-radius: 5px;
    color: var(--text-muted);
    transition: var(--transition);
}
.view-toggle button.active { background: var(--surface); color: var(--text); box-shadow: var(--shadow); }

select.sort-select {
    background: var(--surface-2);
    border: 1px solid transparent;
    padding: 7px 10px;
    border-radius: 6px;
    outline: none;
    transition: var(--transition);
    font-size: 13px;
}
select.sort-select:focus { border-color: var(--accent); }

/* ============== FILE LIST ============== */
.file-area {
    padding: 16px 24px 60px;
    min-height: calc(100% - 60px);
    position: relative;
}
.file-area.dragover::after {
    content: 'Drop files here';
    position: absolute; inset: 8px;
    background: var(--accent-soft);
    border: 2px dashed var(--accent);
    border-radius: 12px;
    display: grid; place-items: center;
    font-size: 24px; font-weight: 600; color: var(--accent);
    z-index: 100;
    pointer-events: none;
}
.empty-state {
    text-align: center; padding: 80px 20px;
    color: var(--text-muted);
}
.empty-state .icon { font-size: 56px; opacity: .4; margin-bottom: 14px; }
.empty-state h3 { margin: 0 0 6px; color: var(--text); font-weight: 600; }

/* GRID VIEW */
.grid-view {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
    gap: 12px;
}
.file-card {
    background: var(--surface);
    border: 1px solid var(--border-soft);
    border-radius: var(--radius);
    padding: 16px 12px 12px;
    cursor: pointer;
    transition: var(--transition);
    position: relative;
    display: flex; flex-direction: column; align-items: center;
    gap: 8px; text-align: center;
    user-select: none;
}
.file-card:hover { border-color: var(--accent); transform: translateY(-1px); box-shadow: var(--shadow); }
.file-card.selected { border-color: var(--accent); background: var(--accent-soft); }
.file-card .checkbox {
    position: absolute; top: 8px; left: 8px;
    width: 16px; height: 16px;
    opacity: 0; transition: opacity var(--transition);
}
.file-card:hover .checkbox, .file-card.selected .checkbox { opacity: 1; }
.file-card .file-icon {
    font-size: 40px; line-height: 1;
    margin: 4px 0;
    width: 56px; height: 56px;
    display: grid; place-items: center;
    border-radius: 10px;
}
.file-card .file-icon.thumb {
    width: 64px; height: 64px;
    background-size: cover; background-position: center;
    border-radius: 8px;
}
.file-card .filename {
    font-size: 13px; font-weight: 500;
    word-break: break-word;
    overflow: hidden; display: -webkit-box;
    -webkit-line-clamp: 2; -webkit-box-orient: vertical;
    line-height: 1.3;
}
.file-card .filemeta { font-size: 11px; color: var(--text-muted); }

/* LIST VIEW */
.list-view { background: var(--surface); border: 1px solid var(--border-soft); border-radius: var(--radius); overflow: hidden; }
.list-row {
    display: grid;
    grid-template-columns: 32px 1fr 110px 90px 110px 40px;
    align-items: center;
    padding: 8px 14px;
    cursor: pointer;
    border-bottom: 1px solid var(--border-soft);
    transition: background var(--transition);
    gap: 12px;
    user-select: none;
}
.list-row:last-child { border-bottom: 0; }
.list-row:hover { background: var(--surface-2); }
.list-row.selected { background: var(--accent-soft); }
.list-row.header-row {
    background: var(--surface-2);
    font-weight: 600; font-size: 12px;
    text-transform: uppercase; color: var(--text-muted);
    letter-spacing: .04em;
    cursor: default;
}
.list-row .file-icon { font-size: 20px; line-height: 1; width: 22px; text-align: center; }
.list-row .filename { display: flex; align-items: center; gap: 10px; min-width: 0; }
.list-row .filename .name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.list-row .filesize, .list-row .filedate, .list-row .filetype {
    font-size: 12.5px; color: var(--text-muted);
}
.list-row .row-action { opacity: 0; transition: opacity var(--transition); }
.list-row:hover .row-action { opacity: 1; }

/* file colors */
.fk-dir { color: #f59e0b; }
.fk-image { color: #10b981; }
.fk-video { color: #ec4899; }
.fk-audio { color: #8b5cf6; }
.fk-pdf { color: #ef4444; }
.fk-text { color: #3b82f6; }
.fk-archive { color: #f97316; }
.fk-file { color: #6c7086; }

/* selection bar */
.selection-bar {
    position: fixed; bottom: 24px; left: 50%; transform: translate(-50%, 80px);
    background: var(--sidebar); color: var(--sidebar-text);
    padding: 10px 14px; border-radius: 12px;
    display: flex; align-items: center; gap: 10px;
    box-shadow: var(--shadow-lg);
    transition: transform 220ms cubic-bezier(.4,0,.2,1);
    z-index: 50;
}
.selection-bar.show { transform: translate(-50%, 0); }
.selection-bar .count {
    background: var(--accent); color: white;
    padding: 3px 10px; border-radius: 12px;
    font-weight: 600; font-size: 12px;
}
.selection-bar button {
    color: var(--sidebar-text);
    padding: 6px 10px; border-radius: 6px;
    transition: var(--transition);
    font-size: 13px;
    display: inline-flex; align-items: center; gap: 5px;
}
.selection-bar button:hover { background: rgba(255,255,255,.08); }

/* ============== MODAL ============== */
.modal-backdrop {
    position: fixed; inset: 0;
    background: rgba(15,15,20,.55);
    backdrop-filter: blur(4px);
    display: none; align-items: center; justify-content: center;
    z-index: 100; padding: 20px;
    opacity: 0; transition: opacity 180ms;
}
.modal-backdrop.show { display: flex; opacity: 1; }
.modal {
    background: var(--surface);
    border-radius: 14px;
    box-shadow: var(--shadow-lg);
    width: 100%; max-width: 460px;
    max-height: 90vh; overflow: hidden;
    display: flex; flex-direction: column;
    transform: scale(.96); transition: transform 180ms;
}
.modal-backdrop.show .modal { transform: scale(1); }
.modal.large { max-width: 1100px; height: 85vh; }
.modal-head {
    display: flex; align-items: center;
    padding: 14px 18px;
    border-bottom: 1px solid var(--border);
    gap: 10px;
}
.modal-head h3 { margin: 0; font-size: 16px; font-weight: 600; flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.modal-close {
    width: 28px; height: 28px; border-radius: 6px;
    display: grid; place-items: center; color: var(--text-muted);
    transition: var(--transition);
}
.modal-close:hover { background: var(--surface-2); color: var(--text); }
.modal-body { padding: 20px; overflow-y: auto; flex: 1; }
.modal-foot {
    padding: 14px 18px;
    border-top: 1px solid var(--border);
    display: flex; justify-content: flex-end; gap: 8px;
}
.modal label { display: block; font-size: 12px; font-weight: 600; margin-bottom: 6px; color: var(--text-muted); text-transform: uppercase; letter-spacing: .04em; }
.modal input[type=text] {
    width: 100%; padding: 10px 12px;
    background: var(--surface-2);
    border: 1px solid var(--border);
    border-radius: 7px; outline: none;
    transition: var(--transition);
}
.modal input[type=text]:focus { border-color: var(--accent); box-shadow: 0 0 0 3px var(--accent-soft); }

/* preview */
.preview-area { display: grid; place-items: center; background: var(--surface-2); padding: 0; min-height: 300px; }
.preview-area img, .preview-area video, .preview-area audio { max-width: 100%; max-height: 70vh; }
.preview-area iframe { width: 100%; height: 70vh; border: 0; background: white; }

/* editor */
.editor-toolbar { padding: 8px 18px; display: flex; gap: 8px; background: var(--surface-2); border-bottom: 1px solid var(--border); }
.editor-host { flex: 1; overflow: hidden; min-height: 400px; display: flex; }
.editor-host .CodeMirror { width: 100%; height: 100%; font-size: 13px; font-family: 'Cascadia Code', Menlo, Monaco, Consolas, monospace; }

/* upload progress */
.uploads { position: fixed; bottom: 24px; right: 24px; width: 320px; z-index: 90; display: flex; flex-direction: column; gap: 8px; }
.upload-item {
    background: var(--surface); border: 1px solid var(--border);
    border-radius: 10px; padding: 12px;
    box-shadow: var(--shadow);
    font-size: 13px;
}
.upload-item .name { font-weight: 500; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.upload-item .bar { height: 4px; background: var(--surface-2); border-radius: 2px; margin-top: 8px; overflow: hidden; }
.upload-item .bar > div { height: 100%; background: var(--accent); width: 0; transition: width 100ms linear; }
.upload-item.done .bar > div { background: var(--success); }
.upload-item.error .bar > div { background: var(--danger); }

/* toast */
.toasts { position: fixed; top: 16px; right: 16px; z-index: 200; display: flex; flex-direction: column; gap: 8px; }
.toast {
    background: var(--surface); border: 1px solid var(--border);
    border-left: 4px solid var(--accent);
    border-radius: 8px; padding: 10px 14px;
    box-shadow: var(--shadow-lg);
    min-width: 240px; max-width: 360px;
    font-size: 13px;
    animation: toast-in 220ms cubic-bezier(.4,0,.2,1);
}
.toast.success { border-left-color: var(--success); }
.toast.error { border-left-color: var(--danger); }
.toast.warning { border-left-color: var(--warning); }
@keyframes toast-in { from { opacity: 0; transform: translateX(20px);} to { opacity:1; transform:none; } }

/* context menu */
.ctx-menu {
    position: fixed; min-width: 200px;
    background: var(--surface); border: 1px solid var(--border);
    border-radius: 8px; padding: 6px;
    box-shadow: var(--shadow-lg);
    z-index: 150; font-size: 13px;
    display: none;
}
.ctx-menu.show { display: block; }
.ctx-menu button {
    display: flex; align-items: center; gap: 10px;
    width: 100%; padding: 8px 10px;
    border-radius: 5px; color: var(--text);
    text-align: left;
    transition: background var(--transition);
}
.ctx-menu button:hover { background: var(--accent-soft); color: var(--accent); }
.ctx-menu button.danger:hover { background: #fee2e2; color: var(--danger); }
[data-theme="dark"] .ctx-menu button.danger:hover { background: #4a1d1d; }
.ctx-menu hr { border: 0; border-top: 1px solid var(--border); margin: 4px 0; }
.ctx-menu .icon { width: 16px; text-align: center; }

/* clipboard indicator */
.clipboard-indicator {
    position: fixed; bottom: 24px; left: 24px;
    background: var(--surface); border: 1px solid var(--border);
    padding: 10px 14px; border-radius: 8px;
    box-shadow: var(--shadow);
    font-size: 13px;
    display: none; align-items: center; gap: 10px;
    z-index: 40;
}
.clipboard-indicator.show { display: flex; }
.clipboard-indicator .badge {
    background: var(--accent); color: white;
    padding: 2px 8px; border-radius: 10px;
    font-size: 11px; font-weight: 600;
}

/* mobile */
@media (max-width: 768px) {
    .app { grid-template-columns: 1fr; grid-template-areas: "header" "main"; }
    .sidebar { position: fixed; left: 0; top: 0; bottom: 0; width: 260px; z-index: 100; transform: translateX(-100%); transition: transform 200ms; }
    .sidebar.open { transform: translateX(0); }
    .search-box { width: 140px; }
    .file-area { padding: 12px; }
    .grid-view { grid-template-columns: repeat(auto-fill, minmax(120px, 1fr)); gap: 10px; }
    .list-row { grid-template-columns: 28px 1fr 80px 30px; }
    .list-row .filedate, .list-row .filetype { display: none; }
}
.menu-toggle { display: none; }
@media (max-width: 768px) { .menu-toggle { display: grid; } }
</style>
</head>
<body data-theme="light">
<?php if (!logged_in()): ?>
<div class="login-wrap">
    <form class="login-card" method="post">
        <div class="login-logo"><?= icon('folder', 28) ?></div>
        <h1><?= htmlspecialchars(APP_TITLE) ?></h1>
        <p>Sign in to continue</p>
        <?php if ($login_error): ?><div class="login-error"><?= htmlspecialchars($login_error) ?></div><?php endif; ?>
        <label>Username</label>
        <input type="text" name="login_user" autofocus required autocomplete="username">
        <label>Password</label>
        <input type="password" name="login_pass" required autocomplete="current-password">
        <button class="btn-primary" type="submit">Sign in</button>
    </form>
</div>
<?php else: ?>

<div class="app">
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-header">
            <div class="sidebar-logo"><?= icon('folder', 18) ?></div>
            <div class="sidebar-title"><?= htmlspecialchars(APP_TITLE) ?></div>
        </div>
        <div class="sidebar-section">Directories</div>
        <div class="sidebar-tree" id="tree"></div>
        <div class="sidebar-footer">
            <div class="user-avatar"><?= strtoupper(htmlspecialchars(substr($USERNAME, 0, 1))) ?></div>
            <div class="name"><?= htmlspecialchars($USERNAME) ?></div>
            <button class="icon-btn" id="themeBtn" title="Toggle theme"></button>
            <a class="icon-btn" href="?logout=1" title="Logout"><?= icon('logout', 16) ?></a>
        </div>
    </aside>

    <header class="header">
        <button class="header-btn menu-toggle" id="menuToggle"><?= icon('menu') ?></button>
        <nav class="breadcrumb" id="breadcrumb"></nav>
        <div class="search-box"><?= icon('search', 16) ?><input type="text" id="searchInput" placeholder="Search this folder..."></div>
    </header>

    <main class="main" id="main">
        <div class="toolbar">
            <button class="btn btn-accent" id="uploadBtn"><?= icon('upload') ?> Upload</button>
            <input type="file" id="fileInput" multiple style="display:none">
            <button class="btn" id="newFolderBtn"><?= icon('folder-plus') ?> New Folder</button>
            <button class="btn" id="newFileBtn"><?= icon('file-plus') ?> New File</button>
            <div class="divider"></div>
            <button class="btn" id="refreshBtn" title="Refresh"><?= icon('refresh') ?></button>
            <div class="divider"></div>
            <select class="sort-select" id="sortSelect" title="Sort by">
                <option value="name">Name</option>
                <option value="size">Size</option>
                <option value="mtime">Modified</option>
                <option value="ext">Type</option>
            </select>
            <button class="btn" id="sortDirBtn" title="Sort direction"></button>
            <div class="view-toggle">
                <button id="viewGrid" title="Grid view"><?= icon('grid', 16) ?></button>
                <button id="viewList" title="List view" class="active"><?= icon('list', 16) ?></button>
            </div>
            <div style="margin-left:auto;color:var(--text-muted);font-size:13px" id="folderStat"></div>
        </div>
        <div class="file-area" id="fileArea">
            <div class="empty-state"><div class="icon"><?= icon('folder-open', 56) ?></div><h3>Loading...</h3></div>
        </div>
    </main>
</div>

<div class="selection-bar" id="selBar">
    <span class="count" id="selCount">0</span>
    <button id="selAllBtn">Select all</button>
    <button id="selDownloadBtn"><?= icon('download', 16) ?> Download</button>
    <button id="selZipBtn"><?= icon('package', 16) ?> Zip</button>
    <button id="selCutBtn"><?= icon('scissors', 16) ?> Cut</button>
    <button id="selCopyBtn"><?= icon('copy', 16) ?> Copy</button>
    <button id="selDeleteBtn" style="color:#fca5a5"><?= icon('trash', 16) ?> Delete</button>
    <button id="selClearBtn"><?= icon('x', 16) ?></button>
</div>

<div class="clipboard-indicator" id="clipIndicator">
    <span class="badge" id="clipMode">CUT</span>
    <span id="clipCount">0 items</span>
    <button class="btn btn-accent" id="clipPasteBtn">Paste here</button>
    <button class="btn" id="clipCancelBtn">Cancel</button>
</div>

<div class="modal-backdrop" id="modal">
    <div class="modal" id="modalContent">
        <div class="modal-head">
            <h3 id="modalTitle">Title</h3>
            <button class="modal-close" data-close><?= icon('x', 16) ?></button>
        </div>
        <div class="modal-body" id="modalBody"></div>
        <div class="modal-foot" id="modalFoot"></div>
    </div>
</div>

<div class="ctx-menu" id="ctxMenu"></div>
<div class="toasts" id="toasts"></div>
<div class="uploads" id="uploads"></div>

<script>
// ============================================================
// State & helpers
// ============================================================
const CSRF = <?= json_encode($CSRF) ?>;
const LAST_DIR = <?= json_encode($LAST_DIR) ?>;
const MAX_UPLOAD_MB = <?= (int)MAX_UPLOAD_MB ?>;
const IMAGE_EXT = <?= json_encode($IMAGE_EXT) ?>;
const VIDEO_EXT = <?= json_encode($VIDEO_EXT) ?>;
const AUDIO_EXT = <?= json_encode($AUDIO_EXT) ?>;
const EDITABLE_EXT = <?= json_encode($EDITABLE_EXT) ?>;

const state = {
    cwd: LAST_DIR || '',
    items: [],
    filtered: [],
    selection: new Set(),
    view: localStorage.getItem('fm_view') || 'list',
    sort: localStorage.getItem('fm_sort') || 'name',
    sortDir: localStorage.getItem('fm_sortdir') || 'asc',
    theme: localStorage.getItem('fm_theme') || 'light',
    search: '',
    clipboard: null, // { mode: 'cut'|'copy', items: [paths] }
};

const $ = sel => document.querySelector(sel);
const $$ = sel => document.querySelectorAll(sel);

const escapeHtml = s => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

const ICONS = <?= json_encode($ICONS) ?>;
function icon(name, size = 18) {
    return `<svg class="ico" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICONS[name] || ''}</svg>`;
}

function fmtSize(b) {
    if (!b) return '—';
    const u = ['B','KB','MB','GB','TB']; let i=0; let n=b;
    while (n >= 1024 && i < u.length-1) { n/=1024; i++; }
    return (i === 0 ? Math.round(n) : n.toFixed(1)) + ' ' + u[i];
}
function fmtDate(ts) {
    if (!ts) return '—';
    const d = new Date(ts * 1000);
    const now = new Date();
    const same = d.toDateString() === now.toDateString();
    if (same) return 'Today, ' + d.toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'});
    if (now - d < 7*24*3600*1000) return d.toLocaleDateString(undefined,{weekday:'short'}) + ', ' + d.toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'});
    return d.toLocaleDateString();
}
function iconFor(item) {
    if (item.type === 'dir') return {name:'folder', cls:'fk-dir'};
    const ext = item.ext;
    if (IMAGE_EXT.includes(ext)) return {name:'image', cls:'fk-image'};
    if (VIDEO_EXT.includes(ext)) return {name:'video', cls:'fk-video'};
    if (AUDIO_EXT.includes(ext)) return {name:'music', cls:'fk-audio'};
    if (ext === 'pdf') return {name:'file-text', cls:'fk-pdf'};
    if (ext === 'zip') return {name:'package', cls:'fk-archive'};
    if (EDITABLE_EXT.includes(ext)) return {name:'file-text', cls:'fk-text'};
    return {name:'file', cls:'fk-file'};
}
function isImage(it) { return it.type === 'file' && IMAGE_EXT.includes(it.ext) && it.ext !== 'svg'; }
function rawUrl(p) { return '?action=raw&path=' + encodeURIComponent(p); }
function downloadUrl(p) { return '?action=download&path=' + encodeURIComponent(p); }

// ============================================================
// API
// ============================================================
async function api(action, opts = {}) {
    const fd = new FormData();
    if (opts.body) for (const [k,v] of Object.entries(opts.body)) fd.append(k, typeof v === 'object' ? JSON.stringify(v) : v);
    fd.append('csrf', CSRF);
    const url = '?action=' + encodeURIComponent(action) + (opts.query ? '&' + opts.query : '');
    const init = opts.method === 'GET' ? { method: 'GET' } : { method: 'POST', body: fd, headers: {'X-CSRF-Token': CSRF } };
    const res = await fetch(url, init);
    if (!res.ok && res.status !== 400) throw new Error('HTTP ' + res.status);
    const json = await res.json();
    if (!json.ok) throw new Error(json.error || 'Action failed');
    return json;
}

// ============================================================
// Toasts
// ============================================================
function toast(msg, type = 'info', dur = 3000) {
    const el = document.createElement('div');
    el.className = 'toast ' + type;
    el.textContent = msg;
    $('#toasts').appendChild(el);
    setTimeout(() => { el.style.opacity = '0'; el.style.transform='translateX(20px)'; el.style.transition='all 200ms'; setTimeout(() => el.remove(), 250); }, dur);
}

// ============================================================
// Modal
// ============================================================
function modal({title, body, foot, large = false, bodyPadding = true, onShow}) {
    const m = $('#modal'); const c = $('#modalContent');
    c.classList.toggle('large', !!large);
    $('#modalTitle').textContent = title;
    const mb = $('#modalBody'); mb.innerHTML = ''; mb.style.padding = bodyPadding ? '' : '0';
    if (typeof body === 'string') mb.innerHTML = body;
    else if (body) mb.appendChild(body);
    const mf = $('#modalFoot'); mf.innerHTML = ''; mf.style.display = '';
    if (foot && (Array.isArray(foot) ? foot.length : 1)) {
        (Array.isArray(foot) ? foot : [foot]).forEach(b => mf.appendChild(b));
    } else {
        mf.style.display = 'none';
    }
    m.classList.add('show');
    if (onShow) onShow();
}
function closeModal() {
    $('#modal').classList.remove('show');
    if (cmInstance) { cmInstance = null; }
}
$('#modal').addEventListener('click', e => { if (e.target === $('#modal') || e.target.closest('[data-close]')) closeModal(); });

// ============================================================
// Theme
// ============================================================
function applyTheme() {
    document.body.dataset.theme = state.theme;
    $('#themeBtn').innerHTML = icon(state.theme === 'dark' ? 'sun' : 'moon', 18);
}
$('#themeBtn').addEventListener('click', () => {
    state.theme = state.theme === 'dark' ? 'light' : 'dark';
    localStorage.setItem('fm_theme', state.theme);
    applyTheme();
});
applyTheme();

// ============================================================
// Breadcrumb
// ============================================================
function renderBreadcrumb() {
    const bc = $('#breadcrumb'); bc.innerHTML = '';
    const parts = state.cwd ? state.cwd.split('/') : [];
    const home = document.createElement('a');
    home.className = 'crumb' + (parts.length === 0 ? ' current' : '');
    home.textContent = 'Home';
    home.onclick = () => navigate('');
    bc.appendChild(home);
    let acc = '';
    parts.forEach((p, i) => {
        const sep = document.createElement('span'); sep.className = 'crumb-sep'; sep.textContent = '›'; bc.appendChild(sep);
        acc += (acc ? '/' : '') + p;
        const a = document.createElement('a');
        a.className = 'crumb' + (i === parts.length - 1 ? ' current' : '');
        a.textContent = p;
        const target = acc;
        a.onclick = () => navigate(target);
        bc.appendChild(a);
    });
}

// ============================================================
// Tree (sidebar)
// ============================================================
const treeState = { expanded: new Set(['']) , data: null };

async function loadTreeNode(path) {
    try {
        const r = await api('tree', { method: 'GET', query: 'path=' + encodeURIComponent(path) });
        return r.tree;
    } catch { return []; }
}

async function renderTree() {
    const root = $('#tree');
    root.innerHTML = '';
    const rootItem = document.createElement('div');
    rootItem.className = 'tree-node' + (state.cwd === '' ? ' active' : '');
    rootItem.innerHTML = `<span class="twisty">${icon('chevron-down', 14)}</span><span class="icon">${icon('home', 16)}</span><span class="label">Home</span>`;
    rootItem.onclick = () => navigate('');
    root.appendChild(rootItem);
    const children = document.createElement('div'); children.className = 'tree-children';
    root.appendChild(children);
    const tree = await loadTreeNode('');
    renderTreeChildren(children, tree, '');
}

function renderTreeChildren(host, nodes, parentPath) {
    host.innerHTML = '';
    nodes.forEach(n => {
        const wrap = document.createElement('div');
        const node = document.createElement('div');
        node.className = 'tree-node' + (state.cwd === n.path ? ' active' : '');
        const expanded = treeState.expanded.has(n.path);
        node.innerHTML = `<span class="twisty">${icon(expanded ? 'chevron-down' : 'chevron-right', 14)}</span><span class="icon">${icon('folder', 16)}</span><span class="label">${escapeHtml(n.name)}</span>`;
        node.onclick = (e) => {
            // click twisty area = toggle, else navigate
            if (e.target.closest('.twisty')) {
                if (treeState.expanded.has(n.path)) treeState.expanded.delete(n.path);
                else treeState.expanded.add(n.path);
                renderTree();
            } else {
                navigate(n.path);
            }
        };
        wrap.appendChild(node);
        if (expanded) {
            const ch = document.createElement('div'); ch.className = 'tree-children';
            wrap.appendChild(ch);
            loadTreeNode(n.path).then(t => renderTreeChildren(ch, t, n.path));
        }
        host.appendChild(wrap);
    });
}

// ============================================================
// File listing
// ============================================================
async function navigate(path) {
    state.cwd = path;
    state.selection.clear();
    state.search = '';
    $('#searchInput').value = '';
    await loadDir();
    renderTree();
}

async function loadDir() {
    try {
        const r = await api('list_dir', { method: 'GET', query: 'path=' + encodeURIComponent(state.cwd) });
        state.cwd = r.cwd;
        state.items = r.items;
        renderBreadcrumb();
        applyFilterSort();
        renderFiles();
        updateClipboardIndicator();
    } catch (e) {
        toast(e.message, 'error');
        $('#fileArea').innerHTML = '<div class="empty-state"><div class="icon">' + icon('alert', 56) + '</div><h3>' + escapeHtml(e.message) + '</h3></div>';
    }
}

function applyFilterSort() {
    let items = state.items.slice();
    if (state.search) {
        const q = state.search.toLowerCase();
        items = items.filter(i => i.name.toLowerCase().includes(q));
    }
    items.sort((a, b) => {
        if (a.type !== b.type) return a.type === 'dir' ? -1 : 1;
        const dir = state.sortDir === 'asc' ? 1 : -1;
        switch (state.sort) {
            case 'size': return (a.size - b.size) * dir;
            case 'mtime': return (a.mtime - b.mtime) * dir;
            case 'ext': return (a.ext || '').localeCompare(b.ext || '') * dir || a.name.localeCompare(b.name);
            default: return a.name.localeCompare(b.name, undefined, {numeric: true, sensitivity: 'base'}) * dir;
        }
    });
    state.filtered = items;
}

function renderFiles() {
    const area = $('#fileArea');
    area.innerHTML = '';
    if (state.filtered.length === 0) {
        const empty = state.search
            ? '<div class="empty-state"><div class="icon">' + icon('search', 56) + '</div><h3>No matches</h3><p>Try a different search</p></div>'
            : '<div class="empty-state"><div class="icon">' + icon('folder-open', 56) + '</div><h3>This folder is empty</h3><p>Drag files here or click Upload</p></div>';
        area.innerHTML = empty;
        updateFolderStat();
        updateSelBar();
        return;
    }
    if (state.view === 'grid') renderGrid(area);
    else renderList(area);
    updateFolderStat();
    updateSelBar();
}

function updateFolderStat() {
    const total = state.items.length;
    const dirs = state.items.filter(i => i.type === 'dir').length;
    const files = total - dirs;
    const totalSize = state.items.filter(i => i.type === 'file').reduce((s,i) => s + i.size, 0);
    $('#folderStat').textContent = `${dirs} folder${dirs!==1?'s':''}, ${files} file${files!==1?'s':''} · ${fmtSize(totalSize)}`;
}

function renderGrid(host) {
    const grid = document.createElement('div');
    grid.className = 'grid-view';
    state.filtered.forEach(it => grid.appendChild(buildCard(it)));
    host.appendChild(grid);
}

function buildCard(it) {
    const card = document.createElement('div');
    card.className = 'file-card' + (state.selection.has(it.path) ? ' selected' : '');
    card.dataset.path = it.path;
    const i = iconFor(it);
    const cb = document.createElement('input');
    cb.type = 'checkbox'; cb.className = 'checkbox'; cb.checked = state.selection.has(it.path);
    cb.onclick = (e) => { e.stopPropagation(); toggleSelect(it.path); };

    const icoEl = document.createElement('div');
    if (isImage(it)) {
        icoEl.className = 'file-icon thumb';
        icoEl.style.backgroundImage = `url("${rawUrl(it.path)}")`;
    } else {
        icoEl.className = 'file-icon ' + i.cls;
        icoEl.innerHTML = icon(i.name, 38);
    }

    const name = document.createElement('div'); name.className = 'filename'; name.textContent = it.name;
    const meta = document.createElement('div'); meta.className = 'filemeta';
    meta.textContent = it.type === 'dir' ? fmtDate(it.mtime) : fmtSize(it.size) + ' · ' + fmtDate(it.mtime);

    card.append(cb, icoEl, name, meta);
    bindItemEvents(card, it);
    return card;
}

function renderList(host) {
    const list = document.createElement('div');
    list.className = 'list-view';
    const head = document.createElement('div');
    head.className = 'list-row header-row';
    head.innerHTML = `<span></span><span class="filename">Name</span><span class="filesize">Size</span><span class="filetype">Type</span><span class="filedate">Modified</span><span></span>`;
    list.appendChild(head);
    state.filtered.forEach(it => {
        const row = document.createElement('div');
        row.className = 'list-row' + (state.selection.has(it.path) ? ' selected' : '');
        row.dataset.path = it.path;
        const i = iconFor(it);
        const cb = document.createElement('input');
        cb.type = 'checkbox'; cb.checked = state.selection.has(it.path);
        cb.onclick = (e) => { e.stopPropagation(); toggleSelect(it.path); };

        let iconHtml;
        if (isImage(it)) iconHtml = `<span class="file-icon" style="display:inline-block;width:20px;height:20px;border-radius:4px;background:url('${rawUrl(it.path)}') center/cover"></span>`;
        else iconHtml = `<span class="file-icon ${i.cls}">${icon(i.name, 18)}</span>`;

        row.append(cb);
        const fn = document.createElement('div');
        fn.className = 'filename';
        fn.innerHTML = iconHtml + `<span class="name">${escapeHtml(it.name)}</span>`;
        row.appendChild(fn);

        const size = document.createElement('span'); size.className = 'filesize'; size.textContent = it.type === 'dir' ? '—' : fmtSize(it.size);
        const type = document.createElement('span'); type.className = 'filetype'; type.textContent = it.type === 'dir' ? 'Folder' : (it.ext ? it.ext.toUpperCase() : 'File');
        const date = document.createElement('span'); date.className = 'filedate'; date.textContent = fmtDate(it.mtime);
        row.append(size, type, date);

        const ra = document.createElement('button'); ra.className = 'icon-btn row-action'; ra.innerHTML = icon('more', 16);
        ra.onclick = (e) => { e.stopPropagation(); openCtxMenu(e, it); };
        ra.style.color = 'var(--text-muted)';
        row.appendChild(ra);

        bindItemEvents(row, it);
        list.appendChild(row);
    });
    host.appendChild(list);
}

let lastClicked = null;
function bindItemEvents(el, it) {
    el.addEventListener('click', e => {
        if (e.target.tagName === 'INPUT') return;
        if (e.shiftKey && lastClicked) rangeSelect(lastClicked, it.path);
        else if (e.ctrlKey || e.metaKey) toggleSelect(it.path);
        else openItem(it);
        lastClicked = it.path;
    });
    el.addEventListener('contextmenu', e => { e.preventDefault(); if (!state.selection.has(it.path)) { state.selection.clear(); state.selection.add(it.path); renderFiles(); } openCtxMenu(e, it); });
    el.addEventListener('dblclick', e => { e.preventDefault(); openItem(it); });
}

function rangeSelect(fromPath, toPath) {
    const idxA = state.filtered.findIndex(i => i.path === fromPath);
    const idxB = state.filtered.findIndex(i => i.path === toPath);
    if (idxA < 0 || idxB < 0) return;
    const [s,e] = idxA <= idxB ? [idxA, idxB] : [idxB, idxA];
    for (let i = s; i <= e; i++) state.selection.add(state.filtered[i].path);
    renderFiles();
}

function toggleSelect(path) {
    if (state.selection.has(path)) state.selection.delete(path);
    else state.selection.add(path);
    renderFiles();
}

function openItem(it) {
    if (it.type === 'dir') return navigate(it.path);
    const ext = it.ext;
    if (IMAGE_EXT.includes(ext)) return openPreview(it, 'image');
    if (VIDEO_EXT.includes(ext)) return openPreview(it, 'video');
    if (AUDIO_EXT.includes(ext)) return openPreview(it, 'audio');
    if (ext === 'pdf') return openPreview(it, 'pdf');
    if (EDITABLE_EXT.includes(ext) || it.size < 1024*1024) return openEditor(it);
    window.location = downloadUrl(it.path);
}

// ============================================================
// Selection bar
// ============================================================
function updateSelBar() {
    const bar = $('#selBar');
    const n = state.selection.size;
    if (n > 0) { bar.classList.add('show'); $('#selCount').textContent = n; }
    else bar.classList.remove('show');
}
$('#selClearBtn').onclick = () => { state.selection.clear(); renderFiles(); };
$('#selAllBtn').onclick = () => { state.filtered.forEach(i => state.selection.add(i.path)); renderFiles(); };
$('#selDeleteBtn').onclick = () => deleteSelected();
$('#selDownloadBtn').onclick = () => downloadSelected();
$('#selZipBtn').onclick = () => zipSelected();
$('#selCutBtn').onclick = () => { state.clipboard = { mode:'cut', items:[...state.selection] }; updateClipboardIndicator(); };
$('#selCopyBtn').onclick = () => { state.clipboard = { mode:'copy', items:[...state.selection] }; updateClipboardIndicator(); };

// ============================================================
// Clipboard
// ============================================================
function updateClipboardIndicator() {
    const c = state.clipboard;
    const ind = $('#clipIndicator');
    if (!c || !c.items.length) { ind.classList.remove('show'); return; }
    ind.classList.add('show');
    $('#clipMode').textContent = c.mode.toUpperCase();
    $('#clipCount').textContent = c.items.length + ' item' + (c.items.length>1?'s':'');
}
$('#clipCancelBtn').onclick = () => { state.clipboard = null; updateClipboardIndicator(); };
$('#clipPasteBtn').onclick = pasteClipboard;

async function pasteClipboard() {
    if (!state.clipboard) return;
    try {
        const r = await api('move', { body: { items: state.clipboard.items, dest: state.cwd, mode: state.clipboard.mode === 'cut' ? 'move' : 'copy' } });
        toast(`${state.clipboard.mode === 'cut' ? 'Moved' : 'Copied'} ${r.done} item(s)`, 'success');
        state.clipboard = null;
        updateClipboardIndicator();
        loadDir();
    } catch (e) { toast(e.message, 'error'); }
}

// ============================================================
// Context menu
// ============================================================
function openCtxMenu(e, it) {
    const menu = $('#ctxMenu');
    const isFile = it.type === 'file';
    const sel = state.selection.size > 1 && state.selection.has(it.path);
    const opts = [];
    if (!sel) {
        if (isFile) opts.push({l:'Open', i:'external', a:() => openItem(it)});
        if (isFile) opts.push({l:'Download', i:'download', a:() => window.location = downloadUrl(it.path)});
        opts.push({l:'Rename', i:'pencil', a:() => promptRename(it)});
    }
    opts.push({l:'Cut', i:'scissors', a:() => { ensureSelection(it.path); state.clipboard = { mode:'cut', items:[...state.selection] }; updateClipboardIndicator(); }});
    opts.push({l:'Copy', i:'copy', a:() => { ensureSelection(it.path); state.clipboard = { mode:'copy', items:[...state.selection] }; updateClipboardIndicator(); }});
    if (!sel && isFile && it.ext === 'zip') opts.push({l:'Extract', i:'package', a:() => unzipItem(it)});
    if (!sel && (EDITABLE_EXT.includes(it.ext) || it.type === 'file')) opts.push({l:'Edit', i:'pencil', a:() => openEditor(it)});
    opts.push({sep:true});
    opts.push({l:'Delete', i:'trash', a:() => { ensureSelection(it.path); deleteSelected(); }, danger:true});

    menu.innerHTML = '';
    opts.forEach(o => {
        if (o.sep) { menu.appendChild(document.createElement('hr')); return; }
        const b = document.createElement('button');
        if (o.danger) b.className = 'danger';
        b.innerHTML = `<span class="icon">${icon(o.i, 16)}</span><span>${o.l}</span>`;
        b.onclick = () => { closeCtxMenu(); o.a(); };
        menu.appendChild(b);
    });
    menu.classList.add('show');
    menu.style.left = Math.min(e.clientX, window.innerWidth - menu.offsetWidth - 12) + 'px';
    menu.style.top = Math.min(e.clientY, window.innerHeight - menu.offsetHeight - 12) + 'px';
}
function closeCtxMenu() { $('#ctxMenu').classList.remove('show'); }
document.addEventListener('click', e => { if (!e.target.closest('#ctxMenu')) closeCtxMenu(); });
window.addEventListener('blur', closeCtxMenu);

function ensureSelection(path) {
    if (!state.selection.has(path)) { state.selection.clear(); state.selection.add(path); renderFiles(); }
}

// ============================================================
// Rename
// ============================================================
function promptRename(it) {
    const input = document.createElement('input');
    input.type = 'text'; input.value = it.name;
    const wrap = document.createElement('div');
    const lab = document.createElement('label'); lab.textContent = 'New name';
    wrap.appendChild(lab); wrap.appendChild(input);
    const cancel = document.createElement('button'); cancel.className = 'btn'; cancel.textContent = 'Cancel'; cancel.onclick = closeModal;
    const ok = document.createElement('button'); ok.className = 'btn btn-accent'; ok.textContent = 'Rename';
    ok.onclick = async () => {
        const v = input.value.trim();
        if (!v || v === it.name) return closeModal();
        try {
            await api('rename', { body: { path: it.path, new_name: v } });
            toast('Renamed', 'success');
            closeModal();
            loadDir();
        } catch (e) { toast(e.message, 'error'); }
    };
    modal({ title: 'Rename', body: wrap, foot: [cancel, ok], onShow: () => {
        setTimeout(() => {
            input.focus();
            const dot = it.type === 'file' ? input.value.lastIndexOf('.') : -1;
            if (dot > 0) input.setSelectionRange(0, dot); else input.select();
        }, 50);
        input.onkeydown = e => { if (e.key === 'Enter') ok.click(); if (e.key === 'Escape') cancel.click(); };
    }});
}

// ============================================================
// New folder / file
// ============================================================
function promptNew(kind) {
    const input = document.createElement('input'); input.type = 'text';
    input.placeholder = kind === 'dir' ? 'Folder name' : 'filename.txt';
    const wrap = document.createElement('div');
    const lab = document.createElement('label'); lab.textContent = kind === 'dir' ? 'New folder name' : 'New file name';
    wrap.appendChild(lab); wrap.appendChild(input);
    const cancel = document.createElement('button'); cancel.className = 'btn'; cancel.textContent = 'Cancel'; cancel.onclick = closeModal;
    const ok = document.createElement('button'); ok.className = 'btn btn-accent'; ok.textContent = 'Create';
    ok.onclick = async () => {
        const v = input.value.trim(); if (!v) return;
        try {
            await api(kind === 'dir' ? 'mkdir' : 'mkfile', { body: { path: state.cwd, name: v } });
            toast('Created', 'success');
            closeModal(); loadDir();
        } catch (e) { toast(e.message, 'error'); }
    };
    modal({ title: kind === 'dir' ? 'New Folder' : 'New File', body: wrap, foot: [cancel, ok], onShow: () => {
        setTimeout(() => input.focus(), 50);
        input.onkeydown = e => { if (e.key === 'Enter') ok.click(); if (e.key === 'Escape') cancel.click(); };
    }});
}

// ============================================================
// Delete
// ============================================================
async function deleteSelected() {
    const items = [...state.selection];
    if (!items.length) return;
    const wrap = document.createElement('div');
    wrap.innerHTML = `<p>Delete <strong>${items.length}</strong> item${items.length>1?'s':''}? This cannot be undone.</p>`;
    const cancel = document.createElement('button'); cancel.className = 'btn'; cancel.textContent = 'Cancel'; cancel.onclick = closeModal;
    const ok = document.createElement('button'); ok.className = 'btn btn-accent'; ok.textContent = 'Delete';
    ok.style.background = 'var(--danger)';
    ok.onclick = async () => {
        try {
            const r = await api('delete', { body: { items } });
            toast(`Deleted ${r.deleted} item(s)`, 'success');
            state.selection.clear();
            closeModal(); loadDir();
        } catch (e) { toast(e.message, 'error'); }
    };
    modal({ title: 'Confirm Delete', body: wrap, foot: [cancel, ok], onShow: () => setTimeout(() => ok.focus(), 50) });
}

// ============================================================
// Download / zip
// ============================================================
function downloadSelected() {
    const items = [...state.selection];
    if (items.length === 1) {
        const it = state.items.find(i => i.path === items[0]);
        if (it && it.type === 'file') { window.location = downloadUrl(items[0]); return; }
    }
    // multiple or includes folders - zip
    const url = '?action=download_zip&csrf=' + encodeURIComponent(CSRF) + '&items=' + encodeURIComponent(JSON.stringify(items));
    window.location = url;
}

async function zipSelected() {
    const items = [...state.selection];
    if (!items.length) return;
    try {
        const r = await api('zip', { body: { items, path: state.cwd } });
        toast('Archive created', 'success');
        loadDir();
    } catch (e) { toast(e.message, 'error'); }
}

async function unzipItem(it) {
    try {
        await api('unzip', { body: { path: it.path } });
        toast('Extracted', 'success');
        loadDir();
    } catch (e) { toast(e.message, 'error'); }
}

// ============================================================
// Preview
// ============================================================
function openPreview(it, kind) {
    let body;
    if (kind === 'image') body = `<div class="preview-area"><img src="${rawUrl(it.path)}" alt=""></div>`;
    else if (kind === 'video') body = `<div class="preview-area"><video controls autoplay src="${rawUrl(it.path)}"></video></div>`;
    else if (kind === 'audio') body = `<div class="preview-area" style="padding:60px"><audio controls autoplay src="${rawUrl(it.path)}" style="width:100%"></audio></div>`;
    else if (kind === 'pdf') body = `<div class="preview-area"><iframe src="${rawUrl(it.path)}"></iframe></div>`;
    const dl = document.createElement('a'); dl.className = 'btn'; dl.innerHTML = icon('download') + ' Download'; dl.href = downloadUrl(it.path);
    const close = document.createElement('button'); close.className = 'btn btn-accent'; close.textContent = 'Close'; close.onclick = closeModal;
    modal({ title: it.name, body, foot: [dl, close], large: true, bodyPadding: false });
}

// ============================================================
// Editor (CodeMirror)
// ============================================================
let cmInstance = null;
async function loadCodeMirror() {
    if (window.CodeMirror) return;
    await Promise.all([
        loadCSS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.css'),
        loadCSS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/theme/dracula.min.css'),
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.js'),
    ]);
    await Promise.all([
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/javascript/javascript.min.js'),
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/css/css.min.js'),
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/xml/xml.min.js'),
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/htmlmixed/htmlmixed.min.js'),
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/php/php.min.js'),
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/clike/clike.min.js'),
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/markdown/markdown.min.js'),
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/yaml/yaml.min.js'),
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/python/python.min.js'),
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/shell/shell.min.js'),
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/sql/sql.min.js'),
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/addon/edit/closebrackets.min.js'),
        loadJS('https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/addon/edit/matchbrackets.min.js'),
    ]);
}
function loadJS(src) { return new Promise((res, rej) => { const s = document.createElement('script'); s.src = src; s.onload = res; s.onerror = rej; document.head.appendChild(s); }); }
function loadCSS(href) { return new Promise(res => { const l = document.createElement('link'); l.rel = 'stylesheet'; l.href = href; l.onload = res; l.onerror = res; document.head.appendChild(l); }); }

function modeForExt(ext) {
    const m = {
        js:'javascript', mjs:'javascript', cjs:'javascript', jsx:'javascript', tsx:'javascript', ts:'javascript', json:'application/json',
        css:'css', scss:'css', less:'css',
        html:'htmlmixed', htm:'htmlmixed', xml:'xml', svg:'xml', vue:'htmlmixed', svelte:'htmlmixed',
        php:'application/x-httpd-php',
        py:'python', rb:'ruby',
        c:'text/x-csrc', cpp:'text/x-c++src', h:'text/x-csrc', hpp:'text/x-c++src', java:'text/x-java', go:'text/x-go',
        md:'markdown', yaml:'yaml', yml:'yaml',
        sh:'shell', bash:'shell',
        sql:'sql',
    };
    return m[ext] || 'text/plain';
}

async function openEditor(it) {
    try {
        const r = await api('get_file', { method: 'GET', query: 'path=' + encodeURIComponent(it.path) });
        await loadCodeMirror();
        const wrap = document.createElement('div');
        wrap.style.cssText = 'display:flex;flex-direction:column;height:100%;';
        const tb = document.createElement('div');
        tb.className = 'editor-toolbar';
        const path = document.createElement('span'); path.textContent = it.path; path.style.cssText = 'flex:1;color:var(--text-muted);font-size:12px;align-self:center;overflow:hidden;text-overflow:ellipsis;white-space:nowrap';
        const saveBtn = document.createElement('button'); saveBtn.className = 'btn btn-accent'; saveBtn.innerHTML = icon('save') + ' Save';
        const closeBtn = document.createElement('button'); closeBtn.className = 'btn'; closeBtn.textContent = 'Close';
        tb.append(path, saveBtn, closeBtn);
        const host = document.createElement('div'); host.className = 'editor-host';
        wrap.append(tb, host);
        modal({ title: it.name, body: wrap, foot: null, large: true, bodyPadding: false });

        cmInstance = CodeMirror(host, {
            value: r.content,
            mode: modeForExt(r.ext),
            theme: state.theme === 'dark' ? 'dracula' : 'default',
            lineNumbers: true,
            indentUnit: 4,
            tabSize: 4,
            autoCloseBrackets: true,
            matchBrackets: true,
            lineWrapping: false,
            extraKeys: { 'Ctrl-S': () => saveBtn.click(), 'Cmd-S': () => saveBtn.click() }
        });
        setTimeout(() => cmInstance.refresh(), 50);

        saveBtn.onclick = async () => {
            try {
                await api('save_file', { body: { path: it.path, content: cmInstance.getValue() } });
                toast('Saved', 'success');
            } catch (e) { toast(e.message, 'error'); }
        };
        closeBtn.onclick = () => closeModal();
    } catch (e) { toast(e.message, 'error'); }
}

// ============================================================
// Upload (XHR with progress)
// ============================================================
function uploadFiles(fileList) {
    if (!fileList.length) return;
    const toSend = []; const skipped = [];
    Array.from(fileList).forEach(f => {
        if (f.size > MAX_UPLOAD_MB * 1024 * 1024) { skipped.push(f.name + ' (too big)'); return; }
        toSend.push(f);
    });
    if (skipped.length) toast('Skipped: ' + skipped.join(', '), 'warning');
    if (!toSend.length) return;

    toSend.forEach(file => {
        const item = document.createElement('div');
        item.className = 'upload-item';
        item.innerHTML = `<div class="name">${escapeHtml(file.name)}</div><div class="bar"><div></div></div><div class="meta" style="font-size:11px;color:var(--text-muted);margin-top:4px">${fmtSize(file.size)}</div>`;
        $('#uploads').appendChild(item);
        const bar = item.querySelector('.bar > div');

        const fd = new FormData();
        fd.append('files[]', file);
        fd.append('path', state.cwd);
        fd.append('csrf', CSRF);

        const xhr = new XMLHttpRequest();
        xhr.open('POST', '?action=upload');
        xhr.setRequestHeader('X-CSRF-Token', CSRF);
        xhr.upload.onprogress = e => {
            if (e.lengthComputable) bar.style.width = (e.loaded / e.total * 100) + '%';
        };
        xhr.onload = () => {
            try {
                const j = JSON.parse(xhr.responseText);
                if (j.ok && j.uploaded.length) {
                    item.classList.add('done'); bar.style.width = '100%';
                    setTimeout(() => item.remove(), 1500);
                    loadDir();
                } else {
                    item.classList.add('error');
                    item.querySelector('.name').textContent = file.name + ' — ' + (j.error || 'rejected');
                    setTimeout(() => item.remove(), 4000);
                }
            } catch {
                item.classList.add('error');
                item.querySelector('.name').textContent = file.name;
                setTimeout(() => item.remove(), 4000);
            }
        };
        xhr.onerror = () => {
            item.classList.add('error');
            item.querySelector('.name').textContent = file.name;
            setTimeout(() => item.remove(), 4000);
        };
        xhr.send(fd);
    });
}

$('#uploadBtn').onclick = () => $('#fileInput').click();
$('#fileInput').onchange = e => { uploadFiles(e.target.files); e.target.value = ''; };

// drag & drop
const fa = $('#fileArea');
let dragDepth = 0;
fa.addEventListener('dragenter', e => { if (e.dataTransfer.types.includes('Files')) { e.preventDefault(); dragDepth++; fa.classList.add('dragover'); } });
fa.addEventListener('dragleave', e => { dragDepth = Math.max(0, dragDepth-1); if (dragDepth === 0) fa.classList.remove('dragover'); });
fa.addEventListener('dragover', e => { if (e.dataTransfer.types.includes('Files')) { e.preventDefault(); e.dataTransfer.dropEffect = 'copy'; }});
fa.addEventListener('drop', e => {
    e.preventDefault(); dragDepth = 0; fa.classList.remove('dragover');
    if (e.dataTransfer.files.length) uploadFiles(e.dataTransfer.files);
});

// ============================================================
// Toolbar wiring
// ============================================================
$('#newFolderBtn').onclick = () => promptNew('dir');
$('#newFileBtn').onclick = () => promptNew('file');
$('#refreshBtn').onclick = () => loadDir();
$('#viewGrid').onclick = () => { state.view = 'grid'; localStorage.setItem('fm_view', 'grid'); updateViewToggle(); renderFiles(); };
$('#viewList').onclick = () => { state.view = 'list'; localStorage.setItem('fm_view', 'list'); updateViewToggle(); renderFiles(); };
function updateViewToggle() {
    $('#viewGrid').classList.toggle('active', state.view === 'grid');
    $('#viewList').classList.toggle('active', state.view === 'list');
}
updateViewToggle();
$('#sortSelect').value = state.sort;
$('#sortSelect').onchange = e => { state.sort = e.target.value; localStorage.setItem('fm_sort', state.sort); applyFilterSort(); renderFiles(); };

function updateSortDirBtn() {
    $('#sortDirBtn').innerHTML = icon(state.sortDir === 'asc' ? 'arrow-up' : 'arrow-down', 16);
    $('#sortDirBtn').title = 'Sort ' + (state.sortDir === 'asc' ? 'ascending' : 'descending');
}
$('#sortDirBtn').onclick = () => {
    state.sortDir = state.sortDir === 'asc' ? 'desc' : 'asc';
    localStorage.setItem('fm_sortdir', state.sortDir);
    updateSortDirBtn();
    applyFilterSort();
    renderFiles();
};
updateSortDirBtn();

$('#searchInput').oninput = e => { state.search = e.target.value.trim(); applyFilterSort(); renderFiles(); };

$('#menuToggle').onclick = () => $('#sidebar').classList.toggle('open');

// ============================================================
// Keyboard shortcuts
// ============================================================
document.addEventListener('keydown', e => {
    if ($('#modal').classList.contains('show')) {
        if (e.key === 'Escape') closeModal();
        return;
    }
    if (e.target.matches('input, textarea, select')) return;
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'a') {
        e.preventDefault();
        state.filtered.forEach(i => state.selection.add(i.path));
        renderFiles();
    } else if (e.key === 'Delete' && state.selection.size) {
        e.preventDefault(); deleteSelected();
    } else if (e.key === 'F2' && state.selection.size === 1) {
        e.preventDefault();
        const path = [...state.selection][0];
        const it = state.items.find(i => i.path === path);
        if (it) promptRename(it);
    } else if (e.key === 'Escape') {
        state.selection.clear(); renderFiles();
    } else if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'v' && state.clipboard) {
        e.preventDefault(); pasteClipboard();
    }
});

// ============================================================
// Boot
// ============================================================
(async function init() {
    await loadDir();
    await renderTree();
})();
</script>
<?php endif; ?>
</body>
</html>
