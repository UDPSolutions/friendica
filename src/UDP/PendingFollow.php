<?php

// UDP Social — friend requests that wait for two nodes to be paired
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\UDP;

use Friendica\Core\Protocol;
use Friendica\Core\Worker;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\APContact;
use Friendica\Model\Contact;
use Friendica\Model\User;
use Friendica\Util\DateTimeFormat;
use Friendica\Util\Strings;

/**
 * Asking for someone on an unpaired node only starts the pairing. This remembers who asked
 * for whom, and sends the actual friend requests once the pairing handshake completes.
 *
 * Stored in config: cat=udp_pending_follow, one row per member and handle.
 */
class PendingFollow
{
	const CAT = 'udp_pending_follow';

	/** Seconds a saved request waits for the nodes to be paired. */
	const TTL = 30 * 86400;

	/**
	 * Seconds between the handshake and the first attempt. The accepting node allowlists us
	 * only after our /udp/pair has answered, so an immediate Follow could get a 403.
	 */
	const DELAY = 60;

	/**
	 * Save a friend request. Repeating one restarts its 30 days.
	 *
	 * @return bool False when $handle is not a full user@host handle
	 */
	public static function remember(int $uid, string $handle): bool
	{
		[$nick, $domain] = PairingRequest::parseTarget($handle) ?? ['', ''];
		if (!$uid || $nick === '') {
			return false;
		}

		self::purgeExpired();

		$addr = $nick . '@' . $domain;
		return DI::config()->set(self::CAT, self::key($uid, $addr), json_encode([
			'uid'        => $uid,
			'addr'       => $addr,
			'domain'     => $domain,
			'expires_at' => time() + self::TTL,
		]));
	}

	/**
	 * Queue every friend request saved for $domain. Call once the pairing handshake is done.
	 *
	 * @return int Number of requests queued
	 */
	public static function release(string $domain): int
	{
		self::purgeExpired();

		$queued = 0;
		foreach (self::all() as $key => $saved) {
			if ($saved['domain'] === strtolower($domain)) {
				Worker::add([
					'priority'  => Worker::PRIORITY_HIGH,
					'delayed'   => DateTimeFormat::utc('now + ' . self::DELAY . ' seconds'),
					'dont_fork' => true,
				], 'UdpPendingFollow', $key);
				$queued++;
			}
		}
		return $queued;
	}

	/**
	 * Send one saved friend request (worker context).
	 *
	 * @return bool False when it should be tried again later
	 */
	public static function deliver(string $key): bool
	{
		$saved = self::all()[$key] ?? null;
		if (!$saved) {
			return true;
		}

		$uid  = (int) $saved['uid'];
		$user = User::getById($uid, ['blocked', 'account_removed', 'account_expired']);
		if ($saved['expires_at'] < time() || !$user || $user['blocked'] || $user['account_removed'] || $user['account_expired']) {
			DI::config()->delete(self::CAT, $key);
			return true;
		}

		// Unpaired again in the meantime: stays saved for the next pairing.
		if (!DI::federationGateway()->isAllowedOutbound($saved['domain'])) {
			return true;
		}

		// Network::isUrlAllowed() reads this; it is not set on the command line.
		$_SERVER['SERVER_NAME'] ??= DI::baseUrl()->getHost();

		$public = Contact::getByURL($saved['addr']);
		if (empty($public['url']) || $public['network'] !== Protocol::ACTIVITYPUB) {
			return false;
		}

		$attempted = !empty($saved['attempted']);
		$own       = DBA::selectFirst('contact', [], [
			'uid' => $uid, 'nurl' => Strings::normaliseLink($public['url']), 'self' => false, 'deleted' => false,
		]);
		$following = $own && in_array($own['rel'], [Contact::SHARING, Contact::FRIEND]);

		// The member connected by hand before we got to it.
		if ($following && !$attempted) {
			DI::config()->delete(self::CAT, $key);
			return true;
		}

		$saved['attempted'] = true;
		DI::config()->set(self::CAT, $key, json_encode($saved));

		$started = DateTimeFormat::utcNow();
		if ($following) {
			Protocol::follow($uid, $own, Protocol::ACTIVITYPUB);
		} else {
			$result = Contact::createFromProbeForUser($uid, $public['url']);
			if (!$result['success']) {
				DI::logger()->notice('UDP saved friend request failed', ['uid' => $uid, 'addr' => $saved['addr'], 'message' => $result['message']]);
				return false;
			}
		}

		// Neither call reports a refused Follow; the inbox status does.
		$inbox = APContact::getByURL($public['url'], false)['inbox'] ?? '';
		if (!DBA::exists('inbox-status', ['`url` = ? AND `success` >= ?', $inbox, $started])) {
			DI::logger()->notice('UDP saved friend request not accepted by the other node yet', ['uid' => $uid, 'addr' => $saved['addr']]);
			return false;
		}

		DI::config()->delete(self::CAT, $key);
		DI::logger()->info('UDP saved friend request sent', ['uid' => $uid, 'addr' => $saved['addr']]);
		return true;
	}

	private static function key(int $uid, string $addr): string
	{
		return substr(hash('sha256', $uid . '|' . strtolower($addr)), 0, 40); // config.k is varbinary(50)
	}

	/** @return array<string, array> Saved requests by config key, read from the database */
	private static function all(): array
	{
		$list = [];
		foreach (DBA::selectToArray('config', ['k', 'v'], ['cat' => self::CAT]) as $row) {
			$json  = @unserialize($row['v'], ['allowed_classes' => false]);
			$saved = is_string($json) ? json_decode($json, true) : null;
			if (isset($saved['uid'], $saved['addr'], $saved['domain'], $saved['expires_at'])) {
				$list[$row['k']] = $saved;
			}
		}
		return $list;
	}

	private static function purgeExpired(): void
	{
		foreach (self::all() as $key => $saved) {
			if ($saved['expires_at'] < time()) {
				DI::config()->delete(self::CAT, $key);
			}
		}
	}
}
