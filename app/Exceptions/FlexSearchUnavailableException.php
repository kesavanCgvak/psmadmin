<?php

namespace App\Exceptions;

/**
 * A Flex contact or inventory search did not finish in a way that can prove a record is absent.
 * Callers must not create a contact or inventory model after this exception.
 */
class FlexSearchUnavailableException extends \RuntimeException {}
