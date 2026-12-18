<?php

// UDP Social — tell the owner when someone files a report (Cat2 — new file)
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\UDP;

use Friendica\DI;
use Friendica\Model\Contact;
use Friendica\Model\User;
use Friendica\Moderation\Entity\Report;
use Friendica\Module\Moderation\Utils\ReportUtil;

/**
 * Called for every new report (Moderation\Repository\Report::save), whether it came from the report
 * form, a phone app or another node. Stock Friendica only stores them.
 */
class ReportNotice
{
	/**
	 * Email the owner. Kept brief on purpose: no post, no comment, no reporter. Those may be
	 * sensitive, and email isn't private; they are on the Reports page.
	 */
	public static function send(Report $report): void
	{
		try {
			$contact  = Contact::getById($report->cid, ['addr', 'url']) ?: [];
			$reported = ($contact['addr'] ?? '') ?: ($contact['url'] ?? '');
			$category = (new ReportUtil(DI::l10n()))->getReportCategoryName($report->category);

			$sent = PairingRequest::mailAdmins(
				DI::l10n()->t('New report in your community'),
				DI::l10n()->t('Someone filed a report about %s.', $reported),
				DI::l10n()->t("Category: %s\n\nRead it and decide what to do here:\n%s", $category, (string) DI::baseUrl() . '/moderation/reports')
			);
			if (!$sent) {
				DI::logger()->warning('UDP report saved, but no owner was emailed', ['report' => $report->id]);
			}
		} catch (\Throwable $e) {
			// The report is already saved; a mail problem must not look like a failed report.
			DI::logger()->warning('UDP report notice failed', ['report' => $report->id, 'error' => $e->getMessage()]);
		}
	}

	/** True when the reported person runs this community, so they would read the report themselves. */
	public static function isAboutOwner(int $cid): bool
	{
		$contact = Contact::getById($cid, ['url']);
		$uid     = empty($contact['url']) ? 0 : User::getIdForURL($contact['url']);
		return $uid && User::isSiteAdmin($uid);
	}
}
