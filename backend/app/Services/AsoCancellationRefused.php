<?php

namespace App\Services;

use RuntimeException;

/** Cancelamento de ASO recusado pela regra (código estável para a interface). */
final class AsoCancellationRefused extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
