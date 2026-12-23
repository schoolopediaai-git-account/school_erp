<?php

namespace App\Support\Auth;

use JsonException;
use SodiumException;

/**
 * The Owner Portal's one-click sign-in token, checked (contract v1:
 * `v1.<payload>.<signature>`, Ed25519, base64url without padding).
 *
 * Only the token itself is judged here - shape, signature, audience, time.
 * Whether its id was used before, and who it signs in, need the database and
 * belong to OwnerSsoController. A refusal is a short reason for the log,
 * never for the screen: the person only ever sees one generic sentence.
 */
final class OwnerSsoToken
{
    /** The portal's own name in `iss`. */
    public const ISSUER = 'owner-portal';

    /** Seconds either way allowed for the two clocks disagreeing. */
    public const LEEWAY = 30;

    /** The longest life a token may claim (`exp - iat`). */
    public const MAX_LIFETIME = 120;

    private function __construct(
        public readonly string $email,
        public readonly string $jti,
        public readonly int $expiresAt,
    ) {}

    /**
     * The configured public key as raw bytes, or null when the feature is off
     * (empty, not base64, or not 32 bytes).
     */
    public static function publicKey(): ?string
    {
        $configured = config('owner_sso.public_key');

        if (! is_string($configured) || trim($configured) === '') {
            return null;
        }

        $key = base64_decode(trim($configured), true);

        return $key !== false && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ? $key : null;
    }

    /**
     * A web address the way the portal writes `aud`: lowercase host, the port
     * only when it is not 80/443, then the path without a trailing slash; no
     * scheme. `https://Patan.Example.com/` -> `patan.example.com`.
     */
    public static function audience(string $url): ?string
    {
        $parts = parse_url(trim($url));

        if ($parts === false || ! isset($parts['host']) || $parts['host'] === '') {
            return null;
        }

        $audience = strtolower($parts['host']);

        if (isset($parts['port']) && ! in_array($parts['port'], [80, 443], true)) {
            $audience .= ':'.$parts['port'];
        }

        return $audience.rtrim($parts['path'] ?? '', '/');
    }

    /**
     * Checks 2-5 of the contract, in its order.
     *
     * @param  list<string>  $audiences  this ERP's own addresses, already normalised
     * @return self|string the token's claims, or why it was refused
     */
    public static function verify(string $token, string $publicKey, array $audiences, int $now): self|string
    {
        // 2. Shape, payload fields and their types, issuer.
        $parts = explode('.', $token);

        if (count($parts) !== 3 || $parts[0] !== 'v1') {
            return 'malformed token';
        }

        [, $encodedPayload, $encodedSignature] = $parts;

        $json = self::base64UrlDecode($encodedPayload);
        $signature = self::base64UrlDecode($encodedSignature);

        if ($json === null || $signature === null) {
            return 'token is not base64url';
        }

        try {
            $payload = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return 'payload is not JSON';
        }

        if (! is_array($payload) || array_is_list($payload)) {
            return 'payload is not a JSON object';
        }

        foreach (['iss', 'aud', 'sub', 'jti'] as $field) {
            if (! isset($payload[$field]) || ! is_string($payload[$field]) || $payload[$field] === '') {
                return "payload field {$field} missing or not a string";
            }
        }

        foreach (['iat', 'exp'] as $field) {
            if (! isset($payload[$field]) || ! is_int($payload[$field])) {
                return "payload field {$field} missing or not an integer";
            }
        }

        if (preg_match('/^[0-9a-f]{32}$/', $payload['jti']) !== 1) {
            return 'jti is not 32 lowercase hex characters';
        }

        if ($payload['iss'] !== self::ISSUER) {
            return 'wrong issuer';
        }

        // 3. Signature over the ASCII "v1.<P>" exactly as it arrived.
        try {
            $valid = strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES
                && sodium_crypto_sign_verify_detached($signature, 'v1.'.$encodedPayload, $publicKey);
        } catch (SodiumException) {
            $valid = false;
        }

        if (! $valid) {
            return 'bad signature';
        }

        // 4. Meant for this school's address, not another one's.
        if (! in_array($payload['aud'], $audiences, true)) {
            return 'wrong audience '.$payload['aud'];
        }

        // 5. Time.
        $iat = $payload['iat'];
        $exp = $payload['exp'];

        if ($iat > $now + self::LEEWAY) {
            return 'issued in the future';
        }

        if ($exp < $now - self::LEEWAY) {
            return 'expired';
        }

        if ($exp - $iat > self::MAX_LIFETIME) {
            return 'lifetime longer than '.self::MAX_LIFETIME.' seconds';
        }

        return new self($payload['sub'], $payload['jti'], $exp);
    }

    /** Strict base64url without padding; null for anything else. */
    private static function base64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return null;
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
