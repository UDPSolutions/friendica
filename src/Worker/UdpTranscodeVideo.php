<?php

// UDP Social — async video transcode worker (Cat2 — new file)
//
// Replaces a stored video attachment with its feed copy: H.264/AAC MP4, 720p or
// smaller, capped bitrate (limits live in UdpVideo). Queued after video uploads;
// safe to run on any attachment, since videos that are already fine are skipped.
//
// Arguments: $attachId (int), $udpMediaId (int)
//
// The attach row already exists in the database and the file is already
// stored in the configured storage backend. This worker:
//   1. Reads the file from storage to a temp path
//   2. Probes it — exits early if already small and quick to start
//   3. Transcodes it, or only repackages it if just the index is misplaced
//   4. Writes the transcoded bytes back to the same storage reference
//   5. Updates the attach row metadata (filetype, filename, filesize)

namespace Friendica\Worker;

use Friendica\Core\Config\Capability\IManageConfigValues;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\Attach;
use Friendica\Model\Item;
use Friendica\Util\DateTimeFormat;
use Friendica\Util\UdpVideo;

class UdpTranscodeVideo
{
	public static function execute(int $attachId, int $udpMediaId)
	{
		$logger = DI::logger();
		$config = DI::config();

		if (!$config->get('system', 'ffmpeg_installed')) {
			return;
		}

		$ffmpeg  = trim((string) shell_exec('which ffmpeg'));
		$ffprobe = trim((string) shell_exec('which ffprobe'));
		if (empty($ffmpeg) || empty($ffprobe)) {
			$logger->warning('UDP transcode: ffmpeg/ffprobe not found', ['attach_id' => $attachId]);
			return;
		}

		$attach = DBA::selectFirst('attach', ['id', 'uid', 'filename', 'filetype', 'filesize', 'backend-class', 'backend-ref'], ['id' => $attachId]);
		if (empty($attach)) {
			$logger->warning('UDP transcode: attach row not found', ['attach_id' => $attachId]);
			return;
		}

		// Read file from storage into a temp file
		$data = Attach::getData($attach);
		if (empty($data)) {
			$logger->warning('UDP transcode: could not read attach data', ['attach_id' => $attachId]);
			return;
		}

		$tmpDir  = sys_get_temp_dir() . '/udp_transcode_' . $attachId;
		@mkdir($tmpDir, 0700, true);
		$srcPath = $tmpDir . '/source';
		file_put_contents($srcPath, $data);
		unset($data);

		$probe = UdpVideo::probe($srcPath);
		if ($probe === null) {
			// No video stream — nothing to do
			self::cleanup($tmpDir);
			return;
		}

		$outPath = $tmpDir . '/output.mp4';
		if (UdpVideo::needsTranscode($probe)) {
			$done = UdpVideo::transcode($srcPath, $outPath);
		} elseif (!UdpVideo::isFastStart($srcPath)) {
			$done = UdpVideo::remux($srcPath, $outPath);
		} else {
			// Already small and quick to start
			self::cleanup($tmpDir);
			return;
		}

		if (!$done) {
			$logger->warning('UDP transcode: ffmpeg failed', ['attach_id' => $attachId, 'probe' => $probe]);
			self::cleanup($tmpDir);
			return;
		}

		$newData = file_get_contents($outPath);
		self::cleanup($tmpDir);

		if (empty($newData)) {
			return;
		}

		// Overwrite the stored blob in-place using the same backend reference
		try {
			$backendClass = DI::storageManager()->getWritableStorageByName($attach['backend-class'] ?? '');
			$backendClass->put($newData, $attach['backend-ref'] ?? '');
		} catch (\Throwable $e) {
			$logger->warning('UDP transcode: storage write failed', [
				'attach_id' => $attachId,
				'error'     => $e->getMessage(),
			]);
			return;
		}

		// Update attach metadata to reflect the transcoded file
		DBA::update('attach', [
			'filetype' => 'video/mp4',
			'filename' => UdpVideo::mp4Name((string) $attach['filename']),
			'filesize' => strlen($newData),
			'edited'   => DateTimeFormat::utcNow(),
		], ['id' => $attachId]);

		$logger->info('UDP transcode: completed', [
			'attach_id'   => $attachId,
			'udp_media_id'=> $udpMediaId,
			'source'      => $probe,
			'new_size'    => strlen($newData),
		]);

		// Followers link to the same URL, so they only need telling if the type changed
		if ($attach['filetype'] === 'video/mp4') {
			return;
		}

		// Re-federate any origin items that embed this attachment so followers
		// receive an AP Update with the corrected video/mp4 MIME type.
		// Item::update() with a new 'edited' timestamp triggers the Notifier,
		// and since edited > created the AP Transmitter sends Update (not Create).
		// Item::update() calls Post::select(post-user-view) internally, which
		// joins post-content — no direct 'item' table query needed.
		// The trailing group stops /attach/12 from also matching /attach/123.
		$attachPattern = '/attach/' . $attachId . '([^0-9]|$)';
		Item::update(
			['edited' => DateTimeFormat::utcNow()],
			['`body` REGEXP ? AND `origin` = 1 AND `deleted` = 0', $attachPattern]
		);
	}

	private static function cleanup(string $dir): void
	{
		foreach (glob($dir . '/*') as $f) {
			@unlink($f);
		}
		@rmdir($dir);
	}
}
