<?php

namespace Jiannius\Autocount\Exceptions;

/**
 * Autocount answered, and said `Status: Fail`.
 *
 * The message is Autocount's own `Message`, unchanged. Usually Autocount ran (or
 * declined to run) the request and told us so. Not when the message reports a SQL or
 * connection failure: a write may then have got part-way, so read the record back
 * before sending it again.
 *
 * The short name of this class is a contract with consumers; do not rename it.
 */
class AutocountRefused extends \Exception
{
}
