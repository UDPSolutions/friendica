<?php

// UDP Social — what people on a connected node may see and do here
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\UDP\Federation;

use Friendica\Core\Worker;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\Contact;
use Friendica\Model\User;
use Friendica\Network\HTTPClient\Client\HttpClientRequest;
use Friendica\Util\Strings;

/**
 * The allowlist (Gateway) decides which nodes are connected at all. This narrows it:
 *
 *   per node:   who on that node may open our members' profile pages (PROFILES_*)
 *   per person: follow the node's rule, always/never see profiles, or PAUSED
 *
 * PAUSED is a full embargo between one remote person and everyone here. We drop what they
 * send (Receiver, Item::isValid) and refuse their visits. Our own posts need the other
 * node's help: it gets one copy in a shared inbox and picks the readers itself. So we send
 * it the list of paused members (sync), and it skips them (withoutPausedMembers).
 *
 * Stored in config, one JSON value per domain:
 *   udp_person_access.<domain>  our settings: {profiles, people: {<nurl>: <level>}, synced}
 *   udp_peer_paused.<domain>    nicknames of OUR members that <domain> has paused
 */
class PersonAccess
{
	public const PROFILES_FRIENDS  = 'friends';
	public const PROFILES_EVERYONE = 'everyone';
	public const PROFILES_CHOSEN   = 'chosen';

	public const LEVEL_DEFAULT    = 'default';
	public const LEVEL_PROFILE    = 'profile';
	public const LEVEL_NO_PROFILE = 'no_profile';
	public const LEVEL_PAUSED     = 'paused';

	public const PROFILE_MODES = [self::PROFILES_FRIENDS, self::PROFILES_EVERYONE, self::PROFILES_CHOSEN];
	public const LEVELS        = [self::LEVEL_DEFAULT, self::LEVEL_PROFILE, self::LEVEL_NO_PROFILE, self::LEVEL_PAUSED];

	private const SIGNATURE_MAX_AGE = 300;

	/**
	 * The profile rule on its own, without database or session.
	 *
	 * @param bool $connected    the visitor follows this member, with the member's approval
	 * @param bool $friendsOnly  the member chose to be seen by friends only (seenByFriendsOnly)
	 */
	public static function allowsProfile(string $mode, string $level, bool $connected, bool $friendsOnly): bool
	{
		if (in_array($level, [self::LEVEL_PAUSED, self::LEVEL_NO_PROFILE], true)) {
			return false;
		}
		if ($connected && $mode !== self::PROFILES_CHOSEN) {
			return true;
		}
		// The admin sets the limit. A member can be stricter, never more open.
		if ($friendsOnly && !$connected) {
			return false;
		}
		return $level === self::LEVEL_PROFILE || $mode === self::PROFILES_EVERYONE;
	}

	/** @return array{profiles: string, people: array<string, string>, synced: bool} */
	public static function settings(string $domain): array
	{
		$data = json_decode((string) DI::config()->get('udp_person_access', strtolower($domain)), true) ?: [];
		return [
			'profiles' => in_array($data['profiles'] ?? '', self::PROFILE_MODES, true) ? $data['profiles'] : self::PROFILES_FRIENDS,
			'people'   => $data['people'] ?? [],
			'synced'   => $data['synced'] ?? true,
		];
	}

	/** @param array<string, string> $people level by profile URL */
	public static function save(string $domain, string $profiles, array $people): void
	{
		$old   = self::settings($domain);
		$clean = [];
		foreach ($people as $url => $level) {
			if (in_array($level, self::LEVELS, true) && $level !== self::LEVEL_DEFAULT && self::host($url) === strtolower($domain)) {
				$clean[Strings::normaliseLink($url)] = $level;
			}
		}

		$settings = [
			'profiles' => in_array($profiles, self::PROFILE_MODES, true) ? $profiles : self::PROFILES_FRIENDS,
			'people'   => $clean,
			'synced'   => $old['synced'] && self::pausedIn($old['people']) === self::pausedIn($clean),
		];
		self::store($domain, $settings);
	}

	public static function level(string $url): string
	{
		$host = self::host($url);
		if ($host === '' || $host === DI::baseUrl()->getHost()) {
			return self::LEVEL_DEFAULT;
		}
		return self::settings($host)['people'][Strings::normaliseLink($url)] ?? self::LEVEL_DEFAULT;
	}

	public static function isPaused(string $url): bool
	{
		return self::level($url) === self::LEVEL_PAUSED;
	}

	/**
	 * True when every one of these contacts is paused, by the admin or through a break with
	 * the sending member, so a delivery has nobody left to reach.
	 */
	public static function allPaused(array $contactIds, int $uid): bool
	{
		$contactIds = array_filter($contactIds);
		if (!$contactIds) {
			return false;
		}
		$contacts = Contact::selectToArray(['url'], ['id' => $contactIds]);
		foreach ($contacts as $contact) {
			if (!self::isPaused($contact['url']) && !PersonBreak::between($uid, $contact['url'])) {
				return false;
			}
		}
		return (bool) $contacts;
	}

	/**
	 * May whoever is looking open this member's profile pages?
	 *
	 * @param array $owner owner-view record of the member
	 */
	public static function mayView(array $owner): bool
	{
		if (!DI::userSession()->isAuthenticated()) {
			return self::visitorMayView($owner);
		}
		// Logged in here: everyone may, except someone this member is taking a break from.
		return !PersonBreak::isOn((int) ($owner['uid'] ?? 0), (string) DI::userSession()->getMyUrl());
	}

	/**
	 * May the visitor from another node, if any, open this member's profile pages?
	 * Only identities proven through OpenWebAuth or an HTTP signature count: `my_url` alone
	 * can come from an unchecked ?zrl= parameter.
	 *
	 * @param array $owner owner-view record of the member
	 */
	public static function visitorMayView(array $owner): bool
	{
		$visitorId = DI::userSession()->getRemoteUserId();
		if (!$visitorId || empty($owner['uid'])) {
			return false;
		}

		$visitor = Contact::getById($visitorId, ['id', 'url', 'nurl', 'blocked']);
		if (empty($visitor['url']) || $visitor['blocked']) {
			return false;
		}

		$host = self::host($visitor['url']);
		if ($host === '' || !DI::federationGateway()->isAllowedOutbound($host)) {
			return false;
		}

		// A member's own block or break beats whatever the admin allows.
		if (Contact\User::isBlocked($visitor['id'], $owner['uid']) || PersonBreak::isOn($owner['uid'], $visitor['url'])) {
			return false;
		}

		$connected = DBA::exists('contact', [
			'uid'     => $owner['uid'],
			'nurl'    => $visitor['nurl'],
			'rel'     => [Contact::FOLLOWER, Contact::FRIEND],
			'self'    => false,
			'pending' => false,
			'blocked' => false,
		]);
		$friendsOnly = self::seenByFriendsOnly($owner['uid']) || ($owner['page-flags'] ?? 0) == User::PAGE_FLAGS_PRVGROUP;

		return self::allowsProfile(self::settings($host)['profiles'], self::level($visitor['url']), $connected, $friendsOnly);
	}

	/**
	 * The member's own setting (Settings → Account → Security and Privacy). It is separate from
	 * `hidewall`, which is about anonymous visitors and on for every new member, so it says
	 * nothing about what the member wants signed-in people on connected nodes to see.
	 */
	public static function seenByFriendsOnly(int $uid): bool
	{
		return DI::pConfig()->get($uid, 'udp', 'connected_profile') === self::PROFILES_FRIENDS;
	}

	public static function setSeenByFriendsOnly(int $uid, bool $friendsOnly): void
	{
		if ($friendsOnly) {
			DI::pConfig()->set($uid, 'udp', 'connected_profile', self::PROFILES_FRIENDS);
		} else {
			DI::pConfig()->delete($uid, 'udp', 'connected_profile');
		}
	}

	/** True when the pairing handshake with this URL's node is done, so it runs UDP too. */
	public static function isPairedUrl(string $url): bool
	{
		$host = self::host($url);
		return $host !== '' && DI::config()->get('udp_shared_secret', $host)
			&& DI::federationGateway()->isAllowedOutbound($host);
	}

	/** Link to a profile on a paired node that signs the local member in there as a visitor. */
	public static function signedInLink(string $profileUrl, string $destination = ''): string
	{
		return 'magic?owa=1&bdest=' . bin2hex($destination ?: $profileUrl) . '&addr=' . urlencode($profileUrl);
	}

	/**
	 * The list for $domain changed: tell it now, and keep trying in the background if it fails.
	 *
	 * @return bool false when the node has not confirmed yet
	 */
	public static function announce(string $domain): bool
	{
		$settings           = self::settings($domain);
		$settings['synced'] = false;
		self::store($domain, $settings);

		if (self::sync($domain)) {
			return true;
		}
		if (DI::config()->get('udp_shared_secret', $domain)) {
			Worker::add(Worker::PRIORITY_MEDIUM, 'UdpPersonAccessSync', $domain);
		}
		return false;
	}

	/**
	 * Tell the other node which of its members are paused here, by the admin or by a member.
	 *
	 * @return bool false when the node did not confirm
	 */
	public static function sync(string $domain): bool
	{
		$secret = DI::config()->get('udp_shared_secret', $domain);
		if (!$secret) {
			return false;
		}

		$paused = [];
		foreach (self::pausedIn(self::settings($domain)['people']) as $url) {
			$paused[] = basename(parse_url($url, PHP_URL_PATH) ?? '');
		}

		$body = json_encode([
			'node'   => DI::baseUrl()->getHost(),
			'ts'     => time(),
			'paused' => $paused,
			'breaks' => PersonBreak::forNode($domain),
		]);
		try {
			$result = DI::httpClient()->post(
				'https://' . $domain . '/udp/person-access',
				$body,
				['Content-Type' => 'application/json', 'X-UDP-Sig' => self::sign($body, $secret)],
				10,
				HttpClientRequest::ACTIVITYPUB
			);
			$response = json_decode($result->getBodyString(), true);
			$ok       = $result->isSuccess() && !empty($response['success']);
		} catch (\Throwable $e) {
			DI::logger()->notice('UDP person access sync failed', ['domain' => $domain, 'error' => $e->getMessage()]);
			$ok = false;
		}

		$settings           = self::settings($domain);
		$settings['synced'] = $ok;
		self::store($domain, $settings);
		return $ok;
	}

	/** Handle a list sent by sync() on another node. False when it isn't genuine. */
	public static function receive(string $body, string $signature): bool
	{
		$data = json_decode($body, true);
		$node = strtolower((string) ($data['node'] ?? ''));
		if ($node === '' || !is_array($data['paused'] ?? null) || abs(time() - (int) ($data['ts'] ?? 0)) > self::SIGNATURE_MAX_AGE) {
			return false;
		}

		$secret = DI::config()->get('udp_shared_secret', $node);
		if (!$secret || !hash_equals(self::sign($body, $secret), $signature)) {
			return false;
		}

		$nicknames = array_values(array_filter($data['paused'], 'is_string'));
		DI::config()->set('udp_peer_paused', $node, json_encode($nicknames));
		PersonBreak::storeFromNode($node, is_array($data['breaks'] ?? null) ? $data['breaks'] : []);
		return true;
	}

	/**
	 * Drop local members that the actor's node has paused from a list of receivers.
	 *
	 * @param array $receivers as built by Receiver::getReceivers(), keyed by uid
	 */
	public static function withoutPausedMembers(array $receivers, string $actor): array
	{
		$host      = self::host($actor);
		$nicknames = $host === '' ? [] : (json_decode((string) DI::config()->get('udp_peer_paused', $host), true) ?: []);
		if (!$nicknames) {
			return $receivers;
		}
		foreach (DBA::selectToArray('user', ['uid'], ['nickname' => $nicknames]) as $user) {
			unset($receivers[$user['uid']]);
		}
		return $receivers;
	}

	/**
	 * Has the node of this author paused our member $uid? withoutPausedMembers() covers messages
	 * addressed to our members; this covers copies made here, like the original post that gets
	 * added to complete a thread when someone else comments on it.
	 */
	public static function isPausedBy(int $uid, string $authorUrl): bool
	{
		return $uid > 0 && !self::withoutPausedMembers([$uid => true], $authorUrl);
	}

	/** @return string[] */
	private static function pausedIn(array $people): array
	{
		$paused = array_keys($people, self::LEVEL_PAUSED, true);
		sort($paused);
		return $paused;
	}

	private static function store(string $domain, array $settings): void
	{
		DI::config()->set('udp_person_access', strtolower($domain), json_encode($settings));
	}

	private static function sign(string $body, string $secret): string
	{
		return hash_hmac('sha256', 'person-access|' . $body, $secret);
	}

	private static function host(string $url): string
	{
		return strtolower(parse_url($url, PHP_URL_HOST) ?: '');
	}
}
