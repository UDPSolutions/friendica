{{* UDP: shown before anyone writes or sends a report about the person who would read it (UDP\ReportNotice::isAboutOwner) *}}
{{if $about_owner}}
<div class="alert alert-warning" role="alert">
	<p><strong>This report is about someone who runs this community.</strong> They would see it, including your name and anything you write.</p>
	<p>To reach UDP instead, email <a href="mailto:support@udp.social">support@udp.social</a>.</p>
</div>
{{/if}}
