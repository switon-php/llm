<?php

declare(strict_types=1);

namespace Switon\Llm\Exception;

/**
 * Raised when the socket transport fails before a complete HTTP response is received.
 *
 * @see \Switon\Llm\Http\Client
 */
class HttpTransportException extends HttpException
{
}
