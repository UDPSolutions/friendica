<?php

// SPDX-FileCopyrightText: 2026 UDP Solutions, LLC
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Security;

use Friendica\App\Request;
use Friendica\Core\Cache\Capability\ICanCache;
use Friendica\Core\Lock\Capability\ICanLock;
use Friendica\Database\Database;
use Psr\Log\LoggerInterface;

/**
 * Attempt limits for password logins and for the forms that email a reset or sign-in link.
 *
 * Added after the 2026-12-24..26 password guessing and reset flood from a single address.
 *
 * - The per-address limit does the everyday work.
 * - The per-account login limit is for guessing spread over many addresses. It is higher than
 *   one address can reach in the same hour (10 per window, at most 5 windows, web and API =
 *   100), so a single attacker can't lock the owner out. While it applies, "Email me a sign-in link" still works.
 * - Attempts refused by a limit are not counted, so a block always ends on time.
 * - If the cache is unavailable, attempts are allowed: a cache fault must not lock everybody out.
 */
class UdpThrottle
{
	const LOGIN_PER_IP         = 10;
	const LOGIN_IP_WINDOW      = 900;
	const LOGIN_PER_ACCOUNT    = 120;
	const LOGIN_ACCOUNT_WINDOW = 3600;

	/** Requests to /lostpass and /login/email together. */
	const MAIL_PER_IP      = 20;
	const MAIL_PER_ACCOUNT = 5;
	const MAIL_WINDOW      = 3600;

	/** Separate address counters, so a phone app with an old password can't block the web login. */
	const CHANNEL_WEB = 'web';
	const CHANNEL_API = 'api';

	private ICanCache $cache;
	private ICanLock $lock;
	private Database $dba;
	private LoggerInterface $logger;
	private string $remoteAddress;

	public function __construct(ICanCache $cache, ICanLock $lock, Database $dba, LoggerInterface $logger, Request $request)
	{
		$this->cache         = $cache;
		$this->lock          = $lock;
		$this->dba           = $dba;
		$this->logger        = $logger;
		$this->remoteAddress = $request->getRemoteAddress();
	}

	/**
	 * Call before checking a password.
	 */
	public function isLoginBlocked(string $login, string $channel = self::CHANNEL_WEB): bool
	{
		$byIp      = $this->count($this->loginIpKey($channel)) >= self::LOGIN_PER_IP;
		$byAccount = !$byIp && $this->count($this->loginAccountKey($login)) >= self::LOGIN_PER_ACCOUNT;

		if ($byIp || $byAccount) {
			$this->logger->warning('udp_throttle: login refused', ['by' => $byIp ? 'address' : 'account', 'channel' => $channel, 'ip' => $this->remoteAddress]);
			return true;
		}
		return false;
	}

	/**
	 * Call after a wrong password or an unknown account.
	 */
	public function countFailedLogin(string $login, string $channel = self::CHANNEL_WEB): void
	{
		$this->take($this->loginIpKey($channel), self::LOGIN_PER_IP, self::LOGIN_IP_WINDOW);
		$this->take($this->loginAccountKey($login), self::LOGIN_PER_ACCOUNT, self::LOGIN_ACCOUNT_WINDOW);
	}

	/**
	 * Count a request to a form that emails a link. False when this address has sent too many.
	 */
	public function allowMailRequest(): bool
	{
		$allowed = $this->take('mail:ip:' . $this->addressId(), self::MAIL_PER_IP, self::MAIL_WINDOW);
		if (!$allowed) {
			$this->logger->warning('udp_throttle: link email request refused', ['by' => 'address', 'ip' => $this->remoteAddress]);
		}
		return $allowed;
	}

	/**
	 * Count a link email to an account. False when the account was sent too many. Don't tell
	 * the visitor: only accounts that exist can reach this limit.
	 */
	public function allowMailToAccount(int $uid): bool
	{
		$allowed = $this->take('mail:uid:' . $uid, self::MAIL_PER_ACCOUNT, self::MAIL_WINDOW);
		if (!$allowed) {
			$this->logger->warning('udp_throttle: link email refused', ['by' => 'account', 'uid' => $uid, 'ip' => $this->remoteAddress]);
		}
		return $allowed;
	}

	private function loginIpKey(string $channel): string
	{
		return 'login:' . $channel . ':ip:' . $this->addressId();
	}

	/**
	 * One counter per account, whichever of its names was typed. Names without an account are
	 * counted too, so reaching the limit doesn't reveal which accounts exist.
	 */
	private function loginAccountKey(string $login): string
	{
		$user = $this->dba->selectFirst('user', ['uid'], ['`email` = ? OR `username` = ? OR `nickname` = ?', $login, $login, $login]);
		if (!empty($user['uid'])) {
			return 'login:uid:' . $user['uid'];
		}
		return 'login:name:' . hash('sha256', strtolower($login));
	}

	/**
	 * Hashed, so visitor addresses never sit in the cache. IPv6 is counted per /64, because one
	 * connection usually controls a whole /64.
	 */
	private function addressId(): string
	{
		$address = $this->remoteAddress;
		$packed  = @inet_pton($address);
		if ($packed !== false && strlen($packed) === 16) {
			$address = bin2hex(substr($packed, 0, 8));
		}
		return hash('sha256', $address);
	}

	private function count(string $key): int
	{
		return $this->read($key)['n'];
	}

	/**
	 * Add one to a counter unless it is full. The window starts at the first attempt.
	 *
	 * @return bool False when the counter was already full
	 */
	private function take(string $key, int $max, int $window): bool
	{
		$lockName = 'udp_throttle:' . hash('sha256', $key);
		$locked   = false;
		try {
			// Parallel requests must not overwrite each other's count.
			$locked = $this->lock->acquire($lockName, 3, 30);
		} catch (\Throwable $e) {
			$this->logger->warning('udp_throttle: no lock, counting anyway', ['error' => $e->getMessage()]);
		}

		try {
			$entry = $this->read($key);
			if ($entry['n'] >= $max) {
				return false;
			}
			$until = $entry['until'] ?: time() + $window;
			$this->cache->set('udp_throttle:' . $key, ['n' => $entry['n'] + 1, 'until' => $until], max(1, $until - time()));
		} catch (\Throwable $e) {
			$this->logger->error('udp_throttle: could not count', ['error' => $e->getMessage()]);
		} finally {
			if ($locked) {
				try {
					$this->lock->release($lockName);
				} catch (\Throwable $e) {
					$this->logger->warning('udp_throttle: could not release lock', ['error' => $e->getMessage()]);
				}
			}
		}
		return true;
	}

	/**
	 * @return array{n: int, until: int}
	 */
	private function read(string $key): array
	{
		try {
			$entry = $this->cache->get('udp_throttle:' . $key);
		} catch (\Throwable $e) {
			$this->logger->error('udp_throttle: could not read', ['error' => $e->getMessage()]);
			$entry = null;
		}
		if (!is_array($entry) || !isset($entry['n'], $entry['until']) || $entry['until'] <= time()) {
			return ['n' => 0, 'until' => 0];
		}
		return $entry;
	}
}
