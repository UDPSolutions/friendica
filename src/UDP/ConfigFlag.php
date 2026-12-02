<?php

// UDP Social — read on/off config flags safely
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\UDP;

use Friendica\DI;

/**
 * `console config <cat> <key> <value>` stores the value as a string, and PHP's
 * (bool) "false" is true. So `config udp_join_event grant_admin false` used to turn
 * grant_admin ON. Read every UDP on/off flag through here instead.
 *
 * Accepts true/false, 1/0, "1"/"0", "true"/"false", "on"/"off", "yes"/"no" and ""
 * (case-insensitive). Anything else (a typo such as "flase") falls back to $default,
 * so each caller's default must be its safe state.
 */
class ConfigFlag
{
	public static function get(string $cat, string $key, bool $default): bool
	{
		$value = DI::config()->get($cat, $key, $default);
		if (is_bool($value)) {
			return $value;
		}

		$flag = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
		return $flag ?? $default;
	}
}
