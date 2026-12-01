<?php

// UDP Social — daily inactivity clean-up for the trial network. See Friendica\UDP\TrialExpiry.
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Worker;

use Friendica\UDP\TrialExpiry;

class UdpTrialExpiry
{
	public static function execute()
	{
		if (!TrialExpiry::enabled()) {
			return;
		}
		TrialExpiry::run(TrialExpiry::configuredDryRun());
	}
}
