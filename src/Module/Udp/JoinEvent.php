<?php

// UDP Social — token-gated self-registration: pick a username → account created → signed in right away
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Udp;

use Friendica\App\Arguments;
use Friendica\App\BaseURL;
use Friendica\App\Request;
use Friendica\BaseModule;
use Friendica\Core\Cache\Enum\Duration;
use Friendica\Core\L10n;
use Friendica\Core\Renderer;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\User;
use Friendica\Navigation\SystemMessages;
use Friendica\Security\Authentication;
use Friendica\UDP\ConfigFlag;
use Friendica\UDP\JoinInvite;
use Friendica\Util\Profiler;
use Psr\Log\LoggerInterface;

/**
 * Token-gated self-registration page ("Just try it" / event QR codes).
 *
 * GET  /join?t=TOKEN — renders the sign-up form (or "closed" if token missing/expired)
 * POST /join?t=TOKEN — creates the account, signs the person in, and hands off to
 *                      /firstlogin (set a password or skip). The welcome email carries a
 *                      sign-in link for coming back later; it is not a gate.
 *
 * Configuration keys (set per slot):
 *   udp_join_event.token       — the secret in the link / QR code URL
 *   udp_join_event.expires_at  — unix timestamp after which the form closes (0 = never)
 *   udp_join_event.grant_admin — true = every joiner becomes a node admin (hand-picked
 *                                cohorts only). Default false: NEVER enable on a slot
 *                                whose link is public.
 *   udp_join_event.daily_cap   — max signups per UTC day through /join (default 50)
 *   udp_join_event.per_ip      — max signups per IP per UTC day (default 6: a family on one Wi-Fi)
 *
 * Abuse guards (the token is public once it's in a link): daily cap, per-IP cap, and a
 * honeypot field. They bound the damage — chiefly the welcome emails we'd send to typed-in
 * addresses — rather than stop a determined attacker. Kill switch: clear the token.
 * Counters live in the node cache (APCu on slots), so a container restart resets them.
 *
 * Joiners must confirm they are 18+ and accept the member terms (/tos §1.1: under-18s
 * need a parent's confirmation before approval, which an instant signup can't honour —
 * they use the normal invite path instead).
 */
class JoinEvent extends BaseModule
{
	const DEFAULT_DAILY_CAP = 50;
	const DEFAULT_PER_IP    = 6;

	/** Hidden field real people never see or fill in; bots that fill every input do. */
	const HONEYPOT = 'website';

	private SystemMessages $sysMessages;
	private Authentication $auth;
	private string $remoteAddress;

	/** Submitted values, echoed back into the form after a validation error. */
	private array $form = [];

	public function __construct(
		SystemMessages $sysMessages,
		Authentication $auth,
		L10n $l10n,
		BaseURL $baseUrl,
		Arguments $args,
		LoggerInterface $logger,
		Profiler $profiler,
		\Friendica\Module\Response $response,
		Request $request,
		array $server,
		array $parameters = []
	) {
		parent::__construct($l10n, $baseUrl, $args, $logger, $profiler, $response, $server, $parameters);
		$this->sysMessages   = $sysMessages;
		$this->auth          = $auth;
		$this->remoteAddress = $request->getRemoteAddress();
	}

	protected function post(array $request = []): void
	{
		$inviter = $this->inviter();
		if (!$this->isOpen($request['t'] ?? '', $inviter)) {
			return;
		}
		if ($inviter && JoinInvite::isFull((int) $inviter['uid'])) {
			return; // content() renders the "group is full" state
		}

		self::checkFormSecurityTokenRedirectOnError('/join', 'udp_join_event');

		// Honeypot: drop silently and look like a normal finish, so a bot learns nothing.
		if (trim($request[self::HONEYPOT] ?? '') !== '') {
			$this->logger->notice('udp_join_event: honeypot tripped', ['ip' => $this->remoteAddress]);
			$this->baseUrl->redirect('login');
		}

		if ($this->limitReached()) {
			return; // content() renders the "full for today" state
		}

		$name    = trim($request['username'] ?? '');
		$nickname = strtolower(trim($request['nickname'] ?? ''));
		$email    = strtolower(trim($request['email'] ?? ''));
		$this->form = ['username' => $name, 'nickname' => $nickname, 'email' => $email];

		if (!$name || !$nickname || !$email) {
			$this->sysMessages->addNotice($this->l10n->t('Please fill in your name, a username, and your email address.'));
			return;
		}

		if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
			$this->sysMessages->addNotice($this->l10n->t('That doesn\'t look like a valid email address.'));
			return;
		}

		if (empty($request['adult_terms'])) {
			$this->sysMessages->addNotice($this->l10n->t('Please confirm you\'re 18 or older and agree to the member terms.'));
			return;
		}

		// /join signs people in without proving they own the address, and Friendica treats any
		// account whose email is in config.admin_email as a site admin. So an address that is
		// already on an account (admin or not) must never open a second, instantly signed-in
		// account. Found 2026-11-30: patbotthree joined try with the admin's address and was admin.
		if (DBA::exists('user', ['email' => $email]) || in_array($email, User::getAdminEmailList(), true)) {
			$this->sysMessages->addNotice($this->l10n->t('That email address already has an account here. If it\'s yours, please sign in instead.'));
			return;
		}

		if (DBA::exists('user', ['nickname' => $nickname])) {
			$this->sysMessages->addNotice($this->l10n->t('Someone already has the username "%s". Please try another.', $nickname));
			return;
		}

		// User::create validates the nickname (allowed characters, length, forbidden names)
		// and throws with a readable message.
		try {
			$result = User::create([
				'username'       => $name,
				'nickname'       => $nickname,
				'email'          => $email,
				'verified'       => true,
				'ignore_invites' => true,
			]);
		} catch (\Exception $e) {
			$this->sysMessages->addNotice($e->getMessage());
			return;
		}

		$user = $result['user'];
		$this->countSignup();

		if ($inviter) {
			// Count the join, connect newcomer and inviter, warn the inviter at 15.
			JoinInvite::recordJoin($inviter, (int) $user['uid']);
		}

		if (ConfigFlag::get('udp_join_event', 'grant_admin', false)) {
			$existing  = DI::config()->get('config', 'admin_email', '');
			$adminList = array_filter(array_map('trim', explode(',', $existing)));
			if (!in_array($email, $adminList)) {
				$adminList[] = $email;
				DI::config()->set('config', 'admin_email', implode(',', $adminList));
			}
		}

		$sitename = DI::config()->get('config', 'sitename');
		$siteurl  = (string) DI::baseUrl();

		// Welcome email with a sign-in link for next time. Not a gate: they're signed in below.
		User::sendRegisterOpenEmail(DI::l10n(), $user, $sitename, $siteurl, $result['password']);

		// Sign in now, the same way MagicLogin does, and hand off to /firstlogin.
		$login = DBA::selectFirst(
			'user',
			['uid', 'username', 'nickname', 'email', 'theme', 'password', 'prvkey',
			 'timezone', 'register_date', 'page-flags', 'pwdreset_time', 'language'],
			['uid' => $user['uid']]
		);
		if (!DBA::isResult($login)) {
			// Account exists but we can't sign in here; the emailed link still works.
			$this->sysMessages->addInfo($this->l10n->t('Your account is ready. Check your email for a sign-in link.'));
			$this->baseUrl->redirect('login');
		}

		DI::session()->set('magic_login', true);
		$this->auth->setForUser($login, true, false);
		$this->baseUrl->redirect('firstlogin');
	}

	protected function content(array $request = []): string
	{
		$token   = $request['t'] ?? '';
		$inviter = $this->inviter();

		if (!$this->isOpen($token, $inviter)) {
			return Renderer::replaceMacros(Renderer::getMarkupTemplate('udp/join_event.tpl'), [
				'$state'    => 'closed',
				'$sitename' => DI::config()->get('config', 'sitename'),
			]);
		}

		if ($inviter && JoinInvite::isFull((int) $inviter['uid'])) {
			return Renderer::replaceMacros(Renderer::getMarkupTemplate('udp/join_event.tpl'), [
				'$state'        => 'group_full',
				'$sitename'     => DI::config()->get('config', 'sitename'),
				'$inviter_name' => $inviter['username'],
				'$invite_max'   => JoinInvite::max(),
			]);
		}

		if ($this->limitReached()) {
			return Renderer::replaceMacros(Renderer::getMarkupTemplate('udp/join_event.tpl'), [
				'$state'    => 'full',
				'$sitename' => DI::config()->get('config', 'sitename'),
			]);
		}

		return Renderer::replaceMacros(Renderer::getMarkupTemplate('udp/join_event.tpl'), [
			'$state'               => 'open',
			'$sitename'            => DI::config()->get('config', 'sitename'),
			'$hostname'            => DI::baseUrl()->getHost(),
			'$token'               => $token,
			'$action'              => $inviter
				? '/join/' . rawurlencode($inviter['nickname'])
				: '/join?t=' . rawurlencode($token),
			'$inviter_name'        => $inviter['username'] ?? '',
			'$fine_print'          => (string) DI::config()->get('udp_join_event', 'fine_print', ''),
			'$form_security_token' => self::getFormSecurityToken('udp_join_event'),
			'$v_username'          => $this->form['username'] ?? '',
			'$v_nickname'          => $this->form['nickname'] ?? '',
			'$v_email'             => $this->form['email'] ?? '',
			'$honeypot'            => self::HONEYPOT,
			// Anonymous visitors never get notices via the ping poll; render them inline
			// like /register does, or validation errors are invisible.
			'$notices'             => $this->sysMessages->flushNotices(),
		]);
	}

	// ── Abuse guards ──────────────────────────────────────────────────────────

	private function dayKey(): string
	{
		return 'udp_join_event:day:' . gmdate('Ymd');
	}

	private function ipKey(): string
	{
		// Hashed so raw visitor IPs never sit in the cache.
		return 'udp_join_event:ip:' . gmdate('Ymd') . ':' . hash('sha256', $this->remoteAddress);
	}

	private function limitReached(): bool
	{
		$dailyCap = (int) DI::config()->get('udp_join_event', 'daily_cap', self::DEFAULT_DAILY_CAP);
		$perIp    = (int) DI::config()->get('udp_join_event', 'per_ip', self::DEFAULT_PER_IP);

		$day = (int) (DI::cache()->get($this->dayKey()) ?? 0);
		$ip  = (int) (DI::cache()->get($this->ipKey()) ?? 0);

		if ($day >= $dailyCap || $ip >= $perIp) {
			$this->logger->notice('udp_join_event: signup limit reached', [
				'day' => $day, 'daily_cap' => $dailyCap, 'ip_count' => $ip, 'per_ip' => $perIp,
			]);
			return true;
		}
		return false;
	}

	private function countSignup(): void
	{
		foreach ([$this->dayKey(), $this->ipKey()] as $key) {
			DI::cache()->set($key, (int) (DI::cache()->get($key) ?? 0) + 1, Duration::DAY * 2);
		}
	}

	/**
	 * Open when the slot's join token is configured and not expired, and the visitor has
	 * either the token or a valid personal invite link (/join/{nickname}). Clearing the
	 * token is the kill switch for both.
	 */
	private function isOpen(string $token, ?array $inviter = null): bool
	{
		$expected   = (string) DI::config()->get('udp_join_event', 'token', '');
		$expires_at = (int) DI::config()->get('udp_join_event', 'expires_at', 0);

		if ($expected === '' || ($expires_at !== 0 && time() >= $expires_at)) {
			return false;
		}
		return $inviter !== null || ($token !== '' && hash_equals($expected, $token));
	}

	/** The member behind a personal invite link (/join/{from}), if any and if enabled. */
	private function inviter(): ?array
	{
		$from = (string) ($this->parameters['from'] ?? '');
		return $from !== '' ? JoinInvite::inviter($from) : null;
	}
}
