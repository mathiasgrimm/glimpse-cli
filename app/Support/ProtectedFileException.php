<?php

namespace MathiasGrimm\GlimpseCli\Support;

use MathiasGrimm\GlimpsePhp\ApiException;

/**
 * A refusal to touch a file. It knows the path, so that the message about
 * it is not printed into that very file when the output is redirected there.
 */
final class ProtectedFileException extends ApiException
{
    public function __construct(string $message, public readonly string $path)
    {
        parent::__construct($message);
    }
}
