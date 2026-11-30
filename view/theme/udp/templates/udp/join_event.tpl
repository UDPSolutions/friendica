{{* UDP — token-gated self-registration ("Just try it" / event QR) *}}
<div class="generic-page-wrapper" style="max-width:480px;margin:3rem auto;">

{{if $state == 'closed'}}
	<h2>Sign-up is closed</h2>
	<p>This sign-up link isn't open right now. If someone invited you, ask them for a fresh link.</p>

{{else}}
	<h2>Join {{$sitename}}</h2>
	<p>Welcome! This is a shared network, so you can try UDP Social without setting anything up. Pick a username and you're in. It takes about two minutes.</p>

	<form method="post" action="/join?t={{$token|escape:'url'}}">
		<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
		<input type="hidden" name="t" value="{{$token|escape}}">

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
			<label>
				<input type="checkbox" name="adult_terms" value="1" required>
				I'm 18 or older, and I agree to the <a href="/tos" target="_blank" rel="noopener">member terms</a>.
			</label>
		</div>

		<button type="submit" class="btn btn-primary" style="margin-top:1.25rem;width:100%;">
			Join {{$sitename}}
		</button>
	</form>
{{/if}}

</div>
