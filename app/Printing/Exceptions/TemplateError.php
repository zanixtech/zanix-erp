<?php

namespace App\Printing\Exceptions;

use RuntimeException;

/** A print format that can't be rendered; the message names the line and the reason (spec §4.10). */
class TemplateError extends RuntimeException {}
