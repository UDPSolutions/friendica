<?php

// UDP Social — /account → the UDP account page on blog.udp.social (Cat2 — new file)
//
// Networks, free trial, billing and receipts live on WordPress (one page for every network a
// person owns), not on any one node. This is just a memorable address on every node.
// Plan: ~/udp/Account-Subscription-Plan.md (§2 entry points).

namespace Friendica\Module\Udp;

use Friendica\BaseModule;
use Friendica\Core\System;
use Friendica\DI;

class Account extends BaseModule
{
	const DEFAULT_URL = 'https://blog.udp.social/account/';

	protected function content(array $request = []): string
	{
		$url = (string) DI::config()->get('udp', 'account_url', self::DEFAULT_URL);
		System::externalRedirect(str_starts_with($url, 'https://') ? $url : self::DEFAULT_URL);
	}
}
