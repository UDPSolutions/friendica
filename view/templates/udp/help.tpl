<div class="generic-page-wrapper udp-help-page">
<h2 data-udp-spot="help-page">Help</h2>

{{if $logged_in}}
<h3>New here?</h3>
<p>A two-minute tour of your timeline, posting, finding people, and alerts.</p>
<p><a class="btn btn-primary" href="udp/welcome"><i class="fa fa-compass" aria-hidden="true"></i> Take the tour</a></p>
{{/if}}

{{if $logged_in}}
<h3>What's this?</h3>
<p>Not sure what a button does? Turn this on, then tap the button. We'll tell you what it's for, and nothing will happen to your posts.</p>
<p><button type="button" class="btn btn-default udp-wt-start" data-elsewhere><i class="fa fa-hand-pointer-o" aria-hidden="true"></i> Go back and ask</button></p>
{{/if}}

<h3>User guide</h3>
{{if $guide}}
<ul class="udp-help-list">
	{{foreach $guide as $item}}
	<li>
		{{if $item.trail}}
		<span class="udp-help-item-title">{{$item.title}}</span>
		<span class="udp-help-item-links">
			<button type="button" class="udp-help-here" data-path="{{$item.trail}}" hidden><i class="fa fa-hand-pointer-o" aria-hidden="true"></i> Show me on this server</button>
			<a href="{{$item.url}}" target="_blank" rel="noopener"><i class="fa fa-book" aria-hidden="true"></i> Show me at the blog <i class="fa fa-external-link" aria-hidden="true"></i></a>
		</span>
		{{else}}
		<a href="{{$item.url}}" target="_blank" rel="noopener">{{$item.title}} <i class="fa fa-external-link" aria-hidden="true"></i></a>
		{{/if}}
	</li>
	{{/foreach}}
</ul>
{{/if}}
<p><a href="{{$help_center_url}}" target="_blank" rel="noopener">Browse the full user guide <i class="fa fa-external-link" aria-hidden="true"></i></a></p>

{{if $is_admin && $admin_guide}}
<h3>For node admins</h3>
<ul class="udp-help-list">
	{{foreach $admin_guide as $item}}
	<li>
		{{if $item.trail}}
		<span class="udp-help-item-title">{{$item.title}}</span>
		<span class="udp-help-item-links">
			<button type="button" class="udp-help-here" data-path="{{$item.trail}}" hidden><i class="fa fa-hand-pointer-o" aria-hidden="true"></i> Show me on this server</button>
			<a href="{{$item.url}}" target="_blank" rel="noopener"><i class="fa fa-book" aria-hidden="true"></i> Show me at the blog <i class="fa fa-external-link" aria-hidden="true"></i></a>
		</span>
		{{else}}
		<a href="{{$item.url}}" target="_blank" rel="noopener">{{$item.title}} <i class="fa fa-external-link" aria-hidden="true"></i></a>
		{{/if}}
	</li>
	{{/foreach}}
</ul>
{{/if}}

{{if $logged_in}}
<h3>Tell us what you think</h3>
<p>What's working, what's broken, what's confusing — it all goes straight to the UDP team.</p>
<p><a class="btn btn-default" href="udp/feedback" target="_blank" rel="noopener"><i class="fa fa-comment-o" aria-hidden="true"></i> Leave feedback</a></p>
{{/if}}

{{if $is_admin}}
<h3>Your account and billing</h3>
<p>See your networks, your free trial and payments, and your receipts.</p>
<p><a class="btn btn-default" href="account" target="_blank" rel="noopener"><i class="fa fa-credit-card" aria-hidden="true"></i> Account &amp; billing</a></p>
{{/if}}

<h3>Still stuck?</h3>
{{if $is_admin}}

<p>Need help with your UDP node? Reach out to UDP support and we'll get back to you.</p>

<p><a class="btn btn-primary" href="mailto:support@udp.social">Email UDP Support</a></p>

{{else}}

<p>Need help? Contact your node admin{{if $admin_name != 'your admin'}}, <strong>{{$admin_name}}</strong>{{/if}}.</p>

<p>
	{{if $admin_email}}
	<a class="btn btn-default" href="mailto:{{$admin_email}}">Email {{$admin_name}}</a>
	{{/if}}
	{{if $admin_profile}}
	<a class="btn btn-default" href="{{$admin_profile}}">Message {{$admin_name}}</a>
	{{/if}}
</p>

{{/if}}

{{if $logged_in}}
<h3>Help button</h3>
<form method="post" action="help">
	<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
	<input type="hidden" name="return" value="help">
	{{if $box_hidden}}
	<p>The help button is hidden. Turn it back on to see guide links on every page.</p>
	<button type="submit" name="action" value="show" class="btn btn-primary">Show help button</button>
	{{else}}
	<p>The <i class="fa fa-question-circle" aria-hidden="true"></i> Help button in the bottom corner shows guide links for the page you're on.</p>
	<button type="submit" name="action" value="hide" class="btn btn-default">Hide help button</button>
	{{/if}}
</form>
{{/if}}

</div>

<script>
/* "Show me on this server" (items with a WordPress "Show-me trail"): hand the trail to the spotlight
   runtime (theme udp/spot.tpl, injected after this page's content — wait for it). */
document.addEventListener('DOMContentLoaded', function () {
	if (!window.udpSpot) return;
	document.querySelectorAll('.udp-help-list .udp-help-here').forEach(function (btn) {
		var path = [];
		try { path = JSON.parse(btn.getAttribute('data-path') || '[]'); } catch (e) {}
		btn.hidden = !window.udpSpot.canShow(path);
		btn.addEventListener('click', function () { window.udpSpot.start(path, ''); });
	});
});
</script>
