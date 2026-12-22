<?php

declare(strict_types=1);

namespace Pam\Native\Update;

use InvalidArgumentException;
use JsonException;

use function array_key_exists;
use function count;
use function is_array;
use function is_int;
use function is_string;

/**
 * The signed description of one OTA bundle.
 *
 * Version 2 adds `sequence`, a number the publisher raises with every manifest
 * of the app (a CI counter is enough), and an optional `expiresAt` (Unix time).
 * Both are inside the signed canonical JSON, so a feed cannot replay an older
 * signed manifest or keep serving a stale one: see UpdateVerifier::evaluate()
 * and UpdateSlotManager. Version 1 manifests (sequence 0) stay readable for the
 * apps that already publish them, until a device has activated a version 2.
 */
final readonly class SignedUpdateManifest
{
    /**
     * The largest sequence a manifest may sign: 2^53 - 1, the largest integer
     * JSON tooling in JavaScript keeps exact. A build number or a CI counter
     * fits; a nanosecond timestamp does not.
     */
    public const MAX_SEQUENCE = 9_007_199_254_740_991;

    /** @param list<string> $capabilities */
    public function __construct(
        public string $buildIdentifier,
        public string $bundleSha256,
        public int $abiVersion,
        public int $protocolVersion,
        public UpdateChannel $channel,
        public int $rolloutBasisPoints,
        public array $capabilities,
        public int $sequence = 0,
        public ?int $expiresAt = null,
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $buildIdentifier) !== 1 || preg_match('/^[a-f0-9]{64}$/D', $bundleSha256) !== 1) {
            throw new InvalidArgumentException('Update build and bundle identifiers must be lowercase SHA-256 values.');
        }
        if ($abiVersion < 1 || $protocolVersion < 1 || $rolloutBasisPoints < 0 || $rolloutBasisPoints > 10_000) {
            throw new InvalidArgumentException('Update compatibility or rollout is invalid.');
        }
        if ($sequence < 0 || ($expiresAt !== null && ($expiresAt < 1 || $sequence === 0))) {
            throw new InvalidArgumentException('Update sequence must be positive, and only a sequenced manifest may expire.');
        }
        if ($sequence > self::MAX_SEQUENCE) {
            throw new InvalidArgumentException('Update sequence must not exceed 2^53 - 1 (use a build number or a counter, not a nanosecond timestamp).');
        }
        if (count($capabilities) > 256 || $capabilities !== array_values(array_unique($capabilities))) {
            throw new InvalidArgumentException('Update capabilities must be a bounded unique list.');
        }
        foreach ($capabilities as $capability) {
            if (!is_string($capability) || preg_match('/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+){1,7}$/D', $capability) !== 1) {
                throw new InvalidArgumentException('Update capability is invalid.');
            }
        }
    }

    /** 2 for a sequenced manifest, 1 for one without a sequence. */
    public function version(): int
    {
        return $this->sequence > 0 ? 2 : 1;
    }

    /** @return array<string,mixed> */
    public function payload(): array
    {
        $payload = [
            'abiVersion' => $this->abiVersion,
            'buildId' => $this->buildIdentifier,
            'bundleSha256' => $this->bundleSha256,
            'capabilities' => $this->capabilities,
            'channel' => $this->channel->value,
        ];
        if ($this->expiresAt !== null) {
            $payload['expiresAt'] = $this->expiresAt;
        }
        $payload['protocolVersion'] = $this->protocolVersion;
        $payload['rolloutBasisPoints'] = $this->rolloutBasisPoints;
        if ($this->sequence > 0) {
            $payload['sequence'] = $this->sequence;
        }
        $payload['version'] = $this->version();

        return $payload;
    }

    /** @throws JsonException */
    public function canonicalJson(): string
    {
        return json_encode($this->payload(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string,mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        $expected = ['abiVersion', 'buildId', 'bundleSha256', 'capabilities', 'channel', 'protocolVersion', 'rolloutBasisPoints', 'version'];
        $version = $payload['version'] ?? null;
        if ($version === 2) {
            $expected[] = 'sequence';
            if (array_key_exists('expiresAt', $payload)) {
                $expected[] = 'expiresAt';
            }
            sort($expected, SORT_STRING);
        }
        $keys = array_keys($payload);
        sort($keys, SORT_STRING);
        if ($keys !== $expected || ($version !== 1 && $version !== 2) || !is_array($payload['capabilities'])) {
            throw new InvalidArgumentException('Update manifest schema is invalid.');
        }
        $sequence = $version === 2 ? $payload['sequence'] : 0;
        $expiresAt = $payload['expiresAt'] ?? null;
        if (!is_int($sequence) || ($version === 2 && $sequence < 1) || ($expiresAt !== null && !is_int($expiresAt))) {
            throw new InvalidArgumentException('Update manifest sequence or expiry is invalid.');
        }
        return new self(
            (string) $payload['buildId'],
            (string) $payload['bundleSha256'],
            (int) $payload['abiVersion'],
            (int) $payload['protocolVersion'],
            UpdateChannel::from((int) $payload['channel']),
            (int) $payload['rolloutBasisPoints'],
            array_values($payload['capabilities']),
            $sequence,
            $expiresAt,
        );
    }
}
