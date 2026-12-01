<?php

// UDP Social — inactivity clean-up for the trial network (try.udp.social)
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\UDP;

use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\User;
use Friendica\Util\DateTimeFormat;

/**
 * Removes trial accounts nobody has used for a while, with an email first. The trial
 * fine print promises exactly this: "Accounts that have not been used for 60 days are
 * removed, and we will email you before that happens."
 *
 * Runs only where BOTH are set (try.udp.social and nowhere else):
 *   udp_join_event.member_links    = true
 *   udp_join_event.inactivity_days > 0      (60 on try)
 * Optional:
 *   udp_join_event.inactivity_warn_days     (default 7: the warning goes out this many days early)
 *   udp_join_event.inactivity_dry_run       (default TRUE: report only; set false to act)
 *
 * Rules, the same for everyone (personal-link joiners included):
 *  - "Last seen" = the later of login_date (any signed-in page view, hourly granularity),
 *    last-activity (also updated by API/app use) and register_date.
 *  - Idle for (days - warn_days): one warning email; pconfig udp_trial_expiry.warned_at.
 *  - Coming back after the warning clears it.
 *  - Removed only when idle >= days AND the warning went out >= warn_days ago, so nobody is
 *    removed without the full notice even if a daily run was missed.
 *  - Removal uses User::remove() (the normal account deletion: federation notices, then
 *    ExpireAndRemoveUsers deletes the data 7 days later).
 *  - The username is released: once the user row is gone, its `userd` entry is deleted so
 *    the name can be registered again.
 *  - Never touched: uid 0, site admins (config.admin_email), groups and other non-normal
 *    page-flags, delegated identities (parent-uid), unverified/blocked/removed/expired users.
 */
class TrialExpiry
{
	const PCAT           = 'udp_trial_expiry';
	const KEY_WARNED_AT  = 'warned_at';
	const KV_RELEASE     = 'udp_trial_expiry_release';

	const DEFAULT_WARN_DAYS = 7;

	public static function days(): int
	{
		return max(0, (int) DI::config()->get('udp_join_event', 'inactivity_days', 0));
	}

	public static function warnDays(): int
	{
		$warn = (int) DI::config()->get('udp_join_event', 'inactivity_warn_days', self::DEFAULT_WARN_DAYS);
		// Keep the warning inside the window and at least one day long.
		return max(1, min($warn, max(1, self::days() - 1)));
	}

	public static function enabled(): bool
	{
		return JoinInvite::enabled() && self::days() > 0;
	}

	public static function configuredDryRun(): bool
	{
		return (bool) DI::config()->get('udp_join_event', 'inactivity_dry_run', true);
	}

	/**
	 * One pass. Returns a report: ['dry_run', 'warned' => [...], 'removed' => [...],
	 * 'cleared' => [...], 'released' => [...], 'errors' => [...]] with nicknames.
	 *
	 * @param bool     $dryRun Report only: no email, no writes.
	 * @param int|null $now    Unix time to evaluate against (testing; default time()).
	 */
	public static function run(bool $dryRun, ?int $now = null): array
	{
		$now    = $now ?? time();
		$report = ['dry_run' => $dryRun, 'warned' => [], 'removed' => [], 'cleared' => [], 'released' => [], 'errors' => []];

		if (!self::enabled()) {
			$report['errors'][] = 'disabled (needs udp_join_event.member_links and inactivity_days > 0)';
			return $report;
		}

		$days     = self::days();
		$warnDays = self::warnDays();
		$admins   = self::adminEmails();

		$users = DBA::select('user', ['uid', 'nickname', 'username', 'email', 'login_date', 'last-activity', 'register_date'], [
			"`uid` > 0 AND (`parent-uid` IS NULL OR `parent-uid` = 0) AND `page-flags` = ? AND `verified`
			 AND NOT `blocked` AND NOT `account_removed` AND NOT `account_expired`",
			User::PAGE_FLAGS_NORMAL,
		]);

		while ($user = DBA::fetch($users)) {
			if (in_array(strtolower(trim($user['email'])), $admins, true)) {
				continue;
			}

			try {
				$uid       = (int) $user['uid'];
				$lastSeen  = self::lastSeen($user);
				$idleDays  = intdiv(max(0, $now - $lastSeen), 86400);
				$warnedAt  = (int) DI::pConfig()->get($uid, self::PCAT, self::KEY_WARNED_AT, 0);
				$entry     = ['uid' => $uid, 'nickname' => $user['nickname'], 'idle_days' => $idleDays];

				if ($warnedAt && $lastSeen > $warnedAt) {
					// Came back after the warning.
					$report['cleared'][] = $entry;
					if (!$dryRun) {
						DI::pConfig()->delete($uid, self::PCAT, self::KEY_WARNED_AT);
					}
					continue;
				}

				if ($warnedAt && $idleDays >= $days && $warnedAt <= $now - $warnDays * 86400) {
					$report['removed'][] = $entry;
					if (!$dryRun) {
						self::remove($user);
					}
					continue;
				}

				if (!$warnedAt && $idleDays >= $days - $warnDays) {
					$removeOn            = $now + $warnDays * 86400;
					$entry['remove_on']  = gmdate('Y-m-d', $removeOn);
					$report['warned'][]  = $entry;
					if (!$dryRun) {
						self::sendWarning($user, $removeOn);
						DI::pConfig()->set($uid, self::PCAT, self::KEY_WARNED_AT, $now);
					}
				}
			} catch (\Throwable $e) {
				$report['errors'][] = $user['nickname'] . ': ' . $e->getMessage();
			}
		}
		DBA::close($users);

		$report['released'] = self::releaseNames($dryRun);

		DI::logger()->notice('UDP trial expiry', [
			'dry_run'  => $dryRun,
			'warned'   => array_column($report['warned'], 'nickname'),
			'removed'  => array_column($report['removed'], 'nickname'),
			'cleared'  => array_column($report['cleared'], 'nickname'),
			'released' => $report['released'],
			'errors'   => $report['errors'],
		]);

		return $report;
	}

	/** The latest sign of use, as a Unix time. */
	public static function lastSeen(array $user): int
	{
		$times = [];
		foreach (['login_date', 'last-activity', 'register_date'] as $field) {
			$value = (string) ($user[$field] ?? '');
			if ($value !== '' && $value > DBA::NULL_DATETIME && $value > DBA::NULL_DATE) {
				$times[] = strtotime($value . (strlen($value) <= 10 ? ' 00:00:00' : '') . ' UTC');
			}
		}
		return $times ? max($times) : 0;
	}

	private static function remove(array $user): void
	{
		User::remove((int) $user['uid']);

		$pending   = self::pendingRelease();
		$pending[] = $user['nickname'];
		DI::keyValue()->set(self::KV_RELEASE, array_values(array_unique($pending)));

		DI::logger()->notice('UDP trial expiry: removed inactive account', ['uid' => $user['uid'], 'nickname' => $user['nickname']]);
	}

	/**
	 * Release the usernames of accounts this job removed, once ExpireAndRemoveUsers has
	 * deleted the user row (about 7 days after removal). Until then the name stays taken.
	 * Only names this job removed are released; other deletions keep Friendica's default.
	 */
	private static function releaseNames(bool $dryRun): array
	{
		$pending  = self::pendingRelease();
		$released = [];
		$left     = [];
		foreach ($pending as $nickname) {
			if (DBA::exists('user', ['nickname' => $nickname])) {
				$left[] = $nickname;
				continue;
			}
			$released[] = $nickname;
			if (!$dryRun) {
				DBA::delete('userd', ['username' => $nickname]);
			}
		}
		if (!$dryRun && $released) {
			DI::keyValue()->set(self::KV_RELEASE, $left);
		}
		return $released;
	}

	private static function pendingRelease(): array
	{
		$list = DI::keyValue()->get(self::KV_RELEASE);
		return is_array($list) ? $list : [];
	}

	private static function adminEmails(): array
	{
		$list = explode(',', (string) DI::config()->get('config', 'admin_email', ''));
		return array_values(array_filter(array_map(fn ($e) => strtolower(trim($e)), $list)));
	}

	private static function sendWarning(array $user, int $removeOn): void
	{
		$sitename = DI::config()->get('config', 'sitename');
		$siteurl  = (string) DI::baseUrl();
		$date     = gmdate('F j, Y', $removeOn);

		$subject  = DI::l10n()->t('Your trial account will be removed on %s', $date);
		$preamble = DI::l10n()->t('Hi %s, we haven\'t seen you on %s in a while.', $user['username'] ?: $user['nickname'], $sitename);
		$body     = DI::l10n()->t(
			"Trial accounts that go %d days without a visit are removed, and yours (%s) is due to be removed on %s.\n\n"
			. "If you'd like to keep it, just sign in before then. That's all it takes. "
			. "If you've forgotten how you signed in, we can email you a sign-in link:\n\n%s/login/email\n\n"
			. "If you're done with the trial, you don't need to do anything. Your posts, photos and connections "
			. "will be deleted, and your username will become available again.\n\n"
			. "Questions? Just reply, or write to notify@udp.social.\n\n— The UDP Team",
			self::days(),
			$user['nickname'],
			$date,
			$siteurl,
		);

		$mail = DI::emailer()
			->newSystemMail()
			->withMessage($subject, $preamble, $body)
			->withRecipient($user['email'])
			->build();
		DI::emailer()->send($mail);
	}
}
