<?php

namespace App\Exceptions;

use Exception;

/**
 * A payroll rule the user can fix (e.g. no employee has a salary yet); its
 * message is shown to them as is.
 */
class PayrollException extends Exception
{
}
