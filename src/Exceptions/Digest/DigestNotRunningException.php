<?php

namespace RSE\Delivra\Exceptions\Digest;

/**
 * Reported, never thrown: lines are waiting and the app does not run delivra:digest-send.
 */
class DigestNotRunningException extends DigestException {}
