<?php

namespace App\Services\Media;

use RuntimeException;

/** The media server refused a file or could not be reached. The message is for the person on the screen. */
class MediaServerException extends RuntimeException {}
