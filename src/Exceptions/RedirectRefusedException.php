<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : RedirectRefusedException.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace APIToolkit\Exceptions;

/** A server redirect was not followed because it would have carried the request to a party it is not meant for. */
class RedirectRefusedException extends ApiException {}
