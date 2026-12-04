{{*
  * UDP: the owner-facing Admin → Site page (Site::contentManaged). Lives in
  * view/templates (not the udp theme) so it renders under any theme.
  * Only the fields Site::postManaged() saves belong here; every other setting is
  * UDP-managed. The full Friendica form shows only when udp.full_admin is on.
  *}}
<link rel="stylesheet" href="view/theme/frio/css/mod_admin.css?v={{$VERSION}}" type="text/css" media="screen"/>

<div id="adminpage" class="adminpage generic-page-wrapper">
	<h1>{{$title}} - {{$page}}</h1>
	<p class="udp-managed-intro">{{$intro}}</p>

	<form action="{{$baseurl}}/admin/site" method="post">
		<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
		{{include file="field_input.tpl" field=$sitename}}
		{{include file="field_select.tpl" field=$language}}
		{{include file="field_textarea.tpl" field=$register_text}}
		<div class="submit">
			<input type="submit" name="page_site" class="btn btn-primary" value="{{$submit}}"/>
		</div>
	</form>

	<p class="udp-managed-help">{{$help nofilter}}</p>
</div>
