<?php

namespace Friendica\UDP\Federation;

use Friendica\Object\Search\ContactResult;
use Friendica\Network\HTTPException\ForbiddenException;
use Friendica\Object\Search\ResultList;
use Friendica\Util\HTTPSignature;

/**
 * Applies the UDP allowlist to higher-level objects before any outbound probe
 * or connection is attempted. All domain checks delegate to Gateway; this class
 * only handles parsing and collection filtering.
 */
class Filter
{
	public function __construct(private Gateway $gateway)
	{
	}

	/**
	 * True if the host of a fully-qualified URL is on the allowlist.
	 */
	public function allowsUrl(string $url): bool
	{
		$domain = parse_url($url, PHP_URL_HOST) ?? '';
		return $this->gateway->isAllowedOutbound($domain);
	}

	/**
	 * True if the domain half of a handle (user@domain or @user@domain) is on the allowlist.
	 * Falls back to allowsUrl() when the input looks like an HTTP URL.
	 */
	public function allowsHandle(string $handle): bool
	{
		$handle = ltrim($handle, '@');

		if (str_starts_with($handle, 'http://') || str_starts_with($handle, 'https://')) {
			return $this->allowsUrl($handle);
		}

		// user@domain.tld
		$parts = explode('@', $handle, 2);
		if (count($parts) === 2 && !empty($parts[1])) {
			return $this->gateway->isAllowedOutbound($parts[1]);
		}

		// No domain extractable — treat as local/safe.
		return true;
	}

	/**
	 * Remove ContactResult entries whose URL domain is not on the allowlist.
	 * Other result types are passed through unchanged.
	 */
	public function filterContactResults(ResultList $results): ResultList
	{
		$filtered = [];
		foreach ($results->getResults() as $result) {
			if (!($result instanceof ContactResult)) {
				$filtered[] = $result;
				continue;
			}
			if ($this->allowsUrl((string) $result->getUrl())) {
				$filtered[] = $result;
			}
		}

		$count = count($filtered);
		return new ResultList($results->getStart(), $count, $count, $filtered);
	}

	/**
	 * Remove URLs from a bulk list whose domain is not on the allowlist.
	 * Used by the contact-import path before handing off to AddContact.
	 */
	public function filterUrls(array $urls): array
	{
		return array_values(array_filter($urls, fn(string $url) => $this->allowsUrl($url)));
	}

	/**
	 * AP actor/object GET endpoints are fetched unsigned during initial contact
	 * discovery, so we cannot gate them by HTTP signature without breaking all
	 * inbound contact lookups. Left as a no-op; the allowlist is enforced on
	 * outbound delivery (ActivityPub/Delivery.php) and inbound AP activities
	 * (ActivityPub/Receiver.php) instead.
	 */
	public function checkInboundFetch(array $server): void
	{
	}

	/**
	 * Gate AP *content* endpoints (outbox, objects, featured, followers, following):
	 * require a valid HTTP signature whose signer is on the allowlist. Unsigned or
	 * non-allowlisted requests get 403 (surface I-4).
	 *
	 * Unlike the actor document (checkInboundFetch, left open for discovery), nothing
	 * legitimate fetches these unsigned: Friendica and Mastodon sign every fetch with
	 * the user's or the instance actor's key. The keyId host is screened first, so a
	 * non-allowlisted signer never triggers an outbound key fetch.
	 */
	public function checkInboundContentFetch(array $server): void
	{
		$keyIdHost = '';
		if (preg_match('/keyId="([^"]+)"/', $server['HTTP_SIGNATURE'] ?? '', $matches)) {
			$keyIdHost = parse_url($matches[1], PHP_URL_HOST) ?? '';
		}
		// Throws 403 for unsigned (empty host) or non-allowlisted; no-op when the gateway is off.
		$this->gateway->checkInbound($keyIdHost);
		if (!$this->gateway->isEnabled()) {
			return;
		}

		$signer = HTTPSignature::getSigner('', $server);
		$this->gateway->checkInbound($signer ? (parse_url($signer, PHP_URL_HOST) ?? '') : '');
		if ($signer && PersonAccess::isPaused($signer)) {
			throw new ForbiddenException();
		}
	}

	/**
	 * WebFinger is never HTTP-signed, so we cannot gate it by allowlist without
	 * breaking all inbound contact lookups. Left as a no-op; discovery protection
	 * is handled at the Mastodon API search and profile-page layers instead.
	 */
	public function checkInboundWebFinger(array $server): void
	{
	}
}
