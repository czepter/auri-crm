<?php

namespace App\Support;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Thrown by settings/owner authorization gates so the HTTP status stays 404
 * while the admin Inertia exception handler can distinguish an access denial
 * from a genuine missing record or asset.
 */
class SettingsAccessDeniedException extends NotFoundHttpException {}
