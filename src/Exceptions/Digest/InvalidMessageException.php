<?php

namespace RSE\Delivra\Exceptions\Digest;

use RSE\Delivra\Exceptions\InApp\InvalidMessageException as InAppInvalidMessageException;

/**
 * Links are shared with bell messages and throw the parent, so catching the parent covers both.
 */
class InvalidMessageException extends InAppInvalidMessageException {}
