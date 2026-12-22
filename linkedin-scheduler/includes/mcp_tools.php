<?php
// Tool definitions + handlers for the /mcp endpoint. Every handler is
// (array $args, int $userId): array and reuses this app's own existing
// functions rather than new query logic — see each tool's comment for
// which one. Throws McpToolError for a validation/not-found problem
// (turned into an isError result by includes/mcp_server.php, never a
// JSON-RPC protocol error); let any other exception propagate so the
// server logs and reports it generically.
require_once __DIR__ . '/helpers.php'; // ALL_POST_FORMATS
require_once __DIR__ . '/post_helpers.php';
require_once __DIR__ . '/social_publish.php';
// social_publish.php's publish_social_post_now() calls publish_post_now()
// for platform='linkedin' but never requires the file that defines it —
// every page that reaches that function (new_post.php, today.php, etc.)
// happens to already require linkedin_api.php directly for its own
// reasons, which masked that social_publish.php can't stand on its own.
// mcp_tools.php has no such other reason to load it, so it's required
// here explicitly — without it, the most basic case this tool set
// handles (an immediate plain-text LinkedIn post) fatals.
require_once __DIR__ . '/linkedin_api.php';
require_once __DIR__ . '/zip_import.php'; // MAX_SLIDES_PER_CAMPAIGN
// Blog Studio tools — same require order pages/blog_studio.php itself
// uses, since several of these files assume their own dependencies
// were already loaded by the caller rather than self-requiring them.
require_once __DIR__ . '/ai_generate.php';
require_once __DIR__ . '/embeddings.php';
require_once __DIR__ . '/content_memory.php';
require_once __DIR__ . '/blog_posts.php';
require_once __DIR__ . '/blog_generate.php';
require_once __DIR__ . '/sitemap.php'; // fetch_sitemap_links(), used by blog_internal_link_candidates()
require_once __DIR__ . '/wordpress_api.php';
require_once __DIR__ . '/jekyll_api.php';
require_once __DIR__ . '/grav_api.php';
require_once __DIR__ . '/collections.php';
require_once __DIR__ . '/link_tracking.php';

class McpToolError extends RuntimeException
{
}

const MCP_PLATFORMS = ['linkedin', 'facebook', 'instagram', 'pinterest', 'google_business'];

// V1 deliberately always resolves the user's Personal workspace rather
// than honoring a session-based "current workspace" (there is no PHP
// session on a bearer-token-authenticated request) — a user with
// multiple company workspaces only gets MCP tools over their personal
// one for now. Documented scope limitation, not an oversight.
function mcp_resolve_workspace_id(int $userId): ?int
{
    $stmt = db()->prepare("SELECT id FROM workspaces WHERE user_id = ? AND type = 'personal' LIMIT 1");
    $stmt->execute([$userId]);
    $id = $stmt->fetchColumn();
    return $id ? (int) $id : null;
}

function mcp_require_string(array $args, string $key): string
{
    $value = $args[$key] ?? null;
    if (!is_string($value) || trim($value) === '') {
        throw new McpToolError("\"{$key}\" is required.");
    }
    return $value;
}

function mcp_require_post_id(array $args): int
{
    $postId = (int) ($args['post_id'] ?? 0);
    if ($postId <= 0) {
        throw new McpToolError('"post_id" is required.');
    }
    return $postId;
}

// Shared by create_post and update_post so both validate/default
// scheduled_time identically. Returns null when no scheduled_date was
// passed at all (distinct from an invalid one, which throws).
function mcp_resolve_scheduled_at(array $args): ?string
{
    if (!array_key_exists('scheduled_date', $args) || !is_string($args['scheduled_date']) || $args['scheduled_date'] === '') {
        return null;
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $args['scheduled_date'])) {
        throw new McpToolError('scheduled_date must be in YYYY-MM-DD format.');
    }
    $time = '09:00';
    if (array_key_exists('scheduled_time', $args) && is_string($args['scheduled_time']) && $args['scheduled_time'] !== '') {
        if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $args['scheduled_time'])) {
            throw new McpToolError('scheduled_time must be 24-hour HH:MM, e.g. "18:30".');
        }
        $time = $args['scheduled_time'];
    }
    return $args['scheduled_date'] . ' ' . $time . ':00';
}

// First http(s) URL found in free text, if any — drives create_post's
// "a link needs a look before it goes out" confirmation requirement.
function mcp_detect_link(string $text): ?string
{
    return preg_match('#https?://\S+#i', $text, $m) ? rtrim($m[0], '.,)>]"\'') : null;
}

function mcp_ip_is_public(string $ip): bool
{
    return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
}

// Fetches an externally-supplied file URL server-side (create_post's
// image_urls/video_url) with basic SSRF guards: scheme must be
// http/https, the resolved IP must be public (rules out loopback/
// private/link-local ranges), redirects are not followed (a public URL
// could otherwise redirect to an internal one), and the response must
// actually declare one of $allowedContentTypes under $maxBytes.
function mcp_fetch_remote_file(string $url, array $allowedContentTypes, int $maxBytes, string $kind, int $timeoutSeconds = 10): string
{
    $parts = parse_url($url);
    $host = $parts['host'] ?? '';
    if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || $host === '') {
        throw new McpToolError("\"{$url}\" is not a valid http(s) {$kind} URL.");
    }
    $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
    if (!mcp_ip_is_public($ip)) {
        throw new McpToolError("\"{$url}\" resolves to a private/internal address and can't be fetched.");
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => $timeoutSeconds,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
    ]);
    $body = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);

    if ($status !== 200 || !$body) {
        throw new McpToolError("Could not download the {$kind} at \"{$url}\" (HTTP {$status}).");
    }
    if (strlen($body) > $maxBytes) {
        throw new McpToolError("The {$kind} at \"{$url}\" is too large (max " . round($maxBytes / 1024 / 1024) . "MB).");
    }
    if (!in_array($contentType, $allowedContentTypes, true)) {
        throw new McpToolError("\"{$url}\" did not return a " . implode('/', $allowedContentTypes) . " {$kind} (got \"{$contentType}\").");
    }
    return $body;
}

function mcp_fetch_remote_image(string $url): string
{
    return mcp_fetch_remote_file($url, ['image/png', 'image/jpeg', 'image/jpg'], 15 * 1024 * 1024, 'image');
}

// ISO base media file format (MP4, and its relatives MOV/M4A/...): a
// 4-byte big-endian box size followed by a 4-byte box type. The first
// box is almost always 'ftyp' (file type box); walk the first few box
// headers rather than only checking byte offset 4, since a handful of
// encoders write a small box before it. Used to verify actual file
// content rather than trusting a server's declared content-type alone
// — see mcp_fetch_remote_video() below for why that matters.
function mcp_looks_like_mp4(string $bytes): bool
{
    $offset = 0;
    for ($i = 0; $i < 3 && $offset + 8 <= strlen($bytes); $i++) {
        if (substr($bytes, $offset + 4, 4) === 'ftyp') {
            return true;
        }
        $boxSize = unpack('N', substr($bytes, $offset, 4))[1] ?? 0;
        if ($boxSize < 8) {
            break;
        }
        $offset += $boxSize;
    }
    return false;
}

// 200MB practical cap (not a LinkedIn limit) + a longer timeout than an
// image fetch, since a video this size takes real time to download.
// Accepts application/octet-stream alongside video/mp4 — GitHub's raw
// file server (and plenty of other CDNs/hosts) serve a .mp4 with that
// generic content-type rather than a real one, which this app's own
// video upload field (new_post.php) never has to deal with since it
// sniffs the file directly rather than trusting an HTTP header. Since
// octet-stream is actually ambiguous, the downloaded bytes are then
// verified to really be an MP4 container regardless of which
// content-type came back, rather than trusting either blindly.
function mcp_fetch_remote_video(string $url): string
{
    $body = mcp_fetch_remote_file($url, ['video/mp4', 'application/octet-stream'], 200 * 1024 * 1024, 'video', 60);
    if (!mcp_looks_like_mp4($body)) {
        throw new McpToolError("\"{$url}\" does not look like a valid MP4 file.");
    }
    return $body;
}

// Decodes an inline file for create_post's image_base64/video_base64 —
// for a file the caller already has the bytes for (e.g. one attached in
// chat), as opposed to the "fetch this public URL" path above. Expects
// a data: URI exactly like the ones this app's own UI already sends for
// AI-generated/pasted images (see pages/new_post.php, pages/post.php).
function mcp_decode_base64_file(string $dataUri, array $allowedMimeTypes, int $maxBytes, string $kind): string
{
    $pattern = '#^data:(' . implode('|', array_map(fn ($m) => preg_quote($m, '#'), $allowedMimeTypes)) . ');base64,(.+)$#';
    if (!preg_match($pattern, trim($dataUri), $m)) {
        // Temporary diagnostic (safe to leave: never echoes more than a
        // short prefix) — a client sent something that didn't match the
        // expected data: URI shape; show enough of it to tell why.
        $preview = substr($dataUri, 0, 60);
        throw new McpToolError("{$kind}_base64 entries must be a data URI like \"data:{$allowedMimeTypes[0]};base64,...\". Got (" . strlen($dataUri) . " chars, starts with): " . var_export($preview, true));
    }
    $bytes = base64_decode($m[2], true);
    if ($bytes === false) {
        throw new McpToolError("{$kind}_base64 entry is not valid base64.");
    }
    if (strlen($bytes) > $maxBytes) {
        throw new McpToolError("A {$kind}_base64 entry is too large (max " . round($maxBytes / 1024 / 1024) . "MB).");
    }
    return $bytes;
}

function mcp_decode_base64_image(string $dataUri): string
{
    return mcp_decode_base64_file($dataUri, ['image/png', 'image/jpeg', 'image/jpg'], 15 * 1024 * 1024, 'image');
}

// 50MB practical cap for inline base64 — a JSON-RPC payload much larger
// than this is impractical regardless of what LinkedIn itself allows;
// use video_url for a larger file.
function mcp_decode_base64_video(string $dataUri): string
{
    $bytes = mcp_decode_base64_file($dataUri, ['video/mp4'], 50 * 1024 * 1024, 'video');
    if (!mcp_looks_like_mp4($bytes)) {
        throw new McpToolError('video_base64 does not look like a valid MP4 file.');
    }
    return $bytes;
}

// Resolves which connected account a create_post call should use.
// $accountId omitted + exactly one connected account for the platform ->
// auto-selected. Zero or ambiguous (and no explicit id given) -> a clear
// McpToolError telling the caller to use list_accounts first, same
// "look up ids before acting" guidance as the rest of this tool set.
function mcp_resolve_account(string $platform, ?int $accountId, int $userId, ?int $workspaceId): array
{
    if ($platform === 'linkedin') {
        $accounts = fetch_user_accounts($userId, $workspaceId);
        $idKey = 'linkedin_account_id';
    } else {
        $accounts = fetch_user_social_accounts($userId, $platform);
        $idKey = 'social_account_id';
    }

    if ($accountId !== null) {
        $usable = $platform === 'linkedin'
            ? account_usable_in_workspace($accountId, $userId, $workspaceId)
            : social_account_usable($accountId, $userId);
        if (!$usable) {
            throw new McpToolError("account_id {$accountId} isn't a connected {$platform} account for this user.");
        }
        return [$idKey, $accountId];
    }
    if (count($accounts) === 1) {
        return [$idKey, (int) $accounts[0]['id']];
    }
    if (empty($accounts)) {
        throw new McpToolError("No connected {$platform} account — connect one first in Accounts.");
    }
    $names = implode(', ', array_map(fn ($a) => "{$a['id']} ({$a['display_name']})", $accounts));
    throw new McpToolError("Multiple {$platform} accounts connected — pass account_id. Options: {$names}. Use list_accounts to see them again.");
}

// --- today --------------------------------------------------------

function mcp_tool_today(array $args, int $userId): array
{
    $workspaceId = mcp_resolve_workspace_id($userId);
    $stmt = db()->prepare(
        "SELECT id, campaign_id, title, platform, format, status, scheduled_at
         FROM posts
         WHERE (workspace_id = ? OR (user_id = ? AND workspace_id IS NULL))
           AND status = 'scheduled' AND DATE(scheduled_at) = CURDATE()
         ORDER BY scheduled_at ASC"
    );
    $stmt->execute([$workspaceId, $userId]);
    return [
        'today'      => date('Y-m-d'),
        'due_today'  => $stmt->fetchAll(),
    ];
}

// --- list_posts -----------------------------------------------------

function mcp_tool_list_posts(array $args, int $userId): array
{
    $workspaceId = mcp_resolve_workspace_id($userId);
    $status = $args['status'] ?? null;
    $platform = $args['platform'] ?? null;

    $sql = 'SELECT id, campaign_id, title, caption, platform, format, status, scheduled_at, posted_at, error_message
            FROM posts WHERE (workspace_id = ? OR (user_id = ? AND workspace_id IS NULL))';
    $params = [$workspaceId, $userId];
    if (is_string($status) && $status !== '') {
        $sql .= ' AND status = ?';
        $params[] = $status;
    }
    if (is_string($platform) && $platform !== '') {
        $sql .= ' AND platform = ?';
        $params[] = $platform;
    }
    $sql .= ' ORDER BY updated_at DESC LIMIT 50';

    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return ['posts' => $stmt->fetchAll()];
}

// --- get_post ---------------------------------------------------------

function mcp_tool_get_post(array $args, int $userId): array
{
    $post = fetch_post(mcp_require_post_id($args), $userId);
    if (!$post) {
        throw new McpToolError('Post not found. Use list_posts to look up a valid post_id.');
    }
    return $post;
}

// --- create_post --------------------------------------------------

function mcp_tool_create_post(array $args, int $userId): array
{
    $caption = mcp_require_string($args, 'caption');
    $title = trim((string) ($args['title'] ?? ''));
    $platform = (string) ($args['platform'] ?? 'linkedin');
    if (!in_array($platform, MCP_PLATFORMS, true)) {
        throw new McpToolError('platform must be one of: ' . implode(', ', MCP_PLATFORMS) . '.');
    }
    // Two ways to supply an image: image_urls (fetch a public URL
    // server-side) or image_base64 (the caller already has the bytes —
    // e.g. a file attached in chat — as a data: URI). Combined in the
    // order given: every image_urls entry, then every image_base64
    // entry, so slide order is predictable regardless of which path a
    // given image came through.
    $imageUrls = array_values(array_filter((array) ($args['image_urls'] ?? []), 'is_string'));
    $imageBase64 = array_values(array_filter((array) ($args['image_base64'] ?? []), 'is_string'));
    $imageCount = count($imageUrls) + count($imageBase64);

    // Video — singular (one video per post, no multi-video concept),
    // LinkedIn-only. video_url/video_base64 mirror image_urls/
    // image_base64's two supply paths.
    $videoUrl = is_string($args['video_url'] ?? null) ? trim($args['video_url']) : '';
    $videoBase64 = is_string($args['video_base64'] ?? null) ? trim($args['video_base64']) : '';
    $hasVideo = $videoUrl !== '' || $videoBase64 !== '';
    if ($videoUrl !== '' && $videoBase64 !== '') {
        throw new McpToolError('Pass only one of video_url or video_base64, not both.');
    }
    if ($hasVideo && $imageCount > 0) {
        throw new McpToolError('A post can have images or a video, not both.');
    }
    if ($hasVideo && $platform !== 'linkedin') {
        throw new McpToolError('Video posts are only supported on LinkedIn for now.');
    }

    if ($imageCount > MAX_SLIDES_PER_CAMPAIGN) {
        throw new McpToolError('A post can have at most ' . MAX_SLIDES_PER_CAMPAIGN . ' images.');
    }
    $format = $hasVideo ? 'Video Post' : ($imageCount === 0 ? 'Text Post' : ($imageCount === 1 ? 'Single Image' : 'Carousel'));
    if ($platform === 'instagram' && $format === 'Text Post') {
        throw new McpToolError('Instagram requires at least one image — pass image_urls or image_base64.');
    }
    if (in_array($platform, ['pinterest', 'google_business'], true) && $imageCount > 1) {
        throw new McpToolError(ucfirst(str_replace('_', ' ', $platform)) . ' only supports a single image per post — pass exactly one image_urls/image_base64 entry.');
    }
    if ($format === 'Video Post' && !in_array($format, ALL_POST_FORMATS, true)) {
        // Unreachable once ALL_POST_FORMATS includes it, but a clear
        // failure rather than a confusing one if that ever regresses.
        throw new McpToolError('Video Post support is not available on this server.');
    }

    $workspaceId = mcp_resolve_workspace_id($userId);
    [$accountIdKey, $accountId] = mcp_resolve_account($platform, isset($args['account_id']) ? (int) $args['account_id'] : null, $userId, $workspaceId);

    $campaignId = 'MCP-' . date('Ymd-His') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $linkedinAccountId = $accountIdKey === 'linkedin_account_id' ? $accountId : null;
    $socialAccountId = $accountIdKey === 'social_account_id' ? $accountId : null;

    $stmt = db()->prepare(
        'INSERT INTO posts (user_id, workspace_id, linkedin_account_id, platform, social_account_id, campaign_id, title, format, caption, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "draft")'
    );
    $stmt->execute([$userId, $workspaceId, $linkedinAccountId, $platform, $socialAccountId, $campaignId, $title, $format, $caption]);
    $postId = (int) db()->lastInsertId();

    $previewUrls = [];
    if ($imageCount > 0) {
        $destDir = UPLOAD_DIR . '/' . $userId . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $campaignId);
        if (!is_dir($destDir)) {
            mkdir($destDir, 0775, true);
        }
        $insertSlide = db()->prepare('INSERT INTO post_slides (post_id, slide_order, filename, filepath) VALUES (?, ?, ?, ?)');
        $slideIndex = 0;
        foreach ([...array_map(fn ($u) => ['type' => 'url', 'value' => $u], $imageUrls), ...array_map(fn ($b) => ['type' => 'base64', 'value' => $b], $imageBase64)] as $source) {
            try {
                $bytes = $source['type'] === 'url' ? mcp_fetch_remote_image($source['value']) : mcp_decode_base64_image($source['value']);
            } catch (McpToolError $e) {
                db()->prepare('DELETE FROM posts WHERE id = ?')->execute([$postId]);
                throw $e;
            }
            $slideIndex++;
            $filename = 'slide' . $slideIndex . '.png';
            $filepath = $destDir . '/' . $filename;
            file_put_contents($filepath, $bytes);
            $insertSlide->execute([$postId, $slideIndex, $filename, $filepath]);
            $previewUrls[] = slide_public_url($filepath);
        }
    }

    $videoPreviewUrl = null;
    if ($hasVideo) {
        try {
            $bytes = $videoUrl !== '' ? mcp_fetch_remote_video($videoUrl) : mcp_decode_base64_video($videoBase64);
        } catch (McpToolError $e) {
            db()->prepare('DELETE FROM posts WHERE id = ?')->execute([$postId]);
            throw $e;
        }
        $destDir = UPLOAD_DIR . '/' . $userId . '/' . preg_replace('/[^A-Za-z0-9_-]/', '_', $campaignId);
        if (!is_dir($destDir)) {
            mkdir($destDir, 0775, true);
        }
        $filename = 'video.mp4';
        $filepath = $destDir . '/' . $filename;
        file_put_contents($filepath, $bytes);
        db()->prepare('UPDATE posts SET video_filename = ?, video_filepath = ? WHERE id = ?')->execute([$filename, $filepath, $postId]);
        $videoPreviewUrl = slide_public_url($filepath);
    }

    $detectedLink = mcp_detect_link($caption);
    // A video ALWAYS requires confirmation, regardless of caption
    // content — unlike images/links, this isn't conditional. Per the
    // user's explicit requirement: approval/preview for video is
    // mandatory, monitored through this MCP connection itself.
    $needsConfirmation = $imageCount > 0 || $hasVideo || $detectedLink !== null;

    // scheduled_date only takes effect here for a plain text post (no
    // image/video/link) — exactly the case that would otherwise publish
    // immediately. Previously there was no way to schedule that case at
    // all: by the time it auto-posted, status was already "posted" and
    // update_post refuses to touch an already-published post. For an
    // image/video/link post, this is deliberately left alone — it still
    // needs human confirmation first (see $needsConfirmation above), so
    // the caller schedules it with a separate update_post call only
    // after that confirmation, same as today.
    $scheduledAt = mcp_resolve_scheduled_at($args);
    if ($scheduledAt !== null && !$needsConfirmation) {
        db()->prepare('UPDATE posts SET status = "scheduled", scheduled_at = ? WHERE id = ?')->execute([$scheduledAt, $postId]);
        return [
            'post_id'      => $postId,
            'status'       => 'scheduled',
            'posted'       => false,
            'scheduled_at' => $scheduledAt,
            'message'      => "Scheduled for {$scheduledAt} — not posted yet.",
        ];
    }

    if (!$needsConfirmation) {
        $result = publish_social_post_now($postId, $userId);
        return [
            'post_id'  => $postId,
            'status'   => $result['success'] ? 'posted' : 'failed',
            'posted'   => $result['success'],
            'error'    => $result['success'] ? null : $result['error'],
        ];
    }

    $message = 'Saved as a draft, not posted yet. Show the preview_urls/video_preview_url/detected_link to the user, and only call post_now with this post_id once they confirm it looks right.';
    if ($scheduledAt !== null) {
        $message .= " A scheduled_date was also given, but this post needs confirmation first — after the user confirms, call update_post with scheduled_date/scheduled_time to schedule it instead of calling post_now directly.";
    }

    return [
        'post_id'               => $postId,
        'status'                => 'draft',
        'posted'                => false,
        'preview_urls'          => $previewUrls,
        'video_preview_url'     => $videoPreviewUrl,
        'detected_link'         => $detectedLink,
        'confirmation_required' => true,
        'message'               => $message,
    ];
}

// --- update_post --------------------------------------------------

function mcp_tool_update_post(array $args, int $userId): array
{
    $postId = mcp_require_post_id($args);
    $post = fetch_post($postId, $userId);
    if (!$post) {
        throw new McpToolError('Post not found. Use list_posts to look up a valid post_id.');
    }
    if ($post['status'] === 'posted') {
        throw new McpToolError('This post has already been published and can no longer be edited.');
    }

    $caption = array_key_exists('caption', $args) ? (string) $args['caption'] : $post['caption'];
    $title = array_key_exists('title', $args) ? (string) $args['title'] : $post['title'];
    $status = $post['status'];
    $scheduledAt = $post['scheduled_at'];

    $resolvedScheduledAt = mcp_resolve_scheduled_at($args);
    if ($resolvedScheduledAt !== null) {
        $scheduledAt = $resolvedScheduledAt;
        $status = 'scheduled';
    }
    if (array_key_exists('status', $args) && $args['status'] === 'draft') {
        $status = 'draft';
        $scheduledAt = null;
    }

    db()->prepare('UPDATE posts SET caption = ?, title = ?, status = ?, scheduled_at = ? WHERE id = ?')
        ->execute([$caption, $title, $status, $scheduledAt, $postId]);

    return fetch_post($postId, $userId);
}

// --- delete_post --------------------------------------------------

function mcp_tool_delete_post(array $args, int $userId): array
{
    $postId = mcp_require_post_id($args);
    $post = fetch_post($postId, $userId);
    if (!$post) {
        throw new McpToolError('Post not found. Use list_posts to look up a valid post_id.');
    }
    if ($post['status'] === 'posted') {
        throw new McpToolError('This post has already been published and can no longer be deleted.');
    }
    db()->prepare('DELETE FROM posts WHERE id = ?')->execute([$postId]);
    return ['post_id' => $postId, 'deleted' => true];
}

// --- post_now -----------------------------------------------------

function mcp_tool_post_now(array $args, int $userId): array
{
    $postId = mcp_require_post_id($args);
    $post = fetch_post($postId, $userId);
    if (!$post) {
        throw new McpToolError('Post not found. Use list_posts to look up a valid post_id.');
    }
    if ($post['status'] === 'posted') {
        throw new McpToolError('This post has already been published.');
    }
    $result = publish_social_post_now($postId, $userId);
    return [
        'post_id' => $postId,
        'posted'  => $result['success'],
        'error'   => $result['success'] ? null : $result['error'],
    ];
}

// --- list_accounts --------------------------------------------------

function mcp_tool_list_accounts(array $args, int $userId): array
{
    $workspaceId = mcp_resolve_workspace_id($userId);
    $accounts = [];
    foreach (fetch_user_accounts($userId, $workspaceId) as $a) {
        $accounts[] = ['platform' => 'linkedin', 'account_id' => (int) $a['id'], 'display_name' => $a['display_name']];
    }
    foreach (['facebook', 'instagram', 'pinterest', 'google_business'] as $platform) {
        foreach (fetch_user_social_accounts($userId, $platform) as $a) {
            $accounts[] = ['platform' => $platform, 'account_id' => (int) $a['id'], 'display_name' => $a['display_name']];
        }
    }
    return ['accounts' => $accounts];
}

// --- list_content_pillars -------------------------------------------

function mcp_tool_list_content_pillars(array $args, int $userId): array
{
    $workspaceId = mcp_resolve_workspace_id($userId);
    return ['content_pillars' => fetch_content_pillars($userId, $workspaceId)];
}

// --- upload_media -----------------------------------------------------

// Shared by mcp_tool_upload_media() (base64 over a JSON-RPC tool call)
// and pages/mcp_upload.php (a plain multipart web form, for a file too
// large to practically embed as base64 — a chat client's own attachment
// handling can cap out well below this app's 50MB base64 limit even for
// a file under that limit, since base64 inflates size ~33% on top of
// whatever the client already read into memory). Not tied to any
// post_id/campaign, so the file is saved under its own per-user folder
// rather than UPLOAD_DIR/{user}/{campaign}.
function mcp_store_uploaded_media(int $userId, string $kind, string $bytes, string $ext): array
{
    $destDir = UPLOAD_DIR . '/' . $userId . '/mcp-uploads';
    if (!is_dir($destDir)) {
        mkdir($destDir, 0775, true);
    }
    $filename = strtoupper(bin2hex(random_bytes(8))) . '.' . $ext;
    $filepath = $destDir . '/' . $filename;
    file_put_contents($filepath, $bytes);

    return [
        'media_url'  => slide_public_url($filepath),
        'kind'       => $kind,
        'size_bytes' => strlen($bytes),
    ];
}

// Decouples "give us the file" from "create a post" — a caller that
// already has the bytes (e.g. an AI-generated video) can upload once
// here and reuse the returned media_url across several create_post
// calls (different captions, retries, scheduling the same asset twice)
// instead of resending the same base64 payload every time. Reuses the
// exact same decode/size-cap helpers create_post's image_base64/
// video_base64 already use — this isn't a new way to get bytes in, just
// a way to not have to repeat it. For a file too large to send through
// a chat client at all, see pages/mcp_upload.php instead.
function mcp_tool_upload_media(array $args, int $userId): array
{
    $kind = (string) ($args['kind'] ?? '');
    if (!in_array($kind, ['image', 'video'], true)) {
        throw new McpToolError('"kind" must be "image" or "video".');
    }
    $dataUri = mcp_require_string($args, 'data_base64');
    $bytes = $kind === 'image' ? mcp_decode_base64_image($dataUri) : mcp_decode_base64_video($dataUri);

    $ext = $kind === 'image' ? 'png' : 'mp4';
    if (preg_match('#^data:[a-z]+/([a-z0-9.+-]+);base64,#i', trim($dataUri), $m)) {
        $ext = strtolower($m[1]) === 'jpeg' ? 'jpg' : strtolower($m[1]);
    }

    $stored = mcp_store_uploaded_media($userId, $kind, $bytes, $ext);

    return $stored + [
        'message' => 'Pass this media_url as an image_urls entry (image) or as video_url (video) on create_post. It stays available to reuse across multiple create_post calls without resending the file.',
    ];
}

// --- Blog Studio ----------------------------------------------------

function mcp_require_blog_post(int $postId, int $userId): array
{
    $post = fetch_blog_post($userId, $postId);
    if (!$post) {
        throw new McpToolError('Blog post not found. Use list_blog_posts to look up a valid blog_post_id.');
    }
    return $post;
}

function mcp_tool_list_blog_posts(array $args, int $userId): array
{
    $workspaceId = mcp_resolve_workspace_id($userId);
    $status = is_string($args['status'] ?? null) ? $args['status'] : null;
    if ($status !== null && !in_array($status, ['draft', 'scheduled', 'published', 'unpublished', 'failed'], true)) {
        throw new McpToolError('status must be one of: draft, scheduled, published, unpublished, failed.');
    }
    return ['blog_posts' => $workspaceId ? fetch_blog_posts($userId, $workspaceId, $status) : []];
}

function mcp_tool_get_blog_post(array $args, int $userId): array
{
    return mcp_require_blog_post(mcp_require_blog_post_id($args), $userId);
}

function mcp_require_blog_post_id(array $args): int
{
    $id = (int) ($args['blog_post_id'] ?? 0);
    if ($id <= 0) {
        throw new McpToolError('"blog_post_id" is required.');
    }
    return $id;
}

// Always a draft — mirrors create_post's own image/video/link rule:
// anything headed for a public blog needs a human look before it goes
// out. Reuses the exact pillar-default-resolution shape
// news_generate_blog_draft() uses (includes/news_fetch.php), just
// without a news item behind it. publish_blog_post/schedule_blog_post
// are separate, deliberate follow-up calls — never chained
// automatically from here.
function mcp_tool_generate_blog_post(array $args, int $userId): array
{
    $topicTitle = mcp_require_string($args, 'topic');
    $workspaceId = mcp_resolve_workspace_id($userId);
    if (!$workspaceId) {
        throw new McpToolError('No workspace found for this account.');
    }
    $aiConfig = resolve_ai_config($userId);
    if (!ai_configured($aiConfig)) {
        throw new McpToolError('Add an AI provider key in Settings before generating a blog post.');
    }

    $pillarId = isset($args['content_pillar_id']) ? (int) $args['content_pillar_id'] : null;
    $pillar = $pillarId ? fetch_content_pillar($userId, $pillarId) : null;
    if ($pillarId && !$pillar) {
        throw new McpToolError('content_pillar_id not found. Use list_content_pillars to look up a valid id.');
    }
    $collectionId = isset($args['collection_id']) ? (int) $args['collection_id'] : null;
    if ($collectionId && !fetch_content_collection($userId, $collectionId)) {
        throw new McpToolError('collection_id not found. Use list_collections to look up a valid id.');
    }

    $contentType = (string) ($args['content_type'] ?? '') ?: (($pillar['blog_content_type'] ?? '') ?: BLOG_CONTENT_TYPE_DEFAULT);
    if (!array_key_exists($contentType, BLOG_CONTENT_TYPES)) {
        $contentType = BLOG_CONTENT_TYPE_DEFAULT;
    }
    $length = (string) ($args['length'] ?? '') ?: (($pillar['blog_length'] ?? '') ?: BLOG_LENGTH_DEFAULT);
    if (!array_key_exists($length, BLOG_LENGTH_PRESETS)) {
        $length = BLOG_LENGTH_DEFAULT;
    }
    $freshContext = array_key_exists('fresh_context', $args) ? !empty($args['fresh_context']) : !empty($pillar['blog_fresh_context'] ?? false);

    $workspace = fetch_workspace($userId, $workspaceId);
    $genWorkspace = $freshContext ? null : $workspace;
    $relatedMemory = $freshContext ? [] : content_memory_related_for_topic($workspaceId, $topicTitle, $aiConfig, 'blog');
    $existingPosts = blog_internal_link_candidates($userId, $workspaceId);

    $creative = generate_blog_post_via_ai(['title' => $topicTitle, 'length' => $length], $aiConfig, $genWorkspace, $relatedMemory, null, $existingPosts, BLOG_MODE_ORIGINAL, false, [], $contentType);
    $gravCategory = ($pillar['grav_category'] ?? '') ?: null;
    $blogPostId = create_blog_post($userId, $workspaceId, $creative, null, $pillarId, $contentType, $collectionId, $gravCategory);
    if (!$freshContext) {
        save_blog_content_memory($workspaceId, $blogPostId, $creative['title'] . ' ' . $creative['meta_description'], $creative['title'], $aiConfig);
    }

    return [
        'blog_post_id'      => $blogPostId,
        'status'            => 'draft',
        'title'             => $creative['title'],
        'slug'              => $creative['slug'],
        'meta_description'  => $creative['meta_description'],
        'word_count'        => str_word_count(strip_tags($creative['content_html'])),
        'message'           => 'Saved as a draft, not published. Show the user the title/content before calling publish_blog_post or schedule_blog_post — never publish a generated post without that confirmation.',
    ];
}

function mcp_tool_update_blog_post(array $args, int $userId): array
{
    $postId = mcp_require_blog_post_id($args);
    mcp_require_blog_post($postId, $userId);
    $fields = [];
    foreach (['title', 'slug', 'meta_description', 'keywords', 'content_html', 'grav_category', 'grav_service', 'grav_industry'] as $key) {
        if (array_key_exists($key, $args) && is_string($args[$key])) {
            $fields[$key] = $key === 'slug' ? blog_slugify($args[$key]) : $args[$key];
        }
    }
    if (array_key_exists('content_pillar_id', $args)) {
        $pillarId = (int) $args['content_pillar_id'] ?: null;
        $fields['content_pillar_id'] = ($pillarId !== null && fetch_content_pillar($userId, $pillarId)) ? $pillarId : null;
    }
    if (array_key_exists('collection_id', $args)) {
        $collectionId = (int) $args['collection_id'] ?: null;
        $fields['collection_id'] = ($collectionId !== null && fetch_content_collection($userId, $collectionId)) ? $collectionId : null;
    }
    if ($fields) {
        update_blog_post($userId, $postId, $fields);
    }
    return mcp_require_blog_post($postId, $userId);
}

// Publishes live, right now — no confirmation gate inside this
// function itself (same as post_now for LinkedIn). The caller is
// responsible for only calling this after the user has reviewed the
// post; see mcp_instructions().
function mcp_tool_publish_blog_post(array $args, int $userId): array
{
    $postId = mcp_require_blog_post_id($args);
    $post = mcp_require_blog_post($postId, $userId);
    if ($post['status'] === 'published') {
        throw new McpToolError('This post has already been published.');
    }
    $workspaceId = mcp_resolve_workspace_id($userId);
    $workspace = fetch_workspace($userId, $workspaceId);
    $target = blog_resolve_publish_target($workspace, $post);
    // A soft result, not a thrown McpToolError — same convention
    // post_now uses for a failed LinkedIn publish: a failure to
    // actually publish is a normal, expected outcome the caller should
    // relay honestly to the user, not a tool-usage mistake.
    if ($target === null) {
        $error = 'No WordPress, Jekyll, or Grav connection configured for this workspace — connect one in Settings first.';
        mark_blog_post_failed($postId, $error);
        return ['blog_post_id' => $postId, 'published' => false, 'target' => null, 'url' => null, 'error' => $error];
    }
    if ($target === 'grav') {
        $pillar = $post['content_pillar_id'] ? fetch_content_pillar($userId, (int) $post['content_pillar_id']) : null;
        $result = grav_publish_post($workspace, $post, $pillar);
    } else {
        $publishers = ['wordpress' => 'wordpress_publish_post', 'jekyll' => 'jekyll_publish_post'];
        $result = $publishers[$target]($workspace, $post);
    }
    if ($result['success']) {
        mark_blog_post_published($postId, $result['external_post_id'], $result['external_url'] ?? null, $target);
        return ['blog_post_id' => $postId, 'published' => true, 'target' => $target, 'url' => $result['external_url'] ?? null, 'error' => null];
    }
    mark_blog_post_failed($postId, $result['error']);
    return ['blog_post_id' => $postId, 'published' => false, 'target' => $target, 'url' => null, 'error' => $result['error']];
}

// Schedules rather than publishing immediately — cron/auto_publish_blog.php
// (already running independently of this app's request cycle) picks it
// up once due, same two-step pattern as update_post's scheduled_date
// for a LinkedIn image/video/link post.
function mcp_tool_schedule_blog_post(array $args, int $userId): array
{
    $postId = mcp_require_blog_post_id($args);
    mcp_require_blog_post($postId, $userId);
    $scheduledAt = mcp_resolve_scheduled_at($args);
    if ($scheduledAt === null) {
        throw new McpToolError('"scheduled_date" is required.');
    }
    set_blog_post_schedule($userId, $postId, $scheduledAt);
    return mcp_require_blog_post($postId, $userId);
}

function mcp_tool_delete_blog_post(array $args, int $userId): array
{
    $postId = mcp_require_blog_post_id($args);
    $post = mcp_require_blog_post($postId, $userId);
    if ($post['status'] === 'published') {
        throw new McpToolError('This post has already been published and can no longer be deleted here.');
    }
    delete_blog_post($userId, $postId);
    return ['blog_post_id' => $postId, 'deleted' => true];
}

// --- Content Pillars (create) ----------------------------------------

// Upsert-by-name, same convention pages/knowledge.php's own pillar form
// uses (ON DUPLICATE KEY UPDATE) — calling this again with a name that
// already exists updates it rather than erroring or duplicating.
function mcp_tool_create_content_pillar(array $args, int $userId): array
{
    $name = mcp_require_string($args, 'name');
    $workspaceId = mcp_resolve_workspace_id($userId);
    $blogContentType = (string) ($args['blog_content_type'] ?? '');
    $blogContentType = array_key_exists($blogContentType, BLOG_CONTENT_TYPES) ? $blogContentType : null;
    $blogLength = (string) ($args['blog_length'] ?? '');
    $blogLength = array_key_exists($blogLength, BLOG_LENGTH_PRESETS) ? $blogLength : null;
    // category is a NOT NULL enum('company','personal') with no
    // meaningful empty value — defaults to 'company', same default the
    // column itself declares.
    $category = (string) ($args['category'] ?? '');
    $category = in_array($category, ['company', 'personal'], true) ? $category : 'company';

    $stmt = db()->prepare(
        'INSERT INTO content_pillars (user_id, workspace_id, name, description, category, blog_content_type, blog_length, blog_fresh_context)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE description = VALUES(description), category = VALUES(category), blog_content_type = VALUES(blog_content_type), blog_length = VALUES(blog_length), blog_fresh_context = VALUES(blog_fresh_context), workspace_id = VALUES(workspace_id)'
    );
    $stmt->execute([
        $userId, $workspaceId, mb_substr($name, 0, 255),
        is_string($args['description'] ?? null) ? $args['description'] : null,
        $category,
        $blogContentType, $blogLength,
        !empty($args['blog_fresh_context']) ? 1 : 0,
    ]);
    $id = (int) db()->lastInsertId();
    // lastInsertId() is 0 on the UPDATE branch of an upsert — look the
    // row up by name instead when that happens.
    if ($id === 0) {
        $lookup = db()->prepare('SELECT id FROM content_pillars WHERE name = ? AND (workspace_id = ? OR (user_id = ? AND workspace_id IS NULL))');
        $lookup->execute([$name, $workspaceId, $userId]);
        $id = (int) $lookup->fetchColumn();
    }
    return fetch_content_pillar($userId, $id) ?? ['name' => $name, 'saved' => true];
}

// --- Collections ------------------------------------------------------

function mcp_tool_list_collections(array $args, int $userId): array
{
    $workspaceId = mcp_resolve_workspace_id($userId);
    return ['collections' => fetch_content_collections($userId, $workspaceId)];
}

function mcp_tool_create_collection(array $args, int $userId): array
{
    $name = mcp_require_string($args, 'name');
    $workspaceId = mcp_resolve_workspace_id($userId);
    add_content_collection($userId, $workspaceId, $name, is_string($args['description'] ?? null) ? $args['description'] : '');
    $stmt = db()->prepare('SELECT * FROM content_collections WHERE name = ? AND (workspace_id = ? OR (user_id = ? AND workspace_id IS NULL))');
    $stmt->execute([trim($name), $workspaceId, $userId]);
    return $stmt->fetch() ?: ['name' => $name, 'saved' => true];
}

// --- Link Tracking ------------------------------------------------------

// The one real, measurable signal this app has for "did people click
// through" — see includes/link_tracking.php's own doc comment on why
// native LinkedIn post analytics don't exist for a personal profile.
function mcp_tool_list_tracked_links(array $args, int $userId): array
{
    $workspaceId = mcp_resolve_workspace_id($userId);
    $links = fetch_tracked_links($userId, $workspaceId);
    foreach ($links as &$link) {
        $link['short_url'] = tracked_link_url($link['slug']);
    }
    return ['tracked_links' => $links];
}

function mcp_tool_create_tracked_link(array $args, int $userId): array
{
    $targetUrl = mcp_require_string($args, 'target_url');
    $workspaceId = mcp_resolve_workspace_id($userId);
    try {
        $link = create_tracked_link($userId, $workspaceId, $targetUrl, is_string($args['label'] ?? null) ? $args['label'] : '');
    } catch (InvalidArgumentException|RuntimeException $e) {
        throw new McpToolError($e->getMessage());
    }
    $link['short_url'] = tracked_link_url($link['slug']);
    return $link;
}

// --- Blog automation settings -----------------------------------------

function mcp_tool_get_blog_automation_settings(array $args, int $userId): array
{
    $workspaceId = mcp_resolve_workspace_id($userId);
    $workspace = $workspaceId ? fetch_workspace($userId, $workspaceId) : null;
    return [
        'auto_draft_enabled'     => (bool) ($workspace['news_auto_blog_enabled'] ?? false),
        'drafts_per_day'         => (int) ($workspace['news_blog_drafts_per_day'] ?? 1),
        'auto_publish_enabled'   => (bool) ($workspace['news_auto_blog_publish'] ?? false),
    ];
}

// Easiest possible way to turn on "write a blog post from fresh news
// headlines every day" — a plain chat instruction instead of visiting
// Settings. auto_publish defaults OFF and is a deliberate, separate
// opt-in even when auto-drafting is turned on in the same call — an
// unreviewed AI post going live on its own is a real content-risk
// decision, not something that should follow implicitly from "turn on
// auto-blog." See migrations/0033_auto_blog_publish.sql.
function mcp_tool_set_blog_automation_settings(array $args, int $userId): array
{
    $workspaceId = mcp_resolve_workspace_id($userId);
    if (!$workspaceId) {
        throw new McpToolError('No workspace found for this account.');
    }
    $current = fetch_workspace($userId, $workspaceId);
    $autoDraft = array_key_exists('auto_draft_enabled', $args) ? (bool) $args['auto_draft_enabled'] : (bool) $current['news_auto_blog_enabled'];
    $perDay = array_key_exists('drafts_per_day', $args) ? max(1, min(5, (int) $args['drafts_per_day'])) : (int) $current['news_blog_drafts_per_day'];
    $autoPublish = array_key_exists('auto_publish_enabled', $args) ? (bool) $args['auto_publish_enabled'] : (bool) $current['news_auto_blog_publish'];
    if ($autoPublish && !$autoDraft) {
        throw new McpToolError('auto_publish_enabled requires auto_draft_enabled to also be true — there would be nothing to publish otherwise.');
    }
    db()->prepare('UPDATE workspaces SET news_auto_blog_enabled = ?, news_blog_drafts_per_day = ?, news_auto_blog_publish = ? WHERE id = ?')
        ->execute([$autoDraft ? 1 : 0, $perDay, $autoPublish ? 1 : 0, $workspaceId]);
    return mcp_tool_get_blog_automation_settings($args, $userId);
}

// --- registry -----------------------------------------------------

function mcp_tool_registry(): array
{
    return [
        'today' => [
            'definition' => [
                'name' => 'today', 'title' => "Today's overview",
                'description' => "Returns the current server date and today's scheduled posts. Call this first if you need to know what date it is.",
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
                'annotations' => ['readOnlyHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_today',
        ],
        'list_posts' => [
            'definition' => [
                'name' => 'list_posts', 'title' => 'List posts',
                'description' => 'Lists this user\'s posts (drafts, scheduled, posted, failed), most recently updated first. Optionally filter by status or platform.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'status'   => ['type' => 'string', 'enum' => ['draft', 'scheduled', 'posted', 'failed']],
                    'platform' => ['type' => 'string', 'enum' => MCP_PLATFORMS],
                ]],
                'annotations' => ['readOnlyHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_list_posts',
        ],
        'get_post' => [
            'definition' => [
                'name' => 'get_post', 'title' => 'Get a post',
                'description' => 'Fetches one post by id, with full details.',
                'inputSchema' => ['type' => 'object', 'properties' => ['post_id' => ['type' => 'integer']], 'required' => ['post_id']],
                'annotations' => ['readOnlyHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_get_post',
        ],
        'create_post' => [
            'definition' => [
                'name' => 'create_post', 'title' => 'Create a post',
                'description' => 'Creates a post. A plain text post with no images, video, or link in the caption is published immediately, unless scheduled_date is set — then it\'s scheduled for that date/time instead of posting right away. A post with image_urls/image_base64, video_url/video_base64, and/or a link in the caption is saved as a draft and returns preview_urls/video_preview_url/detected_link for the user to review before calling post_now; scheduled_date is ignored on that kind of post (it still needs confirmation first — call update_post with scheduled_date after the user confirms). A video post always requires that confirmation, even with a plain caption. Constraints: images max 15MB each (PNG/JPEG), at most 20 total (1 = Single Image, 2-20 = Carousel); video LinkedIn-only, max 200MB via video_url or 50MB via video_base64, MP4 only; Instagram requires at least 1 image; Pinterest and Google Business Profile allow at most 1 image each. A file too large for any of these, or too large to attach through this chat at all, can be uploaded directly at the app\'s "Upload for AI" page (under Accounts) to get a URL to use with image_urls/video_url instead.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'caption'        => ['type' => 'string', 'description' => 'The post text.'],
                    'title'          => ['type' => 'string', 'description' => 'Internal title, optional.'],
                    'platform'       => ['type' => 'string', 'enum' => MCP_PLATFORMS, 'description' => 'Defaults to linkedin. Required to be linkedin if video_url/video_base64 is set. Instagram requires at least 1 image. Pinterest and google_business allow at most 1 image.'],
                    'account_id'     => ['type' => 'integer', 'description' => 'Which connected account/page/board to use. Omit if only one is connected for the platform.'],
                    'image_urls'     => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Public http(s) PNG/JPEG URLs to fetch and attach, max 15MB each. Combined with image_base64 — total count across both (max 20): 0 = Text Post, 1 = Single Image, 2-20 = Carousel. Mutually exclusive with video_url/video_base64.'],
                    'image_base64'   => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'For an image you already have the bytes for (e.g. one attached in this chat) rather than a public URL, max 15MB each. Each entry a data URI: "data:image/png;base64,..." or "data:image/jpeg;base64,...". Combined with image_urls for the total image count (max 20 across both).'],
                    'video_url'      => ['type' => 'string', 'description' => 'LinkedIn only. A public http(s) MP4 URL to fetch and attach (max 200MB). Mutually exclusive with image_urls/image_base64 and with video_base64.'],
                    'video_base64'   => ['type' => 'string', 'description' => 'LinkedIn only. For a video you already have the bytes for (e.g. one generated or attached in this chat) rather than a public URL — a data URI: "data:video/mp4;base64,..." (max 50MB — for a larger file, use video_url with a hosted link, or the app\'s "Upload for AI" page). Mutually exclusive with image_urls/image_base64 and with video_url.'],
                    'scheduled_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD. Only takes effect for a plain text post (no image/video/link) — schedules it for this date instead of posting immediately. Ignored (with a note in the response) for an image/video/link post, since that needs confirmation first; use update_post with scheduled_date for those once confirmed.'],
                    'scheduled_time' => ['type' => 'string', 'description' => '24-hour HH:MM, e.g. "18:30" for 6:30pm. Only used together with scheduled_date; defaults to "09:00".'],
                ], 'required' => ['caption']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_create_post',
        ],
        'update_post' => [
            'definition' => [
                'name' => 'update_post', 'title' => 'Update a post',
                'description' => 'Partially updates a draft or scheduled post (not one already posted). Only the fields passed are changed.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'post_id'        => ['type' => 'integer'],
                    'caption'        => ['type' => 'string'],
                    'title'          => ['type' => 'string'],
                    'scheduled_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD. Setting this schedules the post (defaults to 9am local server time if scheduled_time is omitted).'],
                    'scheduled_time' => ['type' => 'string', 'description' => '24-hour HH:MM, e.g. "18:30" for 6:30pm. Only used together with scheduled_date; defaults to "09:00".'],
                    'status'         => ['type' => 'string', 'enum' => ['draft'], 'description' => 'Pass "draft" to unschedule back to a draft.'],
                ], 'required' => ['post_id']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_update_post',
        ],
        'delete_post' => [
            'definition' => [
                'name' => 'delete_post', 'title' => 'Delete a post',
                'description' => 'Permanently deletes a draft or scheduled post. Always confirm with the user first. Cannot delete a post that has already been published.',
                'inputSchema' => ['type' => 'object', 'properties' => ['post_id' => ['type' => 'integer']], 'required' => ['post_id']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_delete_post',
        ],
        'post_now' => [
            'definition' => [
                'name' => 'post_now', 'title' => 'Publish a post now',
                'description' => 'Publishes a draft/scheduled post immediately to its platform. Only call this for an image/carousel/link post after the user has reviewed its preview_urls/detected_link and explicitly confirmed.',
                'inputSchema' => ['type' => 'object', 'properties' => ['post_id' => ['type' => 'integer']], 'required' => ['post_id']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => true],
            ],
            'handler' => 'mcp_tool_post_now',
        ],
        'list_accounts' => [
            'definition' => [
                'name' => 'list_accounts', 'title' => 'List connected accounts',
                'description' => 'Lists every connected LinkedIn/Facebook/Instagram/Pinterest/Google Business Profile account for this user. Read-only — connecting a new account requires the Accounts page.',
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
                'annotations' => ['readOnlyHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_list_accounts',
        ],
        'list_content_pillars' => [
            'definition' => [
                'name' => 'list_content_pillars', 'title' => 'List content pillars',
                'description' => 'Lists this user\'s Content Pillars (knowledge-base categories used to guide content).',
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
                'annotations' => ['readOnlyHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_list_content_pillars',
        ],
        'upload_media' => [
            'definition' => [
                'name' => 'upload_media', 'title' => 'Upload media',
                'description' => 'Uploads an image or video you already have the bytes for (e.g. one generated or attached in this chat) and returns a public media_url. Use this once, then pass that media_url as an image_urls entry or as video_url on create_post — lets you reuse the same uploaded file across multiple posts/retries without resending its bytes every time.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'kind'        => ['type' => 'string', 'enum' => ['image', 'video'], 'description' => 'What kind of file this is.'],
                    'data_base64' => ['type' => 'string', 'description' => 'The file as a data URI: "data:image/png;base64,..." or "data:video/mp4;base64,..." (max 15MB for an image, 50MB for a video).'],
                ], 'required' => ['kind', 'data_base64']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_upload_media',
        ],
        'list_blog_posts' => [
            'definition' => [
                'name' => 'list_blog_posts', 'title' => 'List blog posts',
                'description' => 'Lists this user\'s Blog Studio posts (draft, scheduled, published, unpublished, failed), most recently updated first. Optionally filter by status.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'status' => ['type' => 'string', 'enum' => ['draft', 'scheduled', 'published', 'unpublished', 'failed']],
                ]],
                'annotations' => ['readOnlyHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_list_blog_posts',
        ],
        'get_blog_post' => [
            'definition' => [
                'name' => 'get_blog_post', 'title' => 'Get a blog post',
                'description' => 'Fetches one Blog Studio post by id, with full details including content_html.',
                'inputSchema' => ['type' => 'object', 'properties' => ['blog_post_id' => ['type' => 'integer']], 'required' => ['blog_post_id']],
                'annotations' => ['readOnlyHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_get_blog_post',
        ],
        'generate_blog_post' => [
            'definition' => [
                'name' => 'generate_blog_post', 'title' => 'Generate a blog post',
                'description' => 'Writes a full blog post (title, meta description, keywords, HTML body) from a topic using the account\'s configured AI provider, and saves it as a draft — never published or scheduled by this call. Requires an AI provider key set in Settings. Show the user the result and only call publish_blog_post/schedule_blog_post after they confirm it looks right.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'topic'              => ['type' => 'string', 'description' => 'What to write about.'],
                    'content_pillar_id'  => ['type' => 'integer', 'description' => 'A Content Pillar (from list_content_pillars) to inherit content_type/length/fresh_context/Grav category defaults from, if not overridden below.'],
                    'collection_id'      => ['type' => 'integer', 'description' => 'A Collection (from list_collections) to file this post under.'],
                    'content_type'       => ['type' => 'string', 'description' => 'One of this app\'s blog content-type presets (e.g. "analysis", "how_to", "opinion"). Defaults to the pillar\'s own default, or "analysis".'],
                    'length'             => ['type' => 'string', 'description' => 'One of this app\'s length presets (e.g. "w500", "w1000", "w2000"). Defaults to the pillar\'s own default, or "w1000".'],
                    'fresh_context'      => ['type' => 'boolean', 'description' => 'true skips this workspace\'s brand voice/Memory & Context entirely for a generic, standalone post. Defaults to the pillar\'s own setting, or false.'],
                ], 'required' => ['topic']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_generate_blog_post',
        ],
        'update_blog_post' => [
            'definition' => [
                'name' => 'update_blog_post', 'title' => 'Update a blog post',
                'description' => 'Partially updates a draft/scheduled/unpublished blog post\'s fields. Only the fields passed are changed.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'blog_post_id'      => ['type' => 'integer'],
                    'title'             => ['type' => 'string'],
                    'slug'              => ['type' => 'string'],
                    'meta_description'  => ['type' => 'string'],
                    'keywords'          => ['type' => 'string'],
                    'content_html'      => ['type' => 'string'],
                    'content_pillar_id' => ['type' => 'integer'],
                    'collection_id'     => ['type' => 'integer'],
                    'grav_category'     => ['type' => 'string'],
                    'grav_service'      => ['type' => 'string'],
                    'grav_industry'     => ['type' => 'string'],
                ], 'required' => ['blog_post_id']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_update_blog_post',
        ],
        'publish_blog_post' => [
            'definition' => [
                'name' => 'publish_blog_post', 'title' => 'Publish a blog post now',
                'description' => 'Publishes a draft/scheduled/unpublished blog post immediately to whichever of WordPress/Jekyll/Grav is connected for this workspace. Only call this after the user has reviewed the post\'s title/content and explicitly confirmed — same rule as post_now for an image/video/link LinkedIn post.',
                'inputSchema' => ['type' => 'object', 'properties' => ['blog_post_id' => ['type' => 'integer']], 'required' => ['blog_post_id']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => true],
            ],
            'handler' => 'mcp_tool_publish_blog_post',
        ],
        'schedule_blog_post' => [
            'definition' => [
                'name' => 'schedule_blog_post', 'title' => 'Schedule a blog post',
                'description' => 'Schedules a blog post to auto-publish at a future date/time instead of publishing it immediately — same "review first" expectation as publish_blog_post. A background job publishes it once due.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'blog_post_id'   => ['type' => 'integer'],
                    'scheduled_date' => ['type' => 'string', 'description' => 'YYYY-MM-DD.'],
                    'scheduled_time' => ['type' => 'string', 'description' => '24-hour HH:MM, e.g. "09:00". Defaults to "09:00".'],
                ], 'required' => ['blog_post_id', 'scheduled_date']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_schedule_blog_post',
        ],
        'delete_blog_post' => [
            'definition' => [
                'name' => 'delete_blog_post', 'title' => 'Delete a blog post',
                'description' => 'Permanently deletes a draft/scheduled blog post that has not been published yet. Always confirm with the user first.',
                'inputSchema' => ['type' => 'object', 'properties' => ['blog_post_id' => ['type' => 'integer']], 'required' => ['blog_post_id']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_delete_blog_post',
        ],
        'create_content_pillar' => [
            'definition' => [
                'name' => 'create_content_pillar', 'title' => 'Create a content pillar',
                'description' => 'Creates (or updates, if the name already exists) a Content Pillar — a knowledge-base category used to guide content and, for Blog Studio, set per-pillar auto-generation defaults.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'name'                => ['type' => 'string'],
                    'description'         => ['type' => 'string'],
                    'category'            => ['type' => 'string', 'enum' => ['company', 'personal'], 'description' => 'Defaults to "company".'],
                    'blog_content_type'   => ['type' => 'string', 'description' => 'Default content_type for blog posts generated from this pillar.'],
                    'blog_length'         => ['type' => 'string', 'description' => 'Default length preset for blog posts generated from this pillar.'],
                    'blog_fresh_context'  => ['type' => 'boolean', 'description' => 'Default fresh_context setting for blog posts generated from this pillar.'],
                ], 'required' => ['name']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_create_content_pillar',
        ],
        'list_collections' => [
            'definition' => [
                'name' => 'list_collections', 'title' => 'List content collections',
                'description' => 'Lists this user\'s Content Collections — named groups of related LinkedIn/blog posts.',
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
                'annotations' => ['readOnlyHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_list_collections',
        ],
        'create_collection' => [
            'definition' => [
                'name' => 'create_collection', 'title' => 'Create a content collection',
                'description' => 'Creates (or reactivates, if the name already exists) a Content Collection to group related posts under, e.g. a product launch or a themed content week.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'name'        => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                ], 'required' => ['name']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_create_collection',
        ],
        'list_tracked_links' => [
            'definition' => [
                'name' => 'list_tracked_links', 'title' => 'List tracked links',
                'description' => 'Lists this user\'s short tracked links with their real click counts — the one actual engagement signal this app can measure on its own, since neither LinkedIn nor any other platform gives back post-level analytics through this app\'s API access.',
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
                'annotations' => ['readOnlyHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_list_tracked_links',
        ],
        'create_tracked_link' => [
            'definition' => [
                'name' => 'create_tracked_link', 'title' => 'Create a tracked link',
                'description' => 'Creates a short redirect link for a destination URL so its clicks can be counted. Paste the returned short_url into a post caption or blog post instead of the raw URL.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'target_url' => ['type' => 'string', 'description' => 'The full http(s) destination URL.'],
                    'label'      => ['type' => 'string', 'description' => 'Optional note for your own reference.'],
                ], 'required' => ['target_url']],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_create_tracked_link',
        ],
        'get_blog_automation_settings' => [
            'definition' => [
                'name' => 'get_blog_automation_settings', 'title' => 'Get blog automation settings',
                'description' => 'Reads this workspace\'s auto-blog settings: whether the daily News Studio -> Blog Studio draft generator is on, how many drafts/day, and whether it auto-publishes each draft with no review (off by default).',
                'inputSchema' => ['type' => 'object', 'properties' => (object) []],
                'annotations' => ['readOnlyHint' => true, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_get_blog_automation_settings',
        ],
        'set_blog_automation_settings' => [
            'definition' => [
                'name' => 'set_blog_automation_settings', 'title' => 'Set blog automation settings',
                'description' => 'Turns the daily auto-blog draft generator on/off and sets its drafts-per-day cap. auto_publish_enabled is a separate, deliberate opt-in (requires auto_draft_enabled too) that skips human review entirely and publishes each day\'s draft live the moment it\'s generated — make sure the user actually wants that, not just "turn on auto-blog," before setting it true.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'auto_draft_enabled'   => ['type' => 'boolean'],
                    'drafts_per_day'       => ['type' => 'integer', 'description' => '1-5.'],
                    'auto_publish_enabled' => ['type' => 'boolean', 'description' => 'Off by default. Requires a WordPress/Jekyll/Grav connection for this workspace, or every attempt just fails.'],
                ]],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false],
            ],
            'handler' => 'mcp_tool_set_blog_automation_settings',
        ],
    ];
}
