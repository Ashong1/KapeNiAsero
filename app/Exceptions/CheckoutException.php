<?php

namespace App\Exceptions;

/**
 * A checkout that cannot go ahead for a reason the cashier should see.
 */
class CheckoutException extends \RuntimeException
{
}
