<?php

namespace Insidedigit\ErpLicence\Support;

/**
 * The web address a licence is bound to, in the one form both sides compare.
 *
 * Lower case, no leading `www.`, no port; scheme and sub-path never enter
 * into it. So `https://WWW.StMarys.in:8443/school-erp` and
 * `http://stmarys.in` are the same school, and `localhost` or another
 * domain is a different installation that needs its own licence file.
 *
 * Only ever a host name the browser asked for (or APP_URL on the command
 * line) - never the visitor's IP: a school is used from everywhere.
 */
final class Host
{
    public static function normalise(string $host): string
    {
        $host = strtolower(trim($host));

        // A full URL was given (APP_URL): keep only its host.
        if (str_contains($host, '://')) {
            $host = (string) parse_url($host, PHP_URL_HOST);
        }

        // `[::1]:8000` keeps its brackets; `school.in:8443` loses the port.
        if (preg_match('/^(\[[^\]]+\])(?::\d+)?$/', $host, $m) === 1) {
            $host = $m[1];
        } else {
            $host = (string) preg_replace('/:\d+$/', '', $host);
        }

        return (string) preg_replace('/^www\./', '', rtrim($host, '.'));
    }

    /** The host APP_URL names: what the command line and queue workers use. */
    public static function fromAppUrl(): string
    {
        return self::normalise((string) parse_url((string) config('app.url'), PHP_URL_HOST));
    }
}
