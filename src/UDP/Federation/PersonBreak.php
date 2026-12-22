<?php

// UDP Social — "Take a break": one member pauses contact with one other person
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\UDP\Federation;

use Friendica\DI;
use Friendica\Model\Contact;
use Friendica\Model\User;
use Friendica\Util\Strings;

/**
 * Personal counterpart of PersonAccess::LEVEL_PAUSED, which the admin sets for a whole node.
 * Unlike Friendica's Block it keeps the friendship and is undone without a new friend request.
 *
 * While a break is on, neither side gets the other's posts, comments, reactions or messages,
 * old posts are hidden from both, and the other person can't open the member's profile.
 * The other person may be on this node or on another one. Their node is told through
 * PersonAccess::sync(), because it decides which of its members get a post.
 *
 * Stored in config, so checks need no query while nobody is on a break:
 *   udp_breaks.<uid>          JSON list of normalised profile URLs this member paused
 *   udp_peer_breaks.<domain>  JSON {<our nickname>: [<profile URLs on that domain>]}
 */
class PersonBreak
{
	/** Did this member take a break from that person? */
	public static function isOn(int $uid, string $url): bool
	{
		return $url !== '' && in_array(Strings::normaliseLink($url), self::ownList($uid), true);
	}

	/** Is a break on between the two, whoever started it? */
	public static function between(int $uid, string $url): bool
	{
		return $uid > 0 && $url !== '' && in_array(Strings::normaliseLink($url), self::urls($uid), true);
	}

	public static function set(int $uid, string $url, bool $on): void
	{
		$url  = Strings::normaliseLink($url);
		$list = array_values(array_diff(self::ownList($uid), [$url]));
		if ($on) {
			$list[] = $url;
		}

		if ($list) {
			DI::config()->set('udp_breaks', (string) $uid, json_encode($list));
		} else {
			DI::config()->delete('udp_breaks', (string) $uid);
		}
	}

	/** @return string[] Everyone this member is on a break with, whoever started it */
	public static function urls(int $uid): array
	{
		$local = DI::config()->get('udp_breaks') ?: [];
		$peers = DI::config()->get('udp_peer_breaks') ?: [];
		if ($uid <= 0 || (!$local && !$peers)) {
			return [];
		}

		$nick = User::getById($uid, ['nickname'])['nickname'] ?? '';
		$urls = self::ownList($uid);
		if ($nick === '') {
			return $urls;
		}

		$me = self::localUrl($nick);
		foreach ($local as $otherUid => $json) {
			if ((int) $otherUid !== $uid && in_array($me, self::decode($json), true)) {
				$other = User::getById((int) $otherUid, ['nickname'])['nickname'] ?? '';
				if ($other !== '') {
					$urls[] = self::localUrl($other);
				}
			}
		}
		foreach ($peers as $json) {
			$urls = array_merge($urls, self::decode($json)[$nick] ?? []);
		}

		return array_values(array_unique($urls));
	}

	/** @return int[] Public contact ids for urls(), to leave out of timelines and threads */
	public static function contactIds(int $uid): array
	{
		$urls = self::urls($uid);
		return $urls ? array_map('intval', array_column(Contact::selectToArray(['id'], ['uid' => 0, 'nurl' => $urls]), 'id')) : [];
	}

	/** @param array $receivers as built by Receiver::getReceivers(), keyed by uid */
	public static function withoutReceivers(array $receivers, string $actor): array
	{
		foreach (array_keys($receivers) as $uid) {
			if (self::between((int) $uid, $actor)) {
				unset($receivers[$uid]);
			}
		}
		return $receivers;
	}

	/**
	 * Breaks our members took from people on $domain, in the form its node stores them.
	 *
	 * @return array<string, string[]> our members' profile URLs by nickname on $domain
	 */
	public static function forNode(string $domain): array
	{
		$breaks = [];
		foreach (DI::config()->get('udp_breaks') ?: [] as $uid => $json) {
			foreach (self::decode($json) as $url) {
				if (strcasecmp(parse_url($url, PHP_URL_HOST) ?: '', $domain) !== 0) {
					continue;
				}
				$nick = User::getById((int) $uid, ['nickname'])['nickname'] ?? '';
				if ($nick !== '') {
					$breaks[basename(parse_url($url, PHP_URL_PATH) ?: '')][] = self::localUrl($nick);
				}
			}
		}
		return $breaks;
	}

	/** Store the list another node sent. A node can only speak for its own members. */
	public static function storeFromNode(string $node, array $breaks): void
	{
		$clean = [];
		foreach ($breaks as $nick => $urls) {
			foreach (is_array($urls) ? $urls : [] as $url) {
				if (is_string($url) && strcasecmp(parse_url($url, PHP_URL_HOST) ?: '', $node) === 0) {
					$clean[(string) $nick][] = Strings::normaliseLink($url);
				}
			}
		}

		if ($clean) {
			DI::config()->set('udp_peer_breaks', $node, json_encode($clean));
		} else {
			DI::config()->delete('udp_peer_breaks', $node);
		}
	}

	private static function ownList(int $uid): array
	{
		return self::decode(DI::config()->get('udp_breaks', (string) $uid));
	}

	private static function decode($json): array
	{
		return json_decode((string) $json, true) ?: [];
	}

	private static function localUrl(string $nick): string
	{
		return Strings::normaliseLink(DI::baseUrl() . '/profile/' . $nick);
	}
}
