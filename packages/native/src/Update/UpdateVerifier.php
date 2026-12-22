<?php

declare(strict_types=1);

namespace Pam\Native\Update;

use JsonException;
use Pam\Native\Crypto;
use Pam\Native\CryptoUnavailableException;
use Pam\Native\Protocol;
use Throwable;

use function is_array;
use function is_string;
use function strlen;

final class UpdateVerifier
{
    private const int MAX_MANIFEST_BYTES = 65_536;

    private function __construct()
    {
    }

    /**
     * @param int $minimumSequence the newest sequence this installation activated
     *        (UpdateSlotManager::minimumSequence()): a manifest at or below it is a
     *        replay (Rollback), and so is a version 1 manifest once it is above 0
     * @param UpdateChannel|null $channel the installation's channel; another one is WrongChannel
     * @param int|null $now Unix time for expiresAt (default: time())
     */
    public static function evaluate(
        string $manifestJson,
        string $signatureBase64,
        string $publicKeyBase64,
        string $currentBuildIdentifier,
        int $rolloutBucket,
        int $minimumSequence = 0,
        ?UpdateChannel $channel = null,
        ?int $now = null,
    ): UpdateDecision {
        if (strlen($manifestJson) > self::MAX_MANIFEST_BYTES || $rolloutBucket < 0 || $rolloutBucket >= 10_000
            || $minimumSequence < 0) {
            return new UpdateDecision(UpdateDecisionStatus::InvalidManifest, 'Update input is outside safety bounds.');
        }
        try {
            $payload = json_decode($manifestJson, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($payload) || array_is_list($payload)) {
                throw new \InvalidArgumentException('Expected a manifest object.');
            }
            $manifest = SignedUpdateManifest::fromPayload($payload);
            if (!hash_equals($manifest->canonicalJson(), $manifestJson)) {
                throw new \InvalidArgumentException('Manifest is not canonical JSON.');
            }
        } catch (Throwable $error) {
            return new UpdateDecision(UpdateDecisionStatus::InvalidManifest, $error->getMessage());
        }

        $signature = base64_decode($signatureBase64, true);
        $publicKey = base64_decode($publicKeyBase64, true);
        try {
            // libsodium when loaded, the Android/iOS host otherwise (the mobile
            // PHP runtimes have no ext-sodium); identical decisions.
            $verified = is_string($signature) && is_string($publicKey)
                && Crypto::ed25519Verify($signature, $manifestJson, $publicKey);
        } catch (CryptoUnavailableException $error) {
            return new UpdateDecision(UpdateDecisionStatus::InvalidSignature, $error->getMessage());
        }
        if (!$verified) {
            return new UpdateDecision(UpdateDecisionStatus::InvalidSignature, 'Update signature verification failed.');
        }
        if ($manifest->abiVersion !== Protocol::ABI_VERSION || !Protocol::supports($manifest->protocolVersion)
            || array_diff($manifest->capabilities, Protocol::CAPABILITIES) !== []) {
            return new UpdateDecision(UpdateDecisionStatus::Incompatible, 'Update requires an incompatible runtime contract.', $manifest);
        }
        if ($channel !== null && $manifest->channel !== $channel) {
            return new UpdateDecision(UpdateDecisionStatus::WrongChannel, 'The update belongs to another channel.', $manifest);
        }
        if ($manifest->expiresAt !== null && $manifest->expiresAt <= ($now ?? time())) {
            return new UpdateDecision(UpdateDecisionStatus::Expired, 'The update manifest has expired.', $manifest);
        }
        if (hash_equals($currentBuildIdentifier, $manifest->buildIdentifier)) {
            return new UpdateDecision(UpdateDecisionStatus::AlreadyCurrent, 'The update is already active.', $manifest);
        }
        if ($minimumSequence > 0 && $manifest->sequence <= $minimumSequence) {
            return new UpdateDecision(
                UpdateDecisionStatus::Rollback,
                'The update is not newer than the one this installation activated.',
                $manifest,
            );
        }
        if ($rolloutBucket >= $manifest->rolloutBasisPoints) {
            return new UpdateDecision(UpdateDecisionStatus::OutsideRollout, 'The installation is outside this rollout.', $manifest);
        }
        return new UpdateDecision(UpdateDecisionStatus::Approved, 'Update is verified and compatible.', $manifest);
    }

    public static function verifyBundle(string $path, SignedUpdateManifest $manifest): bool
    {
        return is_file($path) && ($hash = hash_file('sha256', $path)) !== false
            && hash_equals($manifest->bundleSha256, $hash);
    }
}
