<?php
declare(strict_types=1);
// ============================================================
//  NexVest — Helper Functions
//  app/helpers/helpers.php
// Guard against double-loading (Composer + manual require)
// ============================================================
if (function_exists('csrf_token')) return;

// ── Security ──────────────────────────────────────────────────

function csrf_token(): string {
    if (empty($_SESSION['csrf_token']) || empty($_SESSION['csrf_token_time']) ||
        (time() - $_SESSION['csrf_token_time']) > CONFIG['security']['csrf_lifetime']) {
        $_SESSION['csrf_token']      = bin2hex(random_bytes(32));
        $_SESSION['csrf_token_time'] = time();
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string {
    return '<input type="hidden" name="_token" value="' . csrf_token() . '">';
}

function verify_csrf(string $token): bool {
    return isset($_SESSION['csrf_token']) && hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Clean untrusted input for STORAGE. Strips HTML tags and trims — but does NOT
 * HTML-encode. Encoding happens at OUTPUT time (views use htmlspecialchars), so
 * encoding here too would double-encode and turn "A & B" into "A &amp; B".
 * strip_tags removes any tags, so stored values can never carry markup.
 */
function sanitize(string $value): string {
    return trim(strip_tags($value));
}

function sanitize_email(string $email): string|false {
    return filter_var(trim($email), FILTER_SANITIZE_EMAIL) ?: false;
}

function hash_password(string $password): string {
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => CONFIG['security']['bcrypt_rounds']]);
}

function verify_password(string $password, string $hash): bool {
    return password_verify($password, $hash);
}

function validate_password(string $password): bool {
    return strlen($password) >= 8 &&
           preg_match('/[A-Z]/', $password) &&
           preg_match('/[a-z]/', $password) &&
           preg_match('/[0-9]/', $password);
}

function generate_token(int $length = 64): string {
    return bin2hex(random_bytes($length / 2));
}

function generate_otp(): string {
    return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

function generate_reference(string $prefix = 'NV'): string {
    // Higher entropy (10 hex chars) + a uniqueness guard against existing
    // transaction references so we never trip the unique key and fail a transfer.
    for ($i = 0; $i < 8; $i++) {
        $ref = strtoupper($prefix . '-' . substr(bin2hex(random_bytes(6)), 0, 10));
        try {
            // References may be suffixed (e.g. -S / -R for transfers), so match the base as a prefix.
            $exists = DB::fetch("SELECT 1 FROM transactions WHERE reference LIKE ? LIMIT 1", [$ref . '%']);
        } catch (\Throwable $e) {
            return $ref; // table not available yet — high-entropy value is safe to use
        }
        if (!$exists) return $ref;
    }
    // Astronomically unlikely fallback: add extra entropy.
    return strtoupper($prefix . '-' . substr(bin2hex(random_bytes(8)), 0, 14));
}

function generate_referral_code(string $firstName, string $lastName): string {
    $base = strtoupper(substr($firstName, 0, 1) . substr($lastName, 0, 1));
    return 'NV-' . $base . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
}

function generate_cert_ref(): string {
    return 'INV-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
}

// ── Auth ──────────────────────────────────────────────────────

function is_logged_in(): bool {
    return isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
}

function is_admin(): bool {
    return isset($_SESSION['admin_id']) && !empty($_SESSION['admin_id']);
}

function is_super_admin(): bool {
    return is_admin() && ($_SESSION['admin_role'] ?? '') === 'super_admin';
}

function current_user_id(): ?int {
    return isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
}

function current_admin_id(): ?int {
    return isset($_SESSION['admin_id']) ? (int) $_SESSION['admin_id'] : null;
}

function require_login(): void {
    if (!is_logged_in()) redirect('/login');
}

function require_admin(): void {
    if (!is_admin()) redirect('/admin/login');
}

function require_super_admin(): void {
    if (!is_super_admin()) {
        http_response_code(403);
        die('Access denied.');
    }
}

function require_kyc(): void {
    if (!is_logged_in()) redirect('/login');
    $setting = platform_setting('kyc_enabled', '1');
    if ($setting === '1' && ($_SESSION['kyc_status'] ?? '') !== 'verified') {
        redirect('/investor/kyc');
    }
}

// ── Redirect & Response ───────────────────────────────────────

function redirect(string $url, int $code = 302): never {
    header('Location: ' . $url, true, $code);
    exit;
}

function json_response(array $data, int $code = 200): never {
    http_response_code($code);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function abort(int $code, string $message = ''): never {
    http_response_code($code);
    echo $message ?: "HTTP Error $code";
    exit;
}

/**
 * Read a request input value from either $_POST or a JSON request body.
 * app.js post() sends plain objects as JSON (Content-Type: application/json),
 * which does not populate $_POST. This helper transparently handles both cases.
 */
function input(string $key, mixed $default = null): mixed {
    static $jsonBody = null;
    if (!isset($jsonBody)) {
        $raw = file_get_contents('php://input');
        $jsonBody = ($raw && str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json'))
            ? (json_decode($raw, true) ?? [])
            : [];
    }
    return $_POST[$key] ?? $jsonBody[$key] ?? $default;
}

// ── Flash Messages ────────────────────────────────────────────

function flash(string $key, string $message): void {
    $_SESSION['flash'][$key] = $message;
}

function get_flash(string $key): ?string {
    $msg = $_SESSION['flash'][$key] ?? null;
    unset($_SESSION['flash'][$key]);
    return $msg;
}

function has_flash(string $key): bool {
    return isset($_SESSION['flash'][$key]);
}

// ── Formatting ────────────────────────────────────────────────

function fmt_currency(float $amount, ?string $symbol = null): string {
    $sym = $symbol ?? platform_setting('platform_symbol', '$');
    return $sym . number_format($amount, 2);
}

function fmt_date(?string $date, string $format = 'M j, Y'): string {
    if (empty($date)) return '—';
    $ts = strtotime($date);
    return $ts ? date($format, $ts) : '—';
}

function fmt_datetime(?string $datetime, string $format = 'M j, Y g:i A'): string {
    if (empty($datetime)) return '—';
    $ts = strtotime($datetime);
    return $ts ? date($format, $ts) : '—';
}

function time_ago(?string $datetime): string {
    if (empty($datetime)) return '—';
    $diff = time() - strtotime($datetime);
    if ($diff < 60)     return 'Just now';
    if ($diff < 3600)   return floor($diff / 60) . 'm ago';
    if ($diff < 86400)  return floor($diff / 3600) . 'h ago';
    if ($diff < 604800) return floor($diff / 86400) . 'd ago';
    return fmt_date($datetime);
}

function truncate(string $str, int $length = 100, string $append = '…'): string {
    return strlen($str) > $length ? substr($str, 0, $length) . $append : $str;
}

// ── Platform Settings ─────────────────────────────────────────

function platform_setting(string $key, mixed $default = null): mixed {
    static $cache = [];
    if (!isset($cache[$key])) {
        $row = DB::fetch("SELECT setting_value FROM platform_settings WHERE setting_key = ?", [$key]);
        $cache[$key] = $row ? $row['setting_value'] : $default;
    }
    return $cache[$key] ?? $default;
}

/** Upsert a single platform setting (value is read fresh on the next request). */
function set_platform_setting(string $key, string $value, string $group = 'general'): void {
    DB::query(
        "INSERT INTO platform_settings (setting_key, setting_value, setting_group) VALUES (?,?,?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
        [$key, $value, $group]
    );
}

function platform_settings_group(string $group): array {
    $rows = DB::fetchAll("SELECT setting_key, setting_value FROM platform_settings WHERE setting_group = ?", [$group]);
    return array_column($rows, 'setting_value', 'setting_key');
}

/**
 * Pages where the live-chat bubble is actually shown. The script still LOADS on
 * every page (so visitor tracking keeps working), it is just hidden elsewhere.
 * Add more paths here if you want the bubble in more places.
 */
function live_chat_visible_paths(): array {
    return ['/investor/support'];
}

/** True when the current request is a page that should display the chat bubble. */
function live_chat_is_visible_here(): bool {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
    foreach (live_chat_visible_paths() as $p) {
        if (str_starts_with($path, $p) || str_ends_with(rtrim($path, '/'), $p)) return true;
    }
    return false;
}

/**
 * Output third-party live-chat / widget code (e.g. Smartsupp) saved in admin
 * settings. Printed raw and unescaped — it is trusted admin-entered markup.
 *
 * The script loads on every page so Smartsupp still reports who is on the site
 * and which page they are viewing. The chat bubble itself is hidden unless the
 * visitor is on a page listed in live_chat_visible_paths() — this keeps the
 * tracking benefit without a chat bubble following people around the site.
 */
function render_live_chat(): void {
    $code = platform_setting('smartsupp_code', '');
    if (!is_string($code) || trim($code) === '') return;

    echo "\n" . $code . "\n";

    // Smartsupp API: chat:hide keeps the session/tracking alive, it only hides the widget.
    $cmd = live_chat_is_visible_here() ? 'show' : 'hide';
    echo '<script>(function(){function q(){if(window.smartsupp){smartsupp("chat:' . $cmd . '");}else{setTimeout(q,300);}}q();})();</script>' . "\n";
}

// ── File Upload ───────────────────────────────────────────────

function is_absolute_path(string $path): bool {
    return str_starts_with($path, '/') || (strlen($path) > 1 && $path[1] === ':');
}

function upload_file(array $file, string $destDir, array $allowedTypes): string|false {
    if ($file['error'] !== UPLOAD_ERR_OK) return false;
    if ($file['size'] > CONFIG['upload']['max_size']) return false;

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedTypes, true)) return false;

    // Verify MIME type
    $allowedMimes = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png',
                     'webp'=>'image/webp','pdf'=>'application/pdf'];
    if (!isset($allowedMimes[$ext])) return false;
    if (function_exists('finfo_open')) {
        $finfo    = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);
        if ($allowedMimes[$ext] !== $mimeType) return false;
    } elseif (function_exists('mime_content_type')) {
        $mimeType = mime_content_type($file['tmp_name']);
        if ($allowedMimes[$ext] !== $mimeType) return false;
    }

    $fullPath = (is_absolute_path($destDir) ? $destDir : ROOT . '/' . trim($destDir, '/'));
    if (!is_dir($fullPath)) mkdir($fullPath, 0755, true);

    $filename = bin2hex(random_bytes(16)) . '.' . $ext;
    $target   = $fullPath . '/' . $filename;

    if (!move_uploaded_file($file['tmp_name'], $target)) return false;
    // Always return a web-relative path (relative to ROOT) so it can be used directly in URLs.
    $rootNorm = rtrim(str_replace('\\', '/', ROOT), '/');
    $fullNorm = str_replace('\\', '/', $fullPath);
    $relDir   = ltrim(str_replace($rootNorm, '', $fullNorm), '/');
    return $relDir . '/' . $filename;
}

// Convert a stored file path (may be absolute filesystem path or web-relative) into a URL path.
function file_url(string $path): string {
    $pathNorm = str_replace('\\', '/', $path);
    $rootNorm = rtrim(str_replace('\\', '/', ROOT), '/');
    // Strip ROOT prefix if present
    if (str_starts_with($pathNorm, $rootNorm)) {
        $pathNorm = ltrim(substr($pathNorm, strlen($rootNorm)), '/');
    }
    // Get base path from APP_URL (e.g. "/nexvest")
    $baseUrl  = CONFIG['app']['url'];
    $basePath = rtrim(parse_url($baseUrl, PHP_URL_PATH) ?? '', '/');
    return $basePath . '/' . ltrim($pathNorm, '/');
}

/**
 * Absolute (scheme + host) URL for a stored file. Emails cannot use relative
 * paths, so anything rendered into an email must go through this.
 */
function file_url_abs(string $path): string {
    $rel  = file_url($path);
    $base = (string) (CONFIG['app']['url'] ?? platform_setting('platform_website', ''));
    $p    = parse_url(rtrim($base, '/'));
    if (empty($p['host'])) return $rel;
    $origin = ($p['scheme'] ?? 'https') . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    return $origin . $rel;
}

/**
 * <link> tags for the browser tab icon. Uses the uploaded favicon, falling
 * back to the platform logo so the tab is never blank once a logo is set.
 */
function favicon_tag(): string {
    $fav = (string) (platform_setting('platform_favicon', '') ?: platform_setting('platform_logo', ''));
    if (trim($fav) === '') return '';
    $url  = htmlspecialchars(file_url($fav), ENT_QUOTES);
    $ext  = strtolower(pathinfo($fav, PATHINFO_EXTENSION));
    $type = match ($ext) {
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'ico'  => 'image/x-icon',
        'svg'  => 'image/svg+xml',
        default => 'image/jpeg',
    };
    return '<link rel="icon" type="' . $type . '" href="' . $url . '"/>' . "\n"
         . '<link rel="apple-touch-icon" href="' . $url . '"/>' . "\n";
}

// ── Investment calculation helpers ────────────────────────────

function calc_maturity_date(string $startDate, int $durationValue, string $durationUnit): string {
    $date = new DateTime($startDate);
    match ($durationUnit) {
        'days'   => $date->modify("+{$durationValue} days"),
        'weeks'  => $date->modify("+{$durationValue} weeks"),
        'months' => $date->modify("+{$durationValue} months"),
        'years'  => $date->modify("+{$durationValue} years"),
        default  => $date->modify("+{$durationValue} months"),
    };
    return $date->format('Y-m-d');
}

/**
 * ROI model: `roiPercent` is the TOTAL return earned over the FULL duration
 * (e.g. 30% for a 2-month plan means 30% total across those 2 months — NOT
 * per year). Payouts simply distribute that total across the duration
 * according to the chosen frequency.
 */

// Convert a duration to a number of days.
function duration_to_days(int $durationValue, string $durationUnit): float {
    return match ($durationUnit) {
        'years'  => $durationValue * 365,
        'months' => $durationValue * 30.4375,
        'weeks'  => $durationValue * 7,
        'days'   => $durationValue,
        default  => $durationValue * 30.4375,
    };
}

// How many payout periods fit in the duration for a given frequency.
function payout_periods(int $durationValue, string $durationUnit, string $frequency): float {
    if ($frequency === 'at_maturity') return 1.0;
    $days = duration_to_days($durationValue, $durationUnit);
    $periodDays = match ($frequency) {
        'daily'       => 1,
        'weekly'      => 7,
        'monthly'     => 30.4375,
        'quarterly'   => 91.3125,
        'semi_annual' => 182.625,
        default       => 30.4375,
    };
    return max(1.0, $days / $periodDays);
}

// The amount paid at each payout: total return spread across the periods.
function calc_period_return(float $amount, float $roiPercent, string $frequency, int $durationValue, string $durationUnit): float {
    $total   = $amount * ($roiPercent / 100);
    $periods = payout_periods($durationValue, $durationUnit, $frequency);
    return $periods > 0 ? $total / $periods : $total;
}

// Total return over the full duration = amount × roi/100 (roi is already the total).
function calc_total_return(float $amount, float $roiPercent): float {
    return $amount * ($roiPercent / 100);
}

/** Guess a region tag for a news headline (used for the coloured category chip). */
function news_detect_category(string $text): string {
    $t = ' ' . mb_strtolower($text) . ' ';
    $map = [
        'Middle East'   => ['dubai','abu dhabi','uae','saudi','qatar','riyadh','doha'],
        'Europe'        => ['london','uk','britain','paris','france','berlin','germany','madrid','spain','italy','europe','eurozone','amsterdam'],
        'Asia'          => ['singapore','tokyo','japan','hong kong','china','shanghai','beijing','india','mumbai','seoul','asia'],
        'United States' => ['u.s.','us ','usa','manhattan','new york','california','florida','texas','fed','mortgage rate','american'],
        'Africa'        => ['nigeria','lagos','south africa','kenya','egypt','africa'],
        'Australia'     => ['australia','sydney','melbourne'],
    ];
    foreach ($map as $region => $kw) {
        foreach ($kw as $k) if (str_contains($t, ' ' . $k) || str_contains($t, $k . ' ')) return $region;
    }
    return 'Global';
}

/** Deterministic 0..(n-1) bucket for a news item, so its placeholder colour is stable. */
function news_art(int $seed, int $n = 5): int {
    return $seed % $n;
}

/** CSS class for a news item's placeholder photo (stable per id). */
function news_photo_class(array $post): string {
    return 'nw-photo p' . news_art((int) ($post['id'] ?? 0));
}

/** Inside a .nw-photo: the article's real image if present, else the skyline placeholder. */
function news_photo_inner(array $post): string {
    $img = trim((string) ($post['image'] ?? ''));
    if ($img !== '') {
        return '<img src="' . htmlspecialchars($img, ENT_QUOTES) . '" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.style.display=\'none\'"/>';
    }
    return news_sky();
}

/** A small skyline SVG for placeholder photos. */
function news_sky(): string {
    return '<svg class="nw-sky" viewBox="0 0 400 150" preserveAspectRatio="none"><g fill="rgba(255,255,255,.28)"><rect x="30" y="70" width="34" height="80"/><rect x="72" y="45" width="40" height="105"/><rect x="120" y="85" width="28" height="65"/><rect x="156" y="30" width="46" height="120"/><rect x="210" y="60" width="32" height="90"/><rect x="250" y="78" width="38" height="72"/><rect x="296" y="40" width="44" height="110"/><rect x="348" y="72" width="30" height="78"/></g></svg>';
}

/** HTML for a source badge (coloured initial + name). */
function news_source(array $post): string {
    $name = trim((string) ($post['source_name'] ?? '')) ?: 'News';
    $palette = ['#1A1A1A','#0A2A66','#FF6600','#C8102E','#0A66C2','#7A5CF0','#047857','#B45309'];
    $color = $palette[abs(crc32(strtolower($name))) % count($palette)];
    $letter = strtoupper(mb_substr($name, 0, 1));
    return '<span class="nw-src"><span class="nw-fav" style="background:' . $color . '">' . htmlspecialchars($letter) . '</span>' . htmlspecialchars($name) . '</span>';
}

/** Convert RSS article HTML to clean plain text, preserving paragraph breaks. */
function news_html_to_text(string $html): string {
    $html = html_entity_decode($html, ENT_QUOTES, 'UTF-8');
    $html = preg_replace('#<li[^>]*>#i', "\n• ", $html);
    $html = preg_replace('#</(p|div|h[1-6]|li|ul|ol|blockquote)>#i', "\n\n", $html);
    $html = preg_replace('#<br\s*/?>#i', "\n", $html);
    $text = strip_tags($html);
    $text = preg_replace('/[ \t]+/', ' ', $text);
    $text = preg_replace('/[ \t]*\n[ \t]*/', "\n", $text);
    $text = preg_replace('/\n{3,}/', "\n\n", $text);
    return trim($text);
}

/** Fetch a URL body (curl, then file_get_contents fallback). */
function news_http(string $url): string {
    $ua = 'Mozilla/5.0 (compatible; NexVestNewsBot/1.0)';
    $body = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => $ua, CURLOPT_SSL_VERIFYPEER => false]);
        $body = (string) curl_exec($ch);
        curl_close($ch);
    }
    if ($body === '') {
        $ctx = stream_context_create(['http' => ['header' => "User-Agent: {$ua}\r\n", 'timeout' => 20]]);
        $body = (string) @file_get_contents($url, false, $ctx);
    }
    return $body;
}

/**
 * Pull up to $max new items from the configured RSS feed(s) into news_posts.
 * The setting may hold several feed URLs (one per line / comma-separated);
 * items across all feeds are merged and the newest new ones are inserted.
 * Reads real summaries and images when the feed provides them.
 */
function news_pull(int $max = 1): int {
    $raw = trim((string) platform_setting('news_rss_url', ''));
    if ($raw === '') return 0;
    $feeds = array_filter(array_map('trim', preg_split('/[\r\n,]+/', $raw) ?: []));

    $candidates = [];
    foreach ($feeds as $feed) {
        $body = news_http($feed);
        if ($body === '') continue;
        $prev = libxml_use_internal_errors(true);
        $xml  = simplexml_load_string($body);
        libxml_use_internal_errors($prev);
        if ($xml === false || !isset($xml->channel->item)) continue;

        $chan = trim((string) $xml->channel->title);
        $domainMap = [
            'nytimes.com' => 'The New York Times', 'theguardian.com' => 'The Guardian',
            'cnbc.com' => 'CNBC', 'bloomberg.com' => 'Bloomberg', 'reuters.com' => 'Reuters',
            'ft.com' => 'Financial Times', 'wsj.com' => 'The Wall Street Journal',
            'realtor.com' => 'Realtor.com', 'forbes.com' => 'Forbes', 'scmp.com' => 'SCMP',
        ];

        foreach ($xml->channel->item as $item) {
            $link = trim((string) $item->link);
            $guid = trim((string) ($item->guid ?? $link));
            if ($guid === '') continue;
            $hash = sha1($guid);

            $title = trim(html_entity_decode((string) $item->title, ENT_QUOTES, 'UTF-8'));

            // Prefer the item's <source>, else map the article domain, else the channel title.
            $source = trim((string) ($item->source ?? ''));
            if ($source === '') {
                $host = preg_replace('/^www\./', '', (string) parse_url($link, PHP_URL_HOST));
                foreach ($domainMap as $d => $name) { if ($host !== '' && str_contains($host, $d)) { $source = $name; break; } }
                if ($source === '') $source = preg_split('/\s[>|–-]\s/', $chan)[0] ?: $chan;
            }

            // Prefer full syndicated article (content:encoded) over the short teaser.
            $content  = $item->children('http://purl.org/rss/1.0/modules/content/');
            $rawHtml  = isset($content->encoded) ? (string) $content->encoded : '';
            $descHtml = (string) $item->description;
            $bodyHtml = mb_strlen(strip_tags($rawHtml)) > mb_strlen(strip_tags($descHtml)) ? $rawHtml : $descHtml;
            $summary  = news_html_to_text($bodyHtml);
            if (mb_strlen($summary) > 4000) $summary = mb_substr($summary, 0, 3997) . '…';

            // Image: media:content / thumbnail / enclosure, else the first <img> inside the article
            $image = '';
            $media = $item->children('http://search.yahoo.com/mrss/');
            if (isset($media->content) && $media->content[0]->attributes()['url']) $image = (string) $media->content[0]->attributes()['url'];
            elseif (isset($media->thumbnail) && $media->thumbnail[0]->attributes()['url']) $image = (string) $media->thumbnail[0]->attributes()['url'];
            elseif (isset($item->enclosure) && str_contains((string) $item->enclosure->attributes()['type'], 'image')) $image = (string) $item->enclosure->attributes()['url'];
            if ($image === '' && $rawHtml !== '' && preg_match('/<img[^>]+src=["\']([^"\']+)["\']/i', $rawHtml, $im)) $image = $im[1];

            $pub = strtotime((string) $item->pubDate) ?: time();
            $candidates[] = compact('hash', 'title', 'source', 'summary', 'image', 'link', 'pub');
        }
    }
    if (!$candidates) return 0;

    // Newest first.
    usort($candidates, fn($a, $b) => $b['pub'] <=> $a['pub']);

    $inserted = 0;
    foreach ($candidates as $c) {
        if ($inserted >= $max) break;
        if (DB::fetch("SELECT id FROM news_posts WHERE guid_hash=?", [$c['hash']])) continue;
        try {
            DB::query(
                "INSERT INTO news_posts (title, summary, source_name, source_url, category, image, guid_hash, is_manual, status, published_at, expires_at)
                 VALUES (?,?,?,?,?,?,?,0,'published',?,?)",
                [mb_substr($c['title'], 0, 400), $c['summary'] ?: null, ($c['source'] ?: null), ($c['link'] ?: null),
                 news_detect_category($c['title'] . ' ' . $c['summary']), ($c['image'] ?: null), $c['hash'],
                 date('Y-m-d H:i:s', $c['pub']), date('Y-m-d H:i:s', time() + 7 * 86400)]
            );
            $inserted++;
        } catch (\Throwable $e) { /* skip dupes */ }
    }
    return $inserted;
}

/** Full list of country names for country dropdowns (registration, wire requests, etc.). */
function country_list(): array {
    return ['Afghanistan','Albania','Algeria','Andorra','Angola','Antigua and Barbuda','Argentina','Armenia','Australia','Austria','Azerbaijan','Bahamas','Bahrain','Bangladesh','Barbados','Belarus','Belgium','Belize','Benin','Bhutan','Bolivia','Bosnia and Herzegovina','Botswana','Brazil','Brunei','Bulgaria','Burkina Faso','Burundi','Cabo Verde','Cambodia','Cameroon','Canada','Central African Republic','Chad','Chile','China','Colombia','Comoros','Congo (Congo-Brazzaville)','Costa Rica','Croatia','Cuba','Cyprus','Czech Republic','Democratic Republic of the Congo','Denmark','Djibouti','Dominica','Dominican Republic','Ecuador','Egypt','El Salvador','Equatorial Guinea','Eritrea','Estonia','Eswatini','Ethiopia','Fiji','Finland','France','Gabon','Gambia','Georgia','Germany','Ghana','Greece','Grenada','Guatemala','Guinea','Guinea-Bissau','Guyana','Haiti','Honduras','Hungary','Iceland','India','Indonesia','Iran','Iraq','Ireland','Israel','Italy','Ivory Coast','Jamaica','Japan','Jordan','Kazakhstan','Kenya','Kiribati','Kuwait','Kyrgyzstan','Laos','Latvia','Lebanon','Lesotho','Liberia','Libya','Liechtenstein','Lithuania','Luxembourg','Madagascar','Malawi','Malaysia','Maldives','Mali','Malta','Marshall Islands','Mauritania','Mauritius','Mexico','Micronesia','Moldova','Monaco','Mongolia','Montenegro','Morocco','Mozambique','Myanmar','Namibia','Nauru','Nepal','Netherlands','New Zealand','Nicaragua','Niger','Nigeria','North Korea','North Macedonia','Norway','Oman','Pakistan','Palau','Palestine','Panama','Papua New Guinea','Paraguay','Peru','Philippines','Poland','Portugal','Qatar','Romania','Russia','Rwanda','Saint Kitts and Nevis','Saint Lucia','Saint Vincent and the Grenadines','Samoa','San Marino','Sao Tome and Principe','Saudi Arabia','Senegal','Serbia','Seychelles','Sierra Leone','Singapore','Slovakia','Slovenia','Solomon Islands','Somalia','South Africa','South Korea','South Sudan','Spain','Sri Lanka','Sudan','Suriname','Sweden','Switzerland','Syria','Taiwan','Tajikistan','Tanzania','Thailand','Timor-Leste','Togo','Tonga','Trinidad and Tobago','Tunisia','Turkey','Turkmenistan','Tuvalu','Uganda','Ukraine','United Arab Emirates','United Kingdom','United States','Uruguay','Uzbekistan','Vanuatu','Vatican City','Venezuela','Vietnam','Yemen','Zambia','Zimbabwe'];
}

/**
 * Extra wire/bank accounts an admin has added (beyond the primary one),
 * stored as a JSON list in the 'wire_extra_accounts' setting. Returns a
 * clean array of accounts, skipping blank/invalid entries.
 */
function wire_extra_accounts(): array {
    $raw = platform_setting('wire_extra_accounts', '');
    if (trim($raw) === '') return [];
    $arr = json_decode($raw, true);
    if (!is_array($arr)) return [];
    $out = [];
    foreach ($arr as $a) {
        if (!is_array($a)) continue;
        // Inactive accounts are hidden from investors (default: active, for older rows).
        $active = !array_key_exists('active', $a) || $a['active'] === true || $a['active'] === 1 || $a['active'] === '1';
        if (!$active) continue;
        $acc = [
            'label'   => trim((string) ($a['label']   ?? '')),
            'symbol'  => trim((string) ($a['symbol']  ?? '')),
            'bank'    => trim((string) ($a['bank']    ?? '')),
            'holder'  => trim((string) ($a['holder']  ?? '')),
            'number'  => trim((string) ($a['number']  ?? '')),
            'type'    => trim((string) ($a['type']    ?? '')),
            'routing' => trim((string) ($a['routing'] ?? '')),
            'swift'   => trim((string) ($a['swift']   ?? '')),
            'address' => trim((string) ($a['address'] ?? '')),
            'country' => trim((string) ($a['country'] ?? '')),
            'min'     => trim((string) ($a['min']     ?? '')),
            'max'     => trim((string) ($a['max']     ?? '')),
        ];
        if ($acc['number'] !== '' || $acc['bank'] !== '') $out[] = $acc; // skip empty rows
    }
    return $out;
}

/**
 * The full ordered list of payout due-dates for a holding, anchored to its
 * start date (first payout one period after start, last on/before end_date).
 * 'at_maturity' yields a single date on end_date. Used by the payout cron to
 * build an exact, backfillable schedule.
 */
function build_payout_dates(string $startDate, string $endDate, string $frequency): array {
    if ($frequency === 'at_maturity') return [$endDate];
    $step = match ($frequency) {
        'daily'       => '+1 day',
        'weekly'      => '+1 week',
        'quarterly'   => '+3 months',
        'semi_annual' => '+6 months',
        default       => '+1 month',
    };
    $dates = [];
    $d    = new DateTime($startDate);
    $endD = new DateTime($endDate);
    $d->modify($step); // first payout one period after start
    $guard = 0;
    while ($d <= $endD && $guard++ < 5000) {
        $dates[] = $d->format('Y-m-d');
        $d->modify($step);
    }
    if (empty($dates)) $dates = [$endDate]; // sub-period plans still pay at maturity
    return $dates;
}

// ── Pagination ────────────────────────────────────────────────

function paginate(string $countSql, string $dataSql, array $params, int $page, int $perPage = 20): array {
    $row   = DB::fetch($countSql, $params);
    $total = $row ? (int) ($row['total'] ?? 0) : 0;
    $pages = $total > 0 ? (int) ceil($total / $perPage) : 1;
    $page  = max(1, min($page, $pages));
    $offset = ($page - 1) * $perPage;

    $data = DB::fetchAll($dataSql . " LIMIT ? OFFSET ?", [...$params, $perPage, $offset]);

    return compact('data', 'total', 'pages', 'page', 'perPage');
}

// ── IP Address ────────────────────────────────────────────────

function get_ip(): string {
    foreach (['HTTP_CF_CONNECTING_IP','HTTP_X_FORWARDED_FOR','REMOTE_ADDR'] as $key) {
        if (!empty($_SERVER[$key])) {
            $ip = explode(',', $_SERVER[$key])[0];
            if (filter_var(trim($ip), FILTER_VALIDATE_IP)) return trim($ip);
        }
    }
    return '0.0.0.0';
}

// ── Notifications (in-app) ────────────────────────────────────

function create_notification(int $userId, string $type, string $title, string $message, array $data = []): void {
    DB::query(
        "INSERT INTO notifications (user_id, type, title, message, data) VALUES (?,?,?,?,?)",
        [$userId, $type, $title, $message, $data ? json_encode($data) : null]
    );
}

// ── Referral commissions (multi-level) ───────────────────────
//
// Level 1 = the person who referred the investor (rate snapshotted on the referral
// row at signup, so Partner rates keep working). Levels 2+ = the people above them.
// Extra levels are OFF unless an admin raises "Referral levels" in Settings, so the
// default behaviour is the original direct-only commission. Commissions are credited
// by the platform; nothing is deducted from the investor.

/** The most levels an admin can enable. (A function, not a constant: this file exits early if already loaded.) */
function referral_max_levels(): int {
    return 5;
}

/** How many levels are paid right now (1 = direct referrals only). */
function referral_levels(): int {
    return max(1, min(referral_max_levels(), (int) platform_setting('referral_levels', '1')));
}

/** Commission rate (%) for a level; level 1 is the global/partner rate, 2+ come from settings. */
function referral_level_rate(int $level): float {
    if ($level <= 1) return (float) platform_setting('referral_commission', '5');
    return max(0.0, min(100.0, (float) platform_setting('referral_rate_l' . $level, '0')));
}

/**
 * The people above a user, nearest first: [['level' => 1, 'user_id' => 12], ['level' => 2, ...]].
 * Stops at $maxLevels, at the top of the chain, or if a loop is ever found.
 */
function referral_chain(int $userId, int $maxLevels): array {
    $chain = []; $seen = [$userId => true]; $current = $userId;
    for ($level = 1; $level <= $maxLevels; $level++) {
        $row = DB::fetch("SELECT referred_by FROM users WHERE id=?", [$current]);
        $parent = (int) ($row['referred_by'] ?? 0);
        if ($parent <= 0 || isset($seen[$parent])) break;
        $chain[] = ['level' => $level, 'user_id' => $parent];
        $seen[$parent] = true;
        $current = $parent;
    }
    return $chain;
}

/**
 * At signup: record the referrals for levels 2+ so the upline can see their network.
 * (Level 1 is inserted by the registration code itself.) Does nothing when only one
 * level is enabled.
 */
function referral_register_chain(int $newUserId): void {
    $levels = referral_levels();
    if ($levels < 2) return;
    foreach (referral_chain($newUserId, $levels) as $c) {
        if ($c['level'] < 2) continue;
        DB::query(
            "INSERT IGNORE INTO referrals (referrer_id, referred_id, level, commission_rate) VALUES (?,?,?,?)",
            [$c['user_id'], $newUserId, $c['level'], referral_level_rate($c['level'])]
        );
    }
}

/**
 * Pay referral commission for an investment of $amount by $investorId, up the chain.
 * MUST be called inside the caller's DB transaction. Returns what was paid so the caller
 * can send notifications after the commit: [['referrer_id','level','amount'], ...].
 */
function pay_referral_commissions(int $investorId, float $amount, ?int $adminId = null): array {
    $paid = [];
    if ($amount <= 0) return $paid;

    foreach (referral_chain($investorId, referral_levels()) as $c) {
        $level = $c['level']; $referrerId = $c['user_id'];

        // The referral row for this pair (created at signup; created here if it is missing,
        // e.g. when an admin raises the level count after people have already joined).
        $ref = DB::fetch("SELECT * FROM referrals WHERE referrer_id=? AND referred_id=?", [$referrerId, $investorId]);
        if (!$ref) {
            DB::query("INSERT INTO referrals (referrer_id, referred_id, level, commission_rate) VALUES (?,?,?,?)",
                      [$referrerId, $investorId, $level, referral_level_rate($level)]);
            $ref = DB::fetch("SELECT * FROM referrals WHERE referrer_id=? AND referred_id=?", [$referrerId, $investorId]);
        }

        if ($level === 1) {
            $rate = (float) ($ref['commission_rate'] ?? 0);          // snapshot (Partner rate)
            if ($rate <= 0) $rate = referral_level_rate(1);
        } else {
            $rate = referral_level_rate($level);                      // current level setting
        }
        $commission = round($amount * $rate / 100, 2);
        if ($commission <= 0) continue;

        // Lock the referrer's wallet row so concurrent payouts can't overwrite each other.
        $bal = DB::fetch("SELECT wallet_balance FROM users WHERE id=? FOR UPDATE", [$referrerId]);
        if (!$bal) continue;
        $before = (float) $bal['wallet_balance'];
        $after  = round($before + $commission, 2);
        DB::execute("UPDATE users SET wallet_balance=? WHERE id=?", [$after, $referrerId]);

        $desc = $level === 1
            ? 'Referral commission for investor #' . $investorId
            : "Level {$level} referral commission (investor #{$investorId})";
        DB::query(
            "INSERT INTO transactions (user_id,type,amount,balance_before,balance_after,status,reference,description,processed_by,processed_at)
             VALUES (?,'referral_commission',?,?,?,'completed',?,?,?,?)",
            [$referrerId, $commission, $before, $after, generate_reference('COM'), $desc, $adminId, $adminId ? date('Y-m-d H:i:s') : null]
        );
        DB::execute(
            "UPDATE referrals SET commission_amount = commission_amount + ?, commission_rate=?, status='commission_paid' WHERE id=?",
            [$commission, $rate, $ref['id']]
        );
        $paid[] = ['referrer_id' => $referrerId, 'level' => $level, 'amount' => $commission];
    }
    return $paid;
}

/** After the DB commit: in-app notification (all levels) + email (direct referrer only). */
function notify_referral_commissions(array $paid, int $investorId): void {
    if (!$paid) return;
    $investor = DB::fetch("SELECT * FROM users WHERE id=?", [$investorId]);
    foreach ($paid as $p) {
        try {
            $msg = $p['level'] === 1
                ? fmt_currency($p['amount']) . ' commission credited for your referral.'
                : fmt_currency($p['amount']) . ' level ' . $p['level'] . ' commission credited from your referral network.';
            create_notification($p['referrer_id'], 'referral', 'Referral Commission Received', $msg);
            // Only the direct referrer gets the email, which names the investor; indirect
            // levels get the in-app notice only so other members' names aren't shared.
            if ($p['level'] === 1 && $investor) {
                $referrer = DB::fetch("SELECT * FROM users WHERE id=?", [$p['referrer_id']]);
                if ($referrer) Mailer::sendReferralCommission($referrer, $investor, $p['amount']);
            }
        } catch (\Throwable $e) { error_log('Referral notify error: ' . $e->getMessage()); }
    }
}

// ── Audit log ────────────────────────────────────────────────

function audit_log(
    int     $adminId,
    string  $action,
    string  $detail,
    string  $severity   = 'medium',
    ?string $targetType = null,
    ?int    $targetId   = null,
    ?string $targetName = null,
    array  $oldValue   = [],
    array  $newValue   = []
): void {
    try {
        DB::query(
            "INSERT INTO audit_logs (admin_id, action, target_type, target_id, target_name, detail, old_value, new_value, severity, ip_address, user_agent)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)",
            [
                $adminId, $action, $targetType, $targetId, $targetName, $detail,
                $oldValue ? json_encode($oldValue) : null,
                $newValue ? json_encode($newValue) : null,
                $severity, get_ip(),
                substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
            ]
        );
    } catch (\Throwable $e) {
        error_log('audit_log failed: ' . $e->getMessage());
    }
}

// ── View renderer ─────────────────────────────────────────────

function view(string $template, array $_viewData = [], string $layout = 'main'): void {
    // Underscore-prefixed internals so a template that defines a plain
    // variable (e.g. $base) can't clobber the layout-resolution paths.
    $_viewBase = defined('ROOT') ? ROOT : dirname(__DIR__, 2);

    // Always load component helpers first so svgIcon(), badge() etc
    // are available in ALL templates and layouts
    $_componentHelpers = $_viewBase . '/views/components/helpers.php';
    if (file_exists($_componentHelpers) && !function_exists('svgIcon')) {
        require_once $_componentHelpers;
    }

    $_tplFile    = $_viewBase . '/views/' . str_replace('.', '/', $template) . '.php';
    $_layoutFile = $layout ? $_viewBase . '/views/layouts/' . $layout . '.php' : '';
    if (!file_exists($_tplFile)) abort(500, "View not found: {$template}");

    extract($_viewData, EXTR_SKIP);

    ob_start();
    require $_tplFile;
    $_rendered = ob_get_clean();

    if ($layout && file_exists($_layoutFile)) {
        $content = $_rendered; // layouts reference $content for the page body
        require $_layoutFile;
    } else {
        echo $_rendered;
    }
}
