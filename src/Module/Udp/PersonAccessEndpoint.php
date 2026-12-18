<?php

// UDP Social — a connected node tells us which of our members it has paused
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Udp;

use Friendica\BaseModule;
use Friendica\UDP\Federation\PersonAccess;
use Friendica\Util\Network;

/**
 * POST /udp/person-access, signed with the secret from the pairing handshake.
 * See PersonAccess::sync() for the sender.
 */
class PersonAccessEndpoint extends BaseModule
{
	protected function rawContent(array $request = []): void
	{
		if (!PersonAccess::receive(Network::postdata(), $_SERVER['HTTP_X_UDP_SIG'] ?? '')) {
			$this->jsonError(403, ['success' => false, 'error' => 'forbidden']);
		}
		$this->jsonExit(['success' => true]);
	}
}
