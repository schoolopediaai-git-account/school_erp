<?php

namespace Insidedigit\ErpLicence\Support;

use Throwable;

/**
 * The Access ID and Access code the License Admin gives a school's
 * administrator, to sign in on /licence and see the installation key.
 *
 * Access ID = the licence id (`SE-CA7N-ADP8-PS73-CJZ7`). Access code =
 * `AC1-` + Crockford base32 of (8-byte nonce || 64-byte Ed25519 detached
 * signature) over the exact string
 * `school-erp-access/1|<ACCESS_ID>|<nonce as 16 lower-hex chars>`.
 *
 * Checked with the licence public key alone - no call out, no database, so
 * it works on an installation that has never been activated. Only the admin's
 * secret key can make a code that verifies, and a code is bound to its
 * Access ID: changing either breaks the signature.
 */
final class AccessCode
{
    public const PREFIX = 'AC1-';

    private const CONTEXT = 'school-erp-access/1';

    /** `se-ca7n-…  ` -> `SE-CA7N-…`, as the admin issued it. */
    public static function normaliseId(string $accessId): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $accessId));
    }

    /**
     * @param  string  $publicKey  the licence Ed25519 public key, raw 32 bytes
     */
    public static function verify(string $accessId, string $code, string $publicKey): bool
    {
        $accessId = self::normaliseId($accessId);
        $code = strtoupper((string) preg_replace('/\s+/', '', $code));

        if ($accessId === '' || strlen($accessId) > 64 || ! str_starts_with($code, self::PREFIX)) {
            return false;
        }

        $bytes = Crockford::decode(substr($code, strlen(self::PREFIX)));

        if ($bytes === null || strlen($bytes) !== 72) {
            return false;
        }

        $nonce = substr($bytes, 0, 8);
        $signature = substr($bytes, 8);

        try {
            return sodium_crypto_sign_verify_detached($signature, self::CONTEXT.'|'.$accessId.'|'.bin2hex($nonce), $publicKey);
        } catch (Throwable) {
            return false;
        }
    }
}
