<?php

namespace Insidedigit\ErpLicence\Http;

use Illuminate\Contracts\Session\Session;

/**
 * The school's licence administrator, signed in on /licence with the Access
 * ID and Access code the License Admin gave them.
 *
 * Deliberately not a user: there is no row in `users`, no guard, no
 * abilities. It is two values in the session - the Access ID and the time of
 * the last page - and it opens exactly one thing, the installation key and
 * the licence upload on /licence. It ends on sign-out, after an upload that
 * activates the licence, and after 60 minutes without a page.
 */
final class LicenceAdminSession
{
    public const IDLE_SECONDS = 3600;

    private const ACCESS_ID = 'erp_licence.access_id';

    private const SEEN_AT = 'erp_licence.seen_at';

    /** Set when accessId() has just ended an idle session: the page says so once. */
    public bool $timedOut = false;

    public function __construct(private readonly Session $session) {}

    /** A new session id, so a session fixed before sign-in is worth nothing after it. */
    public function start(string $accessId): void
    {
        $this->session->migrate(true);
        $this->session->put(self::ACCESS_ID, $accessId);
        $this->session->put(self::SEEN_AT, now()->getTimestamp());
    }

    /**
     * The Access ID signed in, or null. An idle session ends here; a live one
     * is kept alive by being asked.
     */
    public function accessId(): ?string
    {
        $id = $this->session->get(self::ACCESS_ID);
        $seen = $this->session->get(self::SEEN_AT);

        if (! is_string($id) || ! is_int($seen)) {
            return null;
        }

        if (now()->getTimestamp() - $seen > self::IDLE_SECONDS) {
            $this->end();
            $this->timedOut = true;

            return null;
        }

        $this->session->put(self::SEEN_AT, now()->getTimestamp());

        return $id;
    }

    public function end(): void
    {
        $this->session->forget([self::ACCESS_ID, self::SEEN_AT]);
        $this->session->migrate(true);
    }
}
