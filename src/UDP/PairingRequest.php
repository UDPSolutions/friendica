<?php

// UDP Social — send node-pairing requests to other nodes, and tell admins about incoming ones
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\UDP;

use Friendica\DI;
use Friendica\Model\User;
use Friendica\Network\HTTPClient\Client\HttpClientRequest;

class PairingRequest
{
	/** Most "someone wants to pair" emails sent per UTC day; /udp/pair-request is public. */
	const MAX_NOTICES_PER_DAY = 10;

	/** Seconds before a repeated request from the same domain is emailed again. */
	const RENOTIFY_AFTER = 86400;

	/** Seconds a pairing token stays valid. The emails and pages say "7 days". */
	const TOKEN_TTL = 7 * 86400;

	/**
	 * Create a pairing token on this node.
	 *
	 * @param array $extra Stored along with it: multi_use, sent_to
	 */
	public static function createToken(array $extra = []): string
	{
		$token = bin2hex(random_bytes(24)); // 48 hex chars — fits config.k (varbinary(50))
		DI::config()->set('udp_pair', $token, json_encode([
			'domain'     => DI::baseUrl()->getHost(),
			'expires_at' => time() + self::TOKEN_TTL,
		] + $extra));
		return $token;
	}

	/**
	 * True once the handshake with $domain is done. A domain that was only added to our own
	 * allowlist (manual add, bulk import) has no shared secret yet.
	 */
	public static function isPaired(string $domain): bool
	{
		return DI::config()->get('udp_shared_secret', $domain)
			&& DI::federationGateway()->isAllowedOutbound($domain);
	}

	/** True while a request we sent to $domain can still be accepted. */
	public static function isWaiting(string $domain): bool
	{
		foreach (self::tokensSentTo($domain) as $data) {
			if (($data['expires_at'] ?? 0) > time()) {
				return true;
			}
		}
		return false;
	}

	/** @return array<string, array> Token data by token */
	private static function tokensSentTo(string $domain): array
	{
		$tokens = [];
		foreach (DI::dba()->selectToArray('config', ['k', 'v'], ['cat' => 'udp_pair']) as $row) {
			$json = @unserialize($row['v'], ['allowed_classes' => false]);
			$data = is_string($json) ? json_decode($json, true) : null;
			if (($data['sent_to'] ?? '') === $domain) {
				$tokens[$row['k']] = $data;
			}
		}
		return $tokens;
	}

	/**
	 * Split "@user@host", "user@host" or "host" into [user, host]. Null when it is none of these.
	 */
	public static function parseTarget(string $target): ?array
	{
		$target = ltrim(preg_replace('/^acct:/i', '', trim($target)), '@');
		$parts  = explode('@', $target);

		if (count($parts) > 2) {
			return null;
		}

		$host = strtolower(array_pop($parts));
		$user = $parts[0] ?? '';

		if (!self::isValidHostname($host) || ($parts && !preg_match('/^[\w.\-]{1,64}$/', $user))) {
			return null;
		}

		return [$user, $host];
	}

	public static function isValidHostname(string $domain): bool
	{
		return strlen($domain) <= 253
			&& (bool) preg_match('/^(?:[a-zA-Z0-9](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}$/D', $domain);
	}

	/**
	 * Create a pairing token here and deliver it to the other node's /udp/pair-request.
	 *
	 * @return string|null Null on success, otherwise a translated reason
	 */
	public static function send(string $targetDomain, string $requesterHandle, string $targetHandle): ?string
	{
		$replaced = array_keys(self::tokensSentTo($targetDomain));
		$token    = self::createToken(['sent_to' => $targetDomain]);

		$error = null;
		try {
			$result = DI::httpClient()->post(
				'https://' . $targetDomain . '/udp/pair-request',
				json_encode([
					'requesting_domain' => DI::baseUrl()->getHost(),
					'pairing_token'     => $token,
					'context'           => [
						'requester_handle' => $requesterHandle,
						'target_handle'    => $targetHandle,
					],
				]),
				['Content-Type' => 'application/json'],
				30,
				HttpClientRequest::ACTIVITYPUB
			);
			$response = json_decode($result->getBodyString(), true);
			if (!empty($response['error'])) {
				$error = DI::l10n()->t('%s rejected the pairing request: %s', $targetDomain, $response['error']);
			} elseif (!$result->isSuccess() || empty($response['success'])) {
				$error = DI::l10n()->t('Could not send a pairing request to %s. It may be offline, or it may not be a UDP Social node.', $targetDomain);
			}
		} catch (\Throwable $e) {
			DI::logger()->notice('UDP pairing request failed', ['domain' => $targetDomain, 'error' => $e->getMessage()]);
			$error = DI::l10n()->t('Could not reach %s. The pairing request was not sent.', $targetDomain);
		}

		// The other node keeps one request per domain, so a new one makes the old tokens useless.
		foreach ($error === null ? $replaced : [$token] as $unused) {
			DI::config()->delete('udp_pair', $unused);
		}

		return $error;
	}

	/**
	 * Email this node's admins about an incoming pairing request, within the daily cap.
	 *
	 * @param array $previous The request this one replaces, if any
	 * @return int Time of the last notice for this domain (0 = none), to store with the request
	 */
	public static function notifyAdmins(string $domain, string $requesterHandle, string $targetHandle, array $previous): int
	{
		$notifiedAt = (int) ($previous['notified_at'] ?? 0);
		if ($notifiedAt > time() - self::RENOTIFY_AFTER) {
			return $notifiedAt;
		}

		$today         = gmdate('Y-m-d');
		[$day, $count] = array_pad(explode(':', (string) DI::config()->get('udp_pair_notice', 'sent', '')), 2, 0);
		$count         = $day === $today ? (int) $count : 0;
		if ($count >= self::MAX_NOTICES_PER_DAY) {
			DI::logger()->notice('UDP pairing notice skipped, daily cap reached', ['domain' => $domain]);
			return $notifiedAt;
		}
		DI::config()->set('udp_pair_notice', 'sent', $today . ':' . ($count + 1));

		// The sender is unauthenticated: only repeat names that look like handles.
		$isHandle = fn (string $h): bool => (bool) preg_match('/^@?[\w.\-]{1,64}(@[A-Za-z0-9.\-]{1,253})?$/D', $h);
		$who      = $isHandle($requesterHandle) && $isHandle($targetHandle)
			? DI::l10n()->t('%s on %s wants to connect with %s.', $requesterHandle, $domain, $targetHandle)
			: DI::l10n()->t('Someone on %s wants to connect with your community.', $domain);

		$sent = self::mailAdmins(
			DI::l10n()->t('%s wants to connect with your community', $domain),
			$who,
			DI::l10n()->t(
				"If you accept, people on both communities will be able to follow each other. The request is valid for 7 days.\n\nReview it here:\n%s",
				(string) DI::baseUrl() . '/admin/node-pair'
			)
		);

		return $sent ? time() : $notifiedAt;
	}

	/**
	 * Send one email per admin address (config.admin_email may be a comma-separated list).
	 *
	 * @return int Number of emails accepted for sending
	 */
	public static function mailAdmins(string $subject, string $preamble, string $body): int
	{
		$sent = 0;
		foreach (array_unique(array_filter(User::getAdminEmailList())) as $address) {
			try {
				$mail = DI::emailer()
					->newSystemMail()
					->withMessage($subject, $preamble, $body)
					->withRecipient($address)
					->build();
				$sent += DI::emailer()->send($mail) ? 1 : 0;
			} catch (\Throwable $e) {
				DI::logger()->warning('UDP admin email failed', ['error' => $e->getMessage()]);
			}
		}
		return $sent;
	}
}
