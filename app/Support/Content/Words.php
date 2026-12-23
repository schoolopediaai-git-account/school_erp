<?php

namespace App\Support\Content;

use Attribute;

/**
 * Marks a constant whose strings are screen words, shown through `__($label)`.
 *
 * A constant cannot call `__()`, so `content:scan` - which reads the literal
 * first argument of every `__('…')` - never saw these labels, and the school
 * could not find them on Settings → Content. Put `#[Words]` on the constant
 * and the scanner files every sentence in it: the values, and string keys
 * that read as words (not codes such as `fees.collect` or `paid`).
 *
 * The display side must still pass each label through `__()`; this only
 * makes sure the string is in the list to be reworded.
 */
#[Attribute(Attribute::TARGET_CLASS_CONSTANT)]
final class Words {}
