<?php

namespace App\Media\Support;

use RuntimeException;

/** `vipsheader` could not read the source — the file is not an image this libvips build can decode. */
class UnreadableImageException extends RuntimeException {}
