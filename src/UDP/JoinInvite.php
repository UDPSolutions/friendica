<?php

// UDP Social — personal invite links (try.udp.social): /join/{nickname}
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\UDP;

use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\Contact;
use Friendica\Model\User;
use Friendica\Util\Strings;

/**
 * Personal invite links. Enabled per slot with udp_join_event.member_links = true
 * (try.udp.social). Instead of emailing a typed-in address (an abuse vector on a public
 * node), each member gets a link to share themselves: {baseurl}/join/{nickname}.
 *
 * When someone joins through it:
 *  - the inviter's "joined" count goes up (pconfig udp_join_invite.joined);
 *  - the newcomer follows the inviter, and the inviter's side auto-approves with
 *    follow-back (see consumePreapproval, called from Contact::addRelationship), so both
 *    start out connected;
 *  - at invite_warn_at joins (default 15) the inviter gets a "your group is growing" email;
 *  - at invite_max joins (default 20) the link stops accepting new people.
 *
 * Joins through a personal link still count against /join's daily and per-IP caps.
 */
class JoinInvite
{
	const PCAT            = 'udp_join_invite';
	const KEY_JOINED      = 'joined';
	const KEY_PREAPPROVED = 'preapproved';
	const KEY_WARNED      = 'warned';

	const DEFAULT_WARN_AT = 15;
	const DEFAULT_MAX     = 20;

	public static function enabled(): bool
	{
		return (bool) DI::config()->get('udp_join_event', 'member_links', false);
	}

	public static function warnAt(): int
	{
		return (int) DI::config()->get('udp_join_event', 'invite_warn_at', self::DEFAULT_WARN_AT);
	}

	public static function max(): int
	{
		return (int) DI::config()->get('udp_join_event', 'invite_max', self::DEFAULT_MAX);
	}

	public static function linkFor(string $nickname): string
	{
		return (string) DI::baseUrl() . '/join/' . rawurlencode($nickname);
	}

	/**
	 * The inviter behind a personal link, or null if the link is not usable
	 * (feature off, unknown/removed/blocked account).
	 */
	public static function inviter(string $nickname): ?array
	{
		if (!self::enabled() || $nickname === '') {
			return null;
		}
		$user = DBA::selectFirst('user', ['uid', 'nickname', 'username', 'email', 'language'], [
			'nickname'        => strtolower($nickname),
			'verified'        => true,
			'blocked'         => false,
			'account_removed' => false,
			'account_expired' => false,
		]);
		return DBA::isResult($user) ? $user : null;
	}

	public static function joinedCount(int $uid): int
	{
		return (int) DI::pConfig()->get($uid, self::PCAT, self::KEY_JOINED, 0);
	}

	public static function isFull(int $uid): bool
	{
		return self::joinedCount($uid) >= self::max();
	}

	/**
	 * Record a join through $inviter's link, start the mutual connection, and send the
	 * warning email when the count reaches warnAt. Never throws: the account is already
	 * created, so a failure here must not break signup.
	 */
	public static function recordJoin(array $inviter, int $inviteeUid): void
	{
		try {
			$uid   = (int) $inviter['uid'];
			$count = self::joinedCount($uid) + 1;
			DI::pConfig()->set($uid, self::PCAT, self::KEY_JOINED, $count);

			$inviterOwner = User::getOwnerDataById($uid);
			$inviteeOwner = User::getOwnerDataById($inviteeUid);
			if (!empty($inviterOwner['url']) && !empty($inviteeOwner['url'])) {
				// Pre-approve BEFORE following: the follow can be processed right away.
				$list   = self::preapproved($uid);
				$list[] = Strings::normaliseLink($inviteeOwner['url']);
				DI::pConfig()->set($uid, self::PCAT, self::KEY_PREAPPROVED, array_values(array_unique($list)));

				Contact::createFromProbeForUser($inviteeUid, $inviterOwner['url']);

				// Same-node follows are processed in this request; finish the pair now.
				// (If the inviter's side arrives later, Contact::addRelationship finishes it.)
				self::makeMutual($uid, $inviteeUid);
			}

			if ($count >= self::warnAt() && !DI::pConfig()->get($uid, self::PCAT, self::KEY_WARNED)) {
				self::sendWarning($inviter, $count);
				DI::pConfig()->set($uid, self::PCAT, self::KEY_WARNED, true);
			}

			DI::logger()->info('UDP invite link join', ['inviter' => $uid, 'invitee' => $inviteeUid, 'count' => $count]);
		} catch (\Throwable $e) {
			DI::logger()->warning('UDP invite link join bookkeeping failed', ['inviter' => $inviter['uid'] ?? 0, 'error' => $e->getMessage()]);
		}
	}

	/**
	 * Called from Contact::addRelationship when a follow request arrives for $uid.
	 * True (and the entry is removed) if $url joined through $uid's personal link.
	 */
	public static function consumePreapproval(int $uid, string $url): bool
	{
		if (!self::enabled()) {
			return false;
		}
		$list = self::preapproved($uid);
		$nurl = Strings::normaliseLink($url);
		if (!in_array($nurl, $list, true)) {
			return false;
		}
		DI::pConfig()->set($uid, self::PCAT, self::KEY_PREAPPROVED, array_values(array_diff($list, [$nurl])));
		return true;
	}

	/**
	 * Mark inviter and invitee as mutual connections (FRIEND, not pending) on both sides.
	 *
	 * Both are local users of this node, so there is no remote party to negotiate with.
	 * Introduction::confirm() alone is not enough: local contacts carry network=dfrn, and
	 * confirm() only promotes to FRIEND / sends the follow-back on its ActivityPub branch,
	 * which left inviter=FOLLOWER and invitee=pending SHARING (found 2026-11-30 on try).
	 * Idempotent; returns the number of contact rows that exist and were set.
	 */
	public static function makeMutual(int $inviterUid, int $inviteeUid): int
	{
		$inviterOwner = User::getOwnerDataById($inviterUid);
		$inviteeOwner = User::getOwnerDataById($inviteeUid);
		if (empty($inviterOwner['url']) || empty($inviteeOwner['url'])) {
			return 0;
		}

		$fields = ['rel' => Contact::FRIEND, 'pending' => false, 'writable' => true, 'blocked' => false];
		$done   = 0;
		foreach ([[$inviterUid, $inviteeOwner['url']], [$inviteeUid, $inviterOwner['url']]] as [$uid, $url]) {
			$condition = ['uid' => $uid, 'nurl' => Strings::normaliseLink($url), 'self' => false];
			if (DBA::exists('contact', $condition)) {
				Contact::update($fields, $condition);
				$done++;
			}
		}
		DI::logger()->info('UDP invite link: mutual connection', ['inviter' => $inviterUid, 'invitee' => $inviteeUid, 'rows' => $done]);
		return $done;
	}

	/** Local user id behind a profile URL on this node, or 0. */
	public static function localUid(string $url): int
	{
		return User::getIdForURL($url);
	}

	private static function preapproved(int $uid): array
	{
		$list = DI::pConfig()->get($uid, self::PCAT, self::KEY_PREAPPROVED, []);
		return is_array($list) ? $list : [];
	}

	private static function sendWarning(array $inviter, int $count): void
	{
		$sitename = DI::config()->get('config', 'sitename');
		$max      = self::max();

		$subject  = DI::l10n()->t('Your group is growing!');
		$preamble = DI::l10n()->t('%d people have joined %s through your invite link. Thank you for bringing them!', $count, $sitename);
		$body     = DI::l10n()->t(
			"Trial accounts can bring up to %d people, so you have room for %d more.\n\n"
			. "If your group is ready for a network of its own, with your own name and your own rules, "
			. "you can start one here:\n\nhttps://udp.social/bees\n\n"
			. "Questions? Just reply, or write to notify@udp.social.\n\n— The UDP Team",
			$max,
			max(0, $max - $count),
		);

		$mail = DI::emailer()
			->newSystemMail()
			->withMessage($subject, $preamble, $body)
			->withRecipient($inviter['email'])
			->build();
		DI::emailer()->send($mail);
	}
}
