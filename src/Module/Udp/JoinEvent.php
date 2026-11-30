<?php

// UDP Social — token-gated self-registration: pick a username → account created → signed in right away
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Udp;

use Friendica\App\Arguments;
use Friendica\App\BaseURL;
use Friendica\BaseModule;
use Friendica\Core\L10n;
use Friendica\Core\Renderer;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\User;
use Friendica\Navigation\SystemMessages;
use Friendica\Security\Authentication;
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
 *
 * Joiners must confirm they are 18+ and accept the member terms (/tos §1.1: under-18s
 * need a parent's confirmation before approval, which an instant signup can't honour —
 * they use the normal invite path instead).
 */
class JoinEvent extends BaseModule
{
	private SystemMessages $sysMessages;
	private Authentication $auth;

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
		array $server,
		array $parameters = []
	) {
		parent::__construct($l10n, $baseUrl, $args, $logger, $profiler, $response, $server, $parameters);
		$this->sysMessages = $sysMessages;
		$this->auth        = $auth;
	}

	protected function post(array $request = []): void
	{
		if (!$this->isOpen($request['t'] ?? '')) {
			return;
		}

		self::checkFormSecurityTokenRedirectOnError('/join', 'udp_join_event');

		$name     = trim($request['username'] ?? '');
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

		if (DI::config()->get('udp_join_event', 'grant_admin', false)) {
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
		$token = $request['t'] ?? '';

		if (!$this->isOpen($token)) {
			return Renderer::replaceMacros(Renderer::getMarkupTemplate('udp/join_event.tpl'), [
				'$state'    => 'closed',
				'$sitename' => DI::config()->get('config', 'sitename'),
			]);
		}

		return Renderer::replaceMacros(Renderer::getMarkupTemplate('udp/join_event.tpl'), [
			'$state'               => 'open',
			'$sitename'            => DI::config()->get('config', 'sitename'),
			'$hostname'            => DI::baseUrl()->getHost(),
			'$token'               => $token,
			'$form_security_token' => self::getFormSecurityToken('udp_join_event'),
			'$v_username'          => $this->form['username'] ?? '',
			'$v_nickname'          => $this->form['nickname'] ?? '',
			'$v_email'             => $this->form['email'] ?? '',
		]);
	}

	private function isOpen(string $token): bool
	{
		$expected   = DI::config()->get('udp_join_event', 'token', '');
		$expires_at = (int) DI::config()->get('udp_join_event', 'expires_at', 0);

		return $token && $expected && hash_equals($expected, $token)
			&& ($expires_at === 0 || time() < $expires_at);
	}
}
