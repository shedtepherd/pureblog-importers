<?php
/**
 * Hugo → Pure Blog Importer (Web UI) v0.2.0
 *
 * Migrates Hugo Markdown posts (YAML front matter, page bundles) into Pure Blog.
 *
 * Place this file in your Pure Blog root directory, then visit:
 *   https://yourblog.com/import_hugo.php
 *
 * You must be logged in to the Pure Blog admin to use it.
 *
 * Workflow:
 *   1. Configure — choose a source (ZIP upload or a folder on this server) and the
 *      conversion options.
 *   2. Preview   — a dry run. Nothing is written. Review every post, warning and
 *      error, and download a CSV report.
 *   3. Import    — confirm, and the posts are written using the same settings.
 *
 * Supported Hugo content:
 *   - Page bundles (my-post/index.md + images/) and standalone .md files
 *   - YAML (---) and JSON ({ }) front matter. TOML (+++) is reported as an error.
 *   - Shortcodes: figure, youtube, ref, relref, highlight, rawhtml, audio
 *   - Front matter keys are case-insensitive (Title: and title: both work)
 *   - Markdown images, HTML <img> tags and figure images (referenced images only)
 *
 * Safety:
 *   - Existing Pure Blog posts are never overwritten. A post whose slug already
 *     exists is skipped, so an interrupted import can simply be run again.
 *   - Your Hugo source files are never modified.
 *   - Posts and images are written to a temporary file first, then renamed.
 */

declare(strict_types=1);

@ini_set('max_execution_time', '300');
@ini_set('memory_limit', '256M');

require __DIR__ . '/functions.php';
require_setup_redirect();
start_admin_session();
require_admin_login();

// ─── Settings you may want to adjust ─────────────────────────────────────────

// URL pattern used when converting {{< ref >}} / {{< relref >}} links.
// {slug} is replaced with the post's Pure Blog slug.
const HUGO_POST_URL_PATTERN = '/{slug}';

// Public URL prefix for images copied into PUREBLOG_CONTENT_IMAGES_PATH.
const HUGO_IMAGE_WEB_BASE = '/content/images/';

// File extensions treated as images when looking for unreferenced bundle images.
const HUGO_IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'tif', 'tiff', 'heic'];

// Maximum total uncompressed size of an uploaded ZIP (bytes).
const HUGO_MAX_ZIP_BYTES = 1024 * 1024 * 1024; // 1 GB

// ─────────────────────────────────────────────────────────────────────────────

$config     = load_config();
$fontStack  = font_stack_css($config['theme']['admin_font_stack'] ?? 'sans');
$adminTitle = 'Import from Hugo';

$action  = $_POST['action'] ?? '';
$error   = '';
$preview = null;
$results = null;
$source  = null;
$opts    = hugo_read_options($_POST);

hugo_cleanup_stale_temp_dirs();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $limit = ini_get('post_max_size');
    $error = "The uploaded file exceeds the server's maximum POST size ({$limit}). Copy your Hugo content to the server and enter its folder path instead.";
}

// ─── Action: Preview (dry run) ────────────────────────────────────────────────

if ($action === 'preview') {
    verify_csrf();
    try {
        $source  = hugo_resolve_source_from_request(true);
        $preview = hugo_analyze($source['root'], $opts);
        if (empty($preview['items'])) {
            $error   = 'No Hugo posts were found in that source. Check the folder or ZIP and the subfolder filter.';
            $preview = null;
            hugo_discard_source($source);
            $source  = null;
        }
    } catch (\RuntimeException $e) {
        $error   = $e->getMessage();
        $preview = null;
    }
}

// ─── Action: Discard (start over) ─────────────────────────────────────────────

if ($action === 'discard') {
    verify_csrf();
    try {
        hugo_discard_source(hugo_resolve_source_from_request(false));
    } catch (\RuntimeException $e) {
        // Nothing to clean up.
    }
    header('Location: ' . base_path() . '/import_hugo.php');
    exit;
}

// ─── Action: Cleanup (delete this importer) ──────────────────────────────────

if ($action === 'cleanup') {
    verify_csrf();
    @unlink(__FILE__);
    header('Location: ' . base_path() . '/admin/dashboard.php');
    exit;
}

// ─── Action: Import ───────────────────────────────────────────────────────────

if ($action === 'go') {
    verify_csrf();
    try {
        $source  = hugo_resolve_source_from_request(false);
        $plan    = hugo_analyze($source['root'], $opts);
        $results = hugo_do_import($plan);
        hugo_discard_source($source);
    } catch (\RuntimeException $e) {
        $error = $e->getMessage();
    }
}


// ═════════════════════════════════════════════════════════════════════════════
// Options
// ═════════════════════════════════════════════════════════════════════════════

function hugo_read_options(array $in): array
{
    $pick = function (string $key, array $allowed, string $default) use ($in): string {
        $v = (string) ($in[$key] ?? '');
        return in_array($v, $allowed, true) ? $v : $default;
    };

    return [
        'drafts'    => $pick('opt_drafts',  ['include', 'exclude'], 'include'),
        'on_error'  => $pick('opt_errors',  ['draft', 'skip'],      'draft'),
        'figure'    => $pick('opt_figure',  ['html', 'markdown'],   'html'),
        'youtube'   => $pick('opt_youtube', ['link', 'iframe'],     'link'),
        'slug_from' => $pick('opt_slug',    ['title', 'dir'],       'title'),
        'subfolder' => trim(str_replace('\\', '/', (string) ($in['opt_subfolder'] ?? '')), " /"),
    ];
}

function hugo_option_fields(array $opts): string
{
    $map = [
        'opt_drafts'    => $opts['drafts'],
        'opt_errors'    => $opts['on_error'],
        'opt_figure'    => $opts['figure'],
        'opt_youtube'   => $opts['youtube'],
        'opt_slug'      => $opts['slug_from'],
        'opt_subfolder' => $opts['subfolder'],
    ];
    $html = '';
    foreach ($map as $name => $value) {
        $html .= '<input type="hidden" name="' . hugo_h($name) . '" value="' . hugo_h($value) . '">' . "\n";
    }
    return $html;
}

function hugo_option_summary(array $opts): array
{
    return [
        'Drafts'           => $opts['drafts'] === 'include' ? 'Include (keep draft status)' : 'Exclude drafts',
        'Posts with errors' => $opts['on_error'] === 'draft' ? 'Import as draft for review' : 'Skip',
        'Figures'          => $opts['figure'] === 'html' ? 'HTML <figure> with caption' : 'Markdown image',
        'YouTube'          => $opts['youtube'] === 'link' ? 'Hyperlink' : 'Embedded player (iframe)',
        'Slugs'            => $opts['slug_from'] === 'title' ? 'From post title' : 'From folder name',
        'Subfolder filter' => $opts['subfolder'] !== '' ? $opts['subfolder'] : '(none)',
    ];
}


// ═════════════════════════════════════════════════════════════════════════════
// Source handling (ZIP upload or server directory)
// ═════════════════════════════════════════════════════════════════════════════

/**
 * Returns ['type' => 'zip'|'dir', 'ref' => string, 'root' => string].
 */
function hugo_resolve_source_from_request(bool $allow_upload): array
{
    if ($allow_upload) {
        $upload_error = $_FILES['hugo_zip']['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($upload_error === UPLOAD_ERR_INI_SIZE || $upload_error === UPLOAD_ERR_FORM_SIZE) {
            $limit = ini_get('upload_max_filesize');
            throw new \RuntimeException("The ZIP exceeds the server's upload limit ({$limit}). Copy your Hugo content to the server and enter its folder path instead.");
        }
        if ($upload_error === UPLOAD_ERR_OK && !empty($_FILES['hugo_zip']['tmp_name'])) {
            return hugo_extract_zip($_FILES['hugo_zip']['tmp_name']);
        }
        if ($upload_error !== UPLOAD_ERR_NO_FILE) {
            throw new \RuntimeException('The ZIP upload failed (error code ' . (int) $upload_error . '). Please try again.');
        }
    }

    $type = (string) ($_POST['source_type'] ?? 'dir');
    $ref  = trim((string) ($_POST['source_ref'] ?? ($_POST['hugo_dir'] ?? '')));

    if ($type === 'zip') {
        if (!preg_match('/^pb_hugo_[a-f0-9]{16}$/', $ref)) {
            throw new \RuntimeException('The uploaded ZIP could not be found. Please start again.');
        }
        $root = sys_get_temp_dir() . '/' . $ref;
        if (!is_dir($root)) {
            throw new \RuntimeException('The uploaded ZIP has expired or was removed. Please upload it again.');
        }
        return ['type' => 'zip', 'ref' => $ref, 'root' => $root];
    }

    if ($ref === '') {
        throw new \RuntimeException('Upload a ZIP of your Hugo content or enter the path to a folder on this server.');
    }
    $root = hugo_validate_dir($ref);
    if ($root === null) {
        throw new \RuntimeException('That folder could not be found or is not readable: ' . $ref);
    }
    return ['type' => 'dir', 'ref' => $ref, 'root' => $root];
}

function hugo_validate_dir(string $path): ?string
{
    if (str_starts_with($path, '~/')) {
        $home = getenv('HOME') ?: ($_SERVER['HOME'] ?? '');
        if ($home !== '') {
            $path = rtrim($home, '/') . substr($path, 1);
        }
    }
    $candidates = [$path, __DIR__ . '/' . ltrim($path, '/')];
    if (defined('PUREBLOG_BASE_PATH')) {
        $candidates[] = rtrim(PUREBLOG_BASE_PATH, '/') . '/' . ltrim($path, '/');
    }
    foreach ($candidates as $c) {
        $real = realpath($c);
        if ($real !== false && is_dir($real) && is_readable($real)) {
            return $real;
        }
    }
    return null;
}

function hugo_extract_zip(string $zip_path): array
{
    if (!class_exists('ZipArchive')) {
        throw new \RuntimeException('ZIP uploads need the PHP zip extension, which is not installed on this server. Copy your Hugo content to the server and enter its folder path instead.');
    }

    $zip = new ZipArchive();
    if ($zip->open($zip_path) !== true) {
        throw new \RuntimeException('The uploaded file is not a valid ZIP archive.');
    }

    $ref  = 'pb_hugo_' . bin2hex(random_bytes(8));
    $root = sys_get_temp_dir() . '/' . $ref;
    if (!mkdir($root, 0700, true)) {
        $zip->close();
        throw new \RuntimeException('Could not create a temporary folder to extract the ZIP.');
    }

    $total = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        if ($stat === false) {
            continue;
        }
        $name = str_replace('\\', '/', (string) $stat['name']);

        // Skip directories, macOS metadata and anything unsafe (zip-slip protection).
        if ($name === '' || str_ends_with($name, '/')) continue;
        if (str_starts_with($name, '__MACOSX/') || str_contains($name, '/.') || str_starts_with($name, '.')) continue;
        if (str_starts_with($name, '/') || preg_match('#(^|/)\.\.(/|$)#', $name) || str_contains($name, ':') || str_contains($name, "\0")) continue;

        $total += (int) $stat['size'];
        if ($total > HUGO_MAX_ZIP_BYTES) {
            $zip->close();
            hugo_rrmdir($root);
            throw new \RuntimeException('The ZIP is too large to extract. Copy your Hugo content to the server and enter its folder path instead.');
        }

        $dest = $root . '/' . $name;
        $dir  = dirname($dest);
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            continue;
        }
        $in = $zip->getStream($stat['name']);
        if ($in === false) continue;
        $out = fopen($dest, 'wb');
        if ($out !== false) {
            stream_copy_to_stream($in, $out);
            fclose($out);
        }
        fclose($in);
    }
    $zip->close();

    return ['type' => 'zip', 'ref' => $ref, 'root' => $root];
}

function hugo_discard_source(?array $source): void
{
    if ($source !== null && $source['type'] === 'zip') {
        hugo_rrmdir($source['root']);
    }
}

function hugo_cleanup_stale_temp_dirs(): void
{
    foreach (glob(sys_get_temp_dir() . '/pb_hugo_*', GLOB_ONLYDIR) ?: [] as $dir) {
        if (preg_match('/pb_hugo_[a-f0-9]{16}$/', $dir) && (time() - (int) @filemtime($dir)) > 86400) {
            hugo_rrmdir($dir);
        }
    }
}

function hugo_rrmdir(string $dir): void
{
    $tmp = rtrim(sys_get_temp_dir(), '/') . '/pb_hugo_';
    if (!str_starts_with($dir, $tmp) || !is_dir($dir)) {
        return; // Only ever delete our own temporary folders.
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}


// ═════════════════════════════════════════════════════════════════════════════
// Discovery
// ═════════════════════════════════════════════════════════════════════════════

/**
 * Finds Hugo content files. index.md marks a leaf bundle: other .md files inside
 * that bundle are resources, not posts. _index.md (section/list pages) is skipped.
 */
function hugo_find_posts(string $root, string $subfolder): array
{
    $all = [];
    $it  = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $name = $f->getFilename();
        if (strtolower($f->getExtension()) !== 'md' || $name === '_index.md') continue;
        $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($root))), '/');
        if (preg_match('#(^|/)(\.|__MACOSX)#', $rel)) continue;
        if ($subfolder !== '' && !str_contains('/' . $rel, '/' . $subfolder . '/')) continue;
        $all[$rel] = $f->getPathname();
    }

    $bundle_dirs = [];
    foreach (array_keys($all) as $rel) {
        if (basename($rel) === 'index.md') {
            $bundle_dirs[dirname($rel)] = true;
        }
    }

    $posts = [];
    foreach ($all as $rel => $abs) {
        if (basename($rel) !== 'index.md') {
            $dir = dirname($rel);
            $inside_bundle = false;
            while ($dir !== '.' && $dir !== '' && $dir !== '/') {
                if (isset($bundle_dirs[$dir])) { $inside_bundle = true; break; }
                $dir = dirname($dir);
            }
            if ($inside_bundle) continue;
        }
        $posts[$rel] = $abs;
    }
    ksort($posts);
    return $posts;
}


// ═════════════════════════════════════════════════════════════════════════════
// Front matter parsing
// ═════════════════════════════════════════════════════════════════════════════

/**
 * Returns ['front' => array, 'body' => string, 'error' => ?string].
 */
function hugo_split_front_matter(string $raw): array
{
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);

    if (preg_match('/^---[ \t]*\n(.*?)\n---[ \t]*(\n|$)(.*)$/s', $raw, $m)) {
        return ['front' => hugo_parse_yaml($m[1]), 'body' => $m[3], 'error' => null];
    }
    if (preg_match('/^---[ \t]*\n---[ \t]*(\n|$)(.*)$/s', $raw, $m)) {
        return ['front' => [], 'body' => $m[2], 'error' => null];
    }
    if (str_starts_with($raw, '+++')) {
        return ['front' => [], 'body' => $raw, 'error' => 'TOML front matter (+++) is not supported. Convert it to YAML first (for example with "hugo convert toYAML").'];
    }
    if (str_starts_with($raw, '{')) {
        // JSON front matter: a JSON object followed by the content.
        $depth = 0; $in_str = false; $esc = false; $len = strlen($raw);
        for ($i = 0; $i < $len; $i++) {
            $c = $raw[$i];
            if ($in_str) {
                if ($esc) { $esc = false; }
                elseif ($c === '\\') { $esc = true; }
                elseif ($c === '"') { $in_str = false; }
                continue;
            }
            if ($c === '"') { $in_str = true; }
            elseif ($c === '{') { $depth++; }
            elseif ($c === '}') {
                $depth--;
                if ($depth === 0) {
                    $front = json_decode(substr($raw, 0, $i + 1), true);
                    if (is_array($front)) {
                        $front = array_change_key_case($front, CASE_LOWER);
                        return ['front' => $front, 'body' => ltrim(substr($raw, $i + 1), "\n"), 'error' => null];
                    }
                    break;
                }
            }
        }
        return ['front' => [], 'body' => $raw, 'error' => 'Could not parse JSON front matter.'];
    }
    return ['front' => [], 'body' => $raw, 'error' => 'No front matter found.'];
}

/**
 * Minimal YAML parser for Hugo front matter: top-level scalars, block lists,
 * inline lists, block scalars (| and >) and nested maps (kept as arrays).
 */
function hugo_parse_yaml(string $yaml): array
{
    $lines = explode("\n", $yaml);
    $out   = [];
    $n     = count($lines);
    $i     = 0;

    while ($i < $n) {
        $line = $lines[$i];
        if (trim($line) === '' || preg_match('/^\s*#/', $line)) { $i++; continue; }

        if (!preg_match('/^([A-Za-z0-9_\-\.]+|"[^"]+"|\'[^\']+\')\s*:(?:\s+(.*)|\s*)$/', $line, $m)) { $i++; continue; }
        $key   = strtolower(trim($m[1], "\"'")); // Hugo front matter keys are case-insensitive
        $value = isset($m[2]) ? trim($m[2]) : '';
        $i++;

        // Block scalar
        if (preg_match('/^[|>][+-]?$/', $value)) {
            $fold  = $value[0] === '>';
            $block = [];
            while ($i < $n && (trim($lines[$i]) === '' || preg_match('/^\s+/', $lines[$i]))) {
                $block[] = $lines[$i];
                $i++;
            }
            $indent = PHP_INT_MAX;
            foreach ($block as $b) {
                if (trim($b) !== '') $indent = min($indent, strlen($b) - strlen(ltrim($b)));
            }
            $block = array_map(fn($b) => $indent === PHP_INT_MAX ? '' : substr($b, $indent), $block);
            $text  = $fold ? preg_replace('/(?<!\n)\n(?!\n)/', ' ', implode("\n", $block)) : implode("\n", $block);
            $out[$key] = rtrim((string) $text);
            continue;
        }

        if ($value === '') {
            // Block list or nested map
            $items = [];
            $map   = [];
            while ($i < $n) {
                $l = $lines[$i];
                if (trim($l) === '') { $i++; continue; }
                if (preg_match('/^\s*-\s+(.*)$/', $l, $lm) || preg_match('/^\s*-$/', $l, $lm)) {
                    $items[] = hugo_yaml_scalar(trim($lm[1] ?? ''));
                    $i++;
                    continue;
                }
                if (preg_match('/^\s+/', $l)) {
                    if (preg_match('/^\s+([A-Za-z0-9_\-\.]+)\s*:\s*(.*)$/', $l, $mm)) {
                        $map[$mm[1]] = hugo_yaml_scalar(trim($mm[2]));
                    }
                    $i++;
                    continue;
                }
                break;
            }
            $out[$key] = !empty($items) ? $items : $map;
            continue;
        }

        if ($value[0] === '[' ) {
            $out[$key] = hugo_yaml_inline_list($value);
            continue;
        }

        $out[$key] = hugo_yaml_scalar($value);
    }

    return $out;
}

function hugo_yaml_scalar(string $v)
{
    if ($v === '') return '';
    if ($v[0] === '"') {
        $end = strrpos($v, '"');
        $s   = $end > 0 ? substr($v, 1, $end - 1) : substr($v, 1);
        return stripcslashes($s);
    }
    if ($v[0] === "'") {
        $end = strrpos($v, "'");
        $s   = $end > 0 ? substr($v, 1, $end - 1) : substr($v, 1);
        return str_replace("''", "'", $s);
    }
    $v = preg_replace('/\s+#.*$/', '', $v);
    $lower = strtolower($v);
    if (in_array($lower, ['true', 'yes', 'on'], true))  return true;
    if (in_array($lower, ['false', 'no', 'off'], true)) return false;
    if (in_array($lower, ['null', '~'], true))          return null;
    return $v;
}

function hugo_yaml_inline_list(string $v): array
{
    $v = trim($v);
    $v = preg_replace('/\]\s*(#.*)?$/', '', substr($v, 1));
    $items = [];
    $buf = ''; $quote = '';
    $len = strlen($v);
    for ($i = 0; $i < $len; $i++) {
        $c = $v[$i];
        if ($quote !== '') {
            $buf .= $c;
            if ($c === $quote) $quote = '';
            continue;
        }
        if ($c === '"' || $c === "'") { $quote = $c; $buf .= $c; continue; }
        if ($c === ',') { $items[] = $buf; $buf = ''; continue; }
        $buf .= $c;
    }
    if (trim($buf) !== '') $items[] = $buf;
    return array_values(array_filter(array_map(fn($s) => hugo_yaml_scalar(trim($s)), $items), fn($s) => $s !== '' && $s !== null));
}

function hugo_to_list($v): array
{
    if ($v === null || $v === '' || $v === false) return [];
    if (!is_array($v)) $v = [$v];
    $out = [];
    foreach ($v as $item) {
        if (is_scalar($item) && trim((string) $item) !== '') {
            $out[] = trim((string) $item);
        }
    }
    return $out;
}

function hugo_is_true($v): bool
{
    if (is_bool($v)) return $v;
    return in_array(strtolower(trim((string) $v)), ['true', 'yes', 'on', '1'], true);
}


// ═════════════════════════════════════════════════════════════════════════════
// Analysis (dry run) — shared by Preview and Import
// ═════════════════════════════════════════════════════════════════════════════

function hugo_analyze(string $root, array $opts): array
{
    $files      = hugo_find_posts($root, $opts['subfolder']);
    $used_slugs = hugo_get_existing_slugs();
    $items      = [];

    // Pass 1: parse front matter and determine slugs.
    foreach ($files as $rel => $abs) {
        $raw    = (string) @file_get_contents($abs);
        $split  = hugo_split_front_matter($raw);
        $front  = $split['front'];
        $errors = [];
        $warns  = [];

        if ($split['error'] !== null) {
            $errors[] = $split['error'];
        }

        $title = trim((string) (is_scalar($front['title'] ?? null) ? $front['title'] : ''));
        if ($title === '') {
            $title = 'Untitled';
            $warns[] = 'No title in front matter.';
        }

        $date_raw = $front['date'] ?? ($front['publishdate'] ?? '');
        $date     = hugo_normalize_date(is_scalar($date_raw) ? (string) $date_raw : '');
        if ($date === null) {
            $warns[] = 'No valid date in front matter — the import date will be used.';
        }

        // Slug: explicit front matter slug wins, then the chosen method.
        $is_bundle = basename($rel) === 'index.md';
        $dir_name  = $is_bundle ? basename(dirname($rel)) : preg_replace('/\.md$/i', '', basename($rel));
        if ($dir_name === '.' || $dir_name === '') $dir_name = $title;
        $front_slug = trim((string) (is_scalar($front['slug'] ?? null) ? $front['slug'] : ''));
        if ($front_slug !== '') {
            $slug = hugo_slugify($front_slug);
        } elseif ($opts['slug_from'] === 'dir') {
            $slug = hugo_slugify($dir_name);
        } else {
            $slug = hugo_slugify($title);
        }

        // Tags: tags + categories + series, de-duplicated case-insensitively.
        $tags = [];
        $seen = [];
        foreach (array_merge(hugo_to_list($front['tags'] ?? null), hugo_to_list($front['categories'] ?? null), hugo_to_list($front['series'] ?? null)) as $t) {
            $k = mb_strtolower($t, 'UTF-8');
            if (!isset($seen[$k])) { $seen[$k] = true; $tags[] = $t; }
        }

        $description = $front['description'] ?? ($front['summary'] ?? '');
        $description = is_scalar($description) ? trim((string) $description) : '';

        $items[] = [
            'rel'         => $rel,
            'abs'         => $abs,
            'post_dir'    => dirname($abs),
            'is_bundle'   => $is_bundle,
            'title'       => $title,
            'date'        => $date,
            'slug'        => $slug,
            'tags'        => $tags,
            'description' => $description,
            'is_draft'    => hugo_is_true($front['draft'] ?? false),
            'body'        => $split['body'],
            'fatal'       => $split['error'] !== null,
            'errors'      => $errors,
            'warnings'    => $warns,
            'images'      => [],
            'content'     => '',
            'action'      => '',
            'status'      => '',
            'destination' => '',
            'images_copied' => 0,
        ];
    }

    // Build the ref/relref lookup: Hugo content path → slug.
    $ref_index = [];
    foreach ($items as $idx => $it) {
        $key = $it['is_bundle'] ? dirname($it['rel']) : preg_replace('/\.md$/i', '', $it['rel']);
        $ref_index[] = ['key' => trim($key, '/'), 'idx' => $idx];
    }

    // Decide actions in a stable order and detect duplicate slugs.
    $claimed = [];
    foreach ($items as $idx => &$it) {
        $it['destination'] = hugo_destination_filename($it);

        if ($it['fatal']) {
            $it['action'] = 'skip_error';
            continue;
        }
        if ($it['is_draft'] && $opts['drafts'] === 'exclude') {
            $it['action'] = 'skip_draft';
            continue;
        }
        if (isset($used_slugs[$it['slug']]) || file_exists(PUREBLOG_POSTS_PATH . '/' . $it['destination'])) {
            $it['action'] = 'skip_exists';
            continue;
        }
        if (isset($claimed[$it['slug']])) {
            $it['errors'][] = 'Another Hugo post (' . $claimed[$it['slug']] . ') uses the same slug "' . $it['slug'] . '". Add a unique slug to its front matter.';
            $it['action'] = 'skip_duplicate';
            continue;
        }
        $claimed[$it['slug']] = $it['rel'];
        $it['action'] = 'import';
    }
    unset($it);

    // Pass 2: convert content (needs every slug for ref/relref).
    foreach ($items as $idx => &$it) {
        if ($it['fatal']) {
            continue;
        }
        $ctx = [
            'item'      => &$it,
            'opts'      => $opts,
            'root'      => $root,
            'ref_index' => $ref_index,
            'items'     => $items,
        ];
        $it['content'] = hugo_convert_content($it['body'], $ctx);
        unset($ctx);

        if ($it['is_bundle']) {
            $unused = hugo_unreferenced_images($it);
            if ($unused > 0) {
                $it['warnings'][] = $unused . ' image' . ($unused !== 1 ? 's' : '') . ' in the bundle ' . ($unused !== 1 ? 'are' : 'is') . ' not referenced and will not be copied.';
            }
        }

        // Final status
        if ($it['action'] === 'import') {
            $it['status'] = $it['is_draft'] ? 'draft' : 'published';
            if (!empty($it['errors'])) {
                if ($opts['on_error'] === 'skip') {
                    $it['action'] = 'skip_error';
                } else {
                    $it['status'] = 'draft';
                    $it['action'] = 'import_review';
                }
            }
        }
    }
    unset($it);

    return ['items' => $items, 'opts' => $opts];
}

function hugo_destination_filename(array $it): string
{
    static $config = null;
    $config ??= load_config();
    $date   = $it['date'] ?? current_site_datetime_for_storage($config);
    $prefix = format_datetime_for_display($date, $config, 'Y-m-d');
    if ($prefix === '') {
        $prefix = format_datetime_for_display(current_site_datetime_for_storage($config), $config, 'Y-m-d');
    }
    return $prefix . '-' . $it['slug'] . '.md';
}

function hugo_normalize_date(string $value): ?string
{
    $value = trim($value);
    if ($value === '') return null;
    try {
        // Keep the wall-clock time written in Hugo (same approach as the Ghost importer).
        return (new DateTimeImmutable($value))->format('Y-m-d H:i');
    } catch (\Exception $e) {
        return null;
    }
}

function hugo_slugify(string $text): string
{
    $slug = function_exists('slugify') ? slugify($text) : '';
    if ($slug === '') {
        $slug = mb_strtolower($text, 'UTF-8');
        $slug = str_replace(["'", '’'], '', $slug);
        $slug = preg_replace('/[^a-z0-9\s\-]/', '', $slug);
        $slug = preg_replace('/[\s\-]+/', '-', trim($slug));
        $slug = trim($slug, '-');
    }
    return $slug !== '' ? $slug : 'untitled';
}

function hugo_get_existing_slugs(): array
{
    $used = [];
    foreach (get_all_posts_meta(true, true) as $p) {
        if (($p['slug'] ?? '') !== '') $used[$p['slug']] = $p['path'] ?? true;
    }
    foreach (get_all_pages(true, true) as $p) {
        if (($p['slug'] ?? '') !== '') $used[$p['slug']] = $p['path'] ?? true;
    }
    return $used;
}

function hugo_post_url(string $slug): string
{
    return str_replace('{slug}', $slug, HUGO_POST_URL_PATTERN);
}


// ═════════════════════════════════════════════════════════════════════════════
// Content conversion
// ═════════════════════════════════════════════════════════════════════════════

function hugo_convert_content(string $body, array &$ctx): string
{
    $store = [];
    $ctx['store'] = &$store;

    // 1. {{< highlight lang >}} … {{< /highlight >}} → fenced code block (protected).
    $body = preg_replace_callback(
        '/\{\{[<%]\s*highlight\s+([^\s>%]+)[^>%]*[>%]\}\}\n?(.*?)\n?\{\{[<%]\s*\/highlight\s*[>%]\}\}/s',
        function ($m) use (&$store) {
            $lang = trim($m[1], "\"'");
            $key  = "\x1AHUGOCODE" . count($store) . "\x1A";
            $store[$key] = "```" . $lang . "\n" . rtrim($m[2], "\n") . "\n```";
            return $key;
        },
        $body
    );

    // 2. Protect fenced code blocks and inline code so nothing inside them is converted.
    $body = hugo_protect_code($body, $store);

    // 3a. {{< rawhtml >}} … {{< /rawhtml >}} only wraps HTML — keep the HTML, drop the tags.
    $body = preg_replace('/\{\{[<%]\s*\/?\s*rawhtml\s*[>%]\}\}\n?/i', '', $body);

    // 3. Shortcodes.
    $body = preg_replace_callback(
        '/\{\{([<%])(?!\s*\/\*)\s*(\/?)\s*([\w\-\.\/]+)(.*?)\s*[>%]\}\}/s',
        function ($m) use (&$ctx) {
            return hugo_convert_shortcode($m, $ctx);
        },
        $body
    );

    // 4. Markdown images: ![alt](src "title")
    $body = preg_replace_callback(
        '/!\[((?:[^\]\\\\]|\\\\.)*)\]\(\s*<?([^)\s>]+)>?(?:\s+("[^"]*"|\'[^\']*\'))?\s*\)/',
        function ($m) use (&$ctx) {
            $new = hugo_map_image($m[2], $ctx);
            if ($new === null) return $m[0];
            $title = isset($m[3]) && $m[3] !== '' ? ' ' . $m[3] : '';
            return '![' . $m[1] . '](' . $new . $title . ')';
        },
        $body
    );

    // 5. HTML <img src="…">
    $body = preg_replace_callback(
        '/(<img\b[^>]*?\bsrc\s*=\s*)(["\'])(.*?)\2/i',
        function ($m) use (&$ctx) {
            $old = html_entity_decode($m[3], ENT_QUOTES);
            $new = hugo_map_image($old, $ctx);
            return ($new === null || $new === $old) ? $m[0] : $m[1] . $m[2] . hugo_h($new) . $m[2];
        },
        $body
    );

    // 6. Restore protected code.
    $body = strtr($body, $store);
    $body = strtr($body, $store); // highlight blocks may contain nested placeholders

    // 7. Hugo's escaped shortcodes {{</* … */>}} render literally — unescape them.
    $body = str_replace(['{{</*', '*/>}}', '{{%/*', '*/%}}'], ['{{<', '>}}', '{{%', '%}}'], $body);

    return trim($body, "\n") . "\n";
}

function hugo_protect_code(string $body, array &$store): string
{
    $lines = explode("\n", $body);
    $out   = [];
    $fence = null;
    $buf   = [];

    foreach ($lines as $line) {
        if ($fence === null) {
            if (preg_match('/^ {0,3}(`{3,}|~{3,})/', $line, $m)) {
                $fence = $m[1];
                $buf   = [$line];
                continue;
            }
            $out[] = $line;
        } else {
            $buf[] = $line;
            if (preg_match('/^ {0,3}' . preg_quote($fence[0], '/') . '{' . strlen($fence) . ',}\s*$/', $line)) {
                $key = "\x1AHUGOCODE" . count($store) . "\x1A";
                $store[$key] = implode("\n", $buf);
                $out[] = $key;
                $fence = null;
                $buf   = [];
            }
        }
    }
    if ($fence !== null) {
        // Unclosed fence: protect to end of document.
        $key = "\x1AHUGOCODE" . count($store) . "\x1A";
        $store[$key] = implode("\n", $buf);
        $out[] = $key;
    }
    $body = implode("\n", $out);

    // Inline code spans.
    return preg_replace_callback('/(`+)(?!`)[^\n]*?(?<!`)\1(?!`)/', function ($m) use (&$store) {
        $key = "\x1AHUGOCODE" . count($store) . "\x1A";
        $store[$key] = $m[0];
        return $key;
    }, $body);
}

function hugo_parse_shortcode_args(string $args): array
{
    $named = [];
    $pos   = [];
    preg_match_all('/(?:([\w\-]+)\s*=\s*)?(?:"((?:[^"\\\\]|\\\\.)*)"|`([^`]*)`|\'([^\']*)\'|([^\s"\'`]+))/s', $args, $mm, PREG_SET_ORDER);
    foreach ($mm as $m) {
        $val = '';
        if (isset($m[2]) && $m[2] !== '')      $val = stripcslashes($m[2]);
        elseif (isset($m[3]) && $m[3] !== '')  $val = $m[3];
        elseif (isset($m[4]) && $m[4] !== '')  $val = $m[4];
        elseif (isset($m[5]) && $m[5] !== '')  $val = $m[5];
        if ($m[1] !== '') $named[strtolower($m[1])] = $val;
        else              $pos[] = $val;
    }
    return ['named' => $named, 'pos' => $pos];
}

function hugo_convert_shortcode(array $m, array &$ctx): string
{
    $closing = $m[2] === '/';
    $name    = strtolower($m[3]);
    $args    = hugo_parse_shortcode_args($m[4]);
    $item    = &$ctx['item'];

    if ($closing) {
        $item['errors'][] = 'Unsupported shortcode: {{< /' . $name . ' >}}';
        return $m[0];
    }

    switch ($name) {
        case 'figure':
            $out = hugo_convert_figure($args['named'], $m[0], $ctx);
            if ($out === $m[0]) {
                return $out;
            }
            // Protect the generated markup so later image passes leave it alone.
            $key = "\x1AHUGOCODE" . count($ctx['store']) . "\x1A";
            $ctx['store'][$key] = $out;
            return $key;

        case 'youtube':
            $id    = $args['named']['id'] ?? ($args['pos'][0] ?? '');
            $title = $args['named']['title'] ?? '';
            if (!preg_match('/^[A-Za-z0-9_\-]{6,20}$/', $id)) {
                $item['errors'][] = 'Malformed youtube shortcode: ' . trim($m[0]);
                return $m[0];
            }
            $url = 'https://www.youtube.com/watch?v=' . $id;
            if ($ctx['opts']['youtube'] === 'iframe') {
                return "\n" . '<iframe src="https://www.youtube.com/embed/' . hugo_h($id) . '" title="' . hugo_h($title !== '' ? $title : 'YouTube video') . '"'
                    . ' style="width:100%;aspect-ratio:16/9;border:0" loading="lazy"'
                    . ' allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"'
                    . ' referrerpolicy="strict-origin-when-cross-origin" allowfullscreen></iframe>' . "\n";
            }
            return '[' . hugo_md_text($title !== '' ? $title : 'Watch on YouTube') . '](' . $url . ')';

        case 'audio':
            $sources = [];
            foreach (['src', 'mp3', 'm4a', 'ogg', 'wav', 'flac', 'aac', 'opus'] as $attr) {
                if (!empty($args['named'][$attr])) $sources[] = $args['named'][$attr];
            }
            if (empty($sources) && !empty($args['pos'][0])) $sources[] = $args['pos'][0];
            if (empty($sources)) {
                $item['errors'][] = 'audio shortcode without a source: ' . trim($m[0]);
                return $m[0];
            }
            $mime = ['mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'aac' => 'audio/aac', 'ogg' => 'audio/ogg',
                     'oga' => 'audio/ogg', 'opus' => 'audio/ogg', 'wav' => 'audio/wav', 'flac' => 'audio/flac'];
            $html = '';
            foreach (array_unique($sources) as $s) {
                $url = hugo_map_image($s, $ctx);
                if ($url === null) return $m[0]; // Missing file already recorded.
                $ext  = strtolower(pathinfo(preg_replace('/[?#].*$/', '', $s), PATHINFO_EXTENSION));
                $type = isset($mime[$ext]) ? ' type="' . $mime[$ext] . '"' : '';
                $html .= '<source src="' . hugo_h($url) . '"' . $type . '>';
            }
            $out = "\n<audio controls preload=\"metadata\">" . $html . "</audio>\n";
            $key = "\x1AHUGOCODE" . count($ctx['store']) . "\x1A";
            $ctx['store'][$key] = $out;
            return $key;

        case 'ref':
        case 'relref':
            $target = $args['named']['path'] ?? ($args['pos'][0] ?? '');
            $url = hugo_resolve_ref($target, $ctx);
            return $url ?? $m[0];

        default:
            $item['errors'][] = 'Unsupported shortcode: ' . (strlen(trim($m[0])) > 80 ? substr(trim($m[0]), 0, 77) . '…' : trim($m[0]));
            return $m[0];
    }
}

function hugo_convert_figure(array $a, string $original, array &$ctx): string
{
    $item = &$ctx['item'];
    $src  = $a['src'] ?? '';
    if ($src === '') {
        $item['errors'][] = 'figure shortcode without src: ' . trim($original);
        return $original;
    }

    $new_src = hugo_map_image($src, $ctx);
    if ($new_src === null) {
        return $original; // Error already recorded (missing image).
    }

    $title   = $a['title']   ?? '';
    $caption = $a['caption'] ?? '';
    $alt     = $a['alt']     ?? ($title !== '' ? $title : $caption);
    $link    = $a['link']    ?? '';
    if ($link !== '' && !preg_match('#^([a-z]+:|/|\#)#i', $link)) {
        $mapped = hugo_map_image($link, $ctx, false);
        if ($mapped !== null) $link = $mapped;
    }

    if ($ctx['opts']['figure'] === 'markdown') {
        $md = '![' . hugo_md_text($alt) . '](' . $new_src . ($title !== '' ? ' "' . str_replace('"', '\\"', $title) . '"' : '') . ')';
        if ($link !== '') $md = '[' . $md . '](' . $link . ')';
        if ($caption !== '') $md .= "\n*" . hugo_md_text($caption) . '*';
        return $md;
    }

    $img = '<img src="' . hugo_h($new_src) . '" alt="' . hugo_h($alt) . '"';
    if (!empty($a['width']))  $img .= ' width="'  . hugo_h($a['width'])  . '"';
    if (!empty($a['height'])) $img .= ' height="' . hugo_h($a['height']) . '"';
    $img .= ' loading="lazy">';
    if ($link !== '') {
        $target = !empty($a['target']) ? ' target="' . hugo_h($a['target']) . '"' : '';
        $img = '<a href="' . hugo_h($link) . '"' . $target . '>' . $img . '</a>';
    }

    $cap = '';
    if ($title !== '' && $caption !== '') {
        $cap = '<figcaption><strong>' . hugo_h($title) . '</strong> — ' . hugo_h($caption) . '</figcaption>';
    } elseif ($title !== '' || $caption !== '') {
        $cap = '<figcaption>' . hugo_h($title !== '' ? $title : $caption) . '</figcaption>';
    }

    $class = !empty($a['class']) ? ' class="' . hugo_h($a['class']) . '"' : '';
    return "\n<figure" . $class . '>' . $img . $cap . "</figure>\n";
}

/**
 * Maps a local image reference to its new Pure Blog URL and records the copy.
 * Returns null (and records an error) when a local image is missing.
 * Remote URLs and site-absolute paths are returned unchanged.
 */
function hugo_map_image(string $src, array &$ctx, bool $report_missing = true): ?string
{
    $item = &$ctx['item'];
    $src  = trim($src);

    if ($src === '' || preg_match('#^([a-z][a-z0-9+.\-]*:|//|\#)#i', $src)) {
        return $src; // Remote, data: URI or anchor — leave as-is.
    }
    $clean = rawurldecode(preg_replace('/[?#].*$/', '', $src));

    if ($src[0] === '/') {
        // Site-absolute path (Hugo's static/ folder). Use a file with the same
        // name in the post's bundle if there is one; otherwise leave the path as-is.
        $abs = $item['is_bundle'] ? hugo_find_in_bundle($item['post_dir'], basename($clean)) : null;
        if ($abs === null) {
            if ($report_missing) {
                $item['warnings'][] = 'Site-absolute path not copied (check it exists in Pure Blog): ' . $src;
            }
            return $src;
        }
    } else {
        $abs = hugo_safe_join($item['post_dir'], $clean, $ctx['root']);
        if ($abs === null || !is_file($abs)) {
            if ($report_missing) {
                $item['errors'][] = 'Missing file: ' . $src;
            }
            return null;
        }
    }

    // Reuse the same destination if the image is referenced more than once.
    foreach ($item['images'] as $img) {
        if ($img['source'] === $abs) {
            return $img['web'];
        }
    }

    $filename = preg_replace('/[^A-Za-z0-9._\-]/', '-', basename($abs));
    $taken    = array_column($item['images'], 'filename');
    if (in_array($filename, $taken, true)) {
        $info = pathinfo($filename);
        $n = 2;
        do {
            $candidate = $info['filename'] . '-' . $n . (isset($info['extension']) ? '.' . $info['extension'] : '');
            $n++;
        } while (in_array($candidate, $taken, true));
        $filename = $candidate;
    }

    $web = HUGO_IMAGE_WEB_BASE . $item['slug'] . '/' . $filename;
    $item['images'][] = ['source' => $abs, 'filename' => $filename, 'web' => $web];
    return $web;
}

/** Finds a file by name anywhere in a page bundle (exact match first, then case-insensitive). */
function hugo_find_in_bundle(string $dir, string $name): ?string
{
    if ($name === '' || !is_dir($dir)) return null;
    $loose = null;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        if ($f->getFilename() === $name) {
            return realpath($f->getPathname()) ?: null;
        }
        if ($loose === null && strcasecmp($f->getFilename(), $name) === 0) {
            $loose = realpath($f->getPathname()) ?: null;
        }
    }
    return $loose;
}

/** Joins a relative path to a base dir without allowing it to escape $root. */
function hugo_safe_join(string $base, string $relative, string $root): ?string
{
    $parts = [];
    foreach (explode('/', str_replace('\\', '/', $base . '/' . $relative)) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') { array_pop($parts); continue; }
        $parts[] = $seg;
    }
    $path      = '/' . implode('/', $parts);
    $real      = realpath($path);
    $real_root = realpath($root);
    if ($real === false || $real_root === false) return $real === false ? null : $real;
    return str_starts_with($real, rtrim($real_root, '/') . '/') ? $real : null;
}

function hugo_unreferenced_images(array $it): int
{
    $used = array_column($it['images'], 'source');
    $count = 0;
    $it_dir = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($it['post_dir'], FilesystemIterator::SKIP_DOTS));
    foreach ($it_dir as $f) {
        if ($f->isFile() && in_array(strtolower($f->getExtension()), HUGO_IMAGE_EXTENSIONS, true)) {
            $real = realpath($f->getPathname());
            if ($real !== false && !in_array($real, $used, true)) $count++;
        }
    }
    return $count;
}

function hugo_resolve_ref(string $target, array &$ctx): ?string
{
    $item   = &$ctx['item'];
    $orig   = $target;
    $anchor = '';
    if (($p = strpos($target, '#')) !== false) {
        $anchor = substr($target, $p);
        $target = substr($target, 0, $p);
    }
    if ($target === '') {
        return $anchor !== '' ? $anchor : null; // Same-page anchor.
    }

    $t = str_replace('\\', '/', trim($target));
    $t = preg_replace('#^(\./|\.\./)+#', '', $t);
    $t = preg_replace('#/(_?index)\.md$#i', '', $t);
    $t = preg_replace('#\.md$#i', '', $t);
    $t = preg_replace('#/{2,}#', '/', $t);
    $t = trim($t, '/');
    $t = preg_replace('#^content/#', '', $t);

    // Match regardless of extra leading folders on either side
    // (e.g. "/blog//2025/my-post/index.md" matches "2025/my-post").
    $matches = [];
    foreach ($ctx['ref_index'] as $r) {
        if ($r['key'] === $t
            || str_ends_with('/' . $r['key'], '/' . $t)
            || ($r['key'] !== '' && str_ends_with('/' . $t, '/' . $r['key']))) {
            $matches[] = $r['idx'];
        }
    }

    if (count($matches) !== 1) {
        $item['errors'][] = (count($matches) === 0 ? 'Could not resolve ' : 'Ambiguous ') . 'ref/relref target: ' . $orig;
        return null;
    }

    $linked = $ctx['items'][$matches[0]];
    if (in_array($linked['action'], ['skip_draft', 'skip_duplicate'], true)) {
        $item['warnings'][] = 'Links to a post that is not being imported: ' . $orig;
    }
    return hugo_post_url($linked['slug']) . $anchor;
}

function hugo_md_text(string $s): string
{
    return str_replace(["\n", '[', ']'], [' ', '\\[', '\\]'], $s);
}

function hugo_h(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}


// ═════════════════════════════════════════════════════════════════════════════
// Import
// ═════════════════════════════════════════════════════════════════════════════

function hugo_do_import(array $plan): array
{
    $items    = $plan['items'];
    $written  = 0;

    foreach ($items as &$it) {
        if (!in_array($it['action'], ['import', 'import_review'], true)) {
            continue;
        }
        @set_time_limit(60);

        $path = PUREBLOG_POSTS_PATH . '/' . $it['destination'];
        if (file_exists($path)) {
            $it['action'] = 'skip_exists';
            continue;
        }

        // Copy referenced images (never overwrite existing files).
        $img_dir = rtrim(PUREBLOG_CONTENT_IMAGES_PATH, '/') . '/' . $it['slug'];
        foreach ($it['images'] as $img) {
            $dest = $img_dir . '/' . $img['filename'];
            if (file_exists($dest)) { $it['images_copied']++; continue; }
            if (!is_dir($img_dir) && !@mkdir($img_dir, 0755, true)) {
                $it['errors'][] = 'Could not create image folder: ' . $img_dir;
                break;
            }
            $tmp = $dest . '.tmp-' . bin2hex(random_bytes(4));
            if (@copy($img['source'], $tmp) && @rename($tmp, $dest)) {
                $it['images_copied']++;
            } else {
                @unlink($tmp);
                $it['errors'][] = 'Could not copy image: ' . $img['filename'];
                $it['status'] = 'draft';
                $it['action'] = 'import_review';
            }
        }

        $config = load_config();
        $front = [
            'title'       => $it['title'],
            'slug'        => $it['slug'],
            'date'        => $it['date'] ?? current_site_datetime_for_storage($config),
            'status'      => $it['status'],
            'tags'        => $it['tags'],
            'description' => $it['description'],
        ];
        $body = implode("\n", _build_front_matter_lines($front)) . "\n\n" . ltrim($it['content']) . "\n";

        if (!is_dir(PUREBLOG_POSTS_PATH)) {
            mkdir(PUREBLOG_POSTS_PATH, 0755, true);
        }
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $body) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            $it['errors'][] = 'Unable to write post file.';
            $it['action'] = 'failed';
            continue;
        }
        $it['action'] = $it['action'] === 'import_review' ? 'imported_review' : 'imported';
        $written++;
    }
    unset($it);

    if ($written > 0) {
        build_search_index();
        build_tag_index();
        cache_clear();
    }

    return ['items' => $items, 'opts' => $plan['opts'], 'written' => $written];
}


// ═════════════════════════════════════════════════════════════════════════════
// Reporting
// ═════════════════════════════════════════════════════════════════════════════

function hugo_action_label(string $action): string
{
    return [
        'import'          => 'Will import',
        'import_review'   => 'Will import as draft (needs review)',
        'imported'        => 'Imported',
        'imported_review' => 'Imported as draft (needs review)',
        'skip_draft'      => 'Skipped — draft excluded',
        'skip_exists'     => 'Skipped — already in Pure Blog',
        'skip_duplicate'  => 'Skipped — duplicate slug',
        'skip_error'      => 'Skipped — errors',
        'failed'          => 'Failed',
    ][$action] ?? $action;
}

function hugo_counts(array $items): array
{
    $c = ['total' => count($items), 'published' => 0, 'draft' => 0, 'review' => 0, 'exists' => 0,
          'draft_excluded' => 0, 'error_skipped' => 0, 'duplicate' => 0, 'failed' => 0,
          'missing_images' => 0, 'unsupported' => 0, 'images' => 0];
    foreach ($items as $it) {
        $a = $it['action'];
        if (in_array($a, ['import', 'imported'], true)) {
            $it['status'] === 'draft' ? $c['draft']++ : $c['published']++;
        }
        if (in_array($a, ['import_review', 'imported_review'], true)) $c['review']++;
        if ($a === 'skip_exists')    $c['exists']++;
        if ($a === 'skip_draft')     $c['draft_excluded']++;
        if ($a === 'skip_error')     $c['error_skipped']++;
        if ($a === 'skip_duplicate') $c['duplicate']++;
        if ($a === 'failed')         $c['failed']++;
        foreach ($it['errors'] as $e) {
            if (str_starts_with($e, 'Missing file'))         $c['missing_images']++;
            if (str_starts_with($e, 'Unsupported shortcode')) $c['unsupported']++;
        }
        if (in_array($a, ['import', 'import_review'], true)) $c['images'] += count($it['images']);
        if (in_array($a, ['imported', 'imported_review'], true)) $c['images'] += $it['images_copied'];
    }
    return $c;
}

function hugo_csv_data_uri(array $items): string
{
    $fh = fopen('php://temp', 'w+');
    fputcsv($fh, ['Title', 'Hugo source', 'Pure Blog file', 'Slug', 'Date', 'Result', 'Post status', 'Images', 'Warnings', 'Errors']);
    foreach ($items as $it) {
        $images = in_array($it['action'], ['imported', 'imported_review'], true) ? $it['images_copied'] : count($it['images']);
        fputcsv($fh, [
            $it['title'],
            $it['rel'],
            $it['destination'],
            $it['slug'],
            $it['date'] ?? '',
            hugo_action_label($it['action']),
            $it['status'] !== '' ? $it['status'] : ($it['is_draft'] ? 'draft' : 'published'),
            $images,
            implode(' | ', $it['warnings']),
            implode(' | ', $it['errors']),
        ]);
    }
    rewind($fh);
    $csv = "\xEF\xBB\xBF" . stream_get_contents($fh);
    fclose($fh);
    return 'data:text/csv;charset=utf-8;base64,' . base64_encode($csv);
}


// ─── Output ───────────────────────────────────────────────────────────────────

require __DIR__ . '/includes/admin-head.php';
?>

<main class="admin-main">
    <div class="admin-content">

    <h1>Import from Hugo</h1>

    <?php if ($error !== ''): ?>
        <p class="notice delete"><?= e($error) ?></p>
    <?php endif; ?>


    <?php // ── Step 3: Results ───────────────────────────────────────────────
    if ($results !== null):
        $c = hugo_counts($results['items']);
        $done = $c['published'] + $c['draft'] + $c['review'];
    ?>

        <p class="notice">
            Import complete — <?= $done ?> post<?= $done !== 1 ? 's' : '' ?> imported
            (<?= $c['published'] ?> published, <?= $c['draft'] ?> draft, <?= $c['review'] ?> draft for review),
            <?= $c['images'] ?> image<?= $c['images'] !== 1 ? 's' : '' ?> copied.
        </p>

        <ul>
            <?php if ($c['exists'] > 0): ?><li><?= $c['exists'] ?> skipped because they already exist in Pure Blog</li><?php endif; ?>
            <?php if ($c['draft_excluded'] > 0): ?><li><?= $c['draft_excluded'] ?> drafts excluded</li><?php endif; ?>
            <?php if ($c['error_skipped'] > 0): ?><li><?= $c['error_skipped'] ?> skipped because of errors</li><?php endif; ?>
            <?php if ($c['duplicate'] > 0): ?><li><?= $c['duplicate'] ?> skipped because of duplicate slugs</li><?php endif; ?>
        </ul>

        <?php if ($c['failed'] > 0): ?>
            <p class="notice delete"><?= $c['failed'] ?> post<?= $c['failed'] !== 1 ? 's' : '' ?> failed to save. You can run the importer again — posts already imported will be skipped.</p>
        <?php endif; ?>

        <p><a class="button" download="hugo-import-report.csv" href="<?= hugo_csv_data_uri($results['items']) ?>">Download CSV report</a></p>

        <details>
            <summary>All posts (<?= $c['total'] ?>)</summary>
            <table>
                <thead><tr><th>Title</th><th>Result</th><th>Status</th><th>Notes</th></tr></thead>
                <tbody>
                <?php foreach ($results['items'] as $it): ?>
                    <tr>
                        <td><?= e($it['title']) ?><br><small><code><?= e($it['destination']) ?></code></small></td>
                        <td><?= e(hugo_action_label($it['action'])) ?></td>
                        <td><?= e($it['status']) ?></td>
                        <td><small><?= e(implode(' • ', array_merge($it['errors'], $it['warnings']))) ?></small></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </details>

        <p><a class="button" href="<?= base_path() ?>/admin/dashboard.php">← Back to dashboard</a></p>

        <form method="post" onsubmit="return confirm('Delete this importer file from the server?')">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="cleanup">
            <p><button type="submit" class="delete">Delete importer file and go to dashboard</button></p>
        </form>


    <?php // ── Step 2: Preview (dry run) ─────────────────────────────────────
    elseif ($preview !== null):
        $c = hugo_counts($preview['items']);
        $to_import = $c['published'] + $c['draft'] + $c['review'];
    ?>

        <p><strong>Dry run — nothing has been written yet.</strong> Found <strong><?= $c['total'] ?> Hugo post<?= $c['total'] !== 1 ? 's' : '' ?></strong>.</p>

        <table>
            <tbody>
                <tr><td>Will import as published</td><td><?= $c['published'] ?></td></tr>
                <tr><td>Will import as draft</td><td><?= $c['draft'] ?></td></tr>
                <tr><td>Will import as draft for review (errors)</td><td><?= $c['review'] ?></td></tr>
                <tr><td>Already in Pure Blog (will be skipped)</td><td><?= $c['exists'] ?></td></tr>
                <tr><td>Drafts excluded</td><td><?= $c['draft_excluded'] ?></td></tr>
                <tr><td>Skipped because of errors</td><td><?= $c['error_skipped'] ?></td></tr>
                <tr><td>Duplicate slugs (will be skipped)</td><td><?= $c['duplicate'] ?></td></tr>
                <tr><td>Images to copy</td><td><?= $c['images'] ?></td></tr>
                <tr><td>Missing images or files</td><td><?= $c['missing_images'] ?></td></tr>
                <tr><td>Unsupported shortcodes</td><td><?= $c['unsupported'] ?></td></tr>
            </tbody>
        </table>

        <details>
            <summary>Settings used</summary>
            <ul>
            <?php foreach (hugo_option_summary($preview['opts']) as $label => $value): ?>
                <li><?= e($label) ?>: <?= e($value) ?></li>
            <?php endforeach; ?>
            </ul>
        </details>

        <p><a class="button" download="hugo-dry-run-report.csv" href="<?= hugo_csv_data_uri($preview['items']) ?>">Download dry-run CSV report</a></p>

        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="go">
            <input type="hidden" name="source_type" value="<?= e($source['type']) ?>">
            <input type="hidden" name="source_ref" value="<?= e($source['ref']) ?>">
            <?= hugo_option_fields($preview['opts']) ?>
            <p>
                <?php if ($to_import > 0): ?>
                <button type="submit" onclick="this.disabled=true; this.textContent='Importing…'; this.form.submit();">
                    Import <?= $to_import ?> post<?= $to_import !== 1 ? 's' : '' ?>
                </button>
                <?php else: ?>
                <em>There is nothing new to import.</em>
                <?php endif; ?>
            </p>
        </form>

        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="discard">
            <input type="hidden" name="source_type" value="<?= e($source['type']) ?>">
            <input type="hidden" name="source_ref" value="<?= e($source['ref']) ?>">
            <p><button type="submit" class="delete">Start over</button></p>
        </form>

        <h2>Posts</h2>
        <table>
            <thead><tr><th>Title</th><th>Date</th><th>Result</th><th>Tags</th><th>Notes</th></tr></thead>
            <tbody>
            <?php foreach ($preview['items'] as $it): ?>
                <tr>
                    <td>
                        <?= e($it['title']) ?><br>
                        <small><code><?= e($it['rel']) ?></code> → <code><?= e($it['destination']) ?></code></small>
                        <?php if ($it['content'] !== ''): ?>
                        <details><summary><small>Converted Markdown</small></summary><pre style="white-space:pre-wrap"><?= e($it['content']) ?></pre></details>
                        <?php endif; ?>
                    </td>
                    <td><?= e($it['date'] ? substr($it['date'], 0, 10) : '—') ?></td>
                    <td><?= e(hugo_action_label($it['action'])) ?></td>
                    <td><small><?= e(implode(', ', $it['tags'])) ?></small></td>
                    <td><small>
                        <?php foreach ($it['errors'] as $msg): ?><span style="color:#b00">✗ <?= e($msg) ?></span><br><?php endforeach; ?>
                        <?php foreach ($it['warnings'] as $msg): ?>⚠ <?= e($msg) ?><br><?php endforeach; ?>
                        <?php if (count($it['images']) > 0): ?><?= count($it['images']) ?> image<?= count($it['images']) !== 1 ? 's' : '' ?> to copy<?php endif; ?>
                    </small></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>


    <?php // ── Step 1: Configure ─────────────────────────────────────────────
    else: ?>

        <p>Import posts from your Hugo site's content folder. Your Hugo files are never changed, existing Pure Blog posts are never overwritten, and nothing is written until you confirm after the preview.</p>

        <form method="post" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="preview">

            <fieldset>
                <legend>Source</legend>
                <label>
                    Upload a ZIP of your Hugo posts folder <small>(for example <code>content/posts/blog/</code>)</small>
                    <input type="file" name="hugo_zip" accept=".zip">
                </label>
                <label>
                    Or enter the path to the folder on this server <small>(recommended for large sites)</small>
                    <input type="text" name="hugo_dir" placeholder="/path/to/hugo/content/posts/blog">
                </label>
                <label>
                    Only import from this subfolder <small>(optional, for example <code>posts/blog</code>)</small>
                    <input type="text" name="opt_subfolder" value="<?= e($opts['subfolder']) ?>">
                </label>
            </fieldset>

            <fieldset>
                <legend>Drafts</legend>
                <label><input type="radio" name="opt_drafts" value="include" <?= $opts['drafts'] === 'include' ? 'checked' : '' ?>> Include drafts and keep their draft status</label>
                <label><input type="radio" name="opt_drafts" value="exclude" <?= $opts['drafts'] === 'exclude' ? 'checked' : '' ?>> Import published posts only</label>
            </fieldset>

            <fieldset>
                <legend>Posts with errors <small>(missing images, unsupported shortcodes, unresolved links)</small></legend>
                <label><input type="radio" name="opt_errors" value="draft" <?= $opts['on_error'] === 'draft' ? 'checked' : '' ?>> Import as draft for review</label>
                <label><input type="radio" name="opt_errors" value="skip" <?= $opts['on_error'] === 'skip' ? 'checked' : '' ?>> Skip them</label>
            </fieldset>

            <fieldset>
                <legend>Figure shortcodes</legend>
                <label><input type="radio" name="opt_figure" value="html" <?= $opts['figure'] === 'html' ? 'checked' : '' ?>> HTML <code>&lt;figure&gt;</code> with a visible caption</label>
                <label><input type="radio" name="opt_figure" value="markdown" <?= $opts['figure'] === 'markdown' ? 'checked' : '' ?>> Standard Markdown image</label>
            </fieldset>

            <fieldset>
                <legend>YouTube shortcodes</legend>
                <label><input type="radio" name="opt_youtube" value="link" <?= $opts['youtube'] === 'link' ? 'checked' : '' ?>> Hyperlink to the video</label>
                <label><input type="radio" name="opt_youtube" value="iframe" <?= $opts['youtube'] === 'iframe' ? 'checked' : '' ?>> Embedded player (iframe)</label>
            </fieldset>

            <fieldset>
                <legend>Slugs <small>(used when a post has no <code>slug</code> in its front matter)</small></legend>
                <label><input type="radio" name="opt_slug" value="title" <?= $opts['slug_from'] === 'title' ? 'checked' : '' ?>> From the post title</label>
                <label><input type="radio" name="opt_slug" value="dir" <?= $opts['slug_from'] === 'dir' ? 'checked' : '' ?>> From the post's folder name</label>
            </fieldset>

            <p><button type="submit" onclick="this.textContent='Scanning…';">Preview Import</button></p>
        </form>

        <p><small>Interrupted import? Run it again with the same source and settings — posts already in Pure Blog are skipped automatically.</small></p>

    <?php endif; ?>

    </div>
</main>

<?php require __DIR__ . '/includes/admin-footer.php'; ?>
