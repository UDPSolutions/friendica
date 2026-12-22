<?php

// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Test\src\UDP;

use Friendica\UDP\Federation\PersonAccess;
use PHPUnit\Framework\TestCase;

class PersonAccessTest extends TestCase
{
	/** mode, level, connected, friendsOnly, expected */
	public static function rules(): array
	{
		return [
			'friend, friends mode'            => ['friends', 'default', true, false, true],
			'stranger, friends mode'          => ['friends', 'default', false, false, false],
			'friend of a friends-only member'       => ['friends', 'default', true, true, true],
			'stranger, everyone mode'         => ['everyone', 'default', false, false, true],
			'stranger, friends-only member'         => ['everyone', 'default', false, true, false],
			'friend, not chosen'              => ['chosen', 'default', true, false, false],
			'stranger, chosen'                => ['chosen', 'profile', false, false, true],
			'friend, chosen, friends-only member'   => ['chosen', 'profile', true, true, true],
			'stranger, chosen, friends-only member' => ['chosen', 'profile', false, true, false],
			'stranger allowed, friends mode'  => ['friends', 'profile', false, false, true],
			'friend without profile access'   => ['everyone', 'no_profile', true, false, false],
			'paused friend'                   => ['everyone', 'paused', true, false, false],
		];
	}

	/** @dataProvider rules */
	public function testAllowsProfile(string $mode, string $level, bool $connected, bool $friendsOnly, bool $expected)
	{
		self::assertSame($expected, PersonAccess::allowsProfile($mode, $level, $connected, $friendsOnly));
	}
}
