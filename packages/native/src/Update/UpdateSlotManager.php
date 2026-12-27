<?php

declare(strict_types=1);

namespace Pam\Native\Update;

use RuntimeException;

use function is_array;
use function is_int;
use function is_string;

final class UpdateSlotManager
{
    private const int MAX_BUNDLE_BYTES = 268_435_456;

    private readonly string $root;

    private readonly string $sequencePath;

    /**
     * Uses the private directory the native host reads slots from: PAM_NATIVE_UPDATES_DIR when the
     * host sets it (iOS: Application Support, excluded from backups), else `updates` beside the
     * state directory (Android).
     */
    public static function forRuntime(): self
    {
        $state = getenv('PAM_NATIVE_STATE_DIR');
        $state = is_string($state) && $state !== '' && !str_contains($state, "\0") ? $state : null;
        $updates = getenv('PAM_NATIVE_UPDATES_DIR');
        if (is_string($updates) && $updates !== '' && !str_contains($updates, "\0")) {
            $manager = new self($updates);
            if ($state !== null) {
                $manager->adoptSequence(dirname($state).'/updates.sequence');
            }

            return $manager;
        }
        if ($state === null) {
            throw new RuntimeException('PAM Native state directory is unavailable.');
        }

        return new self(dirname($state).'/updates');
    }

    /**
     * The newest activated sequence is kept next to $root, in `<root>.sequence`:
     * the Android and iOS hosts empty the slot directory when a store update
     * replaces the app bundle, and the sequence must outlive that.
     */
    public function __construct(string $root)
    {
        if (str_contains($root, "\0") || (!is_dir($root) && !mkdir($root, 0o700, true) && !is_dir($root))) {
            throw new RuntimeException('Cannot create the update slot directory.');
        }
        $resolved = realpath($root);
        if (!is_string($resolved) || is_link($root)) {
            throw new RuntimeException('Update slot directory must be a real private directory.');
        }
        $this->root = $resolved;
        $this->sequencePath = $resolved.'.sequence';
    }

    /**
     * The sequence of the newest manifest this installation activated, 0 before
     * any version 2 manifest. Pass it to UpdateVerifier::evaluate(). A local
     * rollback() keeps it: the feed cannot offer that sequence again.
     */
    public function minimumSequence(): int
    {
        if (!file_exists($this->sequencePath) && !is_link($this->sequencePath)) {
            return 0;
        }
        $contents = is_file($this->sequencePath) && !is_link($this->sequencePath)
            ? file_get_contents($this->sequencePath, length: 32)
            : false;
        // Accept exactly what writeSequence() can store: 1 .. SignedUpdateManifest::MAX_SEQUENCE.
        $sequence = is_string($contents) && preg_match('/^[1-9][0-9]{0,15}\n?$/D', $contents) === 1
            ? (int) $contents
            : 0;
        if ($sequence < 1 || $sequence > SignedUpdateManifest::MAX_SEQUENCE) {
            // Never read a damaged record as "no update yet": that would accept any replay.
            throw new RuntimeException('The activated update sequence record is invalid.');
        }
        return $sequence;
    }

    public function stage(string $bundle, SignedUpdateManifest $manifest): UpdateActivationStatus
    {
        $size = is_file($bundle) ? filesize($bundle) : false;
        if (!is_int($size) || $size < 1 || $size > self::MAX_BUNDLE_BYTES || !UpdateVerifier::verifyBundle($bundle, $manifest)) {
            throw new RuntimeException('Update bundle failed size or integrity verification.');
        }
        return $this->locked(function () use ($bundle, $manifest): UpdateActivationStatus {
            $this->assertNewer($manifest);
            $temporary = $this->root.'/candidate.'.bin2hex(random_bytes(8)).'.tmp';
            if (!copy($bundle, $temporary) || !chmod($temporary, 0o600)
                || !UpdateVerifier::verifyBundle($temporary, $manifest)
                || !rename($temporary, $this->path('candidate.bundle'))) {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
                throw new RuntimeException('Cannot stage the verified update bundle.');
            }
            $this->writeMetadata('candidate.json', $manifest);
            return UpdateActivationStatus::Staged;
        });
    }

    public function activate(): UpdateActivationStatus
    {
        return $this->locked(function (): UpdateActivationStatus {
            $candidate = $this->path('candidate.bundle');
            if (!is_file($candidate) || !is_file($this->path('candidate.json'))) {
                throw new RuntimeException('No verified candidate update is staged.');
            }
            $manifest = $this->readMetadata('candidate.json');
            $minimum = $this->assertNewer($manifest);
            $active = $this->path('active.bundle');
            $previous = $this->path('previous.bundle');
            if (is_file($active) && !rename($active, $previous)) {
                throw new RuntimeException('Cannot preserve the active update for rollback.');
            }
            if (!rename($candidate, $active)) {
                if (is_file($previous)) {
                    rename($previous, $active);
                }
                throw new RuntimeException('Cannot activate the staged update.');
            }
            $candidateMetadata = $this->path('candidate.json');
            $activeMetadata = $this->path('active.json');
            if (is_file($activeMetadata)) {
                rename($activeMetadata, $this->path('previous.json'));
            }
            if (!rename($candidateMetadata, $activeMetadata)) {
                rename($active, $candidate);
                if (is_file($previous)) {
                    rename($previous, $active);
                }
                throw new RuntimeException('Cannot activate update metadata.');
            }
            if ($manifest->sequence > $minimum && !$this->writeSequence($manifest->sequence)) {
                // Without the record a replay of an older manifest would pass: undo the activation.
                rename($activeMetadata, $candidateMetadata);
                if (is_file($this->path('previous.json'))) {
                    rename($this->path('previous.json'), $activeMetadata);
                }
                rename($active, $candidate);
                if (is_file($previous)) {
                    rename($previous, $active);
                }
                throw new RuntimeException('Cannot record the activated update sequence.');
            }
            return UpdateActivationStatus::Activated;
        });
    }

    public function rollback(): UpdateActivationStatus
    {
        return $this->locked(function (): UpdateActivationStatus {
            $previous = $this->path('previous.bundle');
            if (!is_file($previous)) {
                throw new RuntimeException('No previous update is available for rollback.');
            }
            $active = $this->path('active.bundle');
            $failed = $this->path('failed.bundle');
            if (is_file($active) && !rename($active, $failed)) {
                throw new RuntimeException('Cannot quarantine the failed update.');
            }
            if (!rename($previous, $active)) {
                if (is_file($failed)) {
                    rename($failed, $active);
                }
                throw new RuntimeException('Cannot roll back the previous update.');
            }
            $previousMetadata = $this->path('previous.json');
            if (is_file($previousMetadata)) {
                if (is_file($this->path('active.json'))) {
                    rename($this->path('active.json'), $this->path('failed.json'));
                }
                rename($previousMetadata, $this->path('active.json'));
            }
            return UpdateActivationStatus::RolledBack;
        });
    }

    public function activeBundle(): ?string
    {
        $path = $this->path('active.bundle');
        return is_file($path) ? $path : null;
    }

    private function path(string $name): string
    {
        return $this->root.'/'.$name;
    }

    /** @return int the current minimum sequence */
    private function assertNewer(SignedUpdateManifest $manifest): int
    {
        $minimum = $this->minimumSequence();
        if ($minimum > 0 && $manifest->sequence <= $minimum) {
            throw new RuntimeException('Update sequence is not newer than the activated one.');
        }
        return $minimum;
    }

    private function readMetadata(string $name): SignedUpdateManifest
    {
        $contents = file_get_contents($this->path($name), length: 65_536);
        try {
            $payload = is_string($contents) ? json_decode($contents, true, 64, JSON_THROW_ON_ERROR) : null;
            if (!is_array($payload) || array_is_list($payload)) {
                throw new RuntimeException('Expected a manifest object.');
            }
            return SignedUpdateManifest::fromPayload($payload);
        } catch (\Throwable $error) {
            throw new RuntimeException('Staged update metadata is invalid.', 0, $error);
        }
    }

    /**
     * Moves the sequence record an earlier release kept at $legacy (iOS: beside
     * `Documents/pam/updates`, before the slots left Documents) next to this
     * root, unless this root already has one. The record moves as it is, so a
     * damaged one is still refused by minimumSequence(): starting over from 0
     * would accept every replay the record was refusing.
     */
    private function adoptSequence(string $legacy): void
    {
        if ($legacy === $this->sequencePath || !is_file($legacy) || is_link($legacy)) {
            return;
        }
        $this->locked(function () use ($legacy): void {
            if (file_exists($this->sequencePath) || is_link($this->sequencePath)) {
                return;
            }
            $contents = file_get_contents($legacy, length: 32);
            $temporary = $this->sequencePath.'.'.bin2hex(random_bytes(8)).'.tmp';
            if (!is_string($contents) || file_put_contents($temporary, $contents, LOCK_EX) === false
                || !chmod($temporary, 0o600) || !rename($temporary, $this->sequencePath)) {
                if (is_file($temporary)) {
                    unlink($temporary);
                }
                throw new RuntimeException('Cannot move the activated update sequence record.');
            }
        });
        if (is_file($legacy)) {
            unlink($legacy);
        }
    }

    private function writeSequence(int $sequence): bool
    {
        $temporary = $this->sequencePath.'.'.bin2hex(random_bytes(8)).'.tmp';
        if (file_put_contents($temporary, $sequence."\n", LOCK_EX) === false
            || !chmod($temporary, 0o600) || !rename($temporary, $this->sequencePath)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }
            return false;
        }
        return true;
    }

    private function writeMetadata(string $name, SignedUpdateManifest $manifest): void
    {
        $temporary = $this->path($name.'.tmp');
        if (file_put_contents($temporary, $manifest->canonicalJson(), LOCK_EX) === false
            || !chmod($temporary, 0o600) || !rename($temporary, $this->path($name))) {
            if (is_file($temporary)) {
                unlink($temporary);
            }
            throw new RuntimeException('Cannot publish update metadata.');
        }
    }

    private function locked(\Closure $operation): mixed
    {
        $lock = fopen($this->path('slots.lock'), 'c+b');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock update slots.');
        }
        try {
            return $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
