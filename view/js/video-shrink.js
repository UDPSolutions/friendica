// UDP Social — shrink videos on the user's device before upload (Cat2 — new file)
//
// Called by dropzone-factory.js. Uses the browser's own video encoder (WebCodecs)
// through Mediabunny, which is only downloaded once someone picks a video.
// Whenever shrinking isn't possible, the original uploads instead and the server
// makes the 720p copy (UdpTranscodeVideo). Keep the limits in step with UdpVideo.php.

var UdpVideoShrink = (function () {
	// Bump the version when replacing the library. It is named .js, not .mjs,
	// because nginx may serve .mjs with a type that browsers refuse to run.
	var LIBRARY = 'view/js/mediabunny/mediabunny.min.js?v=1.66.8';

	var VIDEO_CODEC    = 'avc'; // H.264
	var AUDIO_CODEC    = 'aac';
	var MAX_SHORT_SIDE = 720;
	var VIDEO_BITRATE  = 2500000;
	var MAX_FPS        = 30;
	var PASS_BITRATE   = 3500000;  // at or under this, a 720p H.264 file is left alone
	var MAX_MINUTES    = 20;       // the result is held in memory, so leave long videos to the server
	var STALL_SECONDS  = 30;       // no progress for this long while the page is visible

	var queue = Promise.resolve(); // one video at a time; phones have few hardware encoders

	function supported() {
		return 'VideoEncoder' in window && 'VideoDecoder' in window;
	}

	/**
	 * Resolves to a smaller MP4 Blob, or to the original file if it can't or needn't be shrunk.
	 * Never rejects.
	 *
	 * @param {File}     file
	 * @param {Function} onProgress  called with 0..1
	 * @param {Function} isCanceled  returns true once the upload was canceled
	 */
	function shrink(file, onProgress, isCanceled) {
		if (!supported()) {
			return Promise.resolve(file);
		}
		var job = queue.then(function () {
			return isCanceled() ? file : run(file, onProgress, isCanceled);
		}).catch(function (e) {
			console.log('[UDP video] uploading the original: ' + (e && e.message || e));
			return file;
		});
		queue = job;
		return job;
	}

	async function run(file, onProgress, isCanceled) {
		var state = { conversion: null, input: null, over: false };
		var lock  = null;
		var idle  = 0;
		var timer;

		// Phones pause the encoder while the screen is locked or another app is in
		// front, and resume it afterwards, so only visible time counts as a stall.
		var watchdog = new Promise(function (resolve, reject) {
			timer = setInterval(function () {
				if (isCanceled()) {
					reject(new Error('canceled'));
				} else if (!document.hidden && ++idle >= STALL_SECONDS) {
					reject(new Error('no progress for ' + STALL_SECONDS + ' seconds'));
				}
			}, 1000);
		});

		// Keep the screen on. Not waited for: it is optional and may be refused.
		if (navigator.wakeLock) {
			navigator.wakeLock.request('screen').then(function (l) {
				if (state.over) { l.release(); } else { lock = l; }
			}).catch(function () {});
		}

		try {
			return await Promise.race([
				convert(file, state, function (p) { idle = 0; onProgress(p); }),
				watchdog
			]);
		} finally {
			state.over = true;
			clearInterval(timer);
			if (lock) { lock.release().catch(function () {}); }
			if (state.conversion && state.conversion.state !== 'done') {
				state.conversion.cancel().catch(function () {});
			}
			if (state.input) { state.input.dispose(); }
		}
	}

	async function convert(file, state, onProgress) {
		// Full URL: a relative import() would resolve against this script, not the site
		var M = await import(new URL(LIBRARY, document.baseURI).href);
		if (state.over) { return file; }

		var input = state.input = new M.Input({ source: new M.BlobSource(file), formats: M.ALL_FORMATS });
		var track = await input.getPrimaryVideoTrack();
		if (!track) { throw new Error('no video track'); }

		var info = await Promise.all([
			track.getDisplayWidth(), track.getDisplayHeight(), track.getCodec(),
			track.hasHighDynamicRange(), input.computeDuration(), track.computePacketStats(120)
		]);
		var width = info[0], height = info[1], codec = info[2], hdr = info[3], duration = info[4], fps = info[5].averagePacketRate;
		var shortSide = Math.min(width, height);

		if (codec === VIDEO_CODEC && !hdr && shortSide <= MAX_SHORT_SIDE && file.size * 8 / duration <= PASS_BITRATE) {
			return file; // already small
		}
		if (duration > MAX_MINUTES * 60) {
			throw new Error('longer than ' + MAX_MINUTES + ' minutes');
		}

		var target = Math.floor(Math.min(MAX_SHORT_SIDE, shortSide) / 2) * 2;
		var video  = {
			codec: VIDEO_CODEC,
			quality: new M.Quality({ bitrate: VIDEO_BITRATE }),
			forceTranscode: true,
			allowTransformationMetadata: false // turn the picture itself, not just a rotation flag
		};
		video[width > height ? 'height' : 'width'] = target;
		if (fps > MAX_FPS + 1) { video.frameRate = MAX_FPS; }

		var output = new M.Output({
			format: new M.Mp4OutputFormat({ fastStart: 'in-memory' }),
			target: new M.BufferTarget()
		});
		var conversion = await M.Conversion.init({
			input: input,
			output: output,
			tracks: 'primary',
			showWarnings: false,
			tags: function () { return {}; }, // drops the phone's location and other metadata
			video: video,
			audio: { codec: AUDIO_CODEC }     // AAC is copied as is
		});
		if (state.over) { return file; }
		state.conversion = conversion;

		// A discarded track would mean posting a video without its sound
		if (!conversion.isValid || conversion.discardedTracks.length) {
			throw new Error('unsupported: ' + conversion.discardedTracks.map(function (d) { return d.reason; }).join(', '));
		}

		conversion.onProgress = onProgress;
		await conversion.execute();

		var blob = new Blob([output.target.buffer], { type: 'video/mp4' });
		console.log('[UDP video] shrunk ' + file.size + ' -> ' + blob.size + ' bytes');
		return blob.size > 0 && blob.size < file.size ? blob : file;
	}

	return { supported: supported, shrink: shrink };
})();
