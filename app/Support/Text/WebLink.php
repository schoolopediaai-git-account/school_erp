<?php

namespace App\Support\Text;

use App\Exceptions\DomainRefusal;
use Illuminate\Support\Str;

/**
 * A web address somebody pasted - a video under a homework, a form under a
 * notice.
 *
 * People paste "youtube.com/watch?v=…" without the scheme, so https:// is
 * put in front of it rather than the link refused; anything that still is not
 * an address, or is longer than the 500 the column holds, is refused on the
 * field. One answer for every record that carries a link.
 */
final class WebLink
{
    public const MAX = 500;

    /** The link as stored, or null for an empty box. */
    public static function normalise(mixed $given, string $field = 'link_url'): ?string
    {
        $link = trim((string) $given) ?: null;

        if ($link === null) {
            return null;
        }

        if (! Str::startsWith(Str::lower($link), ['http://', 'https://'])) {
            $link = 'https://'.$link;
        }

        if (mb_strlen($link) > self::MAX || filter_var($link, FILTER_VALIDATE_URL) === false) {
            throw DomainRefusal::forField($field, __('That link does not look like a web address.'));
        }

        return $link;
    }
}
