<?php
/*
 * Created on   : Fri Dec 25 2026
 * Author       : Daniel Jörg Schuppelius
 * Author Uri   : https://schuppelius.org
 * Filename     : BodySigningAuthenticationInterface.php
 * License      : MIT License
 * License Uri  : https://opensource.org/license/mit
 */

namespace APIToolkit\Contracts\Interfaces\API;

/**
 * Marker for request-aware authentication whose signature covers the body.
 *
 * getAuthHeadersFor() receives null both for "no body" and for a body the
 * client cannot read before sending (multipart, non-seekable stream). A
 * signature over the empty string would then claim to cover a payload it
 * never saw, so ClientAbstract refuses such a request instead of signing it.
 */
interface BodySigningAuthenticationInterface extends RequestAwareAuthenticationInterface {}
