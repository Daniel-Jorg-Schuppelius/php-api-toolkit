# Changelog

Changes that callers notice. Older releases: see the
[tags on GitHub](https://github.com/daniel-jorg-schuppelius/php-api-toolkit/tags).

## 2.15.0 (2026-12-27)

- `ApiException::report()` returns `false`. Laravel's exception handler took the exception for
  self-reporting, because the logging trait accepts every method name, and failed with a
  `ReflectionException`. Applications no longer need to map the exception to another class.

## 2.14.0 (2026-12-25)

### Requirements

- PHP 8.2 or later. 8.1 was allowed until now but never worked: `php-error-toolkit` needs 8.2.
- PHP 8.6 is allowed.
- `php-error-toolkit` 2.9 or later.
- The extensions ctype, dom, json and mbstring and the directly used PSR and Guzzle
  packages are declared.

### Credentials stay with their host

- A request to a host other than the base URL is sent without authentication headers and
  without secret default headers or parameters. Allow a second host with
  `addTrustedOrigin()`.
- Redirects to another host: `GET` and `HEAD` follow with neutral headers only, other
  methods throw `RedirectRefusedException`, as does every redirect from https to http. An
  injected Guzzle client gets this through `RedirectGuard::stack()`.
- Secrets are removed from logged headers, URLs, parameters, bodies and error texts. Add
  your own names with `addSensitiveHeader()` and `addSensitiveParam()`.
- Logged stack traces show no argument values.
- Uploaded files are logged as `[file, N bytes]`, never with their content.
- An unexpected answer of an OAuth2 token endpoint is logged without its content.

### OAuth2

- `OAuth2AuthorizationCodeGrant::generateState()` and `verifyState()`.
- `getAuthorizationUrl()` rejects a PKCE verifier that violates RFC 7636 and extra
  parameters named `client_id`, `response_type` or `state`.
- `OAuth2BearerAuthentication` takes an optional refresh lock (`TokenRefreshLockInterface`,
  `FileRefreshLock`).
- `refresh()` returns `false` on any failure instead of hiding the original 401 behind
  another exception.
- A damaged token file counts as "no token". A token with an unreadable expiry counts as
  expired.
- `pollForToken()` ends after 15 minutes when the server names no lifetime.

### Reading responses

- A value of the wrong type sets a nullable property to `null` and throws
  `UnexpectedValueException` for a required one. Until now it was a `TypeError`.
- A response can no longer set `entityName` or `valueClassName`.
- An entity created without data leaves nullable enums and IDs at `null`. They used to
  carry the first enum case, ID 0 or a random GUID, and `toArray()` sent them.
- `new Address()` is a German address, no longer an Afghan one. `isValidZip()`,
  `getFormattedZip()`, `getGermanState()` and `getFullAddress()` work without a zip code.

### Pagination

- `PagedEndpointAbstract::loadPage()` can be overridden to pass on the total or the
  last-page flag of the API (`OffsetPage`).
- The paginators throw `RuntimeException` when a page, cursor or link repeats, or when the
  result ends before the announced total or last page.
- `isTruncated()` tells whether `maxPages` cut the result. The generator of `searchAll()`
  returns `false` in that case.
- `LinkHeader` follows RFC 8288: commas inside URLs and several `rel` values work.

### Cache, transport, rate limit

- `Psr16ResponseCache` keys entries by absolute URL, query, headers and credentials, and
  respects `no-store`, `private`, `no-cache` and `Vary: *`. Existing entries are not reused.
- `Psr18Transport` throws `InvalidArgumentException` for options a PSR-18 client cannot
  carry (multipart, cookies, proxy, client certificate, `verify`). They were dropped
  silently. Timeouts are still up to the PSR-18 client.
- A rejected TLS certificate is not retried.
- A rate-limit reset header only sets the waiting time when the response is a 429 or the
  budget is used up.
- `HmacAuthentication` signs the final URL including the query, and form bodies.
