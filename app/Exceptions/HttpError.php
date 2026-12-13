<?php

namespace App\Exceptions;

use RuntimeException;

/** Galat yang pesannya aman ditampilkan ke pengguna, dengan kode status HTTP. */
class HttpError extends RuntimeException
{
    public function __construct(public readonly int $status, string $message)
    {
        parent::__construct($message);
    }
}
