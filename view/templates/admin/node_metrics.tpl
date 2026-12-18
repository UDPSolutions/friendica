{{*
  * Admin — "Your server at a glance" (routes /admin and /admin/node-metrics)
  * Owner-facing: storage against the plan allowance, members, activity.
  * Worker numbers and raw history only when udp.full_admin is on.
  *}}

<style>
	/* The theme breaks table text mid-word in narrow cells ("conversati-ons"). Wrap whole words. */
	.udp-node-metrics td { word-break: normal; overflow-wrap: normal; hyphens: none; }
	.udp-node-metrics td.text-right { white-space: nowrap; padding-left: 1em; }
	.udp-node-metrics td.text-right .text-muted { white-space: normal; }
</style>
<div id="adminpage" class="udp-node-metrics">
<h1>{{$page}}</h1>
<p class="text-muted">
	<strong>{{$slot_domain}}</strong>
	{{if $updated}} &middot; updated {{$updated}}{{/if}}
</p>

{{if $worker_stalled}}
<div class="alert alert-danger">
	<strong>Something isn't working.</strong> Your server has stopped sending and receiving posts.
	<a href="{{$support_url}}">Write to us</a> and we'll fix it.
</div>
{{elseif $catching_up}}
<div class="alert alert-warning">
	<strong>Catching up.</strong> Your server has {{$queue_depth}} deliveries waiting to go out or come in.
	This usually clears on its own within the hour. If it doesn't, write to us at support@udp.social.
</div>
{{else}}
<div class="alert alert-success">
	<strong>Everything is running normally.</strong>
</div>
{{/if}}

<div class="row">

	{{* Storage *}}
	<div class="col-sm-6">
		<div class="panel panel-default">
			<div class="panel-heading"><h4 class="panel-title">Storage</h4></div>
			<div class="panel-body">
				<p style="font-size:1.6em; font-weight:bold; margin-bottom:.25em">
					{{$used_fmt}} <small class="text-muted">of {{$plan_fmt}} included</small>
				</p>
				<div class="progress" title="{{$storage_pct}}%" style="margin-bottom:.75em">
					<div class="progress-bar {{if $storage_pct > 85}}progress-bar-danger{{elseif $storage_pct > 65}}progress-bar-warning{{else}}progress-bar-info{{/if}}"
					     style="width:{{$storage_pct}}%; min-width:.5em"></div>
				</div>
				<table class="table table-condensed" style="margin:0">
					<tbody>
						<tr>
							<td>Posts &amp; conversations</td>
							<td class="text-right"><strong>{{$db_fmt}}</strong></td>
						</tr>
						<tr>
							<td>Photos &amp; files</td>
							<td class="text-right">
								{{if $r2_known}}<strong>{{$r2_fmt}}</strong>{{else}}<span class="text-muted">still being measured</span>{{/if}}
							</td>
						</tr>
					</tbody>
				</table>
				<p class="text-muted" style="font-size:.85em; margin:.75em 0 0">
					Both include copies from other servers your members follow, such as their posts and profile pictures.
				</p>
			</div>
		</div>
	</div>

	{{* Members *}}
	<div class="col-sm-3">
		<div class="panel panel-default">
			<div class="panel-heading"><h4 class="panel-title">Members</h4></div>
			<div class="panel-body text-center">
				<span style="font-size:2.2em; font-weight:bold">{{$members_total}}</span>
				<table class="table table-condensed" style="margin:.5em 0 0; text-align:left">
					<tbody>
						<tr><td class="text-muted">Active this week</td><td class="text-right"><strong>{{$active_7d}}</strong></td></tr>
						<tr><td class="text-muted">Active this month</td><td class="text-right"><strong>{{$active_30d}}</strong></td></tr>
						<tr><td class="text-muted">Joined this month</td><td class="text-right"><strong>{{$new_30d}}</strong></td></tr>
					</tbody>
				</table>
			</div>
		</div>
	</div>

	{{* Activity *}}
	<div class="col-sm-3">
		<div class="panel panel-default">
			<div class="panel-heading"><h4 class="panel-title">Activity</h4></div>
			<div class="panel-body text-center">
				<span style="font-size:2.2em; font-weight:bold">{{$posts_7d}}</span>
				<div class="text-muted">{{if $posts_7d == 1}}post{{else}}posts{{/if}} this week</div>
				<div class="text-muted" style="margin-top:.75em; font-size:.9em">
					Last post: {{if $last_post}}{{$last_post}}{{else}}none yet{{/if}}
				</div>
			</div>
		</div>
	</div>

</div>{{* /row *}}

{{* Version: the udp theme fills #udp-ver-admin::after with "+UDPv1.1-{hash}" *}}
<p class="text-muted" style="font-size:.85em">
	{{if $data_location}}Your community is hosted in a data center in {{$data_location}}.<br>{{/if}}
	Version: {{$platform}} {{$codename}} {{$VERSION}}<span id="udp-ver-admin"></span>
</p>

{{* ── UDP staff only (udp.full_admin) ─────────────────────────────────── *}}
{{if $full_admin}}
<h3>Worker details <small class="text-muted">UDP staff view</small></h3>
<p class="text-muted" style="font-size:.9em">
	Queue now: {{$queue_depth}} &middot;
	jobs dispatched 24 h / 7 d / 30 d: {{$jobs['1d']}} / {{$jobs['7d']}} / {{$jobs['30d']}} &middot;
	R2 counter: {{$r2_counter_fmt}} ({{if $r2_measured_at}}measured {{$r2_measured_at}}{{else}}not yet reconciled{{/if}})
</p>
{{if $history}}
<table class="table table-condensed table-striped">
	<thead>
		<tr><th>Time (UTC)</th><th>Bin</th><th>Queue</th><th>Jobs</th><th>Disk (old metric)</th></tr>
	</thead>
	<tbody>
	{{foreach $history as $row}}
	<tr>
		<td><small>{{$row.collected_at}}</small></td>
		<td><small>{{$row.bin_size}}</small></td>
		<td>{{$row.queue_depth}}</td>
		<td>{{$row.jobs_dispatched}}</td>
		<td><small>{{$row.disk_local_used_fmt}}</small></td>
	</tr>
	{{/foreach}}
	</tbody>
</table>
{{/if}}
{{/if}}

</div>{{* /adminpage *}}
