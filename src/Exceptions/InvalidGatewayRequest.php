<?php

namespace CashierCore\Exceptions;

use RuntimeException;

/**
 * The gateway rejected a request because it was invalid or the account is not allowed to make it
 * (as opposed to a card decline, which is reported through ChargeResult).
 */
class InvalidGatewayRequest extends RuntimeException
{
    public ?string $errorCode = null;

    public array $response = [];

    public static function fromResponse(string $gateway, ?string $code, ?string $message, array $response = []): static
    {
        $exception = new static("{$gateway}: ".($message ?: 'request rejected').($code !== null ? " ({$code})" : ''));
        $exception->errorCode = $code;
        $exception->response = $response;

        return $exception;
    }
}
