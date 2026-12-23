<?php

namespace Insidedigit\ErpLicence;

use RuntimeException;

/**
 * A licence file this installation will not take, with the one check that
 * failed (`check`) and a sentence the school's administrator can act on
 * (`message`). The sentence never names a web address: the page it lands
 * on is shown to whoever opens the site, and the host is logged instead.
 *
 * Thrown by License::inspect() - on upload, on `license:install`, and when
 * the saved file is read again on every request.
 */
final class LicenseFileRefusal extends RuntimeException
{
    public const FORMAT = 'format';

    public const NO_PUBLIC_KEY = 'no_public_key';

    public const SIGNATURE = 'signature';

    public const DOMAIN = 'domain';

    public const INSTALLATION = 'installation';

    public const STATUS = 'status';

    public const DATE = 'date';

    public function __construct(string $message, public readonly string $check)
    {
        parent::__construct($message);
    }
}
