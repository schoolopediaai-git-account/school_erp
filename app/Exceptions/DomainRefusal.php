<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A rule of the school said no.
 *
 * "This section still has students in it", "there is no Casual leave left",
 * "the school is shut that day" - the request was well formed and the caller
 * was allowed to make it; the domain refused it. Always a sentence somebody
 * can read, because both surfaces show it: the screen as a toast, the API as
 * the message of a 422.
 *
 * It extends RuntimeException deliberately. Every Livewire component already
 * catches RuntimeException around a service call, so nothing had to change on
 * the screens - but a bare RuntimeException escaping from anywhere else is a
 * **bug**, and the API renders it as a 500 with a stack trace in the log. That
 * distinction is the whole reason this class exists: without it, a null
 * dereference somewhere deep would be reported to a mobile client as "the
 * school refused your request", and nobody would ever look at it.
 *
 * `field` is set when the refusal belongs to one input, so the API can put it
 * in the errors bag beside the validation failures and a form can highlight
 * the right box.
 */
class DomainRefusal extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $field = null,
        // Not $code: Exception already owns that one, as an int.
        public readonly string $kind = 'domain_refusal',
    ) {
        parent::__construct($message);
    }

    /** The same refusal, said to be about one field. */
    public static function forField(string $field, string $message): self
    {
        return new self($message, $field);
    }
}
