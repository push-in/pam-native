<?php

declare(strict_types=1);

namespace Pam\Native;

use Closure;
use Pam\Native\System\Files;

/**
 * The third-party notices the app carries (ADR 0043): the license texts of
 * the PHP runtime and the libraries it bundles, of every Composer package in
 * the app bundle and of the Android libraries in the APK. The build writes
 * them to the `NOTICES` asset; an app shows them on its own licenses screen.
 *
 * Android only for now: on iOS the asset does not exist yet and `$failure`
 * receives the native error.
 */
final class Licenses
{
    /** The asset the build writes, relative to the app bundle. */
    public const string ASSET = 'NOTICES';

    /** Where the asset is copied to be read: the cache folder, which "clear cache" may empty. */
    private const string COPY = 'pam-notices/NOTICES';

    private function __construct()
    {
    }

    /**
     * Reads the notices on the native file worker and hands their text to
     * `$callback`.
     *
     * @param Closure(string): void $callback
     * @param null|Closure(string): void $failure
     */
    public static function notices(Closure $callback, ?Closure $failure = null): int
    {
        return Files::copyAsset(
            self::ASSET,
            Files::cachePath(self::COPY),
            static function (FileReference $file) use ($callback, $failure): void {
                Files::read($file->path, $callback, $failure);
            },
            $failure,
        );
    }
}
