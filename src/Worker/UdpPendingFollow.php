<?php

// UDP Social — send a friend request that waited for its node to be paired. See Friendica\UDP\PendingFollow.
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Worker;

use Friendica\Core\Worker;
use Friendica\UDP\PendingFollow;

class UdpPendingFollow
{
	public static function execute(string $key)
	{
		if (!PendingFollow::deliver($key)) {
			Worker::defer();
		}
	}
}
