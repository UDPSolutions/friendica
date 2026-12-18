<?php

// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Test\src\UDP;

use Friendica\UDP\AudienceLabel;
use PHPUnit\Framework\TestCase;

class AudienceLabelTest extends TestCase
{
	/** gateway enabled, author is local, author's node is paired, expected */
	public static function kinds(): array
	{
		return [
			'our own post'                     => [true, true, false, AudienceLabel::OURS],
			'post from a paired node'          => [true, false, true, AudienceLabel::THEIRS],
			'news site or unpaired server'     => [true, false, false, AudienceLabel::PUBLIC],
			'our own post, gateway off'        => [false, true, false, AudienceLabel::PUBLIC],
			'paired node\'s post, gateway off' => [false, false, true, AudienceLabel::PUBLIC],
		];
	}

	/** @dataProvider kinds */
	public function testKind(bool $enabled, bool $local, bool $paired, string $expected)
	{
		self::assertSame($expected, AudienceLabel::kind($enabled, $local, $paired));
	}
}
