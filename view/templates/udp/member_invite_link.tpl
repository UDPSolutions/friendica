{{* UDP — personal invite link (udp_join_event.member_links, e.g. try.udp.social) *}}
<div class="generic-page-wrapper" style="max-width:520px; margin:3em auto;">
	<div class="panel panel-default">
		<div class="panel-heading">
			<h3 class="panel-title">Invite a friend</h3>
		</div>
		<div class="panel-body">
		{{if $full}}
			<p><strong>You've brought {{$max}} people. That's a whole group!</strong></p>
			<p>Trial accounts can't invite anyone else, but your group is ready for a network of its own, with your own name and your own rules.</p>
			<a href="https://udp.social/bees" class="btn btn-primary" style="display:block;text-align:center;">Start your own network</a>
		{{else}}
			<p>Send this link to someone you'd like here, by text, WhatsApp, or however you usually reach them. When they join, you'll be connected straight away.</p>

			<div class="input-group" style="margin:1em 0;">
				<input type="text" id="udp-invite-link" class="form-control" value="{{$link}}" readonly onclick="this.select();">
				<span class="input-group-btn">
					<button type="button" class="btn btn-default" id="udp-invite-copy">Copy</button>
				</span>
			</div>
			<button type="button" class="btn btn-primary" id="udp-invite-share" style="display:none;width:100%;">Share…</button>

			<p class="text-muted" style="margin-top:1em;font-size:.9em;">
				{{if $joined}}{{$joined}} of {{$max}} people have joined through your link.{{else}}You can bring up to {{$max}} people.{{/if}}
				A personal ask works best. Sitting with someone for five minutes beats any message.
			</p>
		{{/if}}
		</div>
	</div>
</div>
{{if !$full}}
<script>
(function () {
	var input = document.getElementById('udp-invite-link');
	var copy  = document.getElementById('udp-invite-copy');
	var share = document.getElementById('udp-invite-share');
	copy.addEventListener('click', function () {
		input.select();
		var done = function () { copy.textContent = 'Copied!'; setTimeout(function () { copy.textContent = 'Copy'; }, 2000); };
		if (navigator.clipboard) { navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); }); }
		else { document.execCommand('copy'); done(); }
	});
	if (navigator.share) {
		share.style.display = 'block';
		share.addEventListener('click', function () {
			navigator.share({ title: {{$share_title_js nofilter}}, text: {{$share_text_js nofilter}}, url: input.value }).catch(function () {});
		});
	}
})();
</script>
{{/if}}
