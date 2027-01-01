<?php

namespace App\Helpers;

use InvalidArgumentException;

/** A reply redirected to an address that FileHelper::isPublicUrl() refuses. */
class PrivateAddressException extends InvalidArgumentException
{
}
