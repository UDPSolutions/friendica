<?php

// UDP Social — retry telling a connected node which of its members are paused
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Worker;

use Friendica\Core\Worker;
use Friendica\UDP\Federation\PersonAccess;

class UdpPersonAccessSync
{
	public static function execute(string $domain)
	{
		if (!PersonAccess::settings($domain)['synced'] && !PersonAccess::sync($domain)) {
			Worker::defer();
		}
	}
}
