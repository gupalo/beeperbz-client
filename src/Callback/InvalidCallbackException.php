<?php

declare(strict_types=1);

namespace Gupalo\BeeperbzClient\Callback;

use Gupalo\BeeperbzClient\Exception\BeeperbzException;

/** Never carries the secret, the signature or the body in its message. */
final class InvalidCallbackException extends BeeperbzException
{
}
