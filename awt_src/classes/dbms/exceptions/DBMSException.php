<?php

namespace dbms\exceptions;

use exception\ExceptionBase;
use Throwable;

class DBMSException extends ExceptionBase
{
    private readonly string $detail;

    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null)
    {
        $this->detail = $message;
        parent::__construct($previous);
        $this->code = $code;
    }

    public function buildMessage(): string
    {
        return (new \ReflectionClass($this))->getShortName() . ': ' . $this->detail;
    }
}
