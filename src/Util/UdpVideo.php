<?php

// UDP Social — shared ffmpeg helpers for uploaded videos (Cat2 — new file)
//
// Used by UploadChunk (quick repackage at upload time) and the
// UdpTranscodeVideo worker (720p feed copy).

namespace Friendica\Util;

class UdpVideo
{
	/** Feed copy: short side in pixels, video bitrate ceiling, frame rate ceiling. */
	const MAX_SHORT_SIDE = 720;
	const MAX_VIDEO_KBPS = 2500;
	const MAX_FPS        = 30;

	/** Files at or under this total bitrate are left alone. Above MAX_VIDEO_KBPS so our own output passes. */
	const PASS_TOTAL_BPS = 3500000;

	/**
	 * @return array|null codec, pix_fmt, short_side, bitrate; null if there is no video stream
	 */
	public static function probe(string $path): ?array
	{
		$json = json_decode((string) shell_exec(
			'ffprobe -v quiet -select_streams v:0'
			. ' -show_entries stream=codec_name,pix_fmt,width,height:format=duration -of json '
			. escapeshellarg($path) . ' 2>/dev/null'
		), true);

		$stream = $json['streams'][0] ?? [];
		if (empty($stream['codec_name'])) {
			return null;
		}

		$duration = (float) ($json['format']['duration'] ?? 0);

		return [
			'codec'      => (string) $stream['codec_name'],
			'pix_fmt'    => (string) ($stream['pix_fmt'] ?? ''),
			'short_side' => min((int) ($stream['width'] ?? 0), (int) ($stream['height'] ?? 0)),
			'bitrate'    => $duration > 0 ? (int) (filesize($path) * 8 / $duration) : 0,
		];
	}

	/**
	 * Whether a probed video is too big, or in a format some phones can't play.
	 */
	public static function needsTranscode(array $probe): bool
	{
		return $probe['codec'] !== 'h264'
			|| !in_array($probe['pix_fmt'], ['yuv420p', 'yuvj420p'])
			|| $probe['short_side'] > self::MAX_SHORT_SIDE
			|| $probe['bitrate'] === 0
			|| $probe['bitrate'] > self::PASS_TOTAL_BPS;
	}

	/**
	 * Whether this is an MP4/MOV whose index (moov) comes before the media data,
	 * so playback can start without fetching the end of the file first.
	 */
	public static function isFastStart(string $path): bool
	{
		$size = (int) @filesize($path);
		$fh   = @fopen($path, 'rb');
		if ($fh === false) {
			return false;
		}

		$result = false;
		$offset = 0;
		while ($offset + 8 <= $size && fseek($fh, $offset) === 0) {
			$header = (string) fread($fh, 16);
			if (strlen($header) < 8) {
				break;
			}
			$length = unpack('N', $header)[1];
			$type   = substr($header, 4, 4);
			if ($type === 'moov') {
				$result = true;
				break;
			}
			if ($type === 'mdat') {
				break;
			}
			if ($length === 1 && strlen($header) === 16) {
				$length = unpack('J', $header, 8)[1]; // 64-bit box size
			}
			if ($length < 8) {
				break;
			}
			$offset += $length;
		}
		fclose($fh);

		return $result;
	}

	/**
	 * Repackage as MP4 with the index up front. No re-encode, so quality is untouched.
	 * Also drops container metadata, which on phones includes the GPS location.
	 */
	public static function remux(string $src, string $dst): bool
	{
		return self::run(
			'ffmpeg -nostdin -y -i ' . escapeshellarg($src)
			. ' -map 0:v:0 -map 0:a:0? -c copy -map_metadata -1 -movflags +faststart -f mp4 '
			. escapeshellarg($dst),
			$dst
		);
	}

	/**
	 * Make the feed copy: H.264 8-bit, 720p or smaller, capped bitrate, index up front.
	 */
	public static function transcode(string $src, string $dst): bool
	{
		// Limit the short side, never upscale, keep dimensions even (libx264 needs it).
		// ffmpeg applies the phone's rotation before this filter runs.
		$max   = self::MAX_SHORT_SIDE;
		$scale = "scale=w='if(gt(iw,ih),-2,trunc(min($max,iw)/2)*2)':h='if(gt(iw,ih),trunc(min($max,ih)/2)*2,-2)'";

		return self::run(
			// Lowest CPU and disk priority, so page loads win
			'nice -n 19 ionice -c 3 ffmpeg -nostdin -y -i ' . escapeshellarg($src)
			. ' -map 0:v:0 -map 0:a:0? -map_metadata -1'
			. ' -vf ' . escapeshellarg($scale)
			. ' -fpsmax ' . self::MAX_FPS
			. ' -c:v libx264 -preset fast -crf 23 -pix_fmt yuv420p'
			. ' -maxrate ' . self::MAX_VIDEO_KBPS . 'k -bufsize ' . (2 * self::MAX_VIDEO_KBPS) . 'k'
			. ' -c:a aac -b:a 128k -ac 2 -movflags +faststart -f mp4 '
			. escapeshellarg($dst),
			$dst
		);
	}

	public static function mp4Name(string $filename): string
	{
		return preg_replace('/\.[^.]+$/', '', $filename ?: 'video') . '.mp4';
	}

	private static function run(string $command, string $dst): bool
	{
		exec($command . ' >/dev/null 2>&1', $output, $exitCode);
		clearstatcache(true, $dst);

		if ($exitCode !== 0 || !is_file($dst) || filesize($dst) === 0) {
			@unlink($dst);
			return false;
		}
		return true;
	}
}
