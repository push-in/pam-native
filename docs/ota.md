# Signed over-the-air bundles

PAM Native OTA is a runtime bundle update mechanism, not an application-store
bypass. Native code, permissions, entitlements, privacy declarations, and
plugin binaries still ship through Google Play or the App Store.

`SignedUpdateManifest` uses canonical JSON and sequential integer contracts for
channel and decision status. `UpdateVerifier` requires:

- a detached Ed25519 signature from the pinned application public key;
- the exact lowercase SHA-256 of the bundle;
- ABI and protocol compatibility with the installed native host;
- only capabilities already present in that host;
- a deterministic rollout bucket from `0` through `9,999`;
- for a version 2 manifest, a `sequence` above the newest one this installation
  activated, the installation's channel when the app passes it, and an
  unexpired `expiresAt` when the manifest has one.

The signature is checked by `Pam\Native\Crypto::ed25519Verify()`: ext-sodium
where it is loaded, the Android/iOS host on a device (the mobile PHP runtimes
have no ext-sodium), with libsodium's exact rules on both. A device host older
than 1.19.0 cannot verify, so every update is refused (`InvalidSignature`).

## Replay, channel and expiry

The signature proves that you published a manifest once, not that it is the
newest one. Without more, whoever controls what the update endpoint serves (a
CDN, a bucket, a deploy account), even without the signing key, could serve an
older signed manifest again and put a bundle with a fixed bug back on every
device, or send a Nightly build to Stable installations.

Version 2 manifests close this. They carry, inside the signed canonical JSON:

| Field | Meaning |
| --- | --- |
| `sequence` | An integer from 1 to 2⁵³ − 1 (`SignedUpdateManifest::MAX_SEQUENCE`) that grows with every manifest you publish for the app, across channels. A CI counter or the build number is enough; it never goes back. Do not use a nanosecond timestamp: it is above the limit and the manifest is refused when you build it. |
| `expiresAt` | Optional Unix time after which the manifest is refused, so a feed cannot keep serving a stale one forever. |
| `version` | `2`. |

```php
$manifest = new SignedUpdateManifest(
    buildIdentifier: $buildId,
    bundleSha256: $bundleSha256,
    abiVersion: Protocol::ABI_VERSION,
    protocolVersion: Protocol::VERSION,
    channel: UpdateChannel::Stable,
    rolloutBasisPoints: 10_000,
    capabilities: ['wire.binary.v1'],
    sequence: $buildNumber, // from CI; must grow with every manifest
    expiresAt: time() + 30 * 86_400,
);
$json = $manifest->canonicalJson(); // sign these exact bytes
```

`UpdateSlotManager` records the sequence of every manifest it activates in a
`0600` file next to the slot directory (`pam/updates.sequence`), outside what
the Android and iOS hosts empty when a store update replaces the app bundle.
Pass it, and the installation's channel, to `UpdateVerifier::evaluate()`:

| Status | When |
| --- | --- |
| `Rollback` (7) | `sequence` is not above `minimumSequence`, or the manifest is version 1 and the installation already activated a version 2 one. |
| `WrongChannel` (8) | `channel` was passed and the manifest names another one. |
| `Expired` (9) | `expiresAt` is at or before `now` (default `time()`). |

`stage()` and `activate()` check the sequence again under the slot lock, so a
manifest evaluated before another update activated cannot slip in afterwards.
A local `rollback()` is the app's decision and keeps the record: the feed
cannot offer the rolled-back update again, so publish the fix with a new
sequence. A damaged record fails closed: `minimumSequence()` throws instead of
reading it as 0.

Version 1 manifests (no `sequence`) are still accepted while the installation
has never activated a version 2 one, so apps that already publish them keep
updating. They have no replay protection: switch the signing step to version 2;
from the first version 2 activation on, version 1 manifests are refused.

**Migration:** PAM Native 1.59.1 and older refuse a version 2 manifest
(`InvalidManifest`). Switch the feed to version 2 only for apps built with
1.60.0 or later: keep serving version 1 manifests, from a separate endpoint or
chosen by the version of the installed store build (not of the active update),
to installations of older builds
until they have moved to a store build with 1.60.0. A bundle published over the
air does not change the native host, so an old build cannot switch by itself.

The record belongs to the installation. A fresh install, a reinstall or
cleared app data starts at 0, so an older signed manifest is accepted until
the first activation. To close that window, ship the sequence current at build
time inside the app and pass the higher of the two, for example
`minimumSequence: max($slots->minimumSequence(), $bundledSequence)`, and set a
short `expiresAt`.

## Building and installing an update

Manifests are capped at 64 KiB and bundles at 256 MiB. Unknown fields,
non-canonical JSON, invalid keys, mismatched bytes, or incompatible capabilities
fail closed before staging.

Build the platform-neutral `PNA1` payload from the exact PHP, Composer and asset
tree that will execute on device:

```bash
pam update:bundle . artifacts/app-1.0.1.pna
```

The command prints the SHA-256 used as `bundleSha256`. It refuses symlinks,
unsafe paths, more than 10,000 files, individual files over 8 MiB, and aggregate
payloads over 256 MiB. Android and iOS use the same bounded decoder.

```php
$slots = UpdateSlotManager::forRuntime();
$decision = UpdateVerifier::evaluate(
    manifestJson: $manifest,
    signatureBase64: $signature,
    publicKeyBase64: $_ENV['PAM_OTA_PUBLIC_KEY'],
    currentBuildIdentifier: $activeBuild,
    rolloutBucket: $installationBucket,
    minimumSequence: $slots->minimumSequence(),
    channel: UpdateChannel::Stable,
);

if ($decision->approved() && UpdateVerifier::verifyBundle($download, $decision->manifest)) {
    $slots->stage($download, $decision->manifest);
    $slots->activate();
}
```

Activation uses a private locked directory, stages on the destination
filesystem, hashes again after copying, atomically renames the candidate, and
keeps one prior slot. On the next cold launch, Android and iOS independently
re-hash `active.bundle`, decode it into a content-addressed private release, and
start that entry. A malformed, truncated or mismatched active slot is
quarantined as `failed.*` and startup falls back to the store bundle.

Slots live in app-private storage that never leaves the device. On Android that
is `files/pam/updates` and `files/pam/ota-releases` (the app has
`allowBackup=false`). On iOS it is `Library/Application Support/pam/updates` and
`…/pam/ota-releases`, both excluded from iCloud and Finder backups. The host
passes the first path to PHP as `PAM_NATIVE_UPDATES_DIR`, which
`UpdateSlotManager::forRuntime()` uses. A restored backup, edited or not,
therefore never brings PHP code the host would run: after a restore the app
starts from its store bundle and downloads the update again. Releases before
this one kept the iOS slots in `Documents/pam`. That copy is deleted on the
first launch and never read, so the update is downloaded once more.
The one thing carried over is the sequence record (`Documents/pam/updates.sequence`):
PHP moves it beside the new slot directory the first time it opens the slots, so
an app updated to this release still refuses the manifests it refused before.

Extraction is crash-safe for both the store bundle (Android
`files/pam/releases/<digest>`) and OTA slots (`pam/ota-releases/<digest>`):
files are written into a staging directory and fsynced, their directories are
fsynced, the tree is renamed into place, and a `.pam-release` completion marker
(`pam-release 1 <digest> <installation id>`, then `<size> <path>` per file) is
written last. A launch reuses a release only when that marker names the
expected digest and every listed file exists at its recorded size (one `stat`
per file, no hashing). A release left by a process killed mid-extraction
(empty or missing sources, no marker) is discarded and extracted again, and
the OPcache file cache is dropped with it so no opcode compiled from a
truncated source survives. Releases installed by earlier versions carry no
marker and are extracted once more on the first launch after the update.

A later launch does not hash `active.bundle` again while it is the file that
was verified: after the hash matches and the release is complete, the host
(Android and iOS) records the bundle's `lstat` (device, inode, size,
modification and change time) in `ota-releases/<digest>/.source`, and a
launch whose `lstat`
matches that record and whose release passes the marker check runs it
directly. Anything else (no record, a malformed one, another value) hashes
the bundle as before. `UpdateSlotManager` replaces `active.bundle` with a
rename, which changes the inode and the change time, so an activation or a
rollback that left `active.bundle` and `active.json` out of step is still
hashed and quarantined. The record guards against stale and accidentally
corrupted state, not against a writer inside the app's sandbox, who could
edit the extracted PHP as well.

The downloader and manifest endpoint are deliberately application choices.
They may be plain HTTPS, PAM HTTP, Laravel, a CDN, or another backend. The
native package imports no server package, and a server needs no native package;
the only shared boundary is the documented JSON and byte contract.
