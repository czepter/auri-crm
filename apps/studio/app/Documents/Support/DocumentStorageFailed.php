<?php

namespace App\Documents\Support;

use RuntimeException;

// Deliberately no Flysystem UnableTo* exception: Laravel swallows those on a disk with 'throw' => false.
class DocumentStorageFailed extends RuntimeException {}
