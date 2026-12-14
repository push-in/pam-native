# Native media cache

Pam Native caches remote image, video, and audio files below the component API.
Downloads, hashing, disk I/O, cache-hit image decoding, request deduplication, and
eviction run away from the UI thread; native views are mutated only on their UI thread.

## Tags

```html
<Image
    source="https://cdn.example.com/avatar.webp"
    cache="stale-while-revalidate"
    cache-key="avatar:user-42:v3"
    cache-max-age="30d"
    cache-tags="avatar,user-42"
    cache-max-bytes="64mb"
    priority="visible"
    resize-width="512"
    resize-height="512"
    pin-offline
    on:cacheHit="avatarCacheHit"
    on:cacheMiss="avatarCacheMiss"
    on:cacheReady="avatarCacheReady"
/>

<MediaPlayer
    source="https://cdn.example.com/video.mp4"
    cache="disk"
    cache-key="video:release-42"
    cache-max-age="7d"
    cache-max-bytes="2gb"
    preload-seconds="12"
    streaming-cache
    download-while-playing
    pin-offline
    controls
/>
```

`preload-seconds` (`preloadSeconds()`) is the player's forward buffer: iOS sets
`AVPlayerItem.preferredForwardBufferDuration`. On Android, a forward buffer
(or `startBufferMs()`) needs a player that controls its buffer, and the core
does not ship one: install `pushinbr/pam-native-video`, whose Media3 ExoPlayer
then plays these players with a load control that keeps that many seconds
loaded ahead of the playhead.

```bash
pam composer require pushinbr/pam-native-video
```

Without that plugin the player still plays, with the platform `MediaPlayer`
and no forward buffer, and the first such player logs why (`PamNative`
warning). `0` (default) always uses `MediaPlayer`. Both Android engines play
HLS (`.m3u8`). An app without video carries no Media3 (about 1 MB of DEX in
PAM Native 1.57).

Durations accept `ms`, `s`, `m`, `h`, and `d`. Byte sizes accept `b`, `kb`, `mb`,
and `gb`. Cache keys and tags are restricted to stable, filesystem-safe identifiers;
the native cache hashes them before creating files.

## PHP API

```php
use Pam\Native\MediaCachePolicy;
use Pam\Native\MediaPriority;
use Pam\Native\UI\Image;
use Pam\Native\UI\MediaPlayer;

$avatar = Image::make($url)
    ->cache(MediaCachePolicy::StaleWhileRevalidate)
    ->cacheKey("avatar:{$userId}:v3")
    ->maxAge(30 * 24 * 60 * 60 * 1000)
    ->cacheTags(['avatar', "user:{$userId}"])
    ->priority(MediaPriority::Visible)
    ->maxCacheSize(64 * 1024 * 1024)
    ->resize(512, 512)
    ->pinOffline();

$video = MediaPlayer::make($url)
    ->cache(MediaCachePolicy::Disk)
    ->cacheKey("video:{$releaseId}")
    ->streamingCache()
    ->downloadWhilePlaying()
    ->preloadSeconds(12);
```

Available policies are `none`, `memory`, `disk`, `memory-and-disk`,
`cache-first`, `network-first`, `cache-only`, and
`stale-while-revalidate`. In PHP these are the sequential integer-backed
`MediaCachePolicy` cases.

## Streaming and the cache copy (Android)

With `streamingCache()` or `downloadWhilePlaying()` the player streams the
remote URL at once and the copy for the cache starts 4 s later, so both do not
split the bandwidth of the first frames. That copy belongs to the player:
releasing it (a closed viewer, a new source, a covered or hidden route, a
detached view) cancels a copy that has not started and stops a running
download no other player of the same source waits for. A player watched to
the end with `downloadWhilePlaying()` still reads the file twice (stream and
copy); omit it where caching the whole file is not needed.

## Playback side effects (Android)

A playing `MediaPlayer` keeps the screen on (`keepScreenOn` while it plays:
loops and viewers do not dim and lock), released when it pauses, ends,
fails, hides or is removed. With sound (not muted, volume above 0) it holds
the audio focus like expo-video's `auto` mode: another app's audio stops
(Android 8+ ducks it for a notification), another app taking the focus or
unplugged headphones pause the player, and a call holds it until the call
ends. Muted players never take the focus. The app's players share one focus
request, so two PAM players do not pause each other.

## Events

Images and media players expose `onCacheHit`, `onCacheMiss`, `onCacheProgress`, and
`onCacheReady`. Their `MediaCacheEvent` contains the stable key, loaded bytes, total
bytes, and whether the result came from disk. Progress is throttled before crossing
the runtime boundary.

`cache-only` never falls back to the network. A miss follows the component's normal
error path. A SHA-256 value supplied with `checksum()` must match before a downloaded
file becomes visible in the cache.

## Inspecting and clearing application cache

Use the typed `Caches` facade from a settings or diagnostics screen. Both
operations run off the UI thread.

```php
use Pam\Native\CacheUsage;
use Pam\Native\System\Caches;

Caches::usage(static function (CacheUsage $usage): void {
    echo $usage->totalBytes;
});

Caches::clear(
    static function (CacheUsage $usage): void {
        echo "Freed {$usage->freedBytes} bytes";
    },
);
```

`Caches::clear()` removes decoded image files, ordinary media, temporary
incoming-share files and the sandbox cache folder (`Files::cachePath()`).
`Caches::usage()` also reports `importBytes`, the files pickers and imports
copied into the sandbox (`pam-files/imports`), included in `totalBytes`;
`clear(imports: true)` removes them too, once no pending upload needs them. Media explicitly marked `pinOffline()` is preserved by
default. Pass `preserveOffline: false` only after explicit user confirmation to
remove downloaded offline content as well.

Both accept an optional `failure: fn (string $error) => ...` callback: when it
is given a native failure is delivered there instead of being thrown
asynchronously (without it, the exception is kept for compatibility).

## Runtime behavior

- Memory and disk hits avoid a duplicate network request.
- Concurrent requests for the same identity share one download.
- Files are written to a temporary path and activated only after validation.
- Expired and oversized entries are evicted by least-recent use.
- Pinned files survive normal eviction and are intended for explicit offline content.
- Recycled native views use source generations, so late work cannot render into a
  component that now represents another item.
- Android retries bounded transient failures while an image view stays attached.
  A completed request is reused only if it still owns a drawable, so an image
  cannot remain blank until its virtualized cell is recycled.
- Inline `data:image/*` assets up to 16 KiB (icon masks) decode synchronously on
  the UI thread in the layout pass, so they paint in the first frame, and stay in
  their own memory cache that photos cannot evict. Larger inline assets decode on
  an isolated Android worker lane, never queued behind remote or animated media.
- One Android load per decoded key is shared; it unregisters itself by identity
  when it completes, so a failed load is never handed to a later request.
- Android validates redirect count, origin-sensitive headers, response type, decoded
  image bounds, byte limits, and checksums.
- iOS stores cache files under the application cache sandbox and uses ImageIO
  downsampling to avoid decoding a full-resolution image when a smaller target is
  requested.

For adaptive HLS/DASH streams, the operating-system player may maintain its own segment
cache. Pam's file cache is intended for ordinary remote files; offline adaptive streams
still require a platform download manifest/license workflow.
