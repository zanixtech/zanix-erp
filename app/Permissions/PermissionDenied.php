<?php

namespace App\Permissions;

use Illuminate\Auth\Access\AuthorizationException;

/** Refused by a permission. The message says what is missing and who can grant it (spec §4.10). */
class PermissionDenied extends AuthorizationException {}
