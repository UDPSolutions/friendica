<?php

// UDP Social customization — node pairing UI for private family/friends federation
// SPDX-FileCopyrightText: 2010-2024 the Friendica project
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Admin;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Friendica\Core\Renderer;
use Friendica\DI;
use Friendica\Model\Contact;
use Friendica\Model\User;
use Friendica\Module\BaseAdmin;
use Friendica\Module\Udp\Directory;
use Friendica\Network\HTTPClient\Client\HttpClientAccept;
use Friendica\Network\HTTPClient\Client\HttpClientRequest;
use Friendica\UDP\Federation\PersonAccess;
use Friendica\UDP\PairingRequest;
use Friendica\UDP\PendingFollow;
use Friendica\Util\Strings;

/**
 * Admin UI for pairing two UDP Social nodes.
 *
 * Flow:
 *   Admin B (sharer) → GET /admin/node-pair/generate → POST to create token → shows QR + copy text
 *   Admin A (joiner) → GET /admin/node-pair/accept   → scans/pastes payload → POST to confirm
 *
 * New file = zero upstream merge conflict risk.
 */
class NodePair extends BaseAdmin
{
	protected function post(array $request = []): void
	{
		parent::post();

		$action = $this->parameters['action'] ?? '';

		if ($action === 'generate') {
			self::checkFormSecurityTokenRedirectOnError('/admin/node-pair/generate', 'admin_node_pair_generate');

			$token = PairingRequest::createToken();

			$recipientEmail = trim($request['email'] ?? '');
			if ($recipientEmail && filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
				$payload    = ['d' => DI::baseUrl()->getHost(), 't' => $token];
				$payloadStr = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
				$inviteUrl  = (string) DI::baseUrl() . '/udp/pair-invite/' . $token;
				$sitename   = DI::config()->get('config', 'sitename');

				$subject  = DI::l10n()->t('%s wants to pair nodes with you', $sitename);
				$preamble = DI::l10n()->t(
					"%s would like to pair their node with yours.\n\nView the pairing QR code here (valid 7 days):\n%s\n\nOr paste this token at your node's Admin → Node Pairing → Scan / paste token:\n\n%s",
					$sitename,
					$inviteUrl,
					$payloadStr
				);

				$mail = DI::emailer()
					->newSystemMail()
					->withMessage($subject, $preamble)
					->withRecipient($recipientEmail)
					->build();

				if (DI::emailer()->send($mail)) {
					DI::sysmsg()->addInfo(DI::l10n()->t('Pairing invitation emailed to %s.', $recipientEmail));
				} else {
					DI::sysmsg()->addNotice(DI::l10n()->t('Token generated but the email to %s could not be sent. Share the token manually.', $recipientEmail));
				}
			}

			DI::baseUrl()->redirect('admin/node-pair/generate?token=' . $token);
		}

		if ($action === 'request') {
			self::checkFormSecurityTokenRedirectOnError('/admin/node-pair', 'admin_node_pair_request');

			$handle = trim($request['handle'] ?? '');
			$target = PairingRequest::parseTarget($handle);
			$return = 'admin/node-pair?handle=' . urlencode($handle);

			if (!$target) {
				DI::sysmsg()->addNotice(DI::l10n()->t('Please enter a handle like @jane@their-node.example, or just the node\'s domain.'));
				DI::baseUrl()->redirect($return);
			}

			[$nick, $domain] = $target;
			if ($domain === DI::baseUrl()->getHost()) {
				DI::sysmsg()->addNotice(DI::l10n()->t('That\'s this node. Enter someone on another node.'));
				DI::baseUrl()->redirect($return);
			}

			if (PairingRequest::isPaired($domain)) {
				DI::sysmsg()->addInfo(DI::l10n()->t('Your community is already connected to %s.', $domain));
				DI::baseUrl()->redirect($nick ? 'contact/follow?url=' . urlencode($nick . '@' . $domain) : 'admin/node-pair');
			}

			$uid   = DI::userSession()->getLocalUserId();
			$me    = User::getById($uid, ['nickname']);
			$error = PairingRequest::send($domain, $me['nickname'] ?? '', $nick ? '@' . $nick . '@' . $domain : '');
			if ($error !== null) {
				DI::sysmsg()->addNotice($error);
				DI::baseUrl()->redirect($return);
			}

			if ($nick && PendingFollow::remember($uid, $nick . '@' . $domain)) {
				DI::sysmsg()->addInfo(DI::l10n()->t('Pairing request sent to %s. We\'ll send your friend request to %s once their admin accepts it.', $domain, '@' . $nick . '@' . $domain));
			} else {
				DI::sysmsg()->addInfo(DI::l10n()->t('Pairing request sent to %s. You can connect once their admin accepts it.', $domain));
			}
			DI::baseUrl()->redirect('admin/node-pair');
		}

		if ($action === 'accept') {
			self::checkFormSecurityTokenRedirectOnError('/admin/node-pair/accept', 'admin_node_pair_accept');

			$payload_raw = trim($request['payload'] ?? '');
			$payload     = json_decode(base64_decode(strtr($payload_raw, '-_', '+/')), true);

			if (empty($payload['d']) || empty($payload['t'])) {
				DI::sysmsg()->addNotice(DI::l10n()->t('Invalid pairing payload — check that you scanned or pasted the full token.'));
				DI::baseUrl()->redirect('admin/node-pair/accept');
			}

			$remote_domain = $payload['d'];
			$token         = $payload['t'];

			$url    = 'https://' . $remote_domain . '/udp/pair';
			$result = DI::httpClient()->post(
				$url,
				json_encode(['token' => $token, 'requesting_domain' => DI::baseUrl()->getHost()]),
				['Content-Type' => 'application/json'],
				30,
				HttpClientRequest::ACTIVITYPUB
			);

			// UDP: /udp/pair answers rejections with 4xx + {"success":false,"error":…}, so read
			// the reason from the body whatever the status.
			$response = json_decode($result->getBodyString(), true);
			if (!empty($response['error'])) {
				DI::sysmsg()->addNotice(DI::l10n()->t('Pairing rejected by %s: %s', $remote_domain, $response['error']));
				DI::baseUrl()->redirect('admin/node-pair/accept');
			}

			if (!$result->isSuccess() || empty($response['success'])) {
				DI::sysmsg()->addNotice(DI::l10n()->t('Could not reach %s or the token was rejected. Make sure the token has not expired (7 day limit).', $remote_domain));
				DI::baseUrl()->redirect('admin/node-pair/accept');
			}

			$this->addToAllowedSites($remote_domain);
			DI::federationGateway()->allow($remote_domain, 'peer');

			// Consume the pending pair request now that the handshake is complete
			DI::config()->delete('udp_pair_request', $remote_domain);

			// Store the shared secret returned by the remote node for HMAC-signed directory requests
			$secret = $response['secret'] ?? '';
			if ($secret && preg_match('/^[0-9a-f]{64}$/', $secret)) {
				DI::config()->set('udp_shared_secret', $remote_domain, $secret);
			}

			PendingFollow::release($remote_domain);

			DI::sysmsg()->addInfo(DI::l10n()->t('Successfully paired with %s! Posts from that node will now appear in your feeds.', $remote_domain));
			DI::baseUrl()->redirect('admin/node-pair');
		}

		if ($action === 'reject') {
			self::checkFormSecurityTokenRedirectOnError('/admin/node-pair', 'admin_node_pair_reject');

			$domain = trim($request['domain'] ?? '');
			if ($domain) {
				DI::config()->delete('udp_pair_request', $domain);
				DI::sysmsg()->addInfo(DI::l10n()->t('Pairing request from %s has been declined.', $domain));
			}
			DI::baseUrl()->redirect('admin/node-pair');
		}

		if ($action === 'people') {
			$domain = strtolower(trim($request['domain'] ?? ''));
			$return = 'admin/node-pair/people?domain=' . urlencode($domain);
			self::checkFormSecurityTokenRedirectOnError('/' . $return, 'admin_node_pair_people');
			$this->savePeople($domain, $request);
			DI::baseUrl()->redirect($return);
		}

		if ($action === 'remove') {
			self::checkFormSecurityTokenRedirectOnError('/admin/node-pair', 'admin_node_pair_remove');

			$domain = trim($request['domain'] ?? '');
			if ($domain) {
				DI::federationGateway()->deny($domain);
				$this->removeFromAllowedSites($domain);
				DI::sysmsg()->addInfo(DI::l10n()->t('%s has been removed from your network.', $domain));
			}
			DI::baseUrl()->redirect('admin/node-pair');
		}

		if ($action === 'add') {
			self::checkFormSecurityTokenRedirectOnError('/admin/node-pair', 'admin_node_pair_add');

			$domain = strtolower(trim($request['domain'] ?? ''));
			if ($domain && $this->isValidHostname($domain)) {
				DI::federationGateway()->allow($domain, 'peer');
				$this->addToAllowedSites($domain);
				DI::sysmsg()->addInfo(DI::l10n()->t('%s has been added to your network.', $domain));
			} else {
				DI::sysmsg()->addNotice(DI::l10n()->t('Invalid domain name.'));
			}
			DI::baseUrl()->redirect('admin/node-pair');
		}

		if ($action === 'bulk_add') {
			self::checkFormSecurityTokenRedirectOnError('/admin/node-pair', 'admin_node_pair_bulk_add');

			$raw        = trim($request['domains'] ?? '');
			$local_host = DI::baseUrl()->getHost();

			$candidates = array_unique(array_filter(array_map(
				fn($d) => strtolower(trim($d, " \t\r\n,.")),
				preg_split('/[\s,]+/', $raw)
			)));

			// Generate a multi-use token so each existing admin can accept independently
			$token = PairingRequest::createToken(['multi_use' => true]);

			$added   = [];
			$invalid = [];
			$failed  = [];

			foreach ($candidates as $domain) {
				if ($domain === $local_host) {
					continue;
				}
				if (!$this->isValidHostname($domain)) {
					$invalid[] = $domain;
					continue;
				}

				DI::federationGateway()->allow($domain, 'peer');
				$this->addToAllowedSites($domain);
				$added[] = $domain;

				// Broadcast "please add me back" — creates a pending pair request on the remote node
				try {
					DI::httpClient()->post(
						'https://' . $domain . '/udp/pair-request',
						json_encode([
							'requesting_domain' => $local_host,
							'pairing_token'     => $token,
						]),
						['Content-Type' => 'application/json'],
						5,
						HttpClientRequest::ACTIVITYPUB
					);
				} catch (\Throwable $e) {
					$failed[] = $domain;
					DI::logger()->notice('UDP bulk announce failed', ['domain' => $domain, 'error' => $e->getMessage()]);
				}
			}

			if ($added) {
				$announced = count($added) - count($failed);
				DI::sysmsg()->addInfo(DI::l10n()->t(
					'%d node(s) added to your allowlist; %d notified (their admins will see a pending pairing request).',
					count($added),
					$announced
				));
			}
			if ($invalid) {
				DI::sysmsg()->addNotice(DI::l10n()->t(
					'%d invalid domain(s) skipped: %s',
					count($invalid),
					implode(', ', $invalid)
				));
			}
			if ($failed) {
				DI::sysmsg()->addNotice(DI::l10n()->t(
					'%d node(s) could not be reached for announcement (added to allowlist anyway): %s',
					count($failed),
					implode(', ', $failed)
				));
			}
			DI::baseUrl()->redirect('admin/node-pair');
		}
	}

	protected function content(array $request = []): string
	{
		parent::content();

		$action     = $this->parameters['action'] ?? '';
		if ($action === 'people') {
			return $this->peopleContent(strtolower(trim($request['domain'] ?? '')));
		}

		$qr_payload = '';
		$qr_svg     = '';

		if ($action === 'generate') {
			$token  = $request['token'] ?? '';
			$stored = $token ? DI::config()->get('udp_pair', $token) : null;

			if ($stored) {
				$data = json_decode($stored, true);
				if (!empty($data['expires_at']) && $data['expires_at'] > time()) {
					$payload    = ['d' => $data['domain'], 't' => $token];
					$qr_payload = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');

					$renderer = new ImageRenderer(new RendererStyle(256), new SvgImageBackEnd());
					$qr_svg   = str_replace('<?xml version="1.0" encoding="UTF-8"?>', '', (new Writer($renderer))->writeString($qr_payload));
				}
			}

			if (!$qr_payload) {
				DI::sysmsg()->addNotice(DI::l10n()->t('Token not found or expired.'));
				DI::baseUrl()->redirect('admin/node-pair');
			}
		}

		$local_host   = DI::baseUrl()->getHost();
		$paired_nodes = DI::dba()->selectToArray(
			'udp_allowlist',
			['allowed_domain', 'source', 'created_at'],
			['slot_domain' => $local_host],
			['order' => ['source', 'allowed_domain']]
		);

		// Load pending inbound pair requests from other UDP nodes
		$pending_requests = [];
		$raw_requests = DI::dba()->selectToArray('config', ['k', 'v'], ['cat' => 'udp_pair_request']);
		foreach ($raw_requests as $row) {
			// DI::config()->set() PHP-serializes values; unserialize before JSON-decoding.
			$json = @unserialize($row['v']);
			$d    = is_string($json) ? json_decode($json, true) : null;
			if (!$d) {
				continue;
			}
			$payload         = ['d' => $d['domain'], 't' => $d['pairing_token']];
			$encoded_payload = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
			$pending_requests[] = [
				'domain'           => $d['domain'],
				'requester_handle' => $d['context']['requester_handle'] ?? '',
				'target_handle'    => $d['context']['target_handle']    ?? '',
				'received_at'      => $d['received_at'] ? date('M j, Y g:i a', $d['received_at']) : '',
				'accept_payload'   => $encoded_payload,
			];
		}

		// Pre-fill the accept textarea when arriving from a pending-request link
		$prefill_payload = $action === 'accept' ? ($request['payload'] ?? '') : '';

		return Renderer::replaceMacros(Renderer::getMarkupTemplate('admin/node_pair.tpl'), [
			'$title'                      => DI::l10n()->t('Administration'),
			'$page'                       => DI::l10n()->t('Node Pairing'),
			'$action'                     => $action,
			'$qr_payload'                 => $qr_payload,
			'$qr_svg'                     => $qr_svg,
			'$paired_nodes'               => $paired_nodes,
			'$pending_requests'           => $pending_requests,
			'$prefill_payload'            => $prefill_payload,
			'$prefill_handle'             => trim($request['handle'] ?? ''),
			'$form_security_token_request' => self::getFormSecurityToken('admin_node_pair_request'),
			'$form_security_token_gen'    => self::getFormSecurityToken('admin_node_pair_generate'),
			'$form_security_token_accept' => self::getFormSecurityToken('admin_node_pair_accept'),
			'$form_security_token_reject' => self::getFormSecurityToken('admin_node_pair_reject'),
			'$form_security_token_remove'    => self::getFormSecurityToken('admin_node_pair_remove'),
			'$form_security_token_add'       => self::getFormSecurityToken('admin_node_pair_add'),
			'$form_security_token_bulk_add'  => self::getFormSecurityToken('admin_node_pair_bulk_add'),
			'$baseurl'                    => (string) DI::baseUrl(),
		]);
	}

	private function isConnected(string $domain): bool
	{
		return $domain !== '' && DI::dba()->exists('udp_allowlist', [
			'slot_domain'    => DI::baseUrl()->getHost(),
			'allowed_domain' => $domain,
		]);
	}

	private function savePeople(string $domain, array $request): void
	{
		if (!$this->isConnected($domain)) {
			DI::sysmsg()->addNotice(DI::l10n()->t('That node isn\'t connected to yours.'));
			DI::baseUrl()->redirect('admin/node-pair');
		}

		// Start from what's stored, so people missing from the form keep their setting.
		$people = PersonAccess::settings($domain)['people'];
		foreach ((array) ($request['person'] ?? []) as $hexUrl => $level) {
			$url = ctype_xdigit((string) $hexUrl) && strlen((string) $hexUrl) % 2 === 0 ? hex2bin((string) $hexUrl) : '';
			if ($url) {
				$people[$url] = (string) $level;
			}
		}

		$handle = trim($request['new_handle'] ?? '');
		if ($handle !== '') {
			$target  = PairingRequest::parseTarget(str_contains(ltrim($handle, '@'), '@') ? $handle : ltrim($handle, '@') . '@' . $domain);
			$contact = $target && $target[0] && $target[1] === $domain ? Contact::getByURL($target[0] . '@' . $domain, null, ['url']) : [];
			if (empty($contact['url'])) {
				DI::sysmsg()->addNotice(DI::l10n()->t('We couldn\'t find %s on %s. Your other changes were saved.', $handle, $domain));
			} else {
				$people[Strings::normaliseLink($contact['url'])] = (string) ($request['new_level'] ?? PersonAccess::LEVEL_DEFAULT);
			}
		}

		PersonAccess::save($domain, (string) ($request['profiles'] ?? ''), $people);

		if (PersonAccess::settings($domain)['synced'] || PersonAccess::announce($domain)) {
			DI::sysmsg()->addInfo(DI::l10n()->t('Your settings have been saved.'));
			return;
		}
		DI::sysmsg()->addInfo(DI::l10n()->t('Your settings have been saved on this server, but %s hasn\'t confirmed yet.', $domain));
	}

	private function peopleContent(string $domain): string
	{
		if (!$this->isConnected($domain)) {
			DI::sysmsg()->addNotice(DI::l10n()->t('That node isn\'t connected to yours.'));
			DI::baseUrl()->redirect('admin/node-pair');
		}

		$settings = PersonAccess::settings($domain);

		// Everyone we know of there: our members' contacts, their public directory, saved settings.
		$people   = [];
		$contacts = DI::dba()->selectToArray('contact', ['nurl', 'name', 'nick'], [
			"`uid` != 0 AND NOT `self` AND NOT `pending` AND NOT `deleted` AND `rel` != ? AND `contact-type` = ? AND `nurl` LIKE ?",
			Contact::NOTHING,
			Contact::TYPE_PERSON, 'http://' . str_replace('_', '\\_', $domain) . '/%',
		]);
		foreach ($contacts as $contact) {
			$members = ($people[$contact['nurl']]['members'] ?? 0) + 1;

			$people[$contact['nurl']] = ['name' => $contact['name'], 'nick' => $contact['nick'], 'members' => $members];
		}
		foreach (Directory::fetchRemoteDirectory($domain) as $user) {
			if (strtolower(parse_url($user['url'] ?? '', PHP_URL_HOST) ?: '') === $domain) {
				$people += [Strings::normaliseLink($user['url']) => ['name' => $user['name'] ?? '', 'nick' => $user['nickname'] ?? '']];
			}
		}
		foreach (array_keys($settings['people']) as $nurl) {
			$people += [$nurl => ['name' => '', 'nick' => basename($nurl)]];
		}

		$rows = [];
		foreach ($people as $nurl => $person) {
			$rows[] = [
				'key'    => bin2hex($nurl),
				'name'   => $person['name'] ?: $person['nick'],
				'handle' => '@' . $person['nick'] . '@' . $domain,
				'level'  => $settings['people'][$nurl] ?? PersonAccess::LEVEL_DEFAULT,
				// How many of our members a pause would cut off from this person
				'connected' => empty($person['members']) ? '' : $this->tt('Connected to %d of your members', 'Connected to %d of your members', $person['members']),
			];
		}
		usort($rows, fn($a, $b) => strcasecmp($a['name'], $b['name']));

		$l10n = DI::l10n();
		return Renderer::replaceMacros(Renderer::getMarkupTemplate('admin/node_people.tpl'), [
			'$page'     => $l10n->t('People on %s', $domain),
			'$domain'   => $domain,
			'$profiles' => $settings['profiles'],
			'$modes'    => [
				PersonAccess::PROFILES_FRIENDS  => $l10n->t('Friends only: people see the profiles of members they\'re connected to'),
				PersonAccess::PROFILES_EVERYONE => $l10n->t('Everyone on that node (members who hide their profile stay hidden from people they don\'t know)'),
				PersonAccess::PROFILES_CHOSEN   => $l10n->t('Only people I choose below'),
			],
			'$levels'   => [
				PersonAccess::LEVEL_DEFAULT    => $l10n->t('Same as everyone there'),
				PersonAccess::LEVEL_PROFILE    => $l10n->t('Can see profiles'),
				PersonAccess::LEVEL_NO_PROFILE => $l10n->t('Can\'t see profiles'),
				PersonAccess::LEVEL_PAUSED     => $l10n->t('Paused for everyone here'),
			],
			'$people'       => $rows,
			'$paired'       => PairingRequest::isPaired($domain),
			'$synced'       => $settings['synced'],
			'$baseurl'      => (string) DI::baseUrl(),
			'$form_security_token' => self::getFormSecurityToken('admin_node_pair_people'),
		]);
	}

	private function addToAllowedSites(string $domain): void
	{
		if (!$this->isValidHostname($domain)) {
			return;
		}
		$current = DI::config()->get('system', 'allowed_sites') ?? '';
		$domains = array_filter(array_map('trim', explode(',', $current)));
		if (!in_array($domain, $domains, true)) {
			$domains[] = $domain;
			DI::config()->set('system', 'allowed_sites', implode(',', $domains));
		}
	}

	private function removeFromAllowedSites(string $domain): void
	{
		$current = DI::config()->get('system', 'allowed_sites') ?? '';
		$domains = array_filter(array_map('trim', explode(',', $current)), fn($d) => $d !== $domain);
		DI::config()->set('system', 'allowed_sites', implode(',', $domains));
	}

	private function isValidHostname(string $domain): bool
	{
		return (bool) preg_match('/^(?:[a-zA-Z0-9](?:[a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}$/', $domain);
	}
}
