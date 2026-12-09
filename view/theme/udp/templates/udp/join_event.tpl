{{* UDP — token-gated self-registration ("Just try it" / event QR) *}}
<div class="generic-page-wrapper" style="max-width:480px;margin:3rem auto;">

{{if $state == 'closed'}}
	<h2>Sign-up is closed</h2>
	<p>This sign-up link isn't open right now. If someone invited you, ask them for a fresh link.</p>

{{elseif $state == 'full'}}
	<h2>We're full for today</h2>
	<p>Thanks for stopping by! We keep sign-ups to {{$sitename}} small each day. Please come back tomorrow, or email us at <a href="mailto:notify@udp.social">notify@udp.social</a> and we'll get you in.</p>

{{elseif $state == 'group_full'}}
	<h2>This group is full</h2>
	<p>{{$inviter_name}} has already brought {{$invite_max}} people to {{$sitename}}, which is as many as one trial account can invite. What a group!</p>
	<p>Ask {{$inviter_name}} about starting a network of your own together at <a href="https://udp.social/bees">udp.social/bees</a>, or just try it yourself at <a href="https://udp.social/try">udp.social/try</a>.</p>

{{else}}
	<h2>Join {{$sitename}}</h2>
	{{if $inviter_name}}<p><strong>{{$inviter_name}} invited you.</strong> Once you join, you'll be connected with them right away.</p>{{/if}}
	<p>Welcome! This is a shared network, so you can try UDP Social without setting anything up. Pick a username and you're in. It takes about two minutes.</p>

	{{if $notices}}
		<div class="alert alert-warning" role="alert">
		{{foreach $notices as $notice}}<p style="margin:0;">{{$notice}}</p>{{/foreach}}
		</div>
	{{/if}}

	<form method="post" action="{{$action}}">
		<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
		<input type="hidden" name="t" value="{{$token|escape}}">

		{{* Honeypot: off-screen, skipped by keyboard and password managers. People never fill it. *}}
		<div aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden;">
			<label for="join-hp">Leave this empty</label>
			<input type="text" id="join-hp" name="{{$honeypot}}" value="" tabindex="-1" autocomplete="off">
		</div>

		<div class="form-group">
			<label for="join-name">Your name</label>
			<input type="text" id="join-name" name="username" class="form-control"
				value="{{$v_username}}" placeholder="First Last" autocomplete="name" required>
		</div>

		<div class="form-group" style="margin-top:.75rem;">
			<label for="join-nick">Username</label>
			<input type="text" id="join-nick" name="nickname" class="form-control"
				value="{{$v_nickname}}" placeholder="yourname"
				autocomplete="username" autocapitalize="none" spellcheck="false"
				pattern="[a-z0-9_]+" title="Lowercase letters, numbers, and underscores" required>
			<small class="text-muted">Your address here will be <em>username</em>@{{$hostname}}. Lowercase letters, numbers, and underscores.</small>
		</div>

		<div class="form-group" style="margin-top:.75rem;">
			<label for="join-email">Email address</label>
			<input type="email" id="join-email" name="email" class="form-control"
				value="{{$v_email}}" placeholder="you@example.com" autocomplete="email" required>
			<small class="text-muted">We'll send you a link for signing in again later.</small>
		</div>

		<div class="checkbox" style="margin-top:1rem;">
			<input type="checkbox" name="adult_terms" id="join-adult-terms" value="1" required>
			<label for="join-adult-terms">
				I'm 18 or older, and I agree to the <a href="/tos" target="_blank" rel="noopener">member terms</a>.
			</label>
		</div>

		<button type="submit" class="btn btn-primary" style="margin-top:1.25rem;width:100%;">
			Join {{$sitename}}
		</button>
	</form>

	{{if $fine_print}}
		<p class="text-muted" style="font-size:.85em;margin-top:1.25rem;">{{$fine_print}}</p>
	{{/if}}
{{/if}}

</div>
