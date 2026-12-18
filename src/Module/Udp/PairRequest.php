<?php

// UDP Social customization — public endpoint for incoming server-to-server pairing requests
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Udp;

use Friendica\BaseModule;
use Friendica\DI;
use Friendica\UDP\PairingRequest;
use Friendica\Util\Network;

/**
 * Receives a pairing request from another UDP Social node.
 *
 * POST /udp/pair-request
 * Body (JSON): {
 *   "requesting_domain": "test3.udp.social",
 *   "pairing_token":     "<48-hex>",
 *   "context": {
 *     "requester_handle": "alice",
 *     "target_handle":    "@emily@test4.udp.social"
 *   }
 * }
 * Response: { "success": true } | { "success": false, "error": "..." }
 *
 * The request is stored in config under cat=udp_pair_request, key=requesting_domain.
 * A second request from the same domain overwrites the first (one pending slot per domain).
 * Every admin is emailed (rate limited, see PairingRequest) and can accept pending requests
 * from /admin/node-pair.
 */
class PairRequest extends BaseModule
{
	protected function rawContent(array $request = []): void
	{
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			$this->jsonExit(['success' => false, 'error' => 'POST required'], 'application/json', 405);
		}

		$body = Network::postdata();
		$data = json_decode($body, true);

		$requestingDomain = $data['requesting_domain'] ?? '';
		$pairingToken     = $data['pairing_token']     ?? '';
		$context          = $data['context']            ?? [];

		if (!$requestingDomain || !$pairingToken) {
			$this->jsonExit(['success' => false, 'error' => 'missing required fields'], 'application/json', 400);
		}

		if (!$this->isValidHostname($requestingDomain)) {
			$this->jsonExit(['success' => false, 'error' => 'invalid requesting_domain'], 'application/json', 400);
		}

		if (!preg_match('/^[0-9a-f]{48}$/', $pairingToken)) {
			$this->jsonExit(['success' => false, 'error' => 'invalid pairing_token format'], 'application/json', 400);
		}

		$requesterHandle = substr(trim($context['requester_handle'] ?? ''), 0, 64);
		$targetHandle    = substr(trim($context['target_handle']    ?? ''), 0, 128);
		$previous        = json_decode((string) DI::config()->get('udp_pair_request', $requestingDomain, ''), true) ?: [];

		$pending = [
			'domain'        => $requestingDomain,
			'pairing_token' => $pairingToken,
			'context'       => [
				'requester_handle' => $requesterHandle,
				'target_handle'    => $targetHandle,
			],
			'received_at'   => time(),
			'notified_at'   => (int) ($previous['notified_at'] ?? 0),
		];

		// Store first, so a mail problem can't lose the request.
		DI::config()->set('udp_pair_request', $requestingDomain, json_encode($pending));

		$notifiedAt = PairingRequest::notifyAdmins($requestingDomain, $requesterHandle, $targetHandle, $previous);
		if ($notifiedAt !== $pending['notified_at']) {
			$pending['notified_at'] = $notifiedAt;
			DI::config()->set('udp_pair_request', $requestingDomain, json_encode($pending));
		}

		$this->jsonExit(['success' => true]);
	}

	private function isValidHostname(string $domain): bool
	{
		return (bool) preg_match('/^(?:[a-zA-Z0-9](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}$/', $domain);
	}
}
