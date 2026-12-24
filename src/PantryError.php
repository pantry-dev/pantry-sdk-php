<?php
declare(strict_types=1);

namespace Pantry;

use Exception;

class PantryError extends Exception
{
    public int $status;
    public ?string $errorCode;
    public ?string $requestId;

    public function __construct(string $message, int $status = 0, ?string $code = null, ?string $requestId = null)
    {
        parent::__construct($message, $status);
        $this->status = $status;
        $this->errorCode = $code;
        $this->requestId = $requestId;
    }

    public function code(): ?string
    {
        return $this->errorCode;
    }
}
