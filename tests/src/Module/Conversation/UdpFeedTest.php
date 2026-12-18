<?php

// UDP Social customization — regression tests for the unified feed
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Test\src\Module\Conversation;

use Friendica\Core\Protocol;
use Friendica\Core\Session\Capability\IHandleUserSessions;
use Friendica\Database\Database;
use Friendica\Model\Item;
use Friendica\Module\Conversation\UdpFeed;
use Friendica\Test\FixtureTestCase;

/**
 * The browser asks for the next page with the timestamps of the last post it shows.
 * UdpFeed has to filter, sort and trim by that same timestamp, otherwise posts are
 * repeated endlessly or skipped.
 */
class UdpFeedTest extends FixtureTestCase
{
	private const UID = 42;

	/** uri-id => [received, commented] */
	private const THREADS = [
		1001 => ['2026-12-18 10:00:00', '2026-12-18 15:00:00'], // oldest post, newest comment
		1002 => ['2026-12-18 11:00:00', '2026-12-18 11:00:00'],
		1003 => ['2026-12-18 12:00:00', '2026-12-18 12:30:00'],
		1004 => ['2026-12-18 13:00:00', '2026-12-18 13:00:00'],
		1005 => ['2026-12-18 14:00:00', '2026-12-18 14:30:00'],
	];

	protected function setUp(): void
	{
		parent::setUp();

		// Only the threads created by the test may be part of the feed
		$dba = $this->dice->create(Database::class);
		$dba->delete('post-thread-user', ['uid' => self::UID]);
	}

	public function testCommentedLocalPostIsNotItsOwnNextPage(): void
	{
		$this->insertLocalThread(1001, '2026-12-18 16:55:31', '2026-12-18 16:58:21');

		self::assertSame([1001], array_keys($this->fetchPage('commented', null, 10)), 'The post has to be on the first page');
		self::assertSame([], array_keys($this->fetchPage('commented', '2026-12-18 16:58:21', 10)));
	}

	public static function dataOrder(): array
	{
		return [
			'commented' => ['commented', 'commented', [1001, 1005, 1004, 1003, 1002]],
			'received'  => ['received', 'received', [1005, 1004, 1003, 1002, 1001]],
			'created'   => ['created', 'effective_created', [1005, 1004, 1003, 1002, 1001]],
		];
	}

	/**
	 * @dataProvider dataOrder
	 */
	public function testScrollingShowsEveryPostExactlyOnce(string $order, string $field, array $expected): void
	{
		foreach (self::THREADS as $uriId => [$received, $commented]) {
			$this->insertLocalThread($uriId, $received, $commented);
		}

		$seen  = [];
		$maxId = null;

		// One request more than needed, so that the final empty page is covered as well
		for ($request = 0; $request < 4; $request++) {
			$page = $this->fetchPage($order, $maxId, 2);
			if (!$page) {
				break;
			}

			$seen = array_merge($seen, array_keys($page));

			// Conversation::render() displays the page sorted by this field, so the last displayed post has the lowest value
			$maxId = min(array_column($page, $field));
		}

		self::assertSame($expected, $seen);
		self::assertSame([], $page, 'Scrolling has to reach the end of the feed');
	}

	private function fetchPage(string $order, ?string $maxId, int $limit): array
	{
		$session = $this->dice->create(IHandleUserSessions::class);
		$session->set('authenticated', true);
		$session->set('uid', self::UID);
		self::assertSame(self::UID, $session->getLocalUserId());

		$feed = $this->dice->create(UdpFeed::class, [$_SERVER]);

		return \Closure::bind(function () use ($order, $maxId, $limit) {
			$this->order        = $order;
			$this->maxId        = $maxId;
			$this->itemsPerPage = $limit;

			return $this->getItems();
		}, $feed, UdpFeed::class)();
	}

	private function insertLocalThread(int $uriId, string $received, string $commented): void
	{
		$common = [
			'uri-id'   => $uriId,
			'uid'      => self::UID,
			'created'  => $received,
			'received' => $received,
			'wall'     => 1,
		];
		$parents  = ['parent-uri-id' => $uriId, 'thr-parent-id' => $uriId];
		$contacts = ['contact-id' => 42, 'author-id' => 42, 'owner-id' => 42, 'causer-id' => 42];
		$post     = ['gravity' => Item::GRAVITY_PARENT, 'private' => Item::PUBLIC, 'vid' => 8];

		$this->loadDirectFixture([
			'item-uri'         => [['id' => $uriId, 'uri' => 'udpfeed-' . $uriId, 'guid' => 'udpfeed-' . $uriId]],
			'post-user'        => [$common + $parents + $contacts + $post + ['id' => $uriId, 'visible' => 1, 'origin' => 1, 'network' => Protocol::DFRN]],
			'post-origin'      => [$common + $parents + $post + ['id' => $uriId]],
			'post-thread-user' => [$common + $contacts + ['commented' => $commented, 'changed' => $commented, 'post-user-id' => $uriId, 'origin' => 1, 'network' => Protocol::DFRN]],
		], $this->dice->create(Database::class));
	}
}
