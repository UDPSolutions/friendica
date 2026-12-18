<?php

// UDP Social — what to call the audience of a "public" post (Cat2 — new file)
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\UDP;

use Friendica\DI;

/**
 * Friendica calls every unrestricted post "Public", but behind the gateway such a post only reaches
 * the author's neighborhood (compose calls it "Your neighborhood"). Used by the globe icon on posts.
 *
 * A paired node's neighborhood is not ours: it can include nodes we aren't paired with, so it is
 * named after that node. Anything we can't vouch for stays "Public", so a post never sounds more
 * private than it is.
 */
class AudienceLabel
{
	public const PUBLIC = 'public';
	public const OURS   = 'ours';
	public const THEIRS = 'theirs';

	/** The rule on its own, without config or database. */
	public static function kind(bool $gatewayEnabled, bool $isLocal, bool $isPaired): string
	{
		if (!$gatewayEnabled) {
			return self::PUBLIC;
		}
		if ($isLocal) {
			return self::OURS;
		}
		return $isPaired ? self::THEIRS : self::PUBLIC;
	}

	/** Label for an unrestricted (Item::PUBLIC) post by this author. */
	public static function forAuthor(string $authorUrl): string
	{
		static $labels = []; // a timeline asks for the same few nodes again and again

		$host = strtolower((string) parse_url($authorUrl, PHP_URL_HOST));
		if (!isset($labels[$host])) {
			$local = $host !== '' && $host === strtolower(DI::baseUrl()->getHost());
			$kind  = self::kind(
				DI::federationGateway()->isEnabled(),
				$local,
				$host !== '' && !$local && PairingRequest::isPaired($host)
			);

			$labels[$host] = match ($kind) {
				self::OURS   => DI::l10n()->t('Your neighborhood'),
				self::THEIRS => DI::l10n()->t('Neighborhood of %s', $host),
				default      => DI::l10n()->t('Public'),
			};
		}
		return $labels[$host];
	}
}
