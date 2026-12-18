<?php

// UDP Social — "Your server at a glance" for the node owner.
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Admin;

use Friendica\App;
use Friendica\Core\Renderer;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\Item;
use Friendica\Model\User;
use Friendica\Module\BaseAdmin;
use Friendica\UDP\ConfigFlag;
use Friendica\Util\DateTimeFormat;
use Friendica\Util\Temporal;

/**
 * Owner-facing usage page: storage against the plan allowance, members, activity.
 *
 * Routes: GET /admin (the admin landing page) and GET /admin/node-metrics
 *
 * Data sources:
 *   - Posts & conversations: this slot's DB size, read live from information_schema.
 *     (Friendica code is identical on every slot and is never counted here.)
 *   - Photos & files: udp_storage_usage.r2_bytes. Only shown once a full R2 count has
 *     set `udp.r2_measured_at`; until then the running counter is incomplete (it only
 *     started 2026-10-26).
 *   - Members / activity: live from `user` and `post-user`.
 *   - Delivery backlog + worker history: udp_node_metrics (global_worker, every 10 min).
 *     Raw worker numbers are shown only when `udp.full_admin` is on.
 *   - Background worker stopped: key-value `last_worker_execution` (global_worker heartbeat).
 *   - Data center location: `udp.data_location`. ToS §8.8 says it is disclosed in the
 *     account dashboard, so it must stay on a page owners can open.
 */
class NodeMetrics extends BaseAdmin
{
	/** Storage included with every plan (ToS: "100 GB of storage"). */
	private const PLAN_STORAGE_BYTES = 100 * 1024 ** 3;

	/** Pending deliveries above this count read as "catching up". */
	private const BACKLOG_THRESHOLD = 50;

	/** Seconds without a worker heartbeat before we say something is wrong (same as Summary). */
	private const WORKER_STALLED_AFTER = 3600;

	protected function content(array $request = []): string
	{
		parent::content();

		$slot_domain = DI::baseUrl()->getHost();
		$full_admin  = ConfigFlag::get('udp', 'full_admin', false);

		// ── Latest worker snapshot ───────────────────────────────────────────
		$latest = DBA::selectFirst(
			'udp_node_metrics',
			[],
			['slot_domain' => $slot_domain, 'bin_size' => '10min'],
			['order' => ['collected_at' => true]]
		);
		$queue_depth = $latest ? (int) $latest['queue_depth'] : 0;

		$last_worker    = (string) DI::keyValue()->get('last_worker_execution');
		$worker_stalled = $last_worker === ''
			|| strtotime(DateTimeFormat::utcNow()) - strtotime($last_worker) > self::WORKER_STALLED_AFTER;

		// ── Storage ──────────────────────────────────────────────────────────
		$db_bytes = (int) DBA::fetchFirst(
			"SELECT COALESCE(SUM(`data_length` + `index_length`), 0) AS `bytes`
			 FROM `information_schema`.`tables` WHERE `table_schema` = DATABASE()"
		)['bytes'];

		$r2_measured_at = (string) DI::config()->get('udp', 'r2_measured_at', '');
		$r2_row         = DBA::selectFirst('udp_storage_usage', ['r2_bytes'], ['slot_domain' => $slot_domain]);
		$r2_bytes       = $r2_row ? (int) $r2_row['r2_bytes'] : 0;
		$r2_known       = $r2_measured_at !== '';

		$used_bytes  = $db_bytes + ($r2_known ? $r2_bytes : 0);
		$storage_pct = min(100, round($used_bytes / self::PLAN_STORAGE_BYTES * 100, 1));

		// ── Members (people only: Group Circles are community accounts) ─────
		$people = "`uid` > 0 AND `verified` AND NOT `blocked` AND NOT `account_removed` AND NOT `account_expired`
			AND `account-type` IN (" . User::ACCOUNT_TYPE_PERSON . ', ' . User::ACCOUNT_TYPE_ORGANISATION . ')';

		$members_total = (int) DBA::fetchFirst("SELECT COUNT(*) AS `n` FROM `user` WHERE $people")['n'];
		$active_7d     = self::countUsers("$people AND `last-activity` >= ?", DateTimeFormat::utc('now - 6 days', 'Y-m-d'));
		$active_30d    = self::countUsers("$people AND `last-activity` >= ?", DateTimeFormat::utc('now - 29 days', 'Y-m-d'));
		$new_30d       = self::countUsers("$people AND `register_date` >= ?", DateTimeFormat::utc('now - 30 days'));

		// ── Activity ─────────────────────────────────────────────────────────
		$posts_7d = (int) DBA::fetchFirst(
			"SELECT COUNT(*) AS `n` FROM `post-user`
			 WHERE `uid` > 0 AND `origin` AND NOT `deleted` AND `gravity` = ? AND `created` >= ?",
			Item::GRAVITY_PARENT,
			DateTimeFormat::utc('now - 7 days')
		)['n'];
		$last_post_at = DBA::fetchFirst(
			"SELECT MAX(`created`) AS `t` FROM `post-user`
			 WHERE `uid` > 0 AND `origin` AND NOT `deleted` AND `gravity` = ?",
			Item::GRAVITY_PARENT
		)['t'] ?? null;

		// ── Raw worker history (UDP staff only) ──────────────────────────────
		$history = [];
		$jobs    = ['1d' => 0, '7d' => 0, '30d' => 0];
		if ($full_admin) {
			$history = array_map(function ($row) {
				$row['disk_local_used_fmt'] = self::fmtBytes((int) $row['disk_local_used']);
				return $row;
			}, DBA::selectToArray(
				'udp_node_metrics',
				['collected_at', 'bin_size', 'queue_depth', 'disk_local_used', 'jobs_dispatched'],
				["`slot_domain` = ? AND `collected_at` >= ?", $slot_domain, DateTimeFormat::utc('now - 30 days')],
				['order' => ['collected_at' => true]]
			));
			foreach (['1d' => 1, '7d' => 7, '30d' => 30] as $key => $days) {
				$jobs[$key] = (int) DBA::fetchFirst(
					"SELECT COALESCE(SUM(`jobs_dispatched`), 0) AS `n` FROM `udp_node_metrics`
					 WHERE `slot_domain` = ? AND `collected_at` >= ?",
					$slot_domain,
					DateTimeFormat::utc("now - $days days")
				)['n'];
			}
		}

		$l10n = DI::l10n();

		return Renderer::replaceMacros(Renderer::getMarkupTemplate('admin/node_metrics.tpl'), [
			'$title'          => $l10n->t('Administration'),
			'$page'           => $l10n->t('Your server at a glance'),
			'$slot_domain'    => $slot_domain,
			'$updated'        => $latest ? Temporal::getRelativeDate($latest['collected_at']) : null,

			'$worker_stalled' => $worker_stalled,
			'$support_url'    => 'mailto:support@udp.social?subject=' . rawurlencode('Problem on ' . $slot_domain),
			'$catching_up'    => $queue_depth > self::BACKLOG_THRESHOLD,
			'$queue_depth'    => $queue_depth,

			'$used_fmt'       => self::fmtBytes($used_bytes),
			'$plan_fmt'       => self::fmtBytes(self::PLAN_STORAGE_BYTES),
			'$storage_pct'    => $storage_pct,
			'$db_fmt'         => self::fmtBytes($db_bytes),
			'$r2_known'       => $r2_known,
			'$r2_fmt'         => self::fmtBytes($r2_bytes),

			'$members_total'  => $members_total,
			'$active_7d'      => $active_7d,
			'$active_30d'     => $active_30d,
			'$new_30d'        => $new_30d,

			'$posts_7d'       => $posts_7d,
			'$last_post'      => $last_post_at ? Temporal::getRelativeDate($last_post_at) : null,

			'$data_location'  => (string) DI::config()->get('udp', 'data_location', ''),
			'$platform'       => App::PLATFORM,
			'$codename'       => App::CODENAME,

			'$full_admin'     => $full_admin,
			'$history'        => $history,
			'$jobs'           => $jobs,
			'$r2_counter_fmt' => self::fmtBytes($r2_bytes),
			'$r2_measured_at' => $r2_measured_at,
		]);
	}

	private static function countUsers(string $where, string $since): int
	{
		return (int) DBA::fetchFirst("SELECT COUNT(*) AS `n` FROM `user` WHERE $where", $since)['n'];
	}

	private static function fmtBytes(int $bytes): string
	{
		if ($bytes >= 1024 ** 3) {
			return round($bytes / 1024 ** 3, 1) . ' GB';
		}
		if ($bytes >= 1024 ** 2) {
			return round($bytes / 1024 ** 2) . ' MB';
		}
		if ($bytes >= 1024) {
			return round($bytes / 1024) . ' KB';
		}
		return $bytes . ' B';
	}
}
