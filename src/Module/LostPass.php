<?php

// Copyright (C) 2010-2024, the Friendica project
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module;

use Friendica\App\Arguments;
use Friendica\App\BaseURL;
use Friendica\BaseModule;
use Friendica\Core\Renderer;
use Friendica\Database\DBA;
use Friendica\Model\User;
use Friendica\Security\UdpThrottle;
use Friendica\Util\DateTimeFormat;
use Friendica\Util\Strings;
use Friendica\Navigation\SystemMessages;
use Friendica\Core\Config\Capability\IManageConfigValues;
use Friendica\Core\L10n;
use Friendica\Util\Emailer;
use Friendica\Util\Profiler;
use Psr\Log\LoggerInterface;

/**
 * Lost password module
 *
 * This module handles password reset functionality for users who have forgotten their passwords.
 */
final class LostPass extends BaseModule
{
	const RESEND_INTERVAL = '2 minutes';

	private SystemMessages $sysMessages;
	private IManageConfigValues $config;
	private Emailer $emailer;
	private UdpThrottle $throttle;

	/**
	 * Initialize the module
	 *
	 * @param L10n $l10n
	 * @param BaseURL $baseUrl
	 * @param Arguments $args
	 * @param LoggerInterface $logger
	 * @param Profiler $profiler
	 * @param Response $response
	 * @param SystemMessages $sysMessages
	 * @param IManageConfigValues $config
	 * @param Emailer $emailer
	 * @param UdpThrottle $throttle
	 * @param array $server
	 * @param array $parameters
	 */
	public function __construct(L10n $l10n, BaseURL $baseUrl, Arguments $args, LoggerInterface $logger, Profiler $profiler, Response $response, SystemMessages $sysMessages, IManageConfigValues $config, Emailer $emailer, UdpThrottle $throttle, array $server, array $parameters = [])
	{
		parent::__construct($l10n, $baseUrl, $args, $logger, $profiler, $response, $server, $parameters);

		$this->sysMessages = $sysMessages;
		$this->config      = $config;
		$this->emailer     = $emailer;
		$this->throttle    = $throttle;
	}

	/**
	 * Handle POST requests for password reset form submission
	 *
	 * @param array $request
	 * @return void
	 */
	protected function post(array $request = [])
	{
		self::checkFormSecurityTokenRedirectOnError('lostpass', 'lostpass');

		$loginame = trim($request['login-name'] ?? '');
		if (!$loginame) {
			$this->baseUrl->redirect('lostpass');
		}

		if (!$this->throttle->allowMailRequest()) {
			$this->sysMessages->addNotice($this->l10n->t('Too many requests. Please wait an hour and try again.'));
			$this->baseUrl->redirect('login');
		}

		// uid 0 is the internal system account. It has no mailbox and must never get a token.
		$condition = ['(`email` = ? OR `nickname` = ?) AND `uid` != 0 AND `verified` AND NOT `blocked` AND NOT `account_removed` AND NOT `account_expired`', $loginame, $loginame];
		$user      = DBA::selectFirst('user', ['uid', 'username', 'nickname', 'email', 'language', 'pwdreset_time'], $condition);
		if (DBA::isResult($user) && !empty($user['email'])) {
			$recent = !empty($user['pwdreset_time']) && $user['pwdreset_time'] > DateTimeFormat::utc('now - ' . self::RESEND_INTERVAL);
			if (!$recent && $this->throttle->allowMailToAccount($user['uid'])) {
				try {
					$this->sendResetLink($user);
				} catch (\Throwable $e) {
					$this->logger->warning('Password reset email failed', ['uid' => $user['uid'], 'error' => $e->getMessage()]);
				}
			}
		}

		// Same answer whether or not the account exists. A notice, because signed-out visitors
		// are never shown infos.
		$this->sysMessages->addNotice($this->l10n->t('If that account exists, we\'ve emailed it a link to reset the password. It may take a minute to arrive, so check your spam folder too.'));
		$this->baseUrl->redirect('login');
	}

	/**
	 * Store a new reset token for the user and email the link
	 *
	 * @param array $user needs uid, username, nickname, email, language
	 */
	private function sendResetLink(array $user): void
	{
		$pwdreset_token = Strings::getRandomHex(32);

		DBA::update('user', [
			'pwdreset'      => hash('sha256', $pwdreset_token),
			'pwdreset_time' => DateTimeFormat::utcNow(),
		], ['uid' => $user['uid']]);

		$sitename  = $this->config->get('config', 'sitename');
		$resetlink = $this->baseUrl . '/lostpass/' . $pwdreset_token;

		$preamble = Strings::deindent($this->l10n->t('
			Hi %1$s,

			We received a request to reset your %2$s password. Use the link
			below to continue — it expires in 1 hour.

			If you did not request this, you can ignore this email. Your
			password will not change.', $user['username'], $sitename));
		$body = Strings::deindent($this->l10n->t('
			Reset your password:

			%1$s

			Your username: %3$s', $resetlink, $this->baseUrl, $user['nickname']));

		$email = $this->emailer->newSystemMail()
			->withMessage($this->l10n->t('Reset your %s password', $sitename), $preamble, $body)
			->forUser($user)
			->withRecipient($user['email'])
			->build();

		$this->emailer->send($email);
	}

	/**
	 * Render page content
	 *
	 * @param array $request
	 * @return string Rendered page content
	 */
	protected function content(array $request = []): string
	{
		if (isset($this->parameters['token'])) {
			$pwdreset_token = $this->parameters['token'];

			$user = DBA::selectFirst('user', ['uid', 'username', 'nickname', 'email', 'pwdreset_time', 'language'], ['pwdreset' => hash('sha256', $pwdreset_token)]);
			if (!DBA::isResult($user)) {
				$this->sysMessages->addNotice($this->l10n->t("Request could not be verified. \x28You may have previously submitted it.\x29 Password reset failed."));

				return $this->form();
			}

			// Password reset requests expire in 60 minutes
			if ($user['pwdreset_time'] < DateTimeFormat::utc('now - 1 hour')) {
				$fields = [
					'pwdreset'      => null,
					'pwdreset_time' => null,
				];
				DBA::update('user', $fields, ['uid' => $user['uid']]);

				$this->sysMessages->addNotice($this->l10n->t('Request has expired, please make a new one.'));

				return $this->form();
			}

			return $this->generatePassword($user);
		} else {
			return $this->form();
		}
	}

	/**
	 * Render the password reset form
	 *
	 * @return string Rendered form HTML
	 */
	private function form(): string
	{
		$tpl = Renderer::getMarkupTemplate('lostpass.tpl');
		$o   = Renderer::replaceMacros($tpl, [
			'$title'  => $this->l10n->t('Forgot your Password?'),
			'$desc'   => $this->l10n->t('Enter your email address and submit to have your password reset. Then check your email for further instructions.'),
			'$name'   => $this->l10n->t('Nickname or email'),
			'$submit' => $this->l10n->t('Reset my password'),
			// Rendered by the template: signed-out visitors get no ping-driven notices.
			'$notices'             => $this->sysMessages->flushNotices(),
			'$form_security_token' => self::getFormSecurityToken('lostpass'),
		]);

		return $o;
	}

	/**
	 * Generate and send a new password to the user
	 *
	 * @param array $user User data array
	 * @return string Rendered success message HTML
	 */
	private function generatePassword(array $user): string
	{
		$o = '';

		$new_password = User::generateNewPassword();
		$result       = User::updatePassword($user['uid'], $new_password);
		if (DBA::isResult($result)) {
			$tpl = Renderer::getMarkupTemplate('pwdreset.tpl');
			$o .= Renderer::replaceMacros($tpl, [
				'$lbl1'    => $this->l10n->t('Password Reset'),
				'$lbl2'    => $this->l10n->t('Your password has been reset as requested.'),
				'$lbl3'    => $this->l10n->t('Your new password is'),
				'$lbl4'    => $this->l10n->t('Save or copy your new password - and then'),
				'$lbl5'    => '<a href="' . $this->baseUrl . '">' . $this->l10n->t('click here to login') . '</a>.',
				'$lbl6'    => $this->l10n->t('Your password may be changed from the <em>Settings</em> page after successful login.'),
				'$newpass' => $new_password,
			]);

			$this->sysMessages->addInfo($this->l10n->t("Your password has been reset."));

			$sitename = $this->config->get('config', 'sitename');
			$preamble = Strings::deindent($this->l10n->t('
				Hi %1$s,

				Your password has been reset.', $user['username']));
			$body = Strings::deindent($this->l10n->t('
				Your new login details:

				  Site:      %1$s
				  Username:  %2$s
				  Password:  %3$s

				Change your password from Settings → Account once you\'re in.
			', $this->baseUrl, $user['nickname'], $new_password));

			$email = $this->emailer->newSystemMail()
				->withMessage($this->l10n->t('Your %s password has been reset', $sitename), $preamble, $body)
				->forUser($user)
				->withRecipient($user['email'])
				->build();
			$this->emailer->send($email);
		}

		return $o;
	}
}
