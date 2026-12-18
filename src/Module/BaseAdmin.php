<?php

// Copyright (C) 2010-2024, the Friendica project
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module;

use Friendica\BaseModule;
use Friendica\Core\Renderer;
use Friendica\DI;
use Friendica\Network\HTTPException;
use Friendica\UDP\ConfigFlag;

/**
 * This abstract module is meant to be extended by all modules that are reserved to administrator users.
 *
 * It performs a blanket permission check in all the module methods as long as the relevant `parent::method()` is
 * called in the inheriting module.
 *
 * Additionally, it puts together the administration page aside with all the administration links.
 *
 * @package Friendica\Module
 */
abstract class BaseAdmin extends BaseModule
{
	/**
	 * Checks admin access and throws exceptions if not logged-in administrator
	 *
	 * @param bool $interactive
	 * @return void
	 * @throws HTTPException\ForbiddenException
	 * @throws HTTPException\InternalServerErrorException
	 */
	public static function checkAdminAccess(bool $interactive = false)
	{
		if (!DI::userSession()->getLocalUserId()) {
			if ($interactive) {
				DI::sysmsg()->addNotice(DI::l10n()->t('Please login to continue.'));
				DI::session()->set('return_path', DI::args()->getQueryString());
				DI::baseUrl()->redirect('login');
			} else {
				throw new HTTPException\UnauthorizedException(DI::l10n()->t('Please login to continue.'));
			}
		}

		if (!DI::userSession()->isSiteAdmin()) {
			throw new HTTPException\ForbiddenException(DI::l10n()->t('You don\'t have access to administration pages.'));
		}

		if (DI::userSession()->getSubManagedUserId()) {
			throw new HTTPException\ForbiddenException(DI::l10n()->t('Submanaged account can\'t access the administration pages. Please log back in as the main account.'));
		}

		// UDP: infrastructure pages are UDP's job, not the slot owner's. They're already out
		// of the sidebar; this closes them to typed URLs too. static::class is the calling
		// module because self:: forwards late static binding.
		if (in_array(static::class, self::UDP_MANAGED_MODULES, true) && !ConfigFlag::get('udp', 'full_admin', false)) {
			if ($interactive) {
				DI::sysmsg()->addNotice(DI::l10n()->t('That page is looked after by UDP Social, so there\'s nothing you need to change there.'));
				DI::baseUrl()->redirect('admin');
			}
			throw new HTTPException\ForbiddenException(DI::l10n()->t('That page is looked after by UDP Social.'));
		}
	}

	/** UDP: admin modules hidden unless `udp.full_admin` is on (friendica.udp.social only). */
	private const UDP_MANAGED_MODULES = [
		Admin\Addons\Details::class,
		Admin\Addons\Index::class,
		Admin\DBSync::class,
		Admin\Features::class,
		Admin\Logs\Settings::class,
		Admin\Logs\View::class,
		Admin\PhpInfo::class,
		Admin\Queue::class,
		Admin\Storage::class,
		Admin\Summary::class,
		Admin\Themes\Details::class,
		Admin\Themes\Embed::class,
		Admin\Themes\Index::class,
	];

	/**
	 * UDP: enforce admin access on every admin POST, not only on page render.
	 * BaseModule::post() is a no-op, so admin modules calling parent::post() (NodePair,
	 * Takedown, MemberInviteApprove, MemberPairApprove) previously relied on the form token
	 * alone to stop non-admins. Non-interactive: 401 when logged out, 403 for non-admins.
	 * Harness: run_vignettes_i_r.yml I-1c, I-11b.
	 *
	 * @throws HTTPException\ForbiddenException
	 * @throws HTTPException\UnauthorizedException
	 */
	protected function post(array $request = [])
	{
		self::checkAdminAccess();
	}

	protected function content(array $request = []): string
	{
		self::checkAdminAccess(true);

		// Header stuff
		DI::page()['htmlhead'] .= Renderer::replaceMacros(Renderer::getMarkupTemplate('admin/settings_head.tpl'), []);

		/*
		 * Side bar links
		 */

		// array(url, name, extra css classes)
		// not part of $aside to make the template more adjustable
		$aside_sub = [
			'information' => [DI::l10n()->t('Information'), [
				'node-metrics' => ['admin'           , DI::l10n()->t('Usage')                   , 'node-metrics'],
				'federation' => ['admin/federation'  , DI::l10n()->t('Federation Statistics')   , 'federation']
			]],
			'configuration' => [DI::l10n()->t('Configuration'), [
				'site'      => ['admin/site'        , DI::l10n()->t('Site')                    , 'site'],
				'tos'       => ['admin/tos'         , DI::l10n()->t('Terms of Service')        , 'tos'],
				'node-pair'    => ['admin/node-pair'    , DI::l10n()->t('Node Pairing')  , 'node-pair'],
			]],
			'legal' => [DI::l10n()->t('Legal'), [
				'takedown' => ['admin/takedown', DI::l10n()->t('Takedown Requests'), 'takedown'],
			]],
		];

		// UDP: the stock summary (raw health checks) is for UDP staff; owners land on Usage.
		if (ConfigFlag::get('udp', 'full_admin', false)) {
			$aside_sub['information'][1]['overview'] = ['admin/overview', DI::l10n()->t('Overview'), 'overview'];
		}

		$addons_admin = [];

		$t = Renderer::getMarkupTemplate('admin/aside.tpl');
		DI::page()['aside'] .= Renderer::replaceMacros($t, [
			'$admin'      => ['addons_admin' => $addons_admin],
			'$subpages'   => $aside_sub,
			'$admtxt'     => DI::l10n()->t('Admin'),
			'$plugadmtxt' => DI::l10n()->t('Addon settings'),
			'$h_pending'  => DI::l10n()->t('User registrations waiting for confirmation'),
			'$admurl'     => 'admin/'
		]);

		return '';
	}
}
