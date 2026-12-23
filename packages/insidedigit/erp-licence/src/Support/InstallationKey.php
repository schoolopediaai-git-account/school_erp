<?php

namespace Insidedigit\ErpLicence\Support;

/**
 * Who this installation is, and the sealed key the school sends to get its
 * licence file.
 *
 * **Install id** - 12 characters, the first 12 of Crockford base32 of
 * `sha256(host + "|" + instance secret raw bytes)`. It changes when either
 * half changes: another web address, or a fresh copy of the ERP (a new
 * secret) at the same address. The secret never leaves the server, so the id
 * gives nothing away and cannot be made up for another server.
 *
 * **Installation key** - `IK1-` + Crockford base32 of
 * `crypto_box_seal({"v":1,"id","host","at"}, curve25519(licence public key))`.
 * Sealed to the License Admin's own key, so only the admin can read which
 * address and id it names - the school copies a key it cannot read, and
 * nobody can hand-edit it into a key for another domain. Sealing is
 * randomised, so the key looks different on every render; every one of them
 * opens to the same id and host.
 */
final class InstallationKey
{
    public const PREFIX = 'IK1-';

    public static function id(string $host, string $secret): string
    {
        return substr(Crockford::encode(hash('sha256', Host::normalise($host).'|'.$secret, true)), 0, 12);
    }

    /**
     * @param  string  $publicKey  the licence Ed25519 public key, raw 32 bytes
     */
    public static function seal(string $id, string $host, string $publicKey, ?int $at = null): string
    {
        $plaintext = (string) json_encode([
            'v' => 1,
            'id' => $id,
            'host' => Host::normalise($host),
            'at' => $at ?? time(),
        ], JSON_UNESCAPED_SLASHES);

        $curve = sodium_crypto_sign_ed25519_pk_to_curve25519($publicKey);

        return self::PREFIX.Crockford::encode(sodium_crypto_box_seal($plaintext, $curve));
    }
}
