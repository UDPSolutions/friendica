{{*
  * UDP Social — who on one connected node can see profiles here, and who is paused
  * (NodePair::peopleContent, route /admin/node-pair/people?domain=…)
  *}}
<div id="adminpage">
	<h1>{{$page}}</h1>
	<p><a href="{{$baseurl}}/admin/node-pair">&larr; Back to connected nodes</a></p>

	{{if !$synced}}
	<div class="alert alert-warning">
		{{if $paired}}
		<strong>{{$domain}} hasn't confirmed your latest pause changes yet.</strong> We'll keep trying for a while.
		Until it does, people you've just paused may still receive posts from your members.
		{{else}}
		<strong>{{$domain}} can't be told about your pauses.</strong> The two nodes haven't finished pairing.
		You won't get anything from people you pause, but they may still receive posts from your members.
		Send a pairing request from the previous page to fix this.
		{{/if}}
	</div>
	{{/if}}

	<div class="alert alert-warning">
		<strong>These settings affect everyone on your server.</strong>
		If only one member needs some distance from someone, they can choose <em>Take a break</em> on that person's contact page instead.
	</div>

	<form action="{{$baseurl}}/admin/node-pair/people" method="post" id="udp-people-form">
		<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
		<input type="hidden" name="domain" value="{{$domain}}">

		<div class="well">
			<h4 style="margin-top:0;">Who can see your members' profiles?</h4>
			<p class="text-muted">
				This is the limit for everyone here. Members can be stricter for themselves under
				<em>Settings &rarr; Security and Privacy Settings</em>, but not more open.
			</p>
			{{foreach $modes as $value => $label}}
			<div>
				<input type="radio" name="profiles" id="udp-mode-{{$value}}" value="{{$value}}" {{if $value == $profiles}}checked{{/if}}>
				<label for="udp-mode-{{$value}}" style="font-weight:normal;">{{$label}}</label>
			</div>
			{{/foreach}}
		</div>

		<div class="well">
			<h4 style="margin-top:0;">One person at a time</h4>
			<p class="text-muted">
				<strong>Can't see profiles</strong> only closes the profile pages. Posts and messages still go both ways.
				<strong>Paused for everyone here</strong> cuts that person off from <strong>all</strong> your members, including their friends, until you change it back. Members see a note about it on that person's contact page.
				They stay in your members' contacts. Anything sent during the pause isn't delivered later.
			</p>
			{{if $people}}
			<table class="table table-condensed">
				<tbody>
				{{foreach $people as $person}}
				<tr>
					<td><label for="udp-person-{{$person.key}}" style="font-weight:normal;"><strong>{{$person.name}}</strong><br><small class="text-muted">{{$person.handle}}{{if $person.connected}}<br>{{$person.connected}}{{/if}}</small></label></td>
					<td>
						<select name="person[{{$person.key}}]" id="udp-person-{{$person.key}}" class="form-control" data-was="{{$person.level}}" data-who="{{$person.name}} ({{$person.handle}}){{if $person.connected}}: {{$person.connected}}{{/if}}">
						{{foreach $levels as $value => $label}}
							<option value="{{$value}}" {{if $value == $person.level}}selected{{/if}}>{{$label}}</option>
						{{/foreach}}
						</select>
					</td>
				</tr>
				{{/foreach}}
				</tbody>
			</table>
			{{/if}}
			<label for="udp-new-handle" style="font-weight:normal;">Someone not listed</label>
			<div style="display:flex; gap:.5em; flex-wrap:wrap;">
				<input type="text" id="udp-new-handle" name="new_handle" class="form-control" autocomplete="off"
					placeholder="@jane@{{$domain}}" style="flex:1; min-width:200px;">
				<select name="new_level" class="form-control" aria-label="Setting for this person" style="flex:1; min-width:180px;">
				{{foreach $levels as $value => $label}}
					{{if $value != 'default'}}<option value="{{$value}}">{{$label}}</option>{{/if}}
				{{/foreach}}
				</select>
			</div>
		</div>

		<button type="submit" class="btn btn-primary">Save for everyone on this server</button>
	</form>

	<script>
	document.getElementById('udp-people-form').addEventListener('submit', function (e) {
		var who = [];
		this.querySelectorAll('select[data-was]').forEach(function (s) {
			if (s.value === 'paused' && s.dataset.was !== 'paused') { who.push(s.dataset.who); }
		});
		var handle = this.elements.new_handle.value.trim();
		if (handle && this.elements.new_level.value === 'paused') { who.push(handle); }
		if (who.length && !confirm('Pause for EVERYONE on your server?\n\n' + who.join('\n') + '\n\nNone of your members will be able to reach them, or hear from them, until you change it back.')) {
			e.preventDefault();
		}
	});
	</script>
</div>
