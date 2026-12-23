<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * One row of an import sheet that was set aside, and why - "Gender "Mle" is
 * not on the Genders list." The message goes into the "Why not imported"
 * column of the "Not imported" workbook (NotImported) as it is, so it is
 * always a sentence the office can act on. Several problems are one per
 * line; the workbook joins them with "; ".
 */
class RowNotImported extends RuntimeException {}
