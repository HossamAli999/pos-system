<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * A submitted id (contact, account, department, …) belongs to a different
 * business than the user's. Extends HttpException so it renders as a 422 when
 * not caught, while controllers that catch \Exception still report it.
 */
class CrossBusinessReferenceException extends HttpException
{
    public function __construct()
    {
        parent::__construct(422, __('lang_v1.invalid_reference'));
    }
}
